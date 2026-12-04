<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Đồng bộ schema: production đã có 2 cột này (ALTER thủ công trước đây),
 * nhưng các môi trường mới (sqlite test, dev fresh) chưa có.
 * Migration này idempotent — bỏ qua nếu cột đã tồn tại.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('order_items', 'album_cover_type')) {
                $table->string('album_cover_type', 50)
                    ->nullable()
                    ->after('color_name')
                    ->comment('Loại bìa album (snapshot)');
            }

            if (! Schema::hasColumn('order_items', 'album_box')) {
                $table->boolean('album_box')
                    ->default(false)
                    ->after('album_cover_type')
                    ->comment('Có hộp album hay không (boolean flag, đi kèm album_box_type)');
            }
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            if (Schema::hasColumn('order_items', 'album_box')) {
                $table->dropColumn('album_box');
            }
            if (Schema::hasColumn('order_items', 'album_cover_type')) {
                $table->dropColumn('album_cover_type');
            }
        });
    }
};
