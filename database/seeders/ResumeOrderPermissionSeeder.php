<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ResumeOrderPermissionSeeder extends Seeder
{
    /** Roles that could resume a paused / cancelled order before the permission existed. Admins always may. */
    public const ROLES = ['super-admin', 'admin', 'moderator', 'Quầy', 'quầy', 'Quay', 'quay'];

    /**
     * Create permission `resume-order` and grant it to ROLES that exist — idempotent. Called by
     * PermissionSeeder (fresh DB) and by the migration `create_resume_order_permission` (existing servers):
     *   php artisan db:seed --class=ResumeOrderPermissionSeeder
     */
    public function run(): void
    {
        $now = now();
        DB::table('permissions')->insertOrIgnore([
            'key' => User::PERMISSION_RESUME_ORDER, 'name' => 'Mở khóa / khôi phục đơn sang Chuẩn bị in', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $permissionId = DB::table('permissions')->where('key', User::PERMISSION_RESUME_ORDER)->value('id');

        foreach (DB::table('roles')->whereIn('name', self::ROLES)->pluck('id') as $roleId) {
            if (! DB::table('permission_role')->where(['permission_id' => $permissionId, 'role_id' => $roleId])->exists()) {
                DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
    }
}
