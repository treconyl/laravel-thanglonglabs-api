<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Case- and accent-insensitive text ('CHÂN ĐỂ BÀN' = 'chân để bàn'), used by every
        // `->caseInsensitive()` column (code / name / email); see AppServiceProvider.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("CREATE COLLATION IF NOT EXISTS ci_ai (provider = icu, locale = 'und-u-ks-level1', deterministic = false)");
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_user_id')->nullable()->constrained('users')->nullOnDelete()->comment('ID tài khoản cha (subaccount)');
            $table->string('name')->caseInsensitive();
            $table->string('shop_name')->caseInsensitive()->nullable()->comment('Tên cửa hàng / Studio');
            $table->string('username')->caseInsensitive()->unique();
            $table->string('email')->caseInsensitive()->unique();
            $table->string('description')->nullable()->comment('Mô tả người dùng');
            $table->string('phone')->nullable()->unique()->comment('Số điện thoại');
            $table->string('affiliate_code')->nullable()->unique()->comment('Mã giới thiệu/affiliate');
            $table->foreignId('referred_by_id')->nullable()->index()->constrained('users')->nullOnDelete()->comment('ID người giới thiệu');
            $table->string('image')->nullable()->comment('Ảnh đại diện');
            $table->string('password');
            $table->enum('status', ['active', 'inactive', 'banned', 'pending'])->default('active')->comment('Trạng thái');
            $table->enum('gender', ['male', 'female', 'other'])->nullable()->comment('Giới tính');
            $table->enum('is_staff', ['staff', 'user'])->default('user')->comment('Nhân viên quản lý ?');
            $table->foreignId('wallet_id')->nullable()->index()->comment('ID ví');
            $table->boolean('allow_debt')->default(false)->comment('Cho phép công nợ');
            $table->decimal('debt_limit', 12, 2)->default(0)->comment('Hạn mức công nợ');
            $table->integer('rush_limit')->default(5)->comment('Monthly rush priority limit');
            $table->boolean('is_priority_customer')->default(false);
            $table->boolean('is_priority_after_cutoff')->default(false);
            $table->string('payout_method', 20)->nullable()->comment('Phương thức nhận hoa hồng');
            $table->string('payout_bank_code', 50)->nullable();
            $table->string('payout_bank_name')->nullable();
            $table->string('payout_account_name')->nullable();
            $table->string('payout_account_number')->nullable();
            $table->string('payout_usdt_address')->nullable();
            $table->string('payout_usdt_network', 50)->nullable();
            $table->timestamp('payout_configured_at')->nullable();
            $table->string('heard_from')->nullable()->comment('Nguồn biết đến');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('email_verification_code', 10)->nullable()->comment('OTP 6 số xác minh email');
            $table->timestamp('email_verification_expires_at')->nullable()->comment('Hết hạn OTP');
            $table->unsignedSmallInteger('email_verification_attempts')->default(0)->comment('Số lần nhập OTP sai');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('social_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('provider');
            $table->string('provider_id');
            $table->string('provider_email')->nullable();
            $table->string('provider_name')->nullable();
            $table->string('avatar')->nullable();

            $table->timestamps();

            $table->unique(['provider', 'provider_id']);
            $table->index(['provider', 'provider_email']);
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->caseInsensitive()->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
