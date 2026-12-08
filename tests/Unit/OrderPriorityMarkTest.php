<?php

use App\Models\Order;

it('marks only rush orders, staff rush (yellow) over customer rush (red)', function (bool $staff, bool $rush, ?string $mark) {
    $order = (new Order)->forceFill(['is_staff_rush' => $staff, 'rush' => $rush]);

    expect($order->priorityMark())->toBe($mark);
})->with([
    'staff and customer' => [true, true, 'yellow'],
    'staff only' => [true, false, 'yellow'],
    'customer only' => [false, true, 'red'],
    'neither' => [false, false, null],
]);
