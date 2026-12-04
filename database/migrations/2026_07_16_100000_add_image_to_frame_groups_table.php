<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ảnh minh hoạ cho Khung (frame_groups) — hiển thị kèm mã/tên ở select chọn khung
 * lúc tạo đơn (app user) và ở modal quản lý khung (admin).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('frame_groups', function (Blueprint $table) {
            $table->string('image')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('frame_groups', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }
};
