<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_frame_combos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete()
                ->comment('Khách chủ shop được hưởng combo. Một khách có thể có nhiều combo.');
            $table->string('code', 32)->caseInsensitive()->unique()->comment('Mã combo do admin đặt, ví dụ BKTC-A01');
            $table->string('name', 191)->caseInsensitive()->comment('Tên combo hiển thị cho admin');
            $table->unsignedBigInteger('price')->default(0)->comment('Giá TRỌN GÓI của MỘT bộ (VND). Đã gồm mọi ảnh trong combo và chân đế.');
            $table->boolean('is_active')->default(true)->comment('Tắt = không so khớp nữa, đơn cũ giữ nguyên snapshot');
            $table->string('note', 255)->nullable()->comment('Ghi chú nội bộ');
            $table->timestamps();

            $table->index(['user_id', 'is_active'], 'customer_frame_combo_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_frame_combos');
    }
};
