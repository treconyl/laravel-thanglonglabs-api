<?php

namespace Database\Seeders;

use App\Models\FrameCutOutput;
use App\Models\FrameCutRule;
use App\Models\FrameProfile;
use App\Models\FrameType;
use App\Models\Material;
use App\Models\MaterialTransaction;
use Illuminate\Database\Seeder;

class MaterialSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Khung AL1V
        $al1vType = FrameType::where('code', 'AL1V')->first();
        $al1vMat = Material::firstOrCreate(
            ['code' => 'AL1V'],
            [
                'name' => 'Khung AL1 Vàng',
                'category' => Material::CATEGORY_FRAME,
                'unit' => 'Mét dài',
                'min_stock' => 30.000,
                'current_stock' => 78.000,
                'status' => 'active',
                'notes' => 'Khung nhôm tiêu chuẩn AL1V, thanh 3.2m',
            ]
        );

        // Transaction khởi tạo nếu chưa có
        if ($al1vMat->transactions()->count() === 0) {
            MaterialTransaction::create([
                'material_id' => $al1vMat->id,
                'type' => MaterialTransaction::TYPE_IMPORT,
                'quantity' => 78.000,
                'before_stock' => 0,
                'after_stock' => 78.000,
                'unit' => 'Mét dài',
                'source_type' => 'import_receipt',
                'source_id' => 'INIT-AL1V',
                'created_by' => null,
                'creator_name' => 'Khởi tạo hệ thống',
                'notes' => 'Tồn kho ban đầu',
            ]);
        }

        $profile = FrameProfile::firstOrCreate(
            ['material_id' => $al1vMat->id],
            [
                'frame_type_id' => $al1vType?->id,
                'code' => 'AL1V',
                'name' => 'Khung AL1 Vàng',
                'standard_bar_length_cm' => 320.00,
                'blade_cut_loss_cm' => 0.50,
                'is_active' => true,
            ]
        );

        // Các quy cách cắt mẫu (B3, B4)
        $standardRules = [
            [
                'name' => 'Phương án 1: 1 khung 60x90',
                'bar' => 320.0,
                'consumed' => 302.0,
                'scrap' => 18.0,
                'priority' => 10,
                'outputs' => [['w' => 60, 'h' => 90, 'qty' => 1]],
            ],
            [
                'name' => 'Phương án 2: 2 khung 30x45',
                'bar' => 320.0,
                'consumed' => 304.0,
                'scrap' => 16.0,
                'priority' => 20,
                'outputs' => [['w' => 30, 'h' => 45, 'qty' => 2]],
            ],
            [
                'name' => 'Phương án 3: 3 khung 20x30',
                'bar' => 320.0,
                'consumed' => 306.0,
                'scrap' => 14.0,
                'priority' => 15,
                'outputs' => [['w' => 20, 'h' => 30, 'qty' => 3]],
            ],
            [
                'name' => 'Phương án 4: 1 khung 50x75 + 1 khung 15x21',
                'bar' => 320.0,
                'consumed' => 320.0,
                'scrap' => 0.0,
                'priority' => 30, // Ưu tiên ghép kết hợp
                'outputs' => [['w' => 50, 'h' => 75, 'qty' => 1], ['w' => 15, 'h' => 21, 'qty' => 1]],
            ],
            [
                'name' => 'Phương án 5: 1 khung 40x60 + 1 khung 15x21',
                'bar' => 320.0,
                'consumed' => 274.0,
                'scrap' => 46.0,
                'priority' => 25,
                'outputs' => [['w' => 40, 'h' => 60, 'qty' => 1], ['w' => 15, 'h' => 21, 'qty' => 1]],
            ],
            [
                'name' => 'Phương án 6: 1 khung 35x50 + 1 khung 20x30',
                'bar' => 320.0,
                'consumed' => 272.0,
                'scrap' => 48.0,
                'priority' => 25,
                'outputs' => [['w' => 35, 'h' => 50, 'qty' => 1], ['w' => 20, 'h' => 30, 'qty' => 1]],
            ],
            [
                'name' => 'Phương án 7: 4 khung 25x38',
                'bar' => 320.0,
                'consumed' => 256.0,
                'scrap' => 64.0,
                'priority' => 15,
                'outputs' => [['w' => 25, 'h' => 38, 'qty' => 4]],
            ],
        ];

        foreach ($standardRules as $r) {
            $rule = FrameCutRule::firstOrCreate(
                [
                    'frame_profile_id' => $profile->id,
                    'rule_name' => $r['name'],
                ],
                [
                    'bar_length_cm' => $r['bar'],
                    'consumed_length_cm' => $r['consumed'],
                    'scrap_length_cm' => $r['scrap'],
                    'priority' => $r['priority'],
                    'is_active' => true,
                ]
            );

            if ($rule->outputs()->count() === 0) {
                foreach ($r['outputs'] as $out) {
                    FrameCutOutput::create([
                        'frame_cut_rule_id' => $rule->id,
                        'width_cm' => $out['w'],
                        'height_cm' => $out['h'],
                        'quantity' => $out['qty'],
                    ]);
                }
            }
        }

        // 2. Meka (MK01)
        Material::firstOrCreate(
            ['code' => 'MK01'],
            [
                'name' => 'Meka trong 2mm',
                'category' => Material::CATEGORY_MEKA,
                'unit' => 'M2',
                'min_stock' => 20.000,
                'current_stock' => 25.000,
                'status' => 'active',
                'notes' => 'Meka phủ mặt ảnh bóng 2mm',
            ]
        );

        // 3. Gỗ (GO01)
        Material::firstOrCreate(
            ['code' => 'GO01'],
            [
                'name' => 'Gỗ tấm MDF 3mm',
                'category' => Material::CATEGORY_WOOD,
                'unit' => 'Tấm',
                'min_stock' => 10.000,
                'current_stock' => 5.000, // Cần nhập
                'status' => 'active',
                'notes' => 'Tấm lót lưng khung MDF 3mm',
            ]
        );

        // 4. Phụ kiện (PK01)
        Material::firstOrCreate(
            ['code' => 'PK01'],
            [
                'name' => 'Tai treo & Móc treo ảnh',
                'category' => Material::CATEGORY_ACCESSORY,
                'unit' => 'Cái',
                'min_stock' => 100.000,
                'current_stock' => 500.000,
                'status' => 'active',
                'notes' => 'Phụ kiện móc treo lưng khung ảnh',
            ]
        );
    }
}
