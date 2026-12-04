<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mã khách hàng dùng CHUNG với phần mềm kế toán (`partners.code` bên đó).
     *
     * Kế toán đã có sẵn danh mục khách nhập từ phần mềm cũ, mã đánh theo tỉnh
     * (`24042` Hà Nội, `221018` Hưng Yên…). Trước cột này, `OrderSyncService`
     * tự chế mã `KH-{users.id}` nên mỗi khách đã có trong danh mục lại bị sinh
     * thêm một partner thứ hai → công nợ của cùng một cửa hàng nằm ở hai sổ.
     *
     * Điền mã thật vào đây thì chứng từ mới bám đúng partner sẵn có. Để trống
     * vẫn chạy như cũ (`KH-{id}`), nên không cần backfill.
     *
     * UNIQUE là bắt buộc: `partners.code` bên kế toán unique, hai khách trùng mã
     * ở đây sẽ dồn doanh thu vào chung một đối tượng mà không báo lỗi.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('customer_code', 50)->caseInsensitive()->nullable()->unique()->after('tax_code')
                ->comment('Mã khách hàng khớp với partners.code bên kế toán');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['customer_code']);
            $table->dropColumn('customer_code');
        });
    }
};
