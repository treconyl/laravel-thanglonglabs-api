<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot combo lên từng dòng đơn.
     *
     * Chép cả mã/tên/giá chứ không chỉ giữ khoá ngoại: admin sửa hoặc xoá combo sau này
     * KHÔNG được làm đơn cũ đọc ra một mức giá khác mức đã thu của khách.
     */
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('frame_combo_id')
                ->nullable()
                ->after('discount_amount')
                ->constrained('customer_frame_combos')
                ->nullOnDelete()
                ->comment('Combo BKTC riêng của khách đã áp cho dòng này; null = tính giá thường');
            $table->string('frame_combo_code', 32)->nullable()->after('frame_combo_id');
            $table->string('frame_combo_name', 191)->nullable()->after('frame_combo_code');
            $table->unsignedBigInteger('frame_combo_price')->nullable()->after('frame_combo_name')
                ->comment('Giá combo MỘT bộ tại thời điểm chốt đơn');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('frame_combo_id');
            $table->dropColumn(['frame_combo_code', 'frame_combo_name', 'frame_combo_price']);
        });
    }
};
