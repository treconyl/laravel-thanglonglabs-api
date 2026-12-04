<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SETTING_SLUG = 'a5_printer_name';

    public function up(): void
    {
        if (! Schema::hasTable('order_a5_print_logs')) {
            Schema::create('order_a5_print_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->string('order_code', 50)->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('user_name', 255)->nullable();
                $table->string('username', 255)->nullable();
                $table->string('action_type', 50)->default('initial'); // 'initial' | 'reprint' | 'additional'
                $table->string('print_type', 50)->default('auto'); // 'auto' | 'manual'
                $table->unsignedInteger('package_count')->nullable();
                $table->unsignedInteger('slip_count')->default(1);
                $table->json('slips_printed')->nullable();
                $table->string('printer_name', 255)->nullable();
                $table->text('note')->nullable();
                $table->timestamps();

                $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            });
        }

        $groupId = DB::table('settings')->where('slug', 'system-settings')->value('id')
            ?: DB::table('settings')->where('slug', 'system')->value('id');

        if ($groupId && ! DB::table('setting_fields')->where('slug', self::SETTING_SLUG)->exists()) {
            DB::table('setting_fields')->insert([
                'name' => 'Tên máy in A5 quầy',
                'slug' => self::SETTING_SLUG,
                'type' => 'text',
                'options' => null,
                'value' => 'A5-QUAY',
                'is_required' => false,
                'placeholder' => 'A5-QUAY',
                'description' => 'Tên máy in phiếu A5 dành cho tài khoản Quầy để in phiếu giao hàng A5.',
                'validation' => null,
                'attributes' => null,
                'order' => 50,
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_a5_print_logs');
        DB::table('setting_fields')->where('slug', self::SETTING_SLUG)->delete();
    }
};
