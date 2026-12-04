<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_year_counters', function (Blueprint $table) {
            $table->unsignedSmallInteger('year')->primary()->comment('2 chữ số cuối của năm, vd 26 = 2026');
            $table->unsignedInteger('last_seq')->default(0)->comment('Counter tăng dần trong năm, base36 padded 4 chars khi format');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_year_counters');
    }
};
