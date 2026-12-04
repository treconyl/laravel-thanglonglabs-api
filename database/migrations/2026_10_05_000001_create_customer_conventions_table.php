<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_conventions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete()
                ->comment('Khách chủ shop');
            $table->string('recognition_mode', 32)
                ->default('folder_only')
                ->comment('folder_only | file_only | folder_and_file');
            $table->string('frame_stand_mode', 32)
                ->default('auto')
                ->comment('auto | always_stand | never_stand');
            $table->boolean('auto_border_8k')->default(false);
            $table->boolean('print_lab_machine')->default(false);
            $table->boolean('auto_crop_lab_nk')->default(false);
            $table->boolean('large_photo_box_4k')->default(false);
            $table->boolean('large_photo_box_4km')->default(false);
            $table->json('product_aliases')->nullable()->comment('Danh sách tên quen thuộc -> sản phẩm web');
            $table->json('suffix_mappings')->nullable()->comment('Danh sách hậu tố khách -> hậu tố web');
            $table->timestamps();

            $table->unique('user_id', 'customer_conventions_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_conventions');
    }
};