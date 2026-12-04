<?php

use App\Events\Order\OrderCreated;
use App\Events\Order\OrderStatusChanged;
use App\Listeners\Material\ProcessMaterialConsumptionOnStatusChanged;
use App\Listeners\Order\CreateAccountantInvoice;
use App\Listeners\Order\DispatchOrderCreationJobs;
use App\Listeners\Order\SyncCheckedOrder;
use Illuminate\Support\Facades\Event;

/**
 * Listener discovery already registers app/Listeners; an extra Event::listen() made every
 * order listener (stock deduction, SO/HD dispatch) run twice per event.
 */
it('registers each order listener exactly once', function (string $event, string $listener) {
    $registered = collect(Event::getRawListeners()[$event] ?? [])
        ->map(fn ($l) => is_string($l) ? explode('@', $l)[0] : $l)
        ->filter(fn ($l) => $l === $listener);

    expect($registered)->toHaveCount(1);
})->with([
    [OrderCreated::class, DispatchOrderCreationJobs::class],
    [OrderStatusChanged::class, SyncCheckedOrder::class],
    [OrderStatusChanged::class, CreateAccountantInvoice::class],
    [OrderStatusChanged::class, ProcessMaterialConsumptionOnStatusChanged::class],
]);
