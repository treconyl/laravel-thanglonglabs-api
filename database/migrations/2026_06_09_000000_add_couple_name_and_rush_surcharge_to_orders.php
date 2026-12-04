<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('couple_name')->caseInsensitive()->nullable()->after('groom_name');
            $table->integer('rush_surcharge')->default(0)->after('rush')->comment('Phụ phí đơn gấp (VND)');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['couple_name', 'rush_surcharge']);
        });
    }
};
