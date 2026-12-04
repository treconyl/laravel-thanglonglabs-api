<?php

use App\Models\User;
use Database\Seeders\ResumeOrderPermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `resume-order` replaces the username / role-name guessing in admin `resume-to-printing` (API-18/21).
 * Existing servers get it here; a fresh `db:seed` gets the same grants from PermissionSeeder. Both call
 * ResumeOrderPermissionSeeder so the role list cannot drift. On a fresh migrate no roles exist yet, so
 * only the permission row is created.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ResumeOrderPermissionSeeder)->run();
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('key', User::PERMISSION_RESUME_ORDER)->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }
};
