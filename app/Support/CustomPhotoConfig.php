<?php

namespace App\Support;

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\Product;
use Modules\Admin\Models\SettingField;

class CustomPhotoConfig
{
    /**
     * Cấu hình giới hạn kích thước cho từng mã khung theo chuẩn Section 4 & 19.
     */
    public const DEFAULT_FRAME_LIMITS = [
        'Q1' => [
            'code' => 'Q1',
            'name' => 'Q1',
            'min_w' => 30,
            'min_h' => 45,
            'max_w' => 90,
            'max_h' => 130,
        ],
        'Q2' => [
            'code' => 'Q2',
            'name' => 'Q2',
            'min_w' => 40,
            'min_h' => 60,
            'max_w' => 100,
            'max_h' => 150,
        ],
        'Q3' => [
            'code' => 'Q3',
            'name' => 'Q3',
            'min_w' => 40,
            'min_h' => 60,
            'max_w' => 100,
            'max_h' => 150,
        ],
        'Q4A' => [
            'code' => 'Q4A',
            'name' => 'Q4A',
            'min_w' => 50,
            'min_h' => 50,
            'max_w' => 120,
            'max_h' => 240,
        ],
        'Q4B' => [
            'code' => 'Q4B',
            'name' => 'Q4B',
            'min_w' => 50,
            'min_h' => 50,
            'max_w' => 120,
            'max_h' => 240,
        ],
        'Q4C' => [
            'code' => 'Q4C',
            'name' => 'Q4C',
            'min_w' => 50,
            'min_h' => 50,
            'max_w' => 120,
            'max_h' => 240,
        ],
        'Q4D' => [
            'code' => 'Q4D',
            'name' => 'Q4D',
            'min_w' => 50,
            'min_h' => 50,
            'max_w' => 120,
            'max_h' => 240,
        ],
        'Q4' => [
            'code' => 'Q4',
            'name' => 'Q4',
            'min_w' => 60,
            'min_h' => 90,
            'max_w' => 120,
            'max_h' => 240,
            'colors' => [
                ['code' => 'Q4A', 'name' => 'Q4A'],
                ['code' => 'Q4B', 'name' => 'Q4B'],
                ['code' => 'Q4C', 'name' => 'Q4C'],
                ['code' => 'Q4D', 'name' => 'Q4D'],
            ],
            'types' => ['Q4A', 'Q4B', 'Q4C', 'Q4D'],
        ],
        'NK3A' => [
            'code' => 'NK3A',
            'name' => 'NK3A',
            'min_w' => 15,
            'min_h' => 21,
            'max_w' => 60,
            'max_h' => 90,
        ],
        'NK3C' => [
            'code' => 'NK3C',
            'name' => 'NK3C',
            'min_w' => 15,
            'min_h' => 21,
            'max_w' => 60,
            'max_h' => 90,
        ],
        'AL5' => [
            'code' => 'AL5',
            'name' => 'AL5',
            'min_w' => 15,
            'min_h' => 21,
            'max_w' => 100,
            'max_h' => 150,
            'colors' => [
                ['code' => 'AL5V', 'name' => 'AL5V (Vàng)'],
                ['code' => 'AL5X', 'name' => 'AL5X (Xanh)'],
                ['code' => 'AL5B', 'name' => 'AL5B (Bạc)'],
                ['code' => 'AL5D', 'name' => 'AL5D (Đen)'],
            ],
            'types' => ['AL5V', 'AL5X', 'AL5B', 'AL5D'],
        ],
        'AL1' => [
            'code' => 'AL1',
            'name' => 'AL1',
            'min_w' => 40,
            'min_h' => 60,
            'max_w' => 120,
            'max_h' => 240,
            'colors' => [
                ['code' => 'AL1V', 'name' => 'AL1V (Vàng)'],
                ['code' => 'AL1X', 'name' => 'AL1X (Xanh)'],
            ],
            'types' => ['AL1V', 'AL1X'],
        ],
        'AL2' => [
            'code' => 'AL2',
            'name' => 'AL2',
            'min_w' => 30,
            'min_h' => 45,
            'max_w' => 80,
            'max_h' => 120,
            'colors' => [
                ['code' => 'AL2V', 'name' => 'AL2V (Vàng)'],
                ['code' => 'AL2B', 'name' => 'AL2B (Bạc)'],
            ],
            'types' => ['AL2V', 'AL2B'],
        ],
        'LT1' => [
            'code' => 'LT1',
            'name' => 'LT1',
            'min_w' => 20,
            'min_h' => 30,
            'max_w' => 100,
            'max_h' => 150,
            'colors' => [
                ['code' => 'LT1A', 'name' => 'LT1A'],
                ['code' => 'LT1B', 'name' => 'LT1B'],
            ],
            'types' => ['LT1A', 'LT1B'],
        ],
        'LT1A' => [
            'code' => 'LT1A',
            'name' => 'LT1A',
            'min_w' => 20,
            'min_h' => 30,
            'max_w' => 100,
            'max_h' => 150,
        ],
        'LT1B' => [
            'code' => 'LT1B',
            'name' => 'LT1B',
            'min_w' => 20,
            'min_h' => 30,
            'max_w' => 100,
            'max_h' => 150,
        ],
        'LT2' => [
            'code' => 'LT2',
            'name' => 'LT2',
            'min_w' => 20,
            'min_h' => 30,
            'max_w' => 100,
            'max_h' => 150,
            'colors' => [
                ['code' => 'LT2A', 'name' => 'LT2A'],
                ['code' => 'LT2B', 'name' => 'LT2B'],
            ],
            'types' => ['LT2A', 'LT2B'],
        ],
        'LT2A' => [
            'code' => 'LT2A',
            'name' => 'LT2A',
            'min_w' => 20,
            'min_h' => 30,
            'max_w' => 100,
            'max_h' => 150,
        ],
        'LT2B' => [
            'code' => 'LT2B',
            'name' => 'LT2B',
            'min_w' => 20,
            'min_h' => 30,
            'max_w' => 100,
            'max_h' => 150,
        ],
        'LT3' => [
            'code' => 'LT3',
            'name' => 'LT3',
            'min_w' => 20,
            'min_h' => 30,
            'max_w' => 100,
            'max_h' => 150,
            'types' => ['LT3'],
        ],
        'LT4' => [
            'code' => 'LT4',
            'name' => 'LT4',
            'min_w' => 20,
            'min_h' => 30,
            'max_w' => 80,
            'max_h' => 80,
            'types' => ['LT4A', 'LT4B'],
        ],
        'LT5' => [
            'code' => 'LT5',
            'name' => 'LT5',
            'min_w' => 50,
            'min_h' => 70,
            'max_w' => 90,
            'max_h' => 130,
            'types' => ['LT5'],
        ],
    ];

    /**
     * Danh s├ích khß╗ò k├¡ch th╞░ß╗¢c chuß║⌐n d├╣ng l├ám khß╗ò t├¡nh gi├í.
     */
    public const STANDARD_PRICING_SIZES = [
        ['w' => 15, 'h' => 21],
        ['w' => 20, 'h' => 30],
        ['w' => 25, 'h' => 35],
        ['w' => 25, 'h' => 38],
        ['w' => 30, 'h' => 45],
        ['w' => 35, 'h' => 50],
        ['w' => 40, 'h' => 60],
        ['w' => 50, 'h' => 75],
        ['w' => 60, 'h' => 90],
        ['w' => 60, 'h' => 120],
        ['w' => 70, 'h' => 110],
        ['w' => 80, 'h' => 120],
        ['w' => 90, 'h' => 130],
        ['w' => 90, 'h' => 140],
        ['w' => 100, 'h' => 150],
        ['w' => 120, 'h' => 180],
        ['w' => 120, 'h' => 200],
        ['w' => 120, 'h' => 240],
    ];

    /**
     * Đường dẫn file lưu danh sách các mã khung bị tắt riêng trong chuyên mục Ảnh Cỡ Lẻ.
     */
    public static function disabledFramesFilePath(): string
    {
        return storage_path('app/custom_photo_disabled_frames.json');
    }

    /**
     * Lấy danh sách mã khung đang bị tắt trong chuyên mục Ảnh Cỡ Lẻ (mảng chuỗi in hoa, ví dụ: ['Q4B']).
     *
     * @return array<int, string>
     */
    public static function getDisabledFrames(): array
    {
        $path = self::disabledFramesFilePath();
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (is_array($decoded)) {
                return array_values(array_unique(array_filter(array_map(
                    static fn ($c) => strtoupper(trim((string) $c)),
                    $decoded
                ))));
            }
        }

        try {
            $setting = SettingField::where('slug', 'custom_photo_disabled_frames')->value('value');
            if ($setting) {
                $decoded = json_decode((string) $setting, true);
                if (is_array($decoded)) {
                    return array_values(array_unique(array_filter(array_map(
                        static fn ($c) => strtoupper(trim((string) $c)),
                        $decoded
                    ))));
                }
            }
        } catch (\Throwable $e) {
            // Ignore fallback error
        }

        return [];
    }

    /**
     * Lưu danh sách mã khung bị tắt trong chuyên mục Ảnh Cỡ Lẻ.
     *
     * @param  array<int, string>  $codes
     * @return array<int, string>
     */
    public static function setDisabledFrames(array $codes): array
    {
        $normalized = array_values(array_unique(array_filter(array_map(
            static fn ($c) => strtoupper(trim((string) $c)),
            $codes
        ))));

        @file_put_contents(
            self::disabledFramesFilePath(),
            json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );

        try {
            $existing = SettingField::where('slug', 'custom_photo_disabled_frames')->first();
            if ($existing) {
                $existing->update(['value' => json_encode($normalized, JSON_UNESCAPED_UNICODE)]);
            }
        } catch (\Throwable $e) {
            // Ignore optional DB sync error
        }

        return $normalized;
    }

    /**
     * Kiểm tra một mã khung có đang bị tắt trong chuyên mục Ảnh Cỡ Lẻ hay không.
     */
    public static function isFrameDisabled(string $frameCode, ?array $disabledList = null): bool
    {
        $code = strtoupper(trim($frameCode));
        if ($code === '' || in_array($code, ['NONE', 'KHONG', 'KV', 'KHONG_KHUNG', 'KHÔNG KHUNG'], true)) {
            return false;
        }

        $disabled = $disabledList !== null
            ? array_map(static fn ($c) => strtoupper(trim((string) $c)), $disabledList)
            : self::getDisabledFrames();

        if (in_array($code, $disabled, true)) {
            return true;
        }

        $groupMap = [
            'AL5' => ['AL5X', 'AL5V', 'AL5B', 'AL5D'],
            'LT1' => ['LT1A', 'LT1B'],
            'LT2' => ['LT2A', 'LT2B'],
        ];

        foreach ($groupMap as $parentCode => $subCodes) {
            if (in_array($code, $subCodes, true) && in_array($parentCode, $disabled, true)) {
                return true;
            }
            if ($code === $parentCode) {
                $allSubDisabled = true;
                foreach ($subCodes as $sc) {
                    if (! in_array($sc, $disabled, true)) {
                        $allSubDisabled = false;
                        break;
                    }
                }
                if ($allSubDisabled) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Danh sách đầy đủ các mã khung của chuyên mục Ảnh Cỡ Lẻ phục vụ hiển thị & Bật/Tắt trên Admin.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getCatalogRows(): array
    {
        $disabled = self::getDisabledFrames();
        $definitions = [
            ['id' => -1001, 'code' => 'Q1',   'name' => 'Khung Q1',                  'frame_group_code' => 'Q1',  'frame_type_code' => 'Q1',   'min_w' => 30, 'min_h' => 45, 'max_w' => 90,  'max_h' => 130],
            ['id' => -1002, 'code' => 'Q2',   'name' => 'Khung Q2',                  'frame_group_code' => 'Q2',  'frame_type_code' => 'Q2',   'min_w' => 40, 'min_h' => 60, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1003, 'code' => 'Q3',   'name' => 'Khung Q3',                  'frame_group_code' => 'Q3',  'frame_type_code' => 'Q3',   'min_w' => 40, 'min_h' => 60, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1004, 'code' => 'Q4',   'name' => 'Khung Q4',                  'frame_group_code' => 'Q4',  'frame_type_code' => 'Q4',   'min_w' => 60, 'min_h' => 90, 'max_w' => 120, 'max_h' => 240],
            ['id' => -1005, 'code' => 'Q4A',  'name' => 'Khung Q4A',                 'frame_group_code' => 'Q4',  'frame_type_code' => 'Q4A',  'min_w' => 50, 'min_h' => 50, 'max_w' => 120, 'max_h' => 240],
            ['id' => -1006, 'code' => 'Q4B',  'name' => 'Khung Q4B',                 'frame_group_code' => 'Q4',  'frame_type_code' => 'Q4B',  'min_w' => 50, 'min_h' => 50, 'max_w' => 120, 'max_h' => 240],
            ['id' => -1007, 'code' => 'Q4C',  'name' => 'Khung Q4C',                 'frame_group_code' => 'Q4',  'frame_type_code' => 'Q4C',  'min_w' => 50, 'min_h' => 50, 'max_w' => 120, 'max_h' => 240],
            ['id' => -1008, 'code' => 'Q4D',  'name' => 'Khung Q4D',                 'frame_group_code' => 'Q4',  'frame_type_code' => 'Q4D',  'min_w' => 50, 'min_h' => 50, 'max_w' => 120, 'max_h' => 240],
            ['id' => -1009, 'code' => 'NK3A', 'name' => 'Khung NK3A',                'frame_group_code' => 'NK',  'frame_type_code' => 'NK3A', 'min_w' => 15, 'min_h' => 21, 'max_w' => 60,  'max_h' => 90],
            ['id' => -1010, 'code' => 'NK3C', 'name' => 'Khung NK3C',                'frame_group_code' => 'NK',  'frame_type_code' => 'NK3C', 'min_w' => 15, 'min_h' => 21, 'max_w' => 60,  'max_h' => 90],
            ['id' => -1011, 'code' => 'AL5',  'name' => 'Khung AL5 (Tất cả màu)',    'frame_group_code' => 'AL5', 'frame_type_code' => 'AL5',  'min_w' => 15, 'min_h' => 21, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1012, 'code' => 'AL5X', 'name' => 'Khung AL5 Xanh (AL5X)',     'frame_group_code' => 'AL5', 'frame_type_code' => 'AL5X', 'min_w' => 15, 'min_h' => 21, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1013, 'code' => 'AL5V', 'name' => 'Khung AL5 Vàng (AL5V)',     'frame_group_code' => 'AL5', 'frame_type_code' => 'AL5V', 'min_w' => 15, 'min_h' => 21, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1014, 'code' => 'AL5B', 'name' => 'Khung AL5 Bạc (AL5B)',      'frame_group_code' => 'AL5', 'frame_type_code' => 'AL5B', 'min_w' => 15, 'min_h' => 21, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1015, 'code' => 'AL5D', 'name' => 'Khung AL5 Đen (AL5D)',      'frame_group_code' => 'AL5', 'frame_type_code' => 'AL5D', 'min_w' => 15, 'min_h' => 21, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1016, 'code' => 'AL1',  'name' => 'Khung AL1',                 'frame_group_code' => 'AL1', 'frame_type_code' => 'AL1',  'min_w' => 40, 'min_h' => 60, 'max_w' => 120, 'max_h' => 240],
            ['id' => -1017, 'code' => 'AL2',  'name' => 'Khung AL2',                 'frame_group_code' => 'AL2', 'frame_type_code' => 'AL2',  'min_w' => 30, 'min_h' => 45, 'max_w' => 80,  'max_h' => 120],
            ['id' => -1018, 'code' => 'LT1',  'name' => 'Khung LT1 (LT1A - LT1B)',   'frame_group_code' => 'LT1', 'frame_type_code' => 'LT1',  'min_w' => 20, 'min_h' => 30, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1023, 'code' => 'LT1A', 'name' => 'Khung LT1A',                'frame_group_code' => 'LT1', 'frame_type_code' => 'LT1A', 'min_w' => 20, 'min_h' => 30, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1024, 'code' => 'LT1B', 'name' => 'Khung LT1B',                'frame_group_code' => 'LT1', 'frame_type_code' => 'LT1B', 'min_w' => 20, 'min_h' => 30, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1019, 'code' => 'LT2',  'name' => 'Khung LT2 (LT2A - LT2B)',   'frame_group_code' => 'LT2', 'frame_type_code' => 'LT2',  'min_w' => 20, 'min_h' => 30, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1025, 'code' => 'LT2A', 'name' => 'Khung LT2A',                'frame_group_code' => 'LT2', 'frame_type_code' => 'LT2A', 'min_w' => 20, 'min_h' => 30, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1026, 'code' => 'LT2B', 'name' => 'Khung LT2B',                'frame_group_code' => 'LT2', 'frame_type_code' => 'LT2B', 'min_w' => 20, 'min_h' => 30, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1020, 'code' => 'LT3',  'name' => 'Khung LT3',                 'frame_group_code' => 'LT3', 'frame_type_code' => 'LT3',  'min_w' => 20, 'min_h' => 30, 'max_w' => 100, 'max_h' => 150],
            ['id' => -1021, 'code' => 'LT4',  'name' => 'Khung LT4',                 'frame_group_code' => 'LT4', 'frame_type_code' => 'LT4',  'min_w' => 20, 'min_h' => 30, 'max_w' => 80,  'max_h' => 80],
            ['id' => -1022, 'code' => 'LT5',  'name' => 'Khung LT5',                 'frame_group_code' => 'LT5', 'frame_type_code' => 'LT5',  'min_w' => 50, 'min_h' => 70, 'max_w' => 90,  'max_h' => 130],
        ];

        $rows = [];
        foreach ($definitions as $def) {
            $code = $def['code'];
            $isActive = ! self::isFrameDisabled($code, $disabled);
            $rows[] = array_merge($def, [
                'product_category_id' => 12,
                'category_code' => 'ACL',
                'category_name' => 'Ảnh Cỡ Lẻ',
                'face_type_code' => '4K / 8K',
                'face_type_name' => '4K / 8K',
                'size_label' => "{$def['min_w']}x{$def['min_h']} → {$def['max_w']}x{$def['max_h']} cm",
                'is_active' => $isActive,
            ]);
        }

        return $rows;
    }

    /**
     * Lß║Ñy cß║Ñu h├¼nh khung (tß╗½ DB setting nß║┐u c├│, fallback vß╗ü DEFAULT_FRAME_LIMITS).
     */
    public static function getFrameLimits(): array
    {
        try {
            $setting = SettingField::where('slug', 'custom_photo_frame_limits')->value('value');
            if ($setting) {
                $decoded = json_decode($setting, true);
                if (is_array($decoded) && ! empty($decoded)) {
                    return $decoded;
                }
            }
        } catch (\Throwable $e) {
            // DB fallback
        }

        return self::DEFAULT_FRAME_LIMITS;
    }

    /**
     * Chuß║⌐n h├│a k├¡ch th╞░ß╗¢c 2 chiß╗üu: trß║ú vß╗ü [minDim, maxDim].
     */
    public static function normalizeDimensions(float|int $w, float|int $h): array
    {
        $min = min($w, $h);
        $max = max($w, $h);

        return [$min, $max];
    }

    /**
     * Kiß╗âm tra xem m├ú khung c├│ ph├╣ hß╗úp vß╗¢i k├¡ch th╞░ß╗¢c nhß║¡p v├áo hay kh├┤ng.
     */
    public static function isFrameEligible(float|int $w, float|int $h, string $frameCode): bool
    {
        $code = strtoupper(trim($frameCode));
        if ($code === '' || $code === 'NONE' || $code === 'KHONG' || $code === 'KV' || $code === 'KHONG_KHUNG') {
            return true;
        }

        if (self::isFrameDisabled($code)) {
            return false;
        }

        // T├ích tiß╗ün tß╗æ khung nß║┐u l├á m├ú chi tiß║┐t (v├¡ dß╗Ñ AL5X -> AL5, LT1A -> LT1, Q4B -> Q4)
        $limits = self::getFrameLimits();
        $matchedKey = null;

        if (isset($limits[$code])) {
            $matchedKey = $code;
        } else {
            foreach ($limits as $key => $conf) {
                if (str_starts_with($code, $key)) {
                    $matchedKey = $key;
                    break;
                }
            }
        }

        if (! $matchedKey || self::isFrameDisabled($matchedKey)) {
            return false;
        }

        $conf = $limits[$matchedKey];
        [$minDim, $maxDim] = self::normalizeDimensions($w, $h);

        $fMinW = (float) $conf['min_w'];
        $fMinH = (float) $conf['min_h'];
        $fMaxW = (float) $conf['max_w'];
        $fMaxH = (float) $conf['max_h'];

        // Cß║ính nhß╗Å phß║úi >= min_w V├Ç <= max_w
        // Cß║ính lß╗¢n phß║úi >= min_h V├Ç <= max_h
        return ($minDim >= $fMinW && $minDim <= $fMaxW) && ($maxDim >= $fMinH && $maxDim <= $fMaxH);
    }

    /**
     * Lß║Ñy danh s├ích c├íc m├ú khung ph├╣ hß╗úp vß╗¢i k├¡ch th╞░ß╗¢c.
     */
    public static function getEligibleFrames(float|int $w, float|int $h): array
    {
        $limits = self::getFrameLimits();
        $disabled = self::getDisabledFrames();
        $eligible = [];

        foreach ($limits as $code => $conf) {
            if (self::isFrameEligible($w, $h, $code)) {
                if (! empty($conf['colors']) && is_array($conf['colors'])) {
                    $conf['colors'] = array_values(array_filter(
                        $conf['colors'],
                        static fn ($c) => ! in_array(strtoupper(trim((string) ($c['code'] ?? ''))), $disabled, true)
                    ));
                }
                $eligible[$code] = $conf;
            }
        }

        return $eligible;
    }

    /**
     * X├íc ─æß╗ïnh chß║Ñt liß╗çu mß║╖c ─æß╗ïnh (4K d╞░ß╗¢i 90x130, 8K tß╗½ 90x130 trß╗ƒ l├¬n).
     */
    public static function is8KMandatory(float|int $w, float|int $h): bool
    {
        [$minDim, $maxDim] = self::normalizeDimensions($w, $h);
        if ($minDim <= 0 || $maxDim <= 0) {
            return false;
        }
        if ($minDim >= 90 && $maxDim >= 130) {
            return true;
        }
        $pricingSize = self::determinePricingSize($w, $h);

        return $pricingSize['w'] >= 90 && $pricingSize['h'] >= 130;
    }

    public static function getDefaultFaceCode(float|int $w, float|int $h): string
    {
        return self::is8KMandatory($w, $h) ? '8K' : '4K';
    }

    /**
     * X├íc ─æß╗ïnh Khß╗ò t├¡nh gi├í ph├╣ hß╗úp nhß║Ñt (khß╗ò chuß║⌐n nhß╗Å nhß║Ñt bao trß╗ìn k├¡ch th╞░ß╗¢c kh├ích ─æß║╖t).
     *
     * @return array{w: int, h: int, label: string}
     */
    public static function determinePricingSize(float|int $w, float|int $h): array
    {
        [$uMin, $uMax] = self::normalizeDimensions($w, $h);
        $candidates = [];

        foreach (self::STANDARD_PRICING_SIZES as $size) {
            $sW = $size['w'];
            $sH = $size['h'];
            $sMin = min($sW, $sH);
            $sMax = max($sW, $sH);

            if ($uMin <= $sMin && $uMax <= $sMax) {
                $area = $sMin * $sMax;
                $candidates[] = [
                    'w' => $sMin,
                    'h' => $sMax,
                    'label' => "{$sMin}x{$sMax}",
                    'area' => $area,
                    'diff' => ($sMin - $uMin) + ($sMax - $uMax),
                ];
            }
        }

        if (empty($candidates)) {
            // V╞░ß╗út k├¡ch th╞░ß╗¢c chuß║⌐n lß╗¢n nhß║Ñt (120x240): giß╗» khß╗ò lß╗¢n nhß║Ñt
            $last = end(self::STANDARD_PRICING_SIZES);

            return [
                'w' => $last['w'],
                'h' => $last['h'],
                'label' => "{$last['w']}x{$last['h']}",
            ];
        }

        // Chß╗ìn khß╗ò c├│ diß╗çn t├¡ch nhß╗Å nhß║Ñt, nß║┐u bß║▒ng nhau th├¼ chß╗ìn ─æß╗Ö lß╗çch ├¡t nhß║Ñt
        usort($candidates, function ($a, $b) {
            if ($a['area'] === $b['area']) {
                return $a['diff'] <=> $b['diff'];
            }

            return $a['area'] <=> $b['area'];
        });

        $best = $candidates[0];

        return [
            'w' => $best['w'],
            'h' => $best['h'],
            'label' => $best['label'],
        ];
    }

    /**
     * Tra cß╗⌐u Product chuß║⌐n trong DB dß╗▒a tr├¬n khß╗ò t├¡nh gi├í, chß║Ñt liß╗çu v├á khung.
     */
    public static function resolveStandardProduct(
        array $pricingSize,
        string $faceCode,
        ?string $frameGroupCode = null,
        ?string $frameTypeCode = null,
        ?string $colorName = null
    ): ?Product {
        $pW = $pricingSize['w'];
        $pH = $pricingSize['h'];

        // Chuß║⌐n h├│a faceCode
        $face = FaceType::where('code', $faceCode)->first();
        if (! $face && ($faceCode === '4K' || $faceCode === '8K')) {
            $face = FaceType::where('name', 'LIKE', $faceCode.'%')->first();
        }

        $query = Product::query()
            ->with(['category', 'faceType', 'frameGroup', 'frameType'])
            ->where('is_active', true)
            ->where(function ($q) use ($pW, $pH) {
                $q->where(function ($q1) use ($pW, $pH) {
                    $q1->where('width_cm', $pW)->where('height_cm', $pH);
                })->orWhere(function ($q2) use ($pW, $pH) {
                    $q2->where('width_cm', $pH)->where('height_cm', $pW);
                });
            });

        if ($face) {
            $query->where('face_type_id', $face->id);
        }

        // Xß╗¡ l├╜ khung
        $isNoFrame = empty($frameGroupCode)
            || strtoupper($frameGroupCode) === 'KV'
            || strtoupper($frameGroupCode) === 'KHONG'
            || strtoupper($frameGroupCode) === 'KHONG_KHUNG';

        if ($isNoFrame) {
            // Không khung: tìm Không Viền (KV) hoặc Bọc Viền (BV)
            $kvGroup = FrameGroup::whereIn('code', ['KV', 'KHÔNG KHUNG', 'BV', 'VIỀN'])->get()->pluck('id');
            $query->whereIn('frame_group_id', $kvGroup);
        } else {
            $targetVariant = strtoupper(trim((string) ($colorName ?: ($frameTypeCode ?: $frameGroupCode))));
            if ($targetVariant) {
                $variantQuery = (clone $query)->where(function ($q) use ($targetVariant) {
                    $q->where('code', 'LIKE', "%{$targetVariant}%")
                        ->orWhere('name', 'LIKE', "%{$targetVariant}%");
                });
                $variantMatches = $variantQuery->get();
                if ($variantMatches->isNotEmpty()) {
                    return $variantMatches->firstWhere('product_category_id', 2) ?? $variantMatches->first();
                }
            }

            if ($frameGroupCode) {
                $query->where(function ($q) use ($frameGroupCode) {
                    $q->where('code', 'LIKE', "%{$frameGroupCode}%")
                        ->orWhere('name', 'LIKE', "%{$frameGroupCode}%");
                });
            }
        }

        // ╞»u ti├¬n ß║ónh Ph├│ng (category 2), sau ─æ├│ ß║ónh B├án (category 5)
        $products = $query->get();
        if ($products->isEmpty()) {
            // Nß╗¢i lß╗Ång t├¼m theo dimension v├á category 2
            return Product::where('product_category_id', 2)
                ->where(function ($q) use ($pW, $pH) {
                    $q->where(function ($q1) use ($pW, $pH) {
                        $q1->where('width_cm', $pW)->where('height_cm', $pH);
                    })->orWhere(function ($q2) use ($pW, $pH) {
                        $q2->where('width_cm', $pH)->where('height_cm', $pW);
                    });
                })
                ->where('is_active', true)
                ->first();
        }

        return $products->firstWhere('product_category_id', 2) ?? $products->first();
    }

    /**
     * T├¡nh to├ín gi├í t├ích biß╗çt: gi├í mß║╖t ß║únh, gi├í khung, tß╗òng gi├í.
     */
    public static function calculateBreakdownPrices(Product $product, bool $hasFrame): array
    {
        $basePrice = (int) $product->price;

        if (! $hasFrame) {
            return [
                'base_price' => $basePrice,
                'face_price' => $basePrice,
                'frame_price' => 0,
            ];
        }

        // T├¼m sß║ún phß║⌐m c├╣ng cß╗í, c├╣ng mß║╖t ß║únh nh╞░ng Kh├┤ng Viß╗ün (KV) ─æß╗â x├íc ─æß╗ïnh gi├í mß║╖t ß║únh
        $pW = $product->width_cm;
        $pH = $product->height_cm;
        $faceId = $product->face_type_id;

        $kvGroupIds = FrameGroup::whereIn('code', ['KV', 'KHÔNG KHUNG', 'BV', 'VIỀN'])->pluck('id');
        $kvProduct = Product::where('product_category_id', $product->product_category_id)
            ->where(function ($q) use ($pW, $pH) {
                $q->where('width_cm', $pW)->where('height_cm', $pH);
            })
            ->where('face_type_id', $faceId)
            ->whereIn('frame_group_id', $kvGroupIds)
            ->where('is_active', true)
            ->first();

        $facePrice = $kvProduct ? (int) $kvProduct->price : $basePrice;
        $framePrice = max(0, $basePrice - $facePrice);

        return [
            'base_price' => $basePrice,
            'face_price' => $facePrice,
            'frame_price' => $framePrice,
        ];
    }

    /**
     * Kiểm tra danh mục sản phẩm có hỗ trợ chọn "Kích thước khác" (nhỡ cỡ) trong dropdown Kích thước:
     * - ẢNH IN GIẤY (Category ID 7, code AIN)
     * - ẢNH ÉP LỤA VÀ PLASTIC (Category ID 25, code ẢNH ÉP LỤA VÀ PLASTIC)
     */
    public static function isCategoryCustomSizeSupported(?Product $product): bool
    {
        if (! $product) {
            return false;
        }

        $catId = (int) ($product->product_category_id ?? 0);
        if (in_array($catId, [7, 25], true)) {
            return true;
        }

        $catCode = mb_strtoupper(trim((string) ($product->category?->code ?? '')), 'UTF-8');
        $catName = mb_strtoupper(trim((string) ($product->category?->name ?? '')), 'UTF-8');

        return in_array($catCode, ['AIN', 'ẢNH ÉP LỤA VÀ PLASTIC', 'ANH EP LUA VA PLASTIC'], true)
            || in_array($catName, ['ẢNH IN GIẤY', 'ANH IN GIAY', 'ẢNH ÉP LỤA VÀ PLASTIC', 'ANH EP LUA VA PLASTIC'], true);
    }

    /**
     * Định dạng nhãn kích thước chuẩn của sản phẩm (ví dụ: 15x21).
     */
    public static function formatProductSizeLabel(Product $product): string
    {
        $w = (float) ($product->width_cm ?? 0);
        $h = (float) ($product->height_cm ?? 0);
        $sMin = min($w, $h);
        $sMax = max($w, $h);
        $minClean = (floor($sMin) == $sMin) ? (int) $sMin : $sMin;
        $maxClean = (floor($sMax) == $sMax) ? (int) $sMax : $sMax;

        return "{$minClean}x{$maxClean}";
    }

    /**
     * Tìm sản phẩm cỡ chuẩn to hơn và gần nhất trong cùng danh mục (giữ nguyên mặt ảnh, khung, loại khung).
     */
    public static function resolveCategoryCustomSizeProduct(Product $selectedProduct, float|int $w, float|int $h): ?Product
    {
        [$uMin, $uMax] = self::normalizeDimensions($w, $h);
        if ($uMin <= 0 || $uMax <= 0) {
            return null;
        }

        $query = Product::query()
            ->with(['category', 'faceType', 'frameGroup', 'frameType'])
            ->where('product_category_id', $selectedProduct->product_category_id)
            ->where('is_active', true);

        if ($selectedProduct->face_type_id) {
            $query->where('face_type_id', $selectedProduct->face_type_id);
        }
        if ($selectedProduct->frame_group_id) {
            $query->where('frame_group_id', $selectedProduct->frame_group_id);
        }
        if ($selectedProduct->frame_type_id) {
            $query->where('frame_type_id', $selectedProduct->frame_type_id);
        }

        $candidates = [];
        foreach ($query->get() as $prod) {
            $pW = (float) ($prod->width_cm ?? 0);
            $pH = (float) ($prod->height_cm ?? 0);
            if ($pW <= 0 || $pH <= 0) {
                continue;
            }
            $sMin = min($pW, $pH);
            $sMax = max($pW, $pH);

            if ($sMin + 1e-6 >= $uMin && $sMax + 1e-6 >= $uMax) {
                $candidates[] = [
                    'product' => $prod,
                    'sMin' => $sMin,
                    'sMax' => $sMax,
                    'area' => $sMin * $sMax,
                    'diff' => ($sMin - $uMin) + ($sMax - $uMax),
                ];
            }
        }

        if (empty($candidates)) {
            return null;
        }

        usort($candidates, static function (array $a, array $b): int {
            if (abs($a['area'] - $b['area']) > 1e-6) {
                return $a['area'] <=> $b['area'];
            }
            if (abs($a['sMax'] - $b['sMax']) > 1e-6) {
                return $a['sMax'] <=> $b['sMax'];
            }
            if (abs($a['sMin'] - $b['sMin']) > 1e-6) {
                return $a['sMin'] <=> $b['sMin'];
            }

            return $a['diff'] <=> $b['diff'];
        });

        return $candidates[0]['product'];
    }
}
