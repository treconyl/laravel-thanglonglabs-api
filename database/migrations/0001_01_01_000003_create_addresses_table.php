<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade')->comment('ID người dùng');
            $table->string('name')->nullable()->comment('Tên người nhận');
            $table->string('phone')->nullable()->comment('Số điện thoại người nhận');
            $table->string('address_type', 20)->default('other')->comment('Loại địa chỉ');
            $table->string('address_line')->comment('Địa chỉ chi tiết');
            $table->string('province')->nullable()->comment('Tỉnh/Thành phố');
            $table->string('postal_code')->nullable()->comment('Mã bưu chính');
            $table->boolean('is_default')->default(false)->comment('Địa chỉ mặc định');

            $table->timestamps();
            $table->softDeletes()->comment('Thời gian xoá mềm');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('addresses');
    }
};
