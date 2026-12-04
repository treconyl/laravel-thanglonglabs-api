<?php

use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

uses(RefreshDatabase::class);

/**
 * Ngân sách thử lại của hai job đồng bộ kế toán, và dấu vết để lại khi hết ngân sách.
 *
 * Mức cũ (3 lượt / `[10, 30, 60]`) cho một đường đi TIỀN chỉ ~90 giây. Ngày 05/09/2026 log
 * ngày bị sai chủ sở hữu ⇒ endpoint kế toán trả HTTP 500 vài phút ⇒ 7 đơn đã giao
 * (5.367.500đ) tiêu hết lượt rồi nằm lại vĩnh viễn, KHÔNG một dòng log nào tra được theo
 * mã đơn.
 *
 * Test này khoá hai điều đó: (1) ngân sách nằm trong khoảng 15–30 phút, không dài hơn —
 * job hỏng vĩnh viễn mà thử mãi là ngốn worker lúc vào vụ; (2) hết lượt thì `failed()`
 * ghi ra kênh 60 ngày kèm MÃ ĐƠN.
 */
function retryBudgetSeconds(object $job): int
{
    // Đúng cách `Worker::calculateBackoff()` đọc: bậc thứ N cho lượt thứ N, hết bậc thì
    // lặp lại bậc cuối. `$tries` lượt ⇒ `$tries - 1` lần chờ.
    $ladder = $job->backoff;
    $total = 0;

    for ($attempt = 1; $attempt < $job->tries; $attempt++) {
        $total += (int) ($ladder[$attempt - 1] ?? last($ladder));
    }

    return $total;
}

function retryBudgetOrder(array $overrides = []): Order
{
    $suffix = (string) (Order::query()->count() + 1);

    $user = User::forceCreate([
        'name' => 'Retry User',
        'username' => 'retry-user-'.$suffix,
        'email' => 'retry'.$suffix.'@example.com',
        'password' => bcrypt('password'),
    ]);

    return Order::forceCreate(array_merge([
        'user_id' => $user->id,
        'code' => 'RB-'.str_pad($suffix, 4, '0', STR_PAD_LEFT),
        'total_amount' => 500000,
        'status' => Order::STATUS_DELIVERED,
    ], $overrides));
}

it('cho mỗi job đồng bộ một ngân sách thử lại 15–30 phút', function (string $jobClass) {
    $job = new $jobClass(1);
    $budget = retryBudgetSeconds($job);

    expect($budget)->toBeGreaterThanOrEqual(15 * 60)
        ->and($budget)->toBeLessThanOrEqual(30 * 60)
        // Trần trên là có chủ ý: `tries` vô hạn thì job hỏng vĩnh viễn sẽ ngốn worker
        // đúng lúc vào vụ, và đơn vẫn không bao giờ vào sổ.
        ->and($job->tries)->toBeLessThanOrEqual(12);
})->with([
    SyncOrderToAccountantJob::class,
    CreateAccountantInvoiceJob::class,
]);

it('bậc thang backoff phải giãn dần, không phải một hằng số lặp lại', function (string $jobClass) {
    $ladder = (new $jobClass(1))->backoff;

    expect($ladder)->not->toBeEmpty()
        ->and($ladder[0])->toBeLessThan($ladder[count($ladder) - 1]);
})->with([
    SyncOrderToAccountantJob::class,
    CreateAccountantInvoiceJob::class,
]);

it('ghi mã đơn ra kênh important khi hết lượt thử lại', function (string $jobClass) {
    $order = retryBudgetOrder();

    $channel = Mockery::mock(LoggerInterface::class);
    $channel->shouldReceive('error')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => ($context['order_code'] ?? null) === $order->code
            && ($context['order_id'] ?? null) === $order->id
            && str_contains((string) ($context['error'] ?? ''), 'kế toán sập'));

    Log::partialMock()->shouldReceive('channel')->with('important')->andReturn($channel);

    (new $jobClass($order->id))->failed(new RuntimeException('kế toán sập'));
})->with([
    SyncOrderToAccountantJob::class,
    CreateAccountantInvoiceJob::class,
]);

it('không kéo worker chết theo khi chính việc ghi log đang hỏng', function (string $jobClass) {
    $order = retryBudgetOrder();

    // `Job::fail()` KHÔNG bắt exception của `failed()`. Mà thủ phạm ngày 05/09 chính là
    // log hỏng quyền ghi — nhánh dọn dẹp không được phép chết vì đúng cái lỗi đó.
    Log::partialMock()
        ->shouldReceive('channel')
        ->with('important')
        ->andThrow(new RuntimeException('storage/logs không ghi được'));

    expect(fn () => (new $jobClass($order->id))->failed(new RuntimeException('kế toán sập')))
        ->not->toThrow(RuntimeException::class);
})->with([
    SyncOrderToAccountantJob::class,
    CreateAccountantInvoiceJob::class,
]);
