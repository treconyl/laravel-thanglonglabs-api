<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ProductionRoleSeeder extends Seeder
{
    /**
     * Tạo vai trò "production" (Nhân viên sản xuất) và gán quyền cơ bản — idempotent.
     *
     * Chạy được nhiều lần, an toàn cho cả DB đã có dữ liệu:
     *   php artisan db:seed --class=ProductionRoleSeeder
     */
    public function run(): void
    {
        $now = now();

        if (! DB::table('roles')->where('name', 'production')->exists()) {
            DB::table('roles')->insert([
                'name' => 'production',
                'description' => 'Nhân viên sản xuất',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleId = DB::table('roles')->where('name', 'production')->value('id');

        // Các quyền cơ bản nhân viên sản xuất được phép dùng
        $allowedPermKeys = [
            'viewAny-dashboard',
            'view-dashboard',
            'viewAny-order',
            'view-order',
        ];

        foreach ($allowedPermKeys as $key) {
            $permissionId = DB::table('permissions')->where('key', $key)->value('id');

            if ($permissionId) {
                $alreadyLinked = DB::table('permission_role')
                    ->where('permission_id', $permissionId)
                    ->where('role_id', $roleId)
                    ->exists();

                if (! $alreadyLinked) {
                    DB::table('permission_role')->insert([
                        'permission_id' => $permissionId,
                        'role_id' => $roleId,
                    ]);
                }
            }
        }
    }
}
