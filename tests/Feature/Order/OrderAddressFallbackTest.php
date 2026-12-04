<?php

/** The order's address wins; the default address is used only when the order has none, never half of it. */

use App\Http\Resources\Order\OrderCollection;
use App\Http\Resources\Order\OrderResource;
use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Address;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('never mixes the order address with the default address', function (?string $line, ?string $province, array $expected) {
    $user = User::factory()->create(['username' => 'addr-fallback']);
    Address::query()->create([
        'user_id' => $user->id,
        'name' => 'Home',
        'address_type' => 'home',
        'address_line' => '1 Le Loi',
        'province' => 'Thành phố Hồ Chí Minh',
        'is_default' => true,
    ]);
    $order = Order::query()->forceCreate([
        'code' => 'AF000001',
        'user_id' => $user->id,
        'status' => Order::STATUS_CREATED,
        'total_amount' => 0,
        'address_line' => $line,
        'province' => $province,
    ])->load('user.addresses', 'user.parentAccount.addresses');

    $request = Request::create('/');
    $detail = (new OrderResource($order))->toArray($request);
    $row = (new OrderCollection($order))->toArray($request);

    foreach ([$detail, $row] as $out) {
        expect([$out['address_line'], $out['province']])->toBe($expected);
    }
})->with([
    'line only' => ['15 Bach Dang, Da Nang', null, ['15 Bach Dang, Da Nang', null]],
    'province only' => [null, 'Đà Nẵng', [null, 'Đà Nẵng']],
    'both empty' => [null, null, ['1 Le Loi', 'Thành phố Hồ Chí Minh']],
    'blank line is no address' => ['   ', null, ['1 Le Loi', 'Thành phố Hồ Chí Minh']],
    'blank line is not shown' => ['   ', 'Đà Nẵng', [null, 'Đà Nẵng']],
]);

/** Owner with a default home address, plus a carrier entry that must never act as an address. */
function addressOwner(): User
{
    $owner = User::factory()->create(['username' => 'addr-owner', 'is_staff' => User::IS_USER, 'status' => User::ACTIVE]);
    foreach ([['carrier', 'Nha xe 51B', null], ['home', '1 Le Loi', 'Thành phố Hồ Chí Minh']] as [$type, $line, $province]) {
        Address::query()->create([
            'user_id' => $owner->id,
            'name' => 'Home',
            'phone' => '0900000009',
            'address_type' => $type,
            'address_line' => $line,
            'province' => $province,
            'is_default' => true,
        ]);
    }

    return $owner;
}

function addressAdmin(): User
{
    $admin = User::factory()->create(['username' => 'addr-admin', 'is_staff' => User::IS_STAFF, 'status' => User::ACTIVE]);
    $admin->roles()->attach(Role::query()->firstOrCreate(['name' => User::ROLE_SUPER_ADMIN], ['description' => 't'])->id);

    return $admin;
}

/** @param array<string, mixed> $attributes */
function addressOrder(User $user, array $attributes): Order
{
    return Order::query()->forceCreate([
        'code' => 'AF000002',
        'user_id' => $user->id,
        'status' => Order::STATUS_PRODUCED,
        'total_amount' => 100000,
        'delivery_address' => 'Nha xe 51B',
        ...$attributes,
    ]);
}

dataset('order address', [
    'line only' => ['15 P. Bến Thành', null, '15 P. Bến Thành'],
    'province only' => [null, 'Đà Nẵng', 'Đà Nẵng'],
    'both empty' => [null, null, '1 Le Loi, Thành phố Hồ Chí Minh'],
]);

it('prints the winning address on the A5 slip', function (?string $line, ?string $province, string $expected) {
    $order = addressOrder(addressOwner(), ['address_line' => $line, 'province' => $province]);
    Sanctum::actingAs(addressAdmin());

    $this->getJson("/api/v1/admin/orders/{$order->id}/a5-slips/history")
        ->assertOk()
        ->assertJsonPath('result.customer_address', $expected);
})->with('order address');

it('takes the A5 recipient from the order first, then the shop owner profile', function (?string $name, ?string $phone, array $expected) {
    $staff = User::factory()->create(['username' => 'addr-staff', 'parent_user_id' => addressOwner()->id]);
    $order = addressOrder($staff, ['delivery_name' => $name, 'delivery_phone' => $phone, 'customer_name' => 'Buyer', 'customer_phone' => '0900000001']);
    Sanctum::actingAs(addressAdmin());

    $this->getJson("/api/v1/admin/orders/{$order->id}/a5-slips/history")
        ->assertOk()
        ->assertJsonPath('result.customer_name', $expected[0])
        ->assertJsonPath('result.customer_phone', $expected[1])
        ->assertJsonPath('result.customer_address', '1 Le Loi, Thành phố Hồ Chí Minh');
})->with([
    'on the order' => ['Receiver', '0911111111', ['Receiver', '0911111111']],
    'not on the order' => [null, null, ['Home', '0900000009']],
]);

it('sends the winning address to the workshop slip', function (?string $line, ?string $province, string $expected) {
    config(['services.workshop.callback_token' => 'addr-token']);
    $order = addressOrder(addressOwner(), ['address_line' => $line, 'province' => $province]);

    $this->withHeader('X-WORKSHOP-TOKEN', 'addr-token')
        ->getJson('/api/workshop/order/'.$order->code)
        ->assertSuccessful()
        ->assertJsonPath('data.dia_chi', $expected);
})->with('order address');

it('syncs the winning address to the accountant', function (?string $line, ?string $province, string $expected) {
    config([
        'services.accountant_sync.enabled' => true,
        'services.accountant_sync.endpoint' => 'http://accountant.example.test/api/order-sync',
        'services.accountant_sync.token' => 'test-token',
    ]);
    Bus::fake([CreateAccountantInvoiceJob::class]);
    Http::fake(['http://accountant.example.test/*' => Http::response(['status' => true])]);
    $order = addressOrder(addressOwner(), ['address_line' => $line, 'province' => $province]);
    OrderItem::forceCreate(['order_id' => $order->id, 'product_name' => 'A4', 'quantity' => 1, 'base_price' => 100000, 'line_total' => 100000, 'images' => []]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(fn ($request) => $request->data()['customer']['address'] === $expected);
})->with('order address');

it('prints the winning address on the customer invoice', function (?string $line, ?string $province, string $expected) {
    $owner = addressOwner();
    $order = addressOrder($owner, ['address_line' => $line, 'province' => $province]);
    Sanctum::actingAs($owner);
    $address = null;
    View::composer('invoices.sales-invoice', function ($view) use (&$address) {
        $address = $view->getData()['customerAddress'];
    });

    $this->get("/api/v1/user/orders/{$order->id}/invoice")->assertOk();

    expect($address)->toBe($expected);
})->with('order address');

it('backfills the owner address only into an order that has none', function (?string $line, ?string $province, array $expected) {
    $staff = User::factory()->create(['username' => 'addr-staff', 'parent_user_id' => addressOwner()->id]);
    $order = addressOrder($staff, ['address_line' => $line, 'province' => $province, 'delivery_address' => null]);

    $this->artisan('orders:backfill-shop-info')->assertSuccessful();

    $order->refresh();
    expect([$order->address_line, $order->province, $order->delivery_address])->toBe($expected);
})->with([
    'line only' => ['15 Bach Dang', null, ['15 Bach Dang', null, null]],
    'province only' => [null, 'Đà Nẵng', [null, 'Đà Nẵng', null]],
    'both empty, carrier entry skipped' => [null, null, ['1 Le Loi', 'Thành phố Hồ Chí Minh', null]],
]);

it('does not keep the old province in the address book on an admin address edit', function () {
    $owner = addressOwner();
    $order = addressOrder($owner, ['address_line' => null, 'province' => null]);
    Sanctum::actingAs(addressAdmin());

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-info", ['address_line' => '15 Bach Dang', 'province' => ''])
        ->assertOk()
        ->assertJsonPath('status', true);

    $home = $owner->addresses()->where('address_type', 'home')->sole();
    expect([$home->address_line, $home->province])->toBe(['15 Bach Dang', null]);
});

it('replaces the whole pair when an admin edit sends the line without a province', function () {
    $order = addressOrder(addressOwner(), ['address_line' => '9 Old Street', 'province' => 'Đà Nẵng']);
    Sanctum::actingAs(addressAdmin());

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-info", ['address_line' => '15 Bach Dang'])
        ->assertOk()
        ->assertJsonPath('result.province', null);

    expect($order->fresh()->province)->toBeNull();
});

it('backfills an address-less order even when its carrier, shop and name are filled', function () {
    $owner = addressOwner();
    $staff = User::factory()->create(['username' => 'addr-staff', 'parent_user_id' => $owner->id]);
    $order = addressOrder($staff, ['shop_name' => 'Shop', 'customer_name' => 'Buyer']);

    $this->artisan('orders:backfill-shop-info')->assertSuccessful();

    expect([$order->fresh()->address_line, $order->fresh()->delivery_address])->toBe(['1 Le Loi', 'Nha xe 51B']);
});
