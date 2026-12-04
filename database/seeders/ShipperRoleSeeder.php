<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ShipperRoleSeeder extends Seeder
{
    /**
     * Tạo vai trò "shipper" (giao hàng) và các quyền giao hàng — idempotent.
     *
     * Chạy được nhiều lần, an toàn cho cả DB đã có dữ liệu:
     *   php artisan db:seed --class=ShipperRoleSeeder
     */
    public function run(): void
    {
        $now = now();

        if (! DB::table('roles')->where('name', 'shipper')->exists()) {
            DB::table('roles')->insert([
                'name' => 'shipper',
                'description' => 'Giao hàng / Shipper',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleId = DB::table('roles')->where('name', 'shipper')->value('id');

        foreach ([
            ['key' => 'viewAny-shipping', 'name' => 'Xem danh sách đơn giao'],
            ['key' => 'update-shipping', 'name' => 'Cập nhật trạng thái giao hàng'],
        ] as $perm) {
            if (! DB::table('permissions')->where('key', $perm['key'])->exists()) {
                DB::table('permissions')->insert([
                    'key' => $perm['key'],
                    'name' => $perm['name'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $permissionId = DB::table('permissions')->where('key', $perm['key'])->value('id');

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
