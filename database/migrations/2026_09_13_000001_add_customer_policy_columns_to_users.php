<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CHÍNH SÁCH KHÁCH HÀNG (khách chốt 13/09/2026) — hai chính sách đầu tiên, cấu hình
     * trên hồ sơ khách ở admin:
     *
     *  - `price_adjustment`: % điều chỉnh giá riêng của khách. Giá khách = giá web ×
     *    (100 + %) / 100. Mặc định 0 ⇒ đúng giá web. KHÔNG sửa bảng giá gốc.
     *  - `payment_before_production`: đơn mới của khách giữ ở "Nhận in" cho tới khi nhân
     *    viên bấm "Đã nhận tiền".
     *
     * Đặt ở TÀI KHOẢN CHỦ cửa hàng; nhân viên (tài khoản phụ) thừa hưởng — xem
     * `App\Support\CustomerPolicy`. Đơn chép lại chính sách lúc đặt (migration kế tiếp)
     * nên đổi chính sách ở đây KHÔNG đụng tới đơn cũ.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('price_adjustment', 5, 2)->default(0)->after('rush_limit')
                ->comment('Chính sách khách: % điều chỉnh giá so với giá web (0 = giá web)');
            $table->boolean('payment_before_production')->default(false)->after('price_adjustment')
                ->comment('Chính sách khách: phải xác nhận đã nhận tiền mới được sản xuất');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['price_adjustment', 'payment_before_production']);
        });
    }
};
