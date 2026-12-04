<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_product_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete()
                ->comment('Khách chủ shop được hưởng chiết khấu');
            $table->foreignId('product_id')
                ->constrained('products')
                ->cascadeOnDelete()
                ->comment('Sản phẩm áp dụng chiết khấu');
            $table->enum('discount_type', ['percent', 'fixed', 'add_percent', 'add_fixed'])
                ->default('percent')
                ->comment('percent/fixed = giảm; add_percent/add_fixed = tăng giá trị');
            $table->unsignedBigInteger('discount_value')
                ->default(0)
                ->comment('Giá trị: 0-100 nếu percent, VND nếu fixed');
            $table->string('note', 255)->nullable()->comment('Ghi chú nội bộ');
            $table->timestamps();

            $table->unique(['user_id', 'product_id'], 'customer_product_discount_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_product_discounts');
    }
};
