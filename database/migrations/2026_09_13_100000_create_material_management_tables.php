<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Danh mục vật tư
        if (! Schema::hasTable('materials')) {
            Schema::create('materials', function (Blueprint $table) {
                $table->id();
                $table->string('code')->caseInsensitive()->unique();
                $table->string('name')->caseInsensitive();
                $table->string('category')->default('frame')->index(); // frame, meka, wood, glass, paper, packaging, accessory, other
                $table->string('unit')->default('Mét dài'); // Cái, Chiếc, Tấm, M2, Mét dài,...
                $table->decimal('min_stock', 12, 3)->default(0);
                $table->decimal('current_stock', 12, 3)->default(0);
                $table->decimal('cost_price', 14, 2)->nullable();
                $table->string('status')->default('active')->index(); // active, inactive
                $table->text('notes')->nullable();
                $table->decimal('bars_per_bundle', 10, 3)->nullable();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }

        // 2. Lịch sử giao dịch nhập, xuất, điều chỉnh
        if (! Schema::hasTable('material_transactions')) {
            Schema::create('material_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
                $table->string('type')->index(); // import, consumption, adjust_increase, adjust_decrease, return
                $table->decimal('quantity', 12, 3);
                $table->decimal('before_stock', 12, 3)->default(0);
                $table->decimal('after_stock', 12, 3)->default(0);
                $table->string('unit');
                $table->string('source_type')->nullable(); // import_receipt, order, inventory_audit, cancellation
                $table->string('source_id')->nullable()->index();
                $table->string('reference_code')->nullable()->index();
                $table->decimal('unit_price', 14, 2)->nullable();
                $table->decimal('total_price', 14, 2)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->string('creator_name')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        // 3. Cấu hình mã khung
        if (! Schema::hasTable('frame_profiles')) {
            Schema::create('frame_profiles', function (Blueprint $table) {
                $table->id();
                $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
                $table->unsignedBigInteger('frame_type_id')->nullable()->index();
                $table->string('code')->caseInsensitive()->unique();
                $table->string('name')->caseInsensitive();
                $table->decimal('standard_bar_length_cm', 8, 2)->default(320.00);
                $table->decimal('blade_cut_loss_cm', 5, 2)->default(0.50);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        // 4. Cấu hình quy cách cắt
        if (! Schema::hasTable('frame_cut_rules')) {
            Schema::create('frame_cut_rules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('frame_profile_id')->constrained('frame_profiles')->cascadeOnDelete();
                $table->string('rule_name');
                $table->decimal('bar_length_cm', 8, 2)->default(320.00);
                $table->decimal('consumed_length_cm', 8, 2)->default(0);
                $table->decimal('scrap_length_cm', 8, 2)->default(0);
                $table->integer('priority')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        // 5. Thành phẩm tạo ra từ từng quy cách cắt
        if (! Schema::hasTable('frame_cut_outputs')) {
            Schema::create('frame_cut_outputs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('frame_cut_rule_id')->constrained('frame_cut_rules')->cascadeOnDelete();
                $table->decimal('width_cm', 6, 2);
                $table->decimal('height_cm', 6, 2);
                $table->integer('quantity')->default(1);
                $table->timestamps();
            });
        }

        // 6. Mẩu khung thừa
        if (! Schema::hasTable('frame_scraps')) {
            Schema::create('frame_scraps', function (Blueprint $table) {
                $table->id();
                $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
                $table->unsignedBigInteger('frame_profile_id')->nullable()->index();
                $table->decimal('length_cm', 8, 2);
                $table->integer('quantity')->default(1);
                $table->decimal('total_length_cm', 8, 2);
                $table->unsignedBigInteger('source_order_id')->nullable()->index();
                $table->string('status')->default('available')->index(); // available, used, discarded
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        // 7. Định mức vật tư của từng sản phẩm (BoM)
        if (! Schema::hasTable('product_material_rules')) {
            Schema::create('product_material_rules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
                $table->string('formula_type')->default('fixed_per_item'); // fixed_per_item, area_based, perimeter_based, custom
                $table->decimal('norm_quantity', 10, 4)->default(1.0000);
                $table->string('notes')->nullable();
                $table->timestamps();
            });
        }

        // 8. Tiêu thụ vật tư theo đơn hàng (tách nhu cầu vs tiêu thụ, chống trừ 2 lần)
        if (! Schema::hasTable('material_consumptions')) {
            Schema::create('material_consumptions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('order_item_id')->nullable()->index();
                $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
                $table->string('type')->default('actual')->index(); // estimated, actual
                $table->decimal('quantity', 12, 3);
                $table->string('unit');
                $table->json('details')->nullable();
                $table->string('status')->default('pending')->index(); // pending, confirmed, cancelled
                $table->timestamp('confirmed_at')->nullable();
                $table->unsignedBigInteger('confirmed_by')->nullable();
                $table->unsignedBigInteger('transaction_id')->nullable()->index();
                $table->timestamps();

                // Idempotency: 1 đơn hàng + 1 vật tư chỉ có 1 bản ghi tiêu thụ thực tế
                $table->unique(['order_id', 'material_id', 'type'], 'uniq_order_mat_consumption');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('material_consumptions');
        Schema::dropIfExists('product_material_rules');
        Schema::dropIfExists('frame_scraps');
        Schema::dropIfExists('frame_cut_outputs');
        Schema::dropIfExists('frame_cut_rules');
        Schema::dropIfExists('frame_profiles');
        Schema::dropIfExists('material_transactions');
        Schema::dropIfExists('materials');
    }
};
