<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('ai_dispatched_at')
                ->nullable()
                ->after('accountant_synced_at')
                ->comment('Thời điểm đã đẩy đơn vào xử lý AI (hết cửa sổ sửa hoặc khách xác nhận ngay). Dùng làm chốt idempotent.');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('ai_dispatched_at');
        });
    }
};
