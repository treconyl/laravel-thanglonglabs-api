<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            // Đường dẫn ẢNH GỐC (full-res) song song với từng phần tử trong `images`
            // (vốn chỉ lưu `_preview.webp`). Máy upscale cần ảnh gốc; lưu hẳn ở đây để
            // ComposeOrderImagesJob không phải đoán bằng cách quét thư mục lúc runtime.
            $table->json('original_images')->nullable()->after('images');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('original_images');
        });
    }
};
