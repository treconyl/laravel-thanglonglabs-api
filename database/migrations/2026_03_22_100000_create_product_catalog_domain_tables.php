<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code')->caseInsensitive()->unique();
            $table->string('name')->caseInsensitive();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('face_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->caseInsensitive()->unique();
            $table->string('name')->caseInsensitive();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('frame_groups', function (Blueprint $table) {
            $table->id();
            $table->string('code')->caseInsensitive()->unique();
            $table->string('name')->caseInsensitive();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('frame_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->caseInsensitive()->unique();
            $table->string('name')->caseInsensitive();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_category_id')->constrained('product_categories')->cascadeOnDelete();
            $table->foreignId('face_type_id')->constrained('face_types')->restrictOnDelete();
            $table->foreignId('frame_group_id')->constrained('frame_groups')->restrictOnDelete();
            $table->foreignId('frame_type_id')->constrained('frame_types')->restrictOnDelete();
            $table->string('code')->caseInsensitive()->unique();
            $table->string('name')->caseInsensitive();
            $table->string('image')->nullable();
            $table->unsignedSmallInteger('width_cm');
            $table->unsignedSmallInteger('height_cm');
            $table->unsignedBigInteger('price');
            $table->unsignedInteger('quantity');
            $table->json('display_sizes')->nullable();
            $table->string('size_summary')->nullable();
            $table->unsignedBigInteger('extra_image_price')->default(0);
            $table->string('color_name')->nullable();
            $table->string('orientation', 20)->nullable();
            $table->boolean('has_stand')->default(false);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['product_category_id', 'is_active']);
            $table->index(['frame_group_id', 'is_active']);
        });

        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->foreign('product_id')
                    ->references('id')
                    ->on('products')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropForeign(['product_id']);
            });
        }

        Schema::dropIfExists('products');
        Schema::dropIfExists('frame_types');
        Schema::dropIfExists('frame_groups');
        Schema::dropIfExists('face_types');
        Schema::dropIfExists('product_categories');
    }
};
