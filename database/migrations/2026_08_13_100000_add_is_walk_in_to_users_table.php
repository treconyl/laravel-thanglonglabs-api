<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Khách vãng lai: admin tạo nhanh ngay trong form đặt đơn hộ (modal chỉ
            // hỏi tên + SĐT + địa chỉ). Tài khoản dạng này có email nội bộ tự sinh,
            // mật khẩu ngẫu nhiên và KHÔNG bao giờ đăng nhập — cờ này để phân biệt
            // với studio ký hợp đồng thật, phục vụ nhãn trên UI và lọc/dọn về sau.
            $table->boolean('is_walk_in')->default(false)->after('is_staff')->comment('Khách vãng lai do admin tạo nhanh ở quầy');
            $table->index('is_walk_in');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['is_walk_in']);
            $table->dropColumn('is_walk_in');
        });
    }
};
