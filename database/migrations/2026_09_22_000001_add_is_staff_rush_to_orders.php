<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thêm cờ `is_staff_rush` (Nhân viên tích ưu tiên gấp) cho đơn hàng.
 *
 * Phân biệt:
 * - Khách tự tích gấp: rush = 1, is_staff_rush = false (tính số lần, tính phụ phí).
 * - Nhân viên tích hộ: rush = 1, is_staff_rush = true (không tính số lần, không phụ phí).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('is_staff_rush')->default(false)->after('rush');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('is_staff_rush');
        });
    }
};
