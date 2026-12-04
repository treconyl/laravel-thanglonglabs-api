<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_conventions', function (Blueprint $table) {
            $table->string('folder_naming_profile', 32)->nullable()
                ->comment('null | t_frame_sets | enlargement_60x90 (admin folder parsing)');
        });
    }

    public function down(): void
    {
        Schema::table('customer_conventions', function (Blueprint $table) {
            $table->dropColumn('folder_naming_profile');
        });
    }
};
