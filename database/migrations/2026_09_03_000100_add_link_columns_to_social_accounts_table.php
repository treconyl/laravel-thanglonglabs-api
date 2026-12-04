<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link bookkeeping on `social_accounts`: who linked a social login to a customer and when.
     * `placeholder_user_id` keeps the account the link pointed at before, so unlinking can
     * point it back.
     */
    public function up(): void
    {
        Schema::table('social_accounts', function (Blueprint $table) {
            // THỨ TỰ CHUỖI PHƯƠNG THỨC LÀ BẮT BUỘC: `->comment()` PHẢI đứng TRƯỚC
            // `->constrained()`. `constrained()` trả về `ForeignKeyDefinition` chứ không
            // phải `ColumnDefinition`, nên `->comment()` đặt sau sẽ gắn vào định nghĩa
            // khoá ngoại và bị grammar bỏ qua IM LẶNG. Bằng chứng trên DB thật:
            // `users.parent_user_id` và `users.referred_by_id` (viết kiểu cũ) có
            // COLUMN_COMMENT rỗng, còn `users.customer_code` (comment đặt trên cột) giữ được.
            $table->foreignId('placeholder_user_id')->nullable()->after('user_id')
                ->comment('Tài khoản liên kết trỏ tới trước khi gán — giữ để gỡ liên kết trả về đúng chỗ')
                ->constrained('users')->nullOnDelete();

            $table->timestamp('linked_at')->nullable()->after('avatar')
                ->comment('Thời điểm nhân viên gán liên kết này cho khách');

            $table->foreignId('linked_by_id')->nullable()->after('linked_at')
                ->comment('Nhân viên bấm nút gán')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('social_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('placeholder_user_id');
            $table->dropConstrainedForeignId('linked_by_id');
            $table->dropColumn('linked_at');
        });
    }
};
