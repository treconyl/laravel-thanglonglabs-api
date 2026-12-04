<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nhà xe chốt lúc shipper bấm "Xác nhận giao" — lấy từ mục Nhà xe trong hồ sơ khách,
     * hiện ở cột "Nhà xe" trang "Đơn hàng của bạn". Tách khỏi `delivery_address` vì đơn web
     * đang lưu địa chỉ nhà khách vào cột đó.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('delivery_carrier', 255)->nullable()->after('delivery_address');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('delivery_carrier');
        });
    }
};
