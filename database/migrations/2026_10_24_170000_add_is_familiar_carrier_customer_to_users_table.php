<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_familiar_carrier_customer')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_familiar_carrier_customer')
                    ->default(false)
                    ->after('is_priority_customer');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'is_familiar_carrier_customer')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('is_familiar_carrier_customer');
            });
        }
    }
};
