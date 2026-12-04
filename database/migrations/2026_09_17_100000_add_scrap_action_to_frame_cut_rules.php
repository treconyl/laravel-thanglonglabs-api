<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('frame_cut_rules')) {
            Schema::table('frame_cut_rules', function (Blueprint $table) {
                if (!Schema::hasColumn('frame_cut_rules', 'scrap_action')) {
                    $table->string('scrap_action', 30)->default('discard')->after('scrap_length_cm')->comment('Hành động phần mẩu thừa: discard (bỏ đi), store_precut (cất kho)');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('frame_cut_rules')) {
            Schema::table('frame_cut_rules', function (Blueprint $table) {
                if (Schema::hasColumn('frame_cut_rules', 'scrap_action')) {
                    $table->dropColumn('scrap_action');
                }
            });
        }
    }
};
