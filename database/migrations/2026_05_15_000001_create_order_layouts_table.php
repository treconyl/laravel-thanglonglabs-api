<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_layouts', function (Blueprint $table) {
            $table->id();
            $table->string('barcode', 8)
                ->unique()
                ->comment('Code128 6-8 chữ số in lên đầu khổ, khớp tên file TXT toạ độ máy cắt');
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete()
                ->comment('Đơn nguồn — một đơn có thể tách thành nhiều khổ');
            $table->decimal('sheet_width_cm', 6, 2)
                ->default(125)
                ->comment('Chiều rộng khổ in (cm)');
            $table->decimal('max_height_cm', 6, 2)
                ->default(240)
                ->comment('Chiều cao tối đa cho phép (cm)');
            $table->decimal('actual_height_cm', 6, 2)
                ->nullable()
                ->comment('Chiều cao thực sau nesting (workshop trả về)');
            $table->unsignedSmallInteger('dpi')->default(300);
            $table->decimal('utilization', 5, 4)
                ->nullable()
                ->comment('Tỉ lệ sử dụng khổ 0..1');
            $table->text('composed_image_url')
                ->nullable()
                ->comment('URL ảnh tổng hợp PNG/JPG có Code128 + crosshair, workshop trả về');
            $table->text('cut_txt_url')
                ->nullable()
                ->comment('URL file TXT toạ độ cắt tên = {barcode}.txt');
            $table->json('layout_data')
                ->nullable()
                ->comment('Mảng object {photo_code, x_cm, y_cm, w_cm, h_cm, rotation} từ workshop');
            $table->json('placed_photo_ids')
                ->nullable()
                ->comment('Mảng OrderItemPhoto.id đã được đặt vào khổ — phục vụ trace');
            $table->string('status', 16)
                ->default('composed')
                ->comment('composed|printed|cutting|cut|failed');
            $table->timestamp('printed_at')->nullable();
            $table->timestamp('cut_at')->nullable();
            $table->foreignId('cut_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('Operator máy cắt');
            $table->string('fail_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['order_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_layouts');
    }
};
