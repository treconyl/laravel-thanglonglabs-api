<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        // 1. Tạo các vai trò
        $roles = [
            ['name' => 'super-admin', 'description' => 'Quản trị hệ thống', 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'admin', 'description' => 'Quản trị viên', 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'editor', 'description' => 'Người viết bài', 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'moderator', 'description' => 'Người kiểm duyệt', 'created_at' => $now, 'updated_at' => $now],
        ];

        DB::table('roles')->insert($roles);

        // 2. Tạo danh sách modules
        $modules = [
            'product' => 'Sản phẩm',
            'post' => 'Bài viết',
            'project' => 'Dự án',
            'setting' => 'Cài đặt',
            'builder' => 'Builder',
            'dashboard' => 'Tổng quan',
            'page' => 'Trang đơn',
            'contact' => 'Liên hệ',
            'user' => 'Người dùng',
            'category' => 'Chuyên mục',
            'announcements' => 'Thông báo',
            'customer' => 'Khách hàng',
            'order' => 'Đơn hàng',
        ];

        // 3. Tạo permission mặc định cho mỗi module
        $actions = [
            'viewAny' => 'Danh sách',
            'create' => 'Tạo mới',
            'view' => 'Xem trước',
            'update' => 'Chỉnh sửa',
            'delete' => 'Xoá',
        ];

        $pivot = [];

        foreach ($modules as $module => $moduleName) {
            foreach ($actions as $key => $actionName) {
                // insertGetId, not explicit ids: those do not advance the Postgres sequence and the
                // next plain insert (ShipperRoleSeeder) would hit the primary key.
                $i = DB::table('permissions')->insertGetId([
                    'key' => "$key-$module",
                    'name' => "$actionName $moduleName",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Gán tất cả quyền cho super-admin
                $pivot[] = [
                    'permission_id' => $i,
                    'role_id' => 1, // Super Admin
                ];

                // Gán quyền tùy theo role
                if (in_array($key, ['viewAny', 'view'])) {
                    $pivot[] = ['permission_id' => $i, 'role_id' => 2]; // admin
                    $pivot[] = ['permission_id' => $i, 'role_id' => 3]; // editor
                    $pivot[] = ['permission_id' => $i, 'role_id' => 4]; // moderator
                }

                if (in_array($key, ['create', 'update'])) {
                    $pivot[] = ['permission_id' => $i, 'role_id' => 2]; // admin
                    $pivot[] = ['permission_id' => $i, 'role_id' => 3]; // editor
                }

                if ($key === 'delete') {
                    $pivot[] = ['permission_id' => $i, 'role_id' => 2]; // admin
                    $pivot[] = ['permission_id' => $i, 'role_id' => 4]; // moderator
                }
            }
        }

        // 4. Insert permission_role
        DB::table('permission_role')->insert($pivot);

        // 5. Gán 1 user mẫu (user_id = 1) vào role super-admin
        DB::table('role_user')->insert([
            [
                'role_id' => 1,
                'user_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'role_id' => 2,
                'user_id' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'role_id' => 3,
                'user_id' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // 6. Vai trò giao hàng (shipper) — tách ra seeder idempotent để chạy lại được
        //    trên DB đã có dữ liệu (php artisan db:seed --class=ShipperRoleSeeder).
        $this->call(ShipperRoleSeeder::class);

        // 7. Quyền `resume-order` (mở khóa / khôi phục đơn) cho moderator, Quầy và admin.
        $this->call(ResumeOrderPermissionSeeder::class);
    }
}
