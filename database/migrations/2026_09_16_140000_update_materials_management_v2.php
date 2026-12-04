<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Bảng tồn khung thành phẩm đã cắt sẵn (Precut / Finished frames)
        if (!Schema::hasTable('precut_frames')) {
            Schema::create('precut_frames', function (Blueprint $table) {
                $table->id();
                $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
                $table->unsignedBigInteger('frame_profile_id')->nullable()->index();
                $table->decimal('width_cm', 6, 2);
                $table->decimal('height_cm', 6, 2);
                $table->integer('current_stock')->default(0);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['material_id', 'width_cm', 'height_cm'], 'uniq_precut_frame_mat_size');
            });
        }

        // 2. Mở rộng bảng materials: thêm alert_threshold, cập nhật nhóm vật tư
        if (Schema::hasTable('materials')) {
            Schema::table('materials', function (Blueprint $table) {
                if (!Schema::hasColumn('materials', 'alert_threshold')) {
                    $table->decimal('alert_threshold', 12, 3)->default(0)->after('min_stock');
                }
            });

            // Cập nhật các danh mục cũ sang 6 nhóm mới chuẩn:
            // aluminum_frame, plastic_frame, pet_8k, pet_4k, glass, led
            DB::table('materials')->where('category', 'frame')->update(['category' => 'aluminum_frame']);
            DB::table('materials')->where('category', 'board')->update(['category' => 'pet_8k']);
        }

        // 3. Mở rộng bảng material_transactions: thêm precut_frame_id, supplier, transaction_date
        if (Schema::hasTable('material_transactions')) {
            Schema::table('material_transactions', function (Blueprint $table) {
                if (!Schema::hasColumn('material_transactions', 'precut_frame_id')) {
                    $table->unsignedBigInteger('precut_frame_id')->nullable()->after('material_id')->index();
                }
                if (!Schema::hasColumn('material_transactions', 'supplier')) {
                    $table->string('supplier')->nullable()->after('unit');
                }
                if (!Schema::hasColumn('material_transactions', 'transaction_date')) {
                    $table->timestamp('transaction_date')->nullable()->after('supplier');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('precut_frames');

        if (Schema::hasTable('materials')) {
            Schema::table('materials', function (Blueprint $table) {
                if (Schema::hasColumn('materials', 'alert_threshold')) {
                    $table->dropColumn('alert_threshold');
                }
            });
        }

        if (Schema::hasTable('material_transactions')) {
            Schema::table('material_transactions', function (Blueprint $table) {
                if (Schema::hasColumn('material_transactions', 'precut_frame_id')) {
                    $table->dropColumn('precut_frame_id');
                }
                if (Schema::hasColumn('material_transactions', 'supplier')) {
                    $table->dropColumn('supplier');
                }
                if (Schema::hasColumn('material_transactions', 'transaction_date')) {
                    $table->dropColumn('transaction_date');
                }
            });
        }
    }
};
