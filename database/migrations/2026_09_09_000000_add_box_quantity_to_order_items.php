<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Số HỘP thật sự tính tiền cho một dòng đơn.
 *
 * Trước 09/09/2026 mọi phụ kiện đều nhân `order_items.quantity` (số bộ) nên cột này thừa.
 * Từ khi hộp đựng ẢNH PHÓNG đếm theo MỖI ẢNH IN RA (khách chốt 09/09/2026), số hộp không
 * còn suy ra được từ `quantity` nữa — mà hoá đơn phải in "Thêm hộp đựng: 2 hộp × 30.000đ"
 * và phép nhân phải khớp `line_total`.
 *
 * Suy lại lúc đọc thay vì snapshot là sai với đơn CŨ: đơn cũ chỉ thu 1 hộp, tính lại theo
 * luật mới sẽ ra 2 và hoá đơn cộng dọc không ra `line_total`. NULL = đơn trước luật mới,
 * hạ nguồn hiểu là "một hộp mỗi bộ" (`OrderItem::boxQuantity()`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('box_quantity')->nullable()->after('box_price');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('box_quantity');
        });
    }
};
