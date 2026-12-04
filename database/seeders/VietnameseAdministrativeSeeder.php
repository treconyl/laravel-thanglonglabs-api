<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Address\AdministrativeRegion;
use App\Models\Address\AdministrativeUnit;
use App\Models\Address\Province;
use App\Models\Address\District;
use App\Models\Address\Ward;

class VietnameseAdministrativeSeeder extends Seeder
{
    public function run(): void
    {
        // Seed administrative_regions
        AdministrativeRegion::insert([
            ['id' => 1, 'name' => 'Đông Bắc Bộ', 'name_en' => 'Northeast', 'code_name' => 'dong_bac_bo', 'code_name_en' => 'northest'],
            ['id' => 2, 'name' => 'Tây Bắc Bộ', 'name_en' => 'Northwest', 'code_name' => 'tay_bac_bo', 'code_name_en' => 'northwest'],
            ['id' => 3, 'name' => 'Đồng bằng sông Hồng', 'name_en' => 'Red River Delta', 'code_name' => 'dong_bang_song_hong', 'code_name_en' => 'red_river_delta'],
            ['id' => 4, 'name' => 'Bắc Trung Bộ', 'name_en' => 'North Central Coast', 'code_name' => 'bac_trung_bo', 'code_name_en' => 'north_central_coast'],
            ['id' => 5, 'name' => 'Duyên hải Nam Trung Bộ', 'name_en' => 'South Central Coast', 'code_name' => 'duyen_hai_nam_trung_bo', 'code_name_en' => 'south_central_coast'],
            ['id' => 6, 'name' => 'Tây Nguyên', 'name_en' => 'Central Highlands', 'code_name' => 'tay_nguyen', 'code_name_en' => 'central_highlands'],
            ['id' => 7, 'name' => 'Đông Nam Bộ', 'name_en' => 'Southeast', 'code_name' => 'dong_nam_bo', 'code_name_en' => 'southeast'],
            ['id' => 8, 'name' => 'Đồng bằng sông Cửu Long', 'name_en' => 'Mekong River Delta', 'code_name' => 'dong_bang_song_cuu_long', 'code_name_en' => 'southwest'],
        ]);

        // Seed administrative_units
        AdministrativeUnit::insert([
            ['id' => 1, 'full_name' => 'Thành phố trực thuộc trung ương', 'full_name_en' => 'Municipality', 'short_name' => 'Thành phố', 'short_name_en' => 'City', 'code_name' => 'thanh_pho_truc_thuoc_trung_uong', 'code_name_en' => 'municipality'],
            ['id' => 2, 'full_name' => 'Tỉnh', 'full_name_en' => 'Province', 'short_name' => 'Tỉnh', 'short_name_en' => 'Province', 'code_name' => 'tinh', 'code_name_en' => 'province'],
            ['id' => 3, 'full_name' => 'Thành phố thuộc thành phố trực thuộc trung ương', 'full_name_en' => 'Municipal city', 'short_name' => 'Thành phố', 'short_name_en' => 'City', 'code_name' => 'thanh_pho_thuoc_thanh_pho_truc_thuoc_trung_uong', 'code_name_en' => 'municipal_city'],
            ['id' => 4, 'full_name' => 'Thành phố thuộc tỉnh', 'full_name_en' => 'Provincial city', 'short_name' => 'Thành phố', 'short_name_en' => 'City', 'code_name' => 'thanh_pho_thuoc_tinh', 'code_name_en' => 'provincial_city'],
            ['id' => 5, 'full_name' => 'Quận', 'full_name_en' => 'Urban district', 'short_name' => 'Quận', 'short_name_en' => 'District', 'code_name' => 'quan', 'code_name_en' => 'urban_district'],
            ['id' => 6, 'full_name' => 'Thị xã', 'full_name_en' => 'District-level town', 'short_name' => 'Thị xã', 'short_name_en' => 'Town', 'code_name' => 'thi_xa', 'code_name_en' => 'district_level_town'],
            ['id' => 7, 'full_name' => 'Huyện', 'full_name_en' => 'District', 'short_name' => 'Huyện', 'short_name_en' => 'District', 'code_name' => 'huyen', 'code_name_en' => 'district'],
            ['id' => 8, 'full_name' => 'Phường', 'full_name_en' => 'Ward', 'short_name' => 'Phường', 'short_name_en' => 'Ward', 'code_name' => 'phuong', 'code_name_en' => 'ward'],
            ['id' => 9, 'full_name' => 'Thị trấn', 'full_name_en' => 'Commune-level town', 'short_name' => 'Thị trấn', 'short_name_en' => 'Township', 'code_name' => 'thi_tran', 'code_name_en' => 'commune_level_town'],
            ['id' => 10, 'full_name' => 'Xã', 'full_name_en' => 'Commune', 'short_name' => 'Xã', 'short_name_en' => 'Commune', 'code_name' => 'xa', 'code_name_en' => 'commune'],
        ]);

        // Load province data
        $json = file_get_contents(database_path('seeders/VietnameseAdministrativeSeeder.json'));
        $provinces = json_decode($json, true);

        foreach ($provinces as $province) {
            Province::create([
                'code' => $province['Code'],
                'name' => $province['Name'],
                'name_en' => $province['NameEn'],
                'full_name' => $province['FullName'],
                'full_name_en' => $province['FullNameEn'],
                'code_name' => $province['CodeName'],
                'administrative_unit_id' => $province['AdministrativeUnitId'],
                'administrative_region_id' => $province['AdministrativeRegionId'],
            ]);

            foreach ($province['District'] as $district) {
                District::create([
                    'code' => $district['Code'],
                    'name' => $district['Name'],
                    'name_en' => $district['NameEn'],
                    'full_name' => $district['FullName'],
                    'full_name_en' => $district['FullNameEn'],
                    'code_name' => $district['CodeName'],
                    'province_code' => $province['Code'],
                    'administrative_unit_id' => $district['AdministrativeUnitId'],
                ]);

                if (!empty($district['Ward']) && is_array($district['Ward'])) {
                    foreach ($district['Ward'] as $ward) {
                        Ward::create([
                            'code' => $ward['Code'],
                            'name' => $ward['Name'],
                            'name_en' => $ward['NameEn'],
                            'full_name' => $ward['FullName'],
                            'full_name_en' => $ward['FullNameEn'],
                            'code_name' => $ward['CodeName'],
                            'district_code' => $district['Code'],
                            'administrative_unit_id' => $ward['AdministrativeUnitId'],
                        ]);
                    }
                }
            }
        }
    }
}
