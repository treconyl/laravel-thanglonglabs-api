<?php

use App\Models\Order;
use App\Support\AccountantSyncMilestone;

it('exposes the canonical order-status metadata via the public endpoint', function () {
    $response = $this->getJson('/api/order-statuses');

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonCount(count(Order::statusMeta()), 'result.statuses');

    $statuses = $response->json('result.statuses');

    // Đúng thứ tự pipeline + đủ khoá.
    expect(array_column($statuses, 'key'))->toBe(array_keys(Order::statusMeta()));

    foreach ($statuses as $status) {
        expect($status['label'])->not->toBe('')
            ->and($status['note'])->not->toBe('')
            ->and($status)->toHaveKeys(['key', 'label', 'note', 'group', 'shipper_actionable', 'system', 'sort']);
    }
});

it('keeps status label + note in sync with statusMeta as the single source', function () {
    foreach (Order::statusMeta() as $key => $meta) {
        expect(Order::statusLabel($key))->toBe($meta['label'])
            ->and(Order::getStatusNote($key))->toBe($meta['note']);
    }
});

it('no longer exposes the removed failed status, but still labels old log rows', function () {
    $this->getJson('/api/order-statuses')->assertOk()->assertJsonCount(8, 'result.statuses');

    expect(Order::statusMeta())->not->toHaveKey('failed')
        ->and(Order::shipperVisibleStatusList())->not->toContain('failed')
        ->and(Order::statusLabel('failed'))->toBe('Đơn lỗi (cũ)');
});

it('marks the delivery-stage statuses as shipper-actionable', function () {
    $meta = Order::statusMeta();

    expect($meta[Order::STATUS_PRODUCED]['shipper_actionable'])->toBeTrue()
        ->and($meta[Order::STATUS_DELIVERING]['shipper_actionable'])->toBeTrue()
        ->and($meta[Order::STATUS_DELIVERED]['shipper_actionable'])->toBeTrue()
        ->and($meta[Order::STATUS_CREATED]['shipper_actionable'])->toBeFalse()
        ->and($meta[Order::STATUS_IN_PRODUCTION]['shipper_actionable'])->toBeFalse();
});

it('mô tả đúng luồng 7 bước sau khi gộp khâu kiểm tra + đóng gói', function () {
    expect(Order::statusSequence())->toBe([
        Order::STATUS_CREATED,
        Order::STATUS_PRINTING,
        Order::STATUS_PRINTED,
        Order::STATUS_IN_PRODUCTION,
        Order::STATUS_PRODUCED,
        Order::STATUS_DELIVERING,
        Order::STATUS_DELIVERED,
    ]);

    // `cancelled` nằm ngoài luồng chạy nhưng vẫn phải có mặt trong meta.
    expect(Order::statusMeta())->toHaveKey(Order::STATUS_CANCELLED)
        ->and(Order::statusSequence())->not->toContain(Order::STATUS_CANCELLED);
});

it('không còn expose hai trạng thái đã bỏ, nhưng vẫn dịch được log cũ', function () {
    expect(Order::statusMeta())->not->toHaveKey(Order::STATUS_CHECKED)
        ->and(Order::statusMeta())->not->toHaveKey(Order::STATUS_READY_TO_SHIP)
        ->and(Order::statusList())->not->toContain(Order::STATUS_CHECKED)
        ->and(Order::statusList())->not->toContain(Order::STATUS_READY_TO_SHIP);

    // Sổ lịch sử `order_status_logs` vẫn còn giá trị cũ → phải ra tiếng Việt.
    expect(Order::statusLabel(Order::STATUS_CHECKED))->toBe('Đã kiểm tra (cũ)')
        ->and(Order::statusLabel(Order::STATUS_READY_TO_SHIP))->toBe('Sẵn sàng giao (cũ)');
});

it('"Đã sản xuất" trở đi chỉ còn ba trạng thái hiện hành (legacy đã migrate)', function () {
    expect(Order::finalizedStatusList())->toBe([
        Order::STATUS_PRODUCED,
        Order::STATUS_DELIVERING,
        Order::STATUS_DELIVERED,
    ])
        ->and((new Order(['status' => Order::STATUS_DELIVERING]))->hasReachedDelivering())->toBeTrue()
        ->and((new Order(['status' => Order::STATUS_IN_PRODUCTION]))->hasReachedDelivering())->toBeFalse();
});

it('đẩy SO và HD sang kế toán từ "Đang in" trở đi', function () {
    expect(Order::accountantSyncStatusList())->toBe([
        Order::STATUS_PRINTED,
        Order::STATUS_IN_PRODUCTION,
        Order::STATUS_PRODUCED,
        Order::STATUS_DELIVERING,
        Order::STATUS_DELIVERED,
        Order::STATUS_CHECKED,
        Order::STATUS_READY_TO_SHIP,
    ]);

    expect((new Order(['status' => Order::STATUS_CREATED]))->isReadyForAccountantInvoice())->toBeFalse()
        ->and((new Order(['status' => Order::STATUS_CANCELLED]))->isReadyForAccountantInvoice())->toBeFalse()
        ->and((new Order(['status' => Order::STATUS_PRINTING]))->isReadyForAccountantInvoice())->toBeFalse()
        ->and((new Order(['status' => Order::STATUS_PRINTING]))->hasReachedAccountantSync())->toBeFalse()
        ->and((new Order(['status' => Order::STATUS_PRINTED]))->isReadyForAccountantInvoice())->toBeTrue()
        ->and((new Order(['status' => Order::STATUS_PRINTED]))->hasReachedAccountantSync())->toBeTrue();
});

it('job, listener và Order cùng đọc một mốc kế toán từ AccountantSyncMilestone', function () {
    expect(AccountantSyncMilestone::statuses())->toBe(Order::accountantSyncStatusList())
        ->and(AccountantSyncMilestone::reached(Order::STATUS_PRINTED))->toBeTrue()
        ->and(AccountantSyncMilestone::reached(Order::STATUS_PRINTING))->toBeFalse()
        ->and(AccountantSyncMilestone::reached(Order::STATUS_CREATED))->toBeFalse()
        ->and(AccountantSyncMilestone::reached(Order::STATUS_CANCELLED))->toBeFalse()
        ->and(AccountantSyncMilestone::reached(null))->toBeFalse();
});
