<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mã số thuế của khách (studio) — admin nhập tay, in lên hoá đơn bán hàng.
     *
     * Nullable vì tuyệt đại đa số khách lẻ không có MST, và toàn bộ khách hiện hữu
     * chưa ai có. KHÔNG unique: cùng một pháp nhân có thể mở nhiều tài khoản
     * (chủ shop + nhân viên), và MST trùng nhau là chuyện bình thường ở đó.
     *
     * MST Việt Nam dài 10 hoặc 13 ký tự (`0123456789-001`), để 20 cho dư.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('tax_code', 20)->nullable()->after('shop_name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('tax_code');
        });
    }
};
