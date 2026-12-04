<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'accountant_covered_by_order_id')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('accountant_covered_by_order_id')
                ->nullable()
                ->after('accountant_invoiced_at')
                ->comment('Đơn con do tách: chứng từ kế toán (SO/HD) nằm ở đơn GỐC này, đơn con không sinh chứng từ riêng. NULL = đơn tự có chứng từ của mình.');

            $table->index('accountant_covered_by_order_id', 'orders_accountant_covered_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('orders', 'accountant_covered_by_order_id')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_accountant_covered_idx');
            $table->dropColumn('accountant_covered_by_order_id');
        });
    }
};
