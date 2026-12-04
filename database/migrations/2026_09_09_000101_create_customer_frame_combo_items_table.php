<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_frame_combo_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_frame_combo_id')
                ->constrained('customer_frame_combos')
                ->cascadeOnDelete();
            // `restrictOnDelete` CHỦ Ý: xoá một mã khung đang nằm trong combo mà cho cascade
            // thì combo âm thầm mất một dòng ⇒ nó quay ra khớp với một bộ NHỎ HƠN, và khách
            // được giá trọn gói cho ít ảnh hơn. Không lỗi, không log — chỉ sai tiền.
            // Chặn ở tầng DB, `ProductController::destroy()` báo lỗi tử tế trước khi tới đây.
            $table->foreignId('product_id')
                ->constrained('products')
                ->restrictOnDelete()
                ->comment('Mã khung BKTC cụ thể — combo chỉ khớp khi khách chọn ĐÚNG mã này');
            $table->unsignedInteger('quantity')->default(1)->comment('Số ẢNH của mã khung này trong MỘT bộ combo');
            $table->timestamps();

            $table->unique(['customer_frame_combo_id', 'product_id'], 'customer_frame_combo_item_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_frame_combo_items');
    }
};
