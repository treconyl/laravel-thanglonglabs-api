<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('pricing_size_label', 50)->nullable()->after('height_cm');
            $table->unsignedBigInteger('face_price')->nullable()->after('base_price');
            $table->unsignedBigInteger('frame_price')->nullable()->after('face_price');
            $table->boolean('is_custom_size')->default(false)->after('has_hook');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['pricing_size_label', 'face_price', 'frame_price', 'is_custom_size']);
        });
    }
};
