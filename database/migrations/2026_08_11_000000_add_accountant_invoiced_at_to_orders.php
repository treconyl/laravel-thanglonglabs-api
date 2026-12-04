<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'accountant_invoiced_at')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('accountant_invoiced_at')
                ->nullable()
                ->after('ai_dispatched_at')
                ->comment('Thời điểm đã báo kế toán dựng Hoá đơn bán hàng (HD) từ SO. Dùng làm chốt idempotent, khác accountant_synced_at (chỉ là SO).');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('orders', 'accountant_invoiced_at')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('accountant_invoiced_at');
        });
    }
};
