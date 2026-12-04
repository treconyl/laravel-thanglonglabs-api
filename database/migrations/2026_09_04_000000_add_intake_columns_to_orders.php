<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `edit_window_expires_at`: per-order override of the edit window (null = `order_edit_window_minutes`).
 * Read by `Order::editableUntil()` and `OrderConfirmationService`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('edit_window_expires_at')->nullable()->after('ai_dispatched_at')
                ->comment('Bản đè cửa sổ sửa đơn cho RIÊNG đơn này. null = dùng order_edit_window_minutes như cũ.');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('edit_window_expires_at');
        });
    }
};
