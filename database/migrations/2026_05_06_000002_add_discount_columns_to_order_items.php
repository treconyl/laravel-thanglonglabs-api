<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('discount_type', 16)
                ->nullable()
                ->after('extra_image_price')
                ->comment('Snapshot loại chiết khấu áp dụng: percent | fixed | null');
            $table->unsignedBigInteger('discount_value')
                ->default(0)
                ->after('discount_type')
                ->comment('Snapshot giá trị chiết khấu cấu hình tại thời điểm đặt');
            $table->unsignedBigInteger('discount_amount')
                ->default(0)
                ->after('discount_value')
                ->comment('Tiền chiết khấu thực tế đã giảm (VND, per package × quantity)');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['discount_type', 'discount_value', 'discount_amount']);
        });
    }
};
