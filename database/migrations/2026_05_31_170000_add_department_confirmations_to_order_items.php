<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('print_confirmed_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('print_confirmed_at')->nullable()->after('print_confirmed_by');
            
            $table->foreignId('cnc_confirmed_by')->nullable()->after('print_confirmed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('cnc_confirmed_at')->nullable()->after('cnc_confirmed_by');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropForeign(['print_confirmed_by']);
            $table->dropColumn(['print_confirmed_by', 'print_confirmed_at']);
            
            $table->dropForeign(['cnc_confirmed_by']);
            $table->dropColumn(['cnc_confirmed_by', 'cnc_confirmed_at']);
        });
    }
};
