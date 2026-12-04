<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('addresses', 'image')) {
            Schema::table('addresses', function (Blueprint $table) {
                $table->string('image', 500)->nullable()->after('address_line');
            });
        }

        if (! Schema::hasColumn('orders', 'carrier_assigned_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('carrier_assigned_at')->nullable()->after('delivery_carrier');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('addresses', 'image')) {
            Schema::table('addresses', function (Blueprint $table) {
                $table->dropColumn('image');
            });
        }

        if (Schema::hasColumn('orders', 'carrier_assigned_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('carrier_assigned_at');
            });
        }
    }
};
