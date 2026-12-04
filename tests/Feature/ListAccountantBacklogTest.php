<?php

use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

uses(RefreshDatabase::class);

/**
 * `orders:accountant-backlog` — lưới vét cho đơn đã giao mà chưa vào sổ kế toán.
 *
 * Hai job đồng bộ có ngân sách thử lại HỮU HẠN; hết ngân sách là đơn nằm lại vĩnh viễn
 * (05/09/2026: 7 đơn, 5.367.500đ). Lệnh này là đường tìm ra chúng — nên điều phải khoá
 * chặt bằng test là "MẶC ĐỊNH KHÔNG ĐỘNG VÀO SỔ": chỉ `--apply` mới được bắn job.
 */
function backlogConfig(bool $enabled = true): void
{
    Config::set('services.accountant_sync.enabled', $enabled);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');
}

function backlogOrder(array $overrides = []): Order
{
    $suffix = (string) (Order::query()->count() + 1);

    $user = User::forceCreate([
        'name' => 'Backlog User',
        'username' => 'backlog-user-'.$suffix,
        'email' => 'backlog'.$suffix.'@example.com',
        'password' => bcrypt('password'),
    ]);

    return Order::forceCreate(array_merge([
        'user_id' => $user->id,
        'code' => 'BL-'.str_pad($suffix, 4, '0', STR_PAD_LEFT),
        'total_amount' => 350000,
        'status' => Order::STATUS_DELIVERED,
        'accountant_synced_at' => null,
        'accountant_invoiced_at' => null,
    ], $overrides));
}

/** Đơn đã giao, chưa từng lên sổ — cần `SyncOrderToAccountantJob`. */
function orderMissingSalesOrder(array $overrides = []): Order
{
    return backlogOrder(array_merge(['accountant_synced_at' => null], $overrides));
}

/** Đơn đã có SO nhưng chưa xuất hoá đơn — cần `CreateAccountantInvoiceJob`. */
function orderMissingInvoice(array $overrides = []): Order
{
    return backlogOrder(array_merge([
        'accountant_synced_at' => now()->subHours(2),
        'accountant_invoiced_at' => null,
    ], $overrides));
}

it('mặc định CHỈ IN BẢNG, không bắn job nào', function () {
    backlogConfig();
    Bus::fake();

    $missingSo = orderMissingSalesOrder();
    $missingHd = orderMissingInvoice();

    $this->artisan('orders:accountant-backlog')
        ->expectsOutputToContain($missingSo->code)
        ->expectsOutputToContain($missingHd->code)
        ->assertSuccessful();

    // Đây là chốt quan trọng nhất của cả file: chạy lệnh mà không gõ cờ thì SỔ KẾ TOÁN
    // KHÔNG bị đụng tới một dòng nào.
    Bus::assertNothingDispatched();
});

it('chỉ bắn job khi có --apply, và bắn đúng job cho từng lỗ hổng', function () {
    backlogConfig();
    Bus::fake();

    $missingSo = orderMissingSalesOrder();
    $missingHd = orderMissingInvoice();

    $this->artisan('orders:accountant-backlog --apply')->assertSuccessful();

    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 1);
    Bus::assertDispatched(
        SyncOrderToAccountantJob::class,
        fn (SyncOrderToAccountantJob $job): bool => $job->orderId === $missingSo->id
    );

    Bus::assertDispatchedTimes(CreateAccountantInvoiceJob::class, 1);
    Bus::assertDispatched(
        CreateAccountantInvoiceJob::class,
        fn (CreateAccountantInvoiceJob $job): bool => $job->orderId === $missingHd->id
    );
});

it('không đếm hai lần: đơn thiếu SO không nằm luôn trong nhóm thiếu HD', function () {
    backlogConfig();
    Bus::fake();

    // Đơn này thiếu CẢ SO lẫn HD. `SyncOrderToAccountantJob` tự bắn tiếp job HD khi đơn
    // đã đạt `delivering`, nên bắn thêm ở đây là dựng hoá đơn cho một SO chưa tồn tại.
    orderMissingSalesOrder(['status' => Order::STATUS_DELIVERED]);

    $this->artisan('orders:accountant-backlog --apply')->assertSuccessful();

    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 1);
    Bus::assertNotDispatched(CreateAccountantInvoiceJob::class);
});

it('bỏ qua đơn con của một lần tách (chứng từ nằm ở đơn gốc)', function () {
    backlogConfig();
    Bus::fake();

    $parent = orderMissingSalesOrder();
    orderMissingSalesOrder([Order::COVERED_BY_COLUMN => $parent->id]);

    $this->artisan('orders:accountant-backlog --apply')->assertSuccessful();

    // Bắn job cho đơn con là ghi doanh thu HAI LẦN cho cùng một lô hàng.
    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 1);
    Bus::assertDispatched(
        SyncOrderToAccountantJob::class,
        fn (SyncOrderToAccountantJob $job): bool => $job->orderId === $parent->id
    );
});

it('bỏ qua đơn chưa vào "Đang in" — chưa tới lượt lên sổ', function () {
    backlogConfig();
    Bus::fake();

    orderMissingSalesOrder(['status' => Order::STATUS_CREATED]);
    orderMissingSalesOrder(['status' => Order::STATUS_PRINTING]);
    orderMissingInvoice(['status' => Order::STATUS_PRINTING]);
    orderMissingInvoice(['status' => Order::STATUS_CANCELLED]);

    $this->artisan('orders:accountant-backlog --apply')->assertSuccessful();

    Bus::assertNothingDispatched();
});

it('đơn đang in đã tới lượt lên sổ, kể cả khi chưa sản phẩm nào xong', function () {
    backlogConfig();
    Bus::fake();

    $missingSo = orderMissingSalesOrder(['status' => Order::STATUS_PRINTED]);
    $missingHd = orderMissingInvoice(['status' => Order::STATUS_PRINTED]);

    $this->artisan('orders:accountant-backlog --apply')->assertSuccessful();

    Bus::assertDispatched(
        SyncOrderToAccountantJob::class,
        fn (SyncOrderToAccountantJob $job): bool => $job->orderId === $missingSo->id
    );
    Bus::assertDispatched(
        CreateAccountantInvoiceJob::class,
        fn (CreateAccountantInvoiceJob $job): bool => $job->orderId === $missingHd->id
    );
});

it('--gap=so chỉ đụng lỗ hổng SO', function () {
    backlogConfig();
    Bus::fake();

    orderMissingSalesOrder();
    orderMissingInvoice();

    $this->artisan('orders:accountant-backlog --gap=so --apply')->assertSuccessful();

    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 1);
    Bus::assertNotDispatched(CreateAccountantInvoiceJob::class);
});

it('--gap=hd chỉ đụng lỗ hổng HD', function () {
    backlogConfig();
    Bus::fake();

    orderMissingSalesOrder();
    orderMissingInvoice();

    $this->artisan('orders:accountant-backlog --gap=hd --apply')->assertSuccessful();

    Bus::assertDispatchedTimes(CreateAccountantInvoiceJob::class, 1);
    Bus::assertNotDispatched(SyncOrderToAccountantJob::class);
});

it('--gap lạ thì DỪNG chứ không tự đoán', function () {
    backlogConfig();
    Bus::fake();

    orderMissingSalesOrder();

    $this->artisan('orders:accountant-backlog --gap=tat-ca --apply')->assertFailed();

    Bus::assertNothingDispatched();
});

it('--limit chặn số job bắn ra mỗi lượt', function () {
    backlogConfig();
    Bus::fake();

    orderMissingSalesOrder();
    orderMissingSalesOrder();
    orderMissingSalesOrder();

    // Trần này là thứ giữ cho lệnh không dội hàng trăm job vào queue lúc vào vụ.
    $this->artisan('orders:accountant-backlog --limit=2 --apply')->assertSuccessful();

    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 2);
});

it('--days cắt đơn cũ ra khỏi phạm vi, --days=0 quét hết lịch sử', function () {
    backlogConfig();
    Bus::fake();

    orderMissingSalesOrder(['created_at' => now()->subDays(120)]);

    $this->artisan('orders:accountant-backlog --apply')->assertSuccessful();
    Bus::assertNothingDispatched();

    $this->artisan('orders:accountant-backlog --days=0 --apply')->assertSuccessful();
    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 1);
});

it('từ chối --apply khi cờ đồng bộ đang tắt, thay vì bắn job rỗng', function () {
    backlogConfig(enabled: false);
    Bus::fake();

    orderMissingSalesOrder();

    $this->artisan('orders:accountant-backlog --apply')->assertFailed();

    // Job bắn ra lúc này chỉ `return` ở dòng đầu: đốt worker mà không đơn nào vào sổ.
    Bus::assertNothingDispatched();
});

it('log của lượt chạy thử chở khoá dry_run = true', function () {
    backlogConfig();
    Bus::fake();
    orderMissingSalesOrder();

    $channel = Mockery::mock(LoggerInterface::class);
    $channel->shouldReceive('info')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => ($context['dry_run'] ?? null) === true);

    Log::partialMock()->shouldReceive('channel')->with('important')->andReturn($channel);

    $this->artisan('orders:accountant-backlog')->assertSuccessful();
});

it('log của lượt ghi thật chở khoá dry_run = false và liệt kê mã đơn', function () {
    backlogConfig();
    Bus::fake();
    $order = orderMissingSalesOrder();

    // Tiền lệ 05/09/2026: một lượt chạy thử đẻ 107 dòng log không phân biệt được với ghi
    // thật. Hai lượt phải đọc ra khác nhau NGAY TRÊN DÒNG LOG, không phải suy từ ngữ cảnh.
    $channel = Mockery::mock(LoggerInterface::class);
    $channel->shouldReceive('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => ($context['dry_run'] ?? null) === false
            && in_array($order->code, $context['missing_so'] ?? [], true));

    Log::partialMock()->shouldReceive('channel')->with('important')->andReturn($channel);

    $this->artisan('orders:accountant-backlog --apply')->assertSuccessful();
});

it('tự chạy bù lúc 18:00 và 23:30 giờ Việt Nam, có --apply', function () {
    $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'orders:accountant-backlog'))
        ->values();

    expect($events)->toHaveCount(2)
        ->and($events->pluck('expression')->all())->toBe(['0 18 * * *', '30 23 * * *'])
        ->and($events->pluck('timezone')->unique()->all())->toBe(['Asia/Ho_Chi_Minh']);

    $events->each(fn ($event) => expect((string) $event->command)
        ->toContain('--apply')
        ->toContain('--gap=all'));
});
