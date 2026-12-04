<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thêm cờ `has_hook` (Móc treo ảnh) cho dòng sản phẩm.
 *
 * Áp dụng cho chuyên mục 'Ảnh bàn' khi khách chọn loại khung là 'Viền'.
 * Lựa chọn này miễn phí (0đ), chỉ để báo cho xưởng và nhân viên biết ảnh này có làm móc treo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('has_hook')->default(false)->after('has_stand');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('has_hook');
        });
    }
};
