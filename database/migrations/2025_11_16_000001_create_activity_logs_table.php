<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('performed_by_id')->nullable()->index();
            $table->string('action');
            $table->string('action_type')->default('note')->comment('note|create|update|delete|auth|other');
            $table->string('status')->default('completed')->comment('pending|completed|failed');
            $table->text('description')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip')->nullable();
            $table->timestamp('performed_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
            $table->foreign('performed_by_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
