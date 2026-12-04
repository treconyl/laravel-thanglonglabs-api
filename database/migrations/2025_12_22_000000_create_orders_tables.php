<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('code')->caseInsensitive()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // thợ ảnh
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete(); // nhân viên sản xuất
            $table->foreignId('delivery_user_id')->nullable()->constrained('users')->nullOnDelete(); // nhân viên giao hàng
            // Plain varchar without CHECK: the status list lives in Order::statusMeta().
            $table->string('status', 32)->default('created');
            $table->integer('sort_order')->default(0);
            $table->unsignedSmallInteger('package_count')->nullable()->comment('Số kiện hàng khi giao');
            $table->index(['status', 'sort_order'], 'orders_status_sort_order_index');
            $table->enum('payment_status', ['unpaid', 'paid', 'refunded'])->default('unpaid');
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->string('customer_name')->caseInsensitive()->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('shop_name')->caseInsensitive()->nullable();
            $table->string('delivery_name')->caseInsensitive()->nullable();
            $table->string('bride_name')->caseInsensitive()->nullable();
            $table->string('groom_name')->caseInsensitive()->nullable();
            $table->string('delivery_phone', 50)->nullable();
            $table->text('delivery_address')->nullable();
            $table->text('delivery_notes')->nullable();
            $table->string('address_line')->nullable();
            $table->string('province')->nullable();
            $table->string('postal_code')->nullable();
            $table->timestamp('expected_delivery_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->boolean('rush')->default(false);
            $table->boolean('color_test')->default(false);
            $table->boolean('split_delivery')->default(false);
            $table->text('notes')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->text('fail_reason')->nullable();
            $table->timestamp('accountant_synced_at')->nullable()->comment('Thời điểm đã sync sang kế toán');
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('product_code', 80)->caseInsensitive()->nullable();
            $table->string('product_name')->caseInsensitive();
            $table->unsignedSmallInteger('width_cm')->nullable();
            $table->unsignedSmallInteger('height_cm')->nullable();
            $table->string('face_type_name')->caseInsensitive()->nullable();
            $table->string('frame_group_name')->caseInsensitive()->nullable();
            $table->string('frame_type_name')->caseInsensitive()->nullable();
            $table->string('color_name')->nullable();
            $table->unsignedBigInteger('base_price')->default(0);
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedInteger('included_quantity')->default(0);
            $table->unsignedInteger('uploaded_quantity')->default(0);
            $table->unsignedInteger('extra_quantity')->default(0);
            $table->unsignedBigInteger('extra_image_price')->default(0);
            $table->unsignedBigInteger('stand_price')->default(0)->comment('Phí chân khung');
            $table->unsignedBigInteger('box_price')->default(0)->comment('Phí hộp album');
            $table->unsignedBigInteger('line_total')->default(0);
            $table->string('status', 32)->nullable();
            $table->string('orientation', 20)->nullable(); // portrait/landscape
            $table->boolean('has_stand')->default(false);
            $table->string('album_box_type', 20)->nullable()->comment('standard|premium|null');
            $table->string('crop_ratio', 50)->nullable();
            $table->string('bleed_mm', 50)->nullable();
            $table->text('cnc_note')->nullable();
            $table->text('print_note')->nullable();
            $table->text('notes')->nullable();
            $table->json('images')->nullable()->comment('Danh sách ảnh theo nhóm (array URL)');
            $table->json('client_filenames')->nullable()->comment('Tên file gốc phía khách, cùng thứ tự với images');
            $table->timestamps();
        });

        Schema::create('order_item_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->string('code')->unique();
            $table->string('group_qr_payload')->nullable();
            $table->unsignedInteger('sequence');
            $table->string('filename')->nullable();
            $table->string('image_fingerprint', 64)->nullable();
            $table->json('image_embedding')->nullable();
            $table->timestamp('recognition_generated_at')->nullable();
            $table->timestamp('scanned_at')->nullable()->index();
            $table->foreignId('scanned_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('group_qr_payload');

            $table->unique(['order_item_id', 'sequence']);
        });

        Schema::create('order_scan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('order_item_photo_id')
                ->constrained('order_item_photos')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('scanned_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['user_id', 'order_item_photo_id']);
            $table->index(['order_id', 'user_id']);
        });

        Schema::create('order_delivery_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('url', 2048);
            $table->string('media_type', 20);
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['order_id', 'user_id']);
        });

        Schema::create('order_status_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('status', 32);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_scan_items');
        Schema::dropIfExists('order_delivery_proofs');
        Schema::dropIfExists('order_item_photos');
        Schema::dropIfExists('order_status_logs');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
