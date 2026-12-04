<?php

use App\Models\Material;
use App\Models\Order;
use App\Models\User;
use App\Services\Material\FrameCuttingService;
use App\Services\Material\MaterialConsumptionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

// Committed rows (no wrapping transaction) so a second connection can hold a row lock on them.
uses(DatabaseTruncation::class);

/**
 * Stock deduction / refund must take the order row lock before reading the "already done" rows,
 * or two concurrent status events both deduct (or both refund). A second connection holds that
 * lock; the service must then wait (and hit lock_timeout) instead of running unguarded.
 */
function lockedOrderRun(Closure $run): void
{
    config(['database.connections.pgsql_blocker' => config('database.connections.pgsql')]);
    $blocker = DB::connection('pgsql_blocker');
    $owner = User::forceCreate([
        'name' => 'Lock owner', 'username' => 'lock-owner', 'email' => 'lock-owner@example.com',
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER,
    ]);
    $order = Order::query()->create([
        'code' => 'ODLOCK1', 'user_id' => $owner->id, 'status' => Order::STATUS_PRINTING, 'sort_order' => 1,
        'payment_status' => 'unpaid', 'total_amount' => 0, 'customer_name' => $owner->name, 'shop_name' => 'Shop',
        'delivery_name' => 'Receiver', 'delivery_phone' => '0901111111', 'delivery_address' => '1 Street',
        'rush' => false, 'color_test' => false, 'split_delivery' => false,
    ]);
    $material = Material::forceCreate(['code' => 'BAR-LOCK', 'name' => 'Bar', 'category' => 'frame', 'unit' => 'Mét dài', 'current_stock' => 10, 'auto_consume_from_orders' => true]);
    $service = Mockery::mock(MaterialConsumptionService::class, [app(FrameCuttingService::class)])->makePartial();
    $service->shouldReceive('calculateEstimatedDemand')->andReturn([['material_id' => $material->id, 'quantity' => 1, 'details' => []]]);

    $blocker->beginTransaction();
    $blocker->select('select id from orders where id = ? for update', [$order->id]);
    DB::statement("SET lock_timeout = '300ms'");

    try {
        expect(fn () => $run($service, $order))->toThrow(QueryException::class, 'lock timeout');
    } finally {
        DB::statement('RESET lock_timeout');
        $blocker->rollBack();
        $blocker->disconnect();
    }
}

it('waits for the order row lock before deducting stock', function () {
    lockedOrderRun(fn (MaterialConsumptionService $service, Order $order) => $service->processActualConsumption($order));
});

it('waits for the order row lock before refunding stock on cancel', function () {
    lockedOrderRun(fn (MaterialConsumptionService $service, Order $order) => $service->processOrderCancellation($order));
});
