<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alerts from the workshop / AI machines and the department reminders
 * (`SystemAlertController`, `MobileOpsController`, `WorkshopCallbackController`). The code used the
 * table through `DB::table()` without a migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('source', 64)->index();
            $table->string('order_code', 50)->nullable()->index();
            $table->string('customer_name')->nullable();
            $table->string('severity', 16)->default('warning');
            $table->string('title');
            $table->text('message')->nullable();
            $table->text('error_detail')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_alerts');
    }
};
