<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chuyển ảnh minh hoạ từ Khung (frame_groups) sang Loại khung (frame_types).
 *
 * Ảnh vốn bị gắn nhầm vào frame_groups; đúng nghiệp vụ thì ảnh thuộc về loại khung.
 * Không migrate dữ liệu ảnh cũ vì frame_groups và frame_types không ánh xạ 1-1.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('frame_types', function (Blueprint $table) {
            $table->string('image')->nullable()->after('name');
        });

        Schema::table('frame_groups', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }

    public function down(): void
    {
        Schema::table('frame_groups', function (Blueprint $table) {
            $table->string('image')->nullable()->after('name');
        });

        Schema::table('frame_types', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }
};
