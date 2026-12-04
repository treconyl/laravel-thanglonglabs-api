<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('material_categories')) {
            Schema::create('material_categories', function (Blueprint $table) {
                $table->id();
                $table->string('code', 50)->caseInsensitive()->unique();
                $table->string('name', 255)->caseInsensitive();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }

        // 10 nhóm vật tư chuẩn theo yêu cầu
        $defaultCategories = [
            ['code' => 'khung_al', 'name' => 'Khung AL', 'sort_order' => 1],
            ['code' => 'khung_t', 'name' => 'Khung T', 'sort_order' => 2],
            ['code' => 'khung_q', 'name' => 'Khung Q', 'sort_order' => 3],
            ['code' => 'pet_8k', 'name' => 'Pet 8k', 'sort_order' => 4],
            ['code' => 'pet_4k', 'name' => 'Pet 4k', 'sort_order' => 5],
            ['code' => 'kinh', 'name' => 'Kính', 'sort_order' => 6],
            ['code' => 'led', 'name' => 'Led', 'sort_order' => 7],
            ['code' => 'hop_lt', 'name' => 'Hộp LT', 'sort_order' => 8],
            ['code' => 'hop_al', 'name' => 'Hộp AL', 'sort_order' => 9],
            ['code' => 'hop_4k', 'name' => 'Hộp 4k', 'sort_order' => 10],
        ];

        foreach ($defaultCategories as $cat) {
            DB::table('material_categories')->updateOrInsert(
                ['code' => $cat['code']],
                ['name' => $cat['name'], 'sort_order' => $cat['sort_order'], 'updated_at' => now(), 'created_at' => now()]
            );
        }

        // Bảo toàn các nhóm vật tư hiện có trong bảng materials
        $existingCodes = DB::table('materials')->distinct()->pluck('category')->toArray();
        $codeToNameMap = [
            'aluminum_frame' => 'Khung AL',
            'plastic_frame' => 'Khung nhựa',
            'glass' => 'Kính',
            'accessory' => 'Phụ kiện',
            'other' => 'Khác',
        ];

        $maxSort = 11;
        foreach ($existingCodes as $c) {
            if (! $c) {
                continue;
            }
            // Nếu là aluminum_frame thì chuyển materials sang khung_al
            if ($c === 'aluminum_frame') {
                DB::table('materials')->where('category', 'aluminum_frame')->update(['category' => 'khung_al']);

                continue;
            }
            if ($c === 'glass') {
                DB::table('materials')->where('category', 'glass')->update(['category' => 'kinh']);

                continue;
            }
            if (! DB::table('material_categories')->where('code', $c)->exists()) {
                DB::table('material_categories')->insert([
                    'code' => $c,
                    'name' => $codeToNameMap[$c] ?? ucfirst($c),
                    'sort_order' => $maxSort++,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('material_categories');
    }
};
