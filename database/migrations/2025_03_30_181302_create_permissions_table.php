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
        Schema::create('roles', function (Blueprint $table) {
            $table->id()->comment('ID của vai trò');
            $table->string('name')->unique()->comment('Tên vai trò');
            $table->string('description')->nullable()->comment('Mô tả vai trò');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique()->comment('Khóa quyền hạn');
            $table->string('name')->comment('Tên quyền hạn');
            $table->timestamps();
        });

        Schema::create('permission_role', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id')->comment('ID quyền hạn');
            $table->unsignedBigInteger('role_id')->comment('ID vai trò');

            $table->foreign('permission_id')->references('id')->on('permissions')->onDelete('cascade');
            $table->foreign('role_id')->references('id')->on('roles')->onDelete('cascade');

            $table->primary(['permission_id', 'role_id'])->comment('Khóa chính của bảng permission_role');
        });

        Schema::create('role_user', function (Blueprint $table) {
            $table->id()->comment('ID của mối quan hệ giữa người dùng và vai trò');
            $table->unsignedBigInteger('role_id')->comment('ID vai trò của người dùng');
            $table->unsignedBigInteger('user_id')->comment('ID người dùng');
            $table->timestamps();

            $table->foreign('role_id')
                ->references('id')
                ->on('roles')
                ->onDelete('cascade')
                ->comment('Khóa ngoại liên kết đến bảng roles, xóa khi vai trò bị xóa');

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->onDelete('cascade')
                ->comment('Khóa ngoại liên kết đến bảng users, xóa khi người dùng bị xóa');

            $table->unique(['role_id', 'user_id'])->comment('Mối quan hệ một vai trò cho một người dùng');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('permission_role');
        Schema::dropIfExists('role_user');
    }
};
