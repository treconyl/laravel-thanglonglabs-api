<?php

use App\Models\Material;
use App\Models\MaterialConsumption;
use App\Models\MaterialTransaction;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Material\FrameCuttingService;
use App\Services\Material\MaterialConsumptionService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function consumptionOrder(): Order
{
    $owner = User::forceCreate([
        'name' => 'Stock owner', 'username' => 'stock-owner', 'email' => 'stock-owner@example.com',
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER,
    ]);

    return Order::query()->create([
        'code' => 'ODSTOCK1', 'user_id' => $owner->id, 'status' => Order::STATUS_PRINTING, 'sort_order' => 1,
        'payment_status' => 'unpaid', 'total_amount' => 0, 'customer_name' => $owner->name, 'shop_name' => 'Shop',
        'delivery_name' => 'Receiver', 'delivery_phone' => '0901111111', 'delivery_address' => '1 Street',
        'rush' => false, 'color_test' => false, 'split_delivery' => false,
    ]);
}

function stockMaterial(string $code, float $stock): Material
{
    return Material::forceCreate([
        'code' => $code, 'name' => $code, 'category' => 'frame', 'unit' => 'Mét dài',
        'current_stock' => $stock, 'auto_consume_from_orders' => true,
    ]);
}

/** Service whose demand calculation is pinned, so the test drives only the stock bookkeeping. */
function consumptionServiceWithDemands(array $demands): MaterialConsumptionService
{
    $service = Mockery::mock(MaterialConsumptionService::class, [app(FrameCuttingService::class)])->makePartial();
    $service->shouldReceive('calculateEstimatedDemand')->andReturn($demands);

    return $service;
}

it('does not link a zero-quantity consumption to the previous material transaction', function () {
    $order = consumptionOrder();
    $bar = stockMaterial('BAR-1', 10);
    $reusedOnly = stockMaterial('BAR-2', 5);

    consumptionServiceWithDemands([
        ['material_id' => $bar->id, 'quantity' => 2.5, 'details' => []],
        ['material_id' => $reusedOnly->id, 'quantity' => 0, 'details' => []],
    ])->processActualConsumption($order);

    $first = MaterialConsumption::where('material_id', $bar->id)->sole();
    $second = MaterialConsumption::where('material_id', $reusedOnly->id)->sole();

    expect($first->transaction_id)->toBe(MaterialTransaction::where('material_id', $bar->id)->sole()->id)
        ->and($second->transaction_id)->toBeNull()
        ->and((float) $bar->fresh()->current_stock)->toBe(7.5)
        ->and((float) $reusedOnly->fresh()->current_stock)->toBe(5.0);
});

it('deducts once and refunds once across repeated print and cancel events', function () {
    $order = consumptionOrder();
    $bar = stockMaterial('BAR-1', 10);
    $service = consumptionServiceWithDemands([['material_id' => $bar->id, 'quantity' => 3, 'details' => []]]);

    expect($service->processActualConsumption($order))->toBeTrue()
        ->and($service->processActualConsumption($order))->toBeFalse()
        ->and((float) $bar->fresh()->current_stock)->toBe(7.0)
        ->and($service->processOrderCancellation($order))->toBeTrue()
        ->and($service->processOrderCancellation($order))->toBeFalse()
        ->and((float) $bar->fresh()->current_stock)->toBe(10.0);
});

it('books an admin stock correction against the stock committed just before it, not the stale page value', function () {
    $admin = User::forceCreate([
        'name' => 'Stock admin', 'username' => 'stock-admin', 'email' => 'stock-admin@example.com',
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]);
    $admin->roles()->sync([Role::query()->firstOrCreate(['name' => User::ROLE_SUPER_ADMIN], ['display_name' => 'sa', 'description' => 'sa'])->id]);
    Sanctum::actingAs($admin);
    $bar = stockMaterial('BAR-1', 10);

    // A production deduction commits between the controller's first read and its transaction.
    Event::listen(TransactionBeginning::class, function () use ($bar) {
        static $done = false;
        if (! $done) {
            $done = true;
            DB::table('materials')->where('id', $bar->id)->update(['current_stock' => 7]);
        }
    });

    $this->putJson("/api/v1/admin/materials/{$bar->id}", ['current_stock' => 12])->assertOk()->assertJsonPath('status', true);

    $tx = MaterialTransaction::where('material_id', $bar->id)->sole();
    expect((float) $tx->before_stock)->toBe(7.0)
        ->and((float) $tx->quantity)->toBe(5.0)
        ->and((float) $bar->fresh()->current_stock)->toBe(12.0);
});
