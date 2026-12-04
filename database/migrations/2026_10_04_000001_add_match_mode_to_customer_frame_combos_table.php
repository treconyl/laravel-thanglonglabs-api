<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_frame_combos', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_frame_combos', 'match_mode')) {
                $table->string('match_mode', 20)->default('strict')->after('price')
                    ->comment('Chế độ so khớp: strict = khớp chính xác, flexible = linh hoạt thừa/thiếu');
                $table->boolean('allow_surplus')->default(true)->after('match_mode')
                    ->comment('Cho phép thừa số lượng');
                $table->unsignedInteger('max_surplus')->nullable()->after('allow_surplus')
                    ->comment('Số lượng thừa tối đa cho phép, null = không giới hạn');
                $table->boolean('allow_shortage')->default(true)->after('max_surplus')
                    ->comment('Cho phép thiếu số lượng');
                $table->unsignedInteger('max_shortage')->nullable()->after('allow_shortage')
                    ->comment('Số lượng thiếu tối đa cho phép, null = không giới hạn');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customer_frame_combos', function (Blueprint $table) {
            $table->dropColumn(['match_mode', 'allow_surplus', 'max_surplus', 'allow_shortage', 'max_shortage']);
        });
    }
};
