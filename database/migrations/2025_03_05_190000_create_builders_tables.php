<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('builders', function (Blueprint $table) {
            $table->id();
            $table->string('name')->comment('Tên hiển thị của builder');
            $table->string('slug')->unique()->comment('Slug duy nhất phục vụ truy vấn');
            $table->text('description')->nullable()->comment('Ghi chú mô tả cho builder');
            $table->enum('status', ['draft', 'published'])->default('draft')->comment('Trạng thái xuất bản');
            $table->string('thumbnail')->nullable()->comment('Ảnh đại diện của builder');
            $table->json('options')->nullable()->comment('Cấu hình tuỳ chỉnh (theme, layout, ...)');
            $table->timestamp('published_at')->nullable()->comment('Thời gian publish gần nhất');
            $table->timestamps();

            $table->index(['status', 'published_at']);
        });

        Schema::create('builder_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('builder_id')->constrained('builders')->cascadeOnDelete();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('builder_blocks')
                ->cascadeOnDelete()
                ->comment('Block cha để hỗ trợ cấu trúc lồng nhau');
            $table->string('title')->nullable()->comment('Tên hoặc mô tả nhanh của block');
            $table->string('slug')->nullable()->comment('Slug phục vụ anchor/scroll');
            $table->string('block_type')->comment('Loại block (hero, gallery, text, ... )');
            $table->json('content')->nullable()->comment('Nội dung chính của block (text, html, data)');
            $table->json('media')->nullable()->comment('Danh sách media gắn với block');
            $table->json('settings')->nullable()->comment('Cấu hình bổ sung (màu sắc, spacing, ...)');
            $table->enum('status', ['draft', 'published'])->default('draft')->comment('Trạng thái hiển thị block');
            $table->enum('target', ['_self', '_blank', '_parent', '_top'])
                ->default('_self')
                ->comment('Cách mở liên kết nếu block có URL');
            $table->unsignedInteger('sort_order')->default(0)->comment('Thứ tự hiển thị trong builder');
            $table->timestamps();

            $table->index(['builder_id', 'parent_id']);
            $table->index(['block_type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('builder_blocks');
        Schema::dropIfExists('builders');
    }
};
