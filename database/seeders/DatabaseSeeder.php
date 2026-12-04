<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(UserSeeder::class);
        $this->call(SettingSeeder::class);
        $this->call(PermissionSeeder::class);
        $this->call(AnnouncementSeeder::class);
        $this->call(BannerHomeBuilderSeeder::class);
        // Provinces / districts / wards for the address pickers (~2.5 s).
        $this->call(VietnameseAdministrativeSeeder::class);
    }
}
