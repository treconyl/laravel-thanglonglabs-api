<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->enum('type', ['deposit', 'withdraw', 'adjustment'])->default('deposit');
            $table->enum('status', ['pending', 'completed', 'failed', 'canceled'])->default('pending');
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3)->default('VND');
            $table->string('provider')->nullable();
            $table->string('reference')->nullable()->unique();
            $table->json('metadata')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
