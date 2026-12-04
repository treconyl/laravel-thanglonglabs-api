<?php

use App\Events\Order\OrderStatusChanged;
use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Listeners\Order\CreateAccountantInvoice;
use App\Listeners\Order\SyncCheckedOrder;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const INVOICE_ENDPOINT = 'http://accountant.example.test/api/order-invoice';

function invoiceConfig(): void
{
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.invoice_endpoint', INVOICE_ENDPOINT);
    Config::set('services.accountant_sync.token', 'test-token');
    Config::set('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN');
}

function makeInvoiceOrder(array $overrides = []): Order
{
    $suffix = (string) (Order::query()->count() + 1);

    $user = User::forceCreate([
        'name' => 'Test User',
        'username' => 'invoice-user-'.$suffix,
        'email' => 'invoice'.$suffix.'@example.com',
        'password' => bcrypt('password'),
    ]);

    return Order::forceCreate(array_merge([
        'user_id' => $user->id,
        'code' => 'SO-INV-'.$suffix,
        'total_amount' => 100000,
        'status' => Order::STATUS_DELIVERING,
        'accountant_synced_at' => now(),
        'accountant_invoiced_at' => null,
    ], $overrides));
}

function fakeInvoiceOk(): void
{
    Http::fake([
        INVOICE_ENDPOINT => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);
}

it('posts the minimal invoice payload to the accountant endpoint', function () {
    invoiceConfig();
    $order = makeInvoiceOrder();
    fakeInvoiceOk();

    (new CreateAccountantInvoiceJob($order->id))->handle();

    expect($order->fresh()->accountant_invoiced_at)->not->toBeNull();

    Http::assertSent(function ($request) use ($order) {
        $data = $request->data();

        return $request->url() === INVOICE_ENDPOINT
            && $request->method() === 'POST'
            && $request->hasHeader('X-WORKSHOP-TOKEN', 'test-token')
            && array_keys($data) === ['order']
            && array_keys($data['order']) === ['code', 'status', 'ready_at']
            && $data['order']['code'] === $order->code
            && $data['order']['status'] === Order::STATUS_DELIVERING
            && $data['order']['ready_at'] === now()->toDateString();
    });
});

it('derives the invoice endpoint from the sync endpoint when not configured', function () {
    invoiceConfig();
    Config::set('services.accountant_sync.invoice_endpoint', null);
    $order = makeInvoiceOrder();
    fakeInvoiceOk();

    (new CreateAccountantInvoiceJob($order->id))->handle();

    Http::assertSent(fn ($request) => $request->url() === INVOICE_ENDPOINT);
});

it('does not send when the order has no SO synced yet', function () {
    invoiceConfig();
    $order = makeInvoiceOrder(['accountant_synced_at' => null]);
    fakeInvoiceOk();

    (new CreateAccountantInvoiceJob($order->id))->handle();

    Http::assertNothingSent();
    expect($order->fresh()->accountant_invoiced_at)->toBeNull();
});

it('does not send while the order is only "Chuẩn bị in" (printing)', function () {
    invoiceConfig();
    $order = makeInvoiceOrder(['status' => Order::STATUS_PRINTING]);
    fakeInvoiceOk();

    (new CreateAccountantInvoiceJob($order->id))->handle();

    Http::assertNothingSent();
    expect($order->fresh()->accountant_invoiced_at)->toBeNull();
});

it('skips an order that was already invoiced', function () {
    invoiceConfig();
    $order = makeInvoiceOrder([
        'status' => Order::STATUS_DELIVERED,
        'accountant_invoiced_at' => now()->subDay(),
    ]);
    fakeInvoiceOk();

    (new CreateAccountantInvoiceJob($order->id))->handle();

    Http::assertNothingSent();
});

it('does not mark the order invoiced when the accountant rejects the signal', function () {
    invoiceConfig();
    $order = makeInvoiceOrder();

    Http::fake([
        INVOICE_ENDPOINT => Http::response(['status' => false, 'message' => 'Không tìm thấy SO'], 200),
    ]);

    (new CreateAccountantInvoiceJob($order->id))->handle();

    Http::assertSentCount(1);
    expect($order->fresh()->accountant_invoiced_at)->toBeNull();
});

it('rethrows HTTP transport errors so the queue retries', function () {
    invoiceConfig();
    $order = makeInvoiceOrder();

    Http::fake(function () {
        throw new ConnectionException('Connection refused');
    });

    expect(fn () => (new CreateAccountantInvoiceJob($order->id))->handle())
        ->toThrow(ConnectionException::class);

    expect($order->fresh()->accountant_invoiced_at)->toBeNull();
});

it('does nothing when the accountant sync is disabled', function () {
    invoiceConfig();
    Config::set('services.accountant_sync.enabled', false);
    $order = makeInvoiceOrder();
    fakeInvoiceOk();

    (new CreateAccountantInvoiceJob($order->id))->handle();

    Http::assertNothingSent();
});

it('dispatches the invoice job when an order moves to delivering', function () {
    Bus::fake();
    $order = makeInvoiceOrder(['status' => Order::STATUS_PRODUCED]);

    (new CreateAccountantInvoice)->handle(
        new OrderStatusChanged($order, Order::STATUS_PRODUCED, Order::STATUS_DELIVERING)
    );

    Bus::assertDispatchedTimes(CreateAccountantInvoiceJob::class, 1);
});

it('dispatches SO and invoice jobs as soon as an order moves to "Đang in" (printed)', function () {
    Bus::fake();
    $order = makeInvoiceOrder(['status' => Order::STATUS_PRINTED, 'accountant_synced_at' => null]);
    $event = new OrderStatusChanged($order, Order::STATUS_PRINTING, Order::STATUS_PRINTED);

    (new SyncCheckedOrder)->handle($event);
    (new CreateAccountantInvoice)->handle($event);

    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 1);
    Bus::assertDispatchedTimes(CreateAccountantInvoiceJob::class, 1);
});

it('does not dispatch SO or invoice jobs for statuses outside the pipeline', function () {
    Bus::fake();
    $order = makeInvoiceOrder(['status' => Order::STATUS_CANCELLED]);
    $event = new OrderStatusChanged($order, Order::STATUS_CREATED, Order::STATUS_CANCELLED);

    (new SyncCheckedOrder)->handle($event);
    (new CreateAccountantInvoice)->handle($event);

    Bus::assertNotDispatched(SyncOrderToAccountantJob::class);
    Bus::assertNotDispatched(CreateAccountantInvoiceJob::class);
});

it('sends the invoice while "Đang in" even when no item has finished production', function () {
    invoiceConfig();
    $order = makeInvoiceOrder(['status' => Order::STATUS_PRINTED]);
    \App\Models\OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'AP60904KVB',
        'product_name' => '60X90 4K Viền Bạc',
        'quantity' => 1,
        'base_price' => 50000,
        'line_total' => 50000,
        'status' => \App\Models\OrderItem::STATUS_IN_PRODUCTION,
        'cnc_confirmed_by' => null,
    ]);
    \App\Models\OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'T24KNK1',
        'product_name' => 'Khung T2',
        'quantity' => 1,
        'base_price' => 50000,
        'line_total' => 50000,
        'status' => \App\Models\OrderItem::STATUS_IN_PRODUCTION,
        'cnc_confirmed_by' => null,
    ]);
    fakeInvoiceOk();

    (new CreateAccountantInvoiceJob($order->id))->handle();

    Http::assertSentCount(1);
    expect($order->fresh()->accountant_invoiced_at)->not->toBeNull();
});
