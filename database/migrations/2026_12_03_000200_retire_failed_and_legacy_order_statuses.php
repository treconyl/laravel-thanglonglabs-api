<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Retire statuses no code writes any more:
 * - `failed` (removed 2026-12-03, owner decision API-01) -> `cancelled`; `fail_reason` is kept.
 * - `checked` / `ready_to_ship` (merged into `produced` on 2026-08-21) -> `produced`.
 *
 * Plain query builder updates: no model events, so no accountant sync or notification fires.
 * `order_status_logs` is history and stays as written; `Order::legacyStatusMeta()` labels those rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('orders')->where('status', 'failed')->update(['status' => 'cancelled']);
        DB::table('orders')->whereIn('status', ['checked', 'ready_to_ship'])->update(['status' => 'produced']);
    }

    public function down(): void
    {
        // No-op: the original status of a migrated row is not recorded, and nothing reads the old values.
    }
};
