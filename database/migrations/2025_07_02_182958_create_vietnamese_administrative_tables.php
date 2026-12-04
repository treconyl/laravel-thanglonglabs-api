<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Vùng địa lý
        Schema::create('administrative_regions', function (Blueprint $table) {
            $table->integer('id')->primary()->comment('ID vùng địa lý (1–8)');
            $table->string('name')->comment('Tên vùng tiếng Việt');
            $table->string('name_en')->comment('Tên vùng tiếng Anh');
            $table->string('code_name')->nullable()->comment('Tên mã hóa vùng (vi)');
            $table->string('code_name_en')->nullable()->comment('Tên mã hóa vùng (en)');
        });

        // 2. Loại đơn vị hành chính
        Schema::create('administrative_units', function (Blueprint $table) {
            $table->integer('id')->primary()->comment('ID loại đơn vị hành chính (1–10)');
            $table->string('full_name')->nullable()->comment('Tên đầy đủ tiếng Việt');
            $table->string('full_name_en')->nullable()->comment('Tên đầy đủ tiếng Anh');
            $table->string('short_name')->nullable()->comment('Tên rút gọn tiếng Việt');
            $table->string('short_name_en')->nullable()->comment('Tên rút gọn tiếng Anh');
            $table->string('code_name')->nullable()->comment('Tên mã hóa tiếng Việt (snake_case)');
            $table->string('code_name_en')->nullable()->comment('Tên mã hóa tiếng Anh (snake_case)');
        });

        // 3. Tỉnh/Thành phố
        Schema::create('provinces', function (Blueprint $table) {
            $table->string('code', 20)->primary()->comment('Mã tỉnh/thành');
            $table->string('name')->caseInsensitive()->comment('Tên tỉnh/thành tiếng Việt');
            $table->string('name_en')->nullable()->comment('Tên tỉnh/thành tiếng Anh');
            $table->string('full_name')->comment('Tên đầy đủ tiếng Việt');
            $table->string('full_name_en')->nullable()->comment('Tên đầy đủ tiếng Anh');
            $table->string('code_name')->nullable()->comment('Tên mã hóa tỉnh/thành');

            $table->integer('administrative_unit_id')->nullable()->comment('ID loại đơn vị hành chính');
            $table->integer('administrative_region_id')->nullable()->comment('ID vùng địa lý');

            $table->foreign('administrative_unit_id')->references('id')->on('administrative_units');
            $table->foreign('administrative_region_id')->references('id')->on('administrative_regions');

            $table->index('administrative_unit_id', 'idx_provinces_unit');
            $table->index('administrative_region_id', 'idx_provinces_region');
        });

        // 4. Quận/Huyện
        Schema::create('districts', function (Blueprint $table) {
            $table->string('code', 20)->primary()->comment('Mã quận/huyện');
            $table->string('name')->caseInsensitive()->comment('Tên quận/huyện tiếng Việt');
            $table->string('name_en')->nullable()->comment('Tên tiếng Anh');
            $table->string('full_name')->nullable()->comment('Tên đầy đủ tiếng Việt');
            $table->string('full_name_en')->nullable()->comment('Tên đầy đủ tiếng Anh');
            $table->string('code_name')->nullable()->comment('Tên mã hóa quận/huyện');

            $table->string('province_code', 20)->nullable()->comment('Mã tỉnh/thành');
            $table->integer('administrative_unit_id')->nullable()->comment('ID loại đơn vị hành chính');

            $table->foreign('province_code')->references('code')->on('provinces');
            $table->foreign('administrative_unit_id')->references('id')->on('administrative_units');

            $table->index('province_code', 'idx_districts_province');
            $table->index('administrative_unit_id', 'idx_districts_unit');
        });

        // 5. Phường/Xã/Thị trấn
        Schema::create('wards', function (Blueprint $table) {
            $table->string('code', 20)->primary()->comment('Mã xã/phường');
            $table->string('name')->caseInsensitive()->comment('Tên xã/phường tiếng Việt');
            $table->string('name_en')->nullable()->comment('Tên tiếng Anh');
            $table->string('full_name')->nullable()->comment('Tên đầy đủ tiếng Việt');
            $table->string('full_name_en')->nullable()->comment('Tên đầy đủ tiếng Anh');
            $table->string('code_name')->nullable()->comment('Tên mã hóa xã/phường');

            $table->string('district_code', 20)->nullable()->comment('Mã quận/huyện');
            $table->integer('administrative_unit_id')->nullable()->comment('ID loại đơn vị hành chính');

            $table->foreign('district_code')->references('code')->on('districts');
            $table->foreign('administrative_unit_id')->references('id')->on('administrative_units');

            $table->index('district_code', 'idx_wards_district');
            $table->index('administrative_unit_id', 'idx_wards_unit');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wards');
        Schema::dropIfExists('districts');
        Schema::dropIfExists('provinces');
        Schema::dropIfExists('administrative_units');
        Schema::dropIfExists('administrative_regions');
    }
};
