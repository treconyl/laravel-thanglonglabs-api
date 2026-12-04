<?php

namespace Database\Seeders;

use App\Models\NotificationSetting;
use App\Models\User;
use App\Models\Wallet\Wallet;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        User::insert([
            [
                'name' => 'Super Admin',
                'email' => 'superadmin@example.com',
                'password' => bcrypt('superadmin123'),
                'email_verified_at' => now(),
                'image' => null,
                'status' => 'active',
                'gender' => 'male',
                'is_staff' => 'staff',
                'username' => 'superadmin',
                'affiliate_code' => 'superadmin',
                'phone' => '0900000002',
                'description' => 'Tài khoản cao nhất hệ thống',
                'wallet_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Admin',
                'email' => 'admin@example.com',
                'password' => bcrypt('admin123'),
                'email_verified_at' => now(),
                'image' => null,
                'status' => 'active',
                'gender' => 'male',
                'is_staff' => 'staff',
                'username' => 'admin',
                'affiliate_code' => 'admin',
                'phone' => '0900000001',
                'description' => 'Tài khoản quản trị viên',
                'wallet_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Tester',
                'email' => 'user@example.com',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'image' => null,
                'status' => 'active',
                'gender' => 'male',
                'is_staff' => 'user',
                'username' => 'usertest',
                'affiliate_code' => 'usertest',
                'phone' => '0900000003',
                'description' => 'Tài khoản người dùng thử nghiệm',
                'wallet_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $users = User::whereIn('email', [
            'superadmin@example.com',
            'admin@example.com',
            'user@example.com',
        ])->get();

        foreach ($users as $user) {
            $wallet = Wallet::create([
                'user_id' => $user->id,
                'balance' => 1000,
            ]);

            NotificationSetting::create([
                'user_id' => $user->id,
                'telegram_notifications_enabled' => false,
                'google_notifications_enabled' => false,
            ]);

            $user->wallet_id = $wallet->id;
            $user->saveQuietly();
        }
    }
}
