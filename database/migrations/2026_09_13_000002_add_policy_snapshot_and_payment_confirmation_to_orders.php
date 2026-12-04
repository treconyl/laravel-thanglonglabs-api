<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CHÍNH SÁCH KHÁCH HÀNG chép lên ĐƠN lúc đặt + dấu vết "Đã nhận tiền" (khách chốt
     * 13/09/2026).
     *
     * Hai cột snapshot là quy tắc 4 của khách: đổi khách từ +20% về 0% (hay tắt "thanh
     * toán trước") KHÔNG được đụng tới đơn cũ, nên đơn không bao giờ đọc lại hồ sơ khách.
     *
     * Nhóm `payment_*` là quy tắc 5: xác nhận thanh toán phải truy được NHÂN VIÊN + THỜI
     * GIAN. Cờ chỉ đi một chiều (chưa → đã), không có thao tác gỡ.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('price_adjustment_applied', 5, 2)->default(0)->after('rush_surcharge')
                ->comment('% điều chỉnh giá của khách chốt LÚC ĐẶT đơn (0 = giá web)');
            $table->boolean('payment_required_before_production')->default(false)->after('price_adjustment_applied')
                ->comment('Khách thuộc diện thanh toán trước khi sản xuất LÚC ĐẶT đơn');
            $table->boolean('payment_confirmed')->default(false)->after('payment_required_before_production')
                ->comment('Nhân viên đã bấm "Đã nhận tiền" — một chiều, không gỡ');
            $table->foreignId('payment_confirmed_by')->nullable()->after('payment_confirmed')
                ->comment('Nhân viên xác nhận đã nhận tiền')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('payment_confirmed_at')->nullable()->after('payment_confirmed_by');
            $table->string('payment_method', 30)->nullable()->after('payment_confirmed_at')
                ->comment('cash | bank_transfer | other — Order::PAYMENT_METHODS');
            $table->unsignedBigInteger('payment_amount')->nullable()->after('payment_method')
                ->comment('Số tiền nhân viên ghi nhận (đồng), tuỳ chọn');
            $table->string('payment_note', 500)->nullable()->after('payment_amount');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_confirmed_by');
            $table->dropColumn([
                'price_adjustment_applied',
                'payment_required_before_production',
                'payment_confirmed',
                'payment_confirmed_at',
                'payment_method',
                'payment_amount',
                'payment_note',
            ]);
        });
    }
};
