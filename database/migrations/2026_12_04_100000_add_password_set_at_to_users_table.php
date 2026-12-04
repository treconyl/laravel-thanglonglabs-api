<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_set_at')->nullable()->after('password')
                ->comment('Lần cuối chính người dùng/nhân viên đặt mật khẩu. NULL = mật khẩu ngẫu nhiên do đăng ký bằng Google tự sinh');
        });

        // Tài khoản tạo qua Google mang mật khẩu ngẫu nhiên; mọi tài khoản khác đã có mật khẩu thật.
        DB::table('users')
            ->where(fn ($q) => $q->whereNull('description')->orWhere('description', 'not like', 'Registered via%'))
            ->update(['password_set_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_set_at');
        });
    }
};
