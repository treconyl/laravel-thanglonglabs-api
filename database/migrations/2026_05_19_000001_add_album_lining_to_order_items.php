<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phụ kiện "Lót album" — tương tự "Hộp album" nhưng là tuỳ chọn có/không (1 loại).
 * Chỉ áp dụng cho Album và chỉ khi số ảnh upload vượt ngưỡng (mặc định > 15 tờ).
 * Idempotent — bỏ qua nếu cột đã tồn tại.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('order_items', 'album_lining')) {
                $table->boolean('album_lining')
                    ->default(false)
                    ->after('box_price')
                    ->comment('Có lót album hay không (chỉ Album, khi số tờ > ngưỡng)');
            }

            if (! Schema::hasColumn('order_items', 'lining_price')) {
                $table->unsignedBigInteger('lining_price')
                    ->default(0)
                    ->after('album_lining')
                    ->comment('Phí lót album (snapshot tại thời điểm đặt)');
            }
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            if (Schema::hasColumn('order_items', 'lining_price')) {
                $table->dropColumn('lining_price');
            }
            if (Schema::hasColumn('order_items', 'album_lining')) {
                $table->dropColumn('album_lining');
            }
        });
    }
};
