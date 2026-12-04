<?php

use Illuminate\Support\Str;

$token = static function (?string $value): ?string {
    if ($value === null) {
        return null;
    }

    $normalized = Str::upper(Str::slug(str_replace('/', ' ', trim($value)), '_'));

    return $normalized === '' ? null : $normalized;
};

$sizeOption = static function (string $label, ?string $note = null, ?string $code = null) use ($token): array {
    preg_match('/(\d{1,3})\s*[xX]\s*(\d{1,3})/', $label, $matches);

    return [
        'code' => $code ?? ($matches ? ((int) $matches[1].'X'.(int) $matches[2]) : $token($label)),
        'label' => $label,
        'width_cm' => $matches ? (int) $matches[1] : null,
        'height_cm' => $matches ? (int) $matches[2] : null,
        'note' => $note,
    ];
};

$faceOption = static function (string $label, ?string $code = null, int $extraPrice = 0) use ($token): array {
    return [
        'code' => $code ?? $token($label),
        'label' => $label,
        'extra_price' => $extraPrice,
    ];
};

$seriesOption = static function (string $label, ?string $code = null, array $variants = []) use ($token): array {
    return [
        'code' => $code ?? $token($label),
        'label' => $label,
        'variants' => $variants,
    ];
};

$frameGroup = static function (string $label, array $series, ?string $code = null) use ($token): array {
    return [
        'code' => $code ?? $token($label),
        'label' => $label,
        'series' => $series,
    ];
};

$priceRow = static function (
    string $sizeCode,
    int $price,
    ?string $faceCode = null,
    ?string $frameGroupCode = null,
    ?string $frameSeriesCode = null,
    ?string $variantCode = null,
    ?string $itemCode = null
): array {
    return [
        'size_code' => $sizeCode,
        'face_code' => $faceCode,
        'frame_group_code' => $frameGroupCode,
        'frame_series_code' => $frameSeriesCode,
        'variant_code' => $variantCode,
        'item_code' => $itemCode,
        'data_code' => null,
        'price' => $price,
        'compare_at_price' => null,
        'effective_date' => '2025-08-15',
        'is_active' => true,
    ];
};

$photoOtherFaces = [
    $faceOption('In giấy bóng'),
    $faceOption('Ép plastic'),
    $faceOption('Ép lụa'),
];

$photoOtherMatrix = [
    '9x12' => ['In giấy bóng' => 1200, 'Ép lụa' => 1400],
    '10x15' => ['In giấy bóng' => 1300, 'Ép plastic' => 3500, 'Ép lụa' => 1500],
    '13x18' => ['In giấy bóng' => 2500, 'Ép plastic' => 4000, 'Ép lụa' => 3000],
    '15x21' => ['In giấy bóng' => 4200, 'Ép plastic' => 6000, 'Ép lụa' => 5600],
    '20x25' => ['In giấy bóng' => 6300, 'Ép lụa' => 9100],
    '20x30' => ['In giấy bóng' => 9000, 'Ép plastic' => 15000, 'Ép lụa' => 13000],
    '25x38' => ['In giấy bóng' => 15000, 'Ép lụa' => 21000],
    '30x45' => ['In giấy bóng' => 21000, 'Ép lụa' => 25000],
    '35x50' => ['In giấy bóng' => 24500, 'Ép lụa' => 30000],
    '40x60' => ['In giấy bóng' => 31500, 'Ép lụa' => 40000],
    '50x70' => ['In giấy bóng' => 50000, 'Ép lụa' => 60000],
    '50x75' => ['In giấy bóng' => 50000, 'Ép lụa' => 60000],
    '60x85' => ['In giấy bóng' => 65000, 'Ép lụa' => 90000],
    '60x90' => ['In giấy bóng' => 65000, 'Ép lụa' => 90000],
    '70x110' => ['In giấy bóng' => 110000, 'Ép lụa' => 150000],
    '76x120' => ['In giấy bóng' => 135000, 'Ép lụa' => 175000],
];

$albumFaces = [
    $faceOption('10 tờ'),
    $faceOption('15 tờ'),
];

$albumAddonMap = [
    'Bìa Meka Tràn, In chữ trên Da' => ['group' => 'COVER', 'series' => 'MEKA_TRAN'],
    'Bìa tạp chí, Bìa da logo inox' => ['group' => 'COVER', 'series' => 'TAP_CHI_LOGO_INOX'],
    'Bìa da dập logo (Mã LG)' => ['group' => 'COVER', 'series' => 'DA_DAP_LOGO_LG'],
    'Hộp đựng AB cao cấp' => ['group' => 'BOX', 'series' => 'AB_CAO_CAP'],
    'Thay ảnh, thêm tờ' => ['group' => 'SERVICE', 'series' => 'THAY_ANH_THEM_TO'],
];

$albumFrameGroups = [
    $frameGroup('Phụ trội bìa', [
        $seriesOption('Bìa Meka Tràn, In chữ trên Da', 'MEKA_TRAN'),
        $seriesOption('Bìa tạp chí, Bìa da logo inox', 'TAP_CHI_LOGO_INOX'),
        $seriesOption('Bìa da dập logo (Mã LG)', 'DA_DAP_LOGO_LG'),
    ], 'COVER'),
    $frameGroup('Hộp đựng', [
        $seriesOption('Hộp đựng AB cao cấp', 'AB_CAO_CAP'),
    ], 'BOX'),
    $frameGroup('Dịch vụ phát sinh', [
        $seriesOption('Thay ảnh, thêm tờ', 'THAY_ANH_THEM_TO'),
    ], 'SERVICE'),
];

$albumBaseMatrix = [
    '15x21' => ['10 tờ' => 220000, '15 tờ' => 280000],
    '20x20' => ['10 tờ' => 290000, '15 tờ' => 370000],
    '20x30' => ['10 tờ' => 340000, '15 tờ' => 450000],
    '25x25' => ['10 tờ' => 340000, '15 tờ' => 450000],
    '25x35' => ['10 tờ' => 500000, '15 tờ' => 660000],
    '25x38' => ['10 tờ' => 520000, '15 tờ' => 680000],
    '30x30' => ['10 tờ' => 520000, '15 tờ' => 680000],
    '30x40' => ['10 tờ' => 700000, '15 tờ' => 940000],
    '35x35' => ['10 tờ' => 700000, '15 tờ' => 940000],
    '30x45' => ['10 tờ' => 750000, '15 tờ' => 990000],
    '38x38' => ['10 tờ' => 990000, '15 tờ' => 1300000],
    '35x50' => ['10 tờ' => 1200000, '15 tờ' => 1450000],
];

$albumAddonMatrix = [
    '15x21' => [
        'Bìa Meka Tràn, In chữ trên Da' => 21000,
        'Bìa tạp chí, Bìa da logo inox' => 20000,
        'Thay ảnh, thêm tờ' => 20000,
    ],
    '20x20' => [
        'Bìa Meka Tràn, In chữ trên Da' => 35000,
        'Bìa tạp chí, Bìa da logo inox' => 30000,
        'Thay ảnh, thêm tờ' => 25000,
    ],
    '20x30' => [
        'Bìa Meka Tràn, In chữ trên Da' => 55000,
        'Bìa tạp chí, Bìa da logo inox' => 30000,
        'Bìa da dập logo (Mã LG)' => 30000,
        'Hộp đựng AB cao cấp' => 120000,
        'Thay ảnh, thêm tờ' => 35000,
    ],
    '25x25' => [
        'Bìa Meka Tràn, In chữ trên Da' => 55000,
        'Bìa tạp chí, Bìa da logo inox' => 30000,
        'Bìa da dập logo (Mã LG)' => 30000,
        'Hộp đựng AB cao cấp' => 120000,
        'Thay ảnh, thêm tờ' => 35000,
    ],
    '25x35' => [
        'Bìa Meka Tràn, In chữ trên Da' => 65000,
        'Bìa tạp chí, Bìa da logo inox' => 35000,
        'Bìa da dập logo (Mã LG)' => 35000,
        'Hộp đựng AB cao cấp' => 120000,
        'Thay ảnh, thêm tờ' => 40000,
    ],
    '25x38' => [
        'Bìa Meka Tràn, In chữ trên Da' => 65000,
        'Bìa tạp chí, Bìa da logo inox' => 35000,
        'Bìa da dập logo (Mã LG)' => 35000,
        'Hộp đựng AB cao cấp' => 120000,
        'Thay ảnh, thêm tờ' => 40000,
    ],
    '30x30' => [
        'Bìa Meka Tràn, In chữ trên Da' => 65000,
        'Bìa tạp chí, Bìa da logo inox' => 35000,
        'Bìa da dập logo (Mã LG)' => 35000,
        'Hộp đựng AB cao cấp' => 120000,
        'Thay ảnh, thêm tờ' => 40000,
    ],
    '30x40' => [
        'Bìa Meka Tràn, In chữ trên Da' => 80000,
        'Bìa tạp chí, Bìa da logo inox' => 50000,
        'Bìa da dập logo (Mã LG)' => 50000,
        'Hộp đựng AB cao cấp' => 180000,
        'Thay ảnh, thêm tờ' => 60000,
    ],
    '35x35' => [
        'Bìa Meka Tràn, In chữ trên Da' => 80000,
        'Bìa tạp chí, Bìa da logo inox' => 50000,
        'Bìa da dập logo (Mã LG)' => 50000,
        'Hộp đựng AB cao cấp' => 180000,
        'Thay ảnh, thêm tờ' => 60000,
    ],
    '30x45' => [
        'Bìa Meka Tràn, In chữ trên Da' => 80000,
        'Bìa tạp chí, Bìa da logo inox' => 60000,
        'Bìa da dập logo (Mã LG)' => 60000,
        'Hộp đựng AB cao cấp' => 180000,
        'Thay ảnh, thêm tờ' => 60000,
    ],
    '38x38' => [
        'Bìa Meka Tràn, In chữ trên Da' => 95000,
        'Bìa tạp chí, Bìa da logo inox' => 60000,
        'Bìa da dập logo (Mã LG)' => 60000,
        'Hộp đựng AB cao cấp' => 250000,
        'Thay ảnh, thêm tờ' => 80000,
    ],
    '35x50' => [
        'Bìa Meka Tràn, In chữ trên Da' => 120000,
        'Bìa tạp chí, Bìa da logo inox' => 70000,
        'Bìa da dập logo (Mã LG)' => 70000,
        'Hộp đựng AB cao cấp' => 300000,
        'Thay ảnh, thêm tờ' => 90000,
    ],
];

$frameChoiceGroups = [
    $frameGroup('Khung NK', [
        $seriesOption('Khung NK', 'NK'),
    ], 'NK'),
    $frameGroup('Khung hợp kim', [
        $seriesOption('AL5', 'AL5'),
    ], 'AL'),
];

$qSeriesFrameGroups = [
    $frameGroup('Khung Hàn Quốc mã LT', [
        $seriesOption('LT', 'LT'),
    ], 'LT'),
    $frameGroup('Khung Hàn Quốc mã Q', [
        $seriesOption('Q1', 'Q1'),
        $seriesOption('Q2', 'Q2'),
        $seriesOption('Q3', 'Q3'),
        $seriesOption('Q4', 'Q4'),
    ], 'Q'),
];

$importMetalFrameGroups = [
    $frameGroup('Khung Hợp kim AL5', [
        $seriesOption('AL5', 'AL5'),
    ], 'AL5'),
    $frameGroup('Khung Hợp kim AL1-2-3-4', [
        $seriesOption('AL1-2-3-4', 'AL1_2_3_4'),
    ], 'AL'),
];

$buildFaceMatrixRows = static function (array $matrix) use ($token, $sizeOption, $priceRow): array {
    $rows = [];

    foreach ($matrix as $sizeLabel => $faces) {
        $size = $sizeOption($sizeLabel);

        foreach ($faces as $faceLabel => $price) {
            if ($price === null) {
                continue;
            }

            $rows[] = $priceRow($size['code'], $price, $token($faceLabel));
        }
    }

    return $rows;
};

$buildUniformFaceRows = static function (array $pricesBySize, array $faces) use ($token, $sizeOption, $priceRow): array {
    $rows = [];

    foreach ($pricesBySize as $sizeLabel => $price) {
        $size = $sizeOption($sizeLabel);

        foreach ($faces as $faceLabel) {
            $rows[] = $priceRow($size['code'], $price, $token($faceLabel));
        }
    }

    return $rows;
};

$qSeriesMatrix = [
    '40x60' => [
        'LT' => ['8K Siêu Trong/Mờ' => 180000],
        'Q1' => ['8K Siêu Trong/Mờ' => 180000],
        'Q2' => ['8K Siêu Trong/Mờ' => 200000],
        'Q3' => ['8K Siêu Trong/Mờ' => 240000],
    ],
    '50x75' => [
        'LT' => ['8K Siêu Trong/Mờ' => 200000],
        'Q1' => ['8K Siêu Trong/Mờ' => 250000],
        'Q2' => ['8K Siêu Trong/Mờ' => 270000],
        'Q3' => ['8K Siêu Trong/Mờ' => 310000],
        'Q4' => ['8K Siêu Trong/Mờ' => 350000],
    ],
    '60x90' => [
        'LT' => ['8K Siêu Trong/Mờ' => 270000, '8K Ultra Siêu Phẳng' => 340000],
        'Q1' => ['8K Siêu Trong/Mờ' => 320000, '8K Ultra Siêu Phẳng' => 380000],
        'Q2' => ['8K Siêu Trong/Mờ' => 340000, '8K Ultra Siêu Phẳng' => 400000],
        'Q3' => ['8K Siêu Trong/Mờ' => 360000, '8K Ultra Siêu Phẳng' => 420000],
        'Q4' => ['8K Siêu Trong/Mờ' => 450000, '8K Ultra Siêu Phẳng' => 540000],
    ],
    '70x110' => [
        'LT' => ['8K Siêu Trong/Mờ' => 420000, '8K Ultra Siêu Phẳng' => 520000],
        'Q1' => ['8K Siêu Trong/Mờ' => 480000, '8K Ultra Siêu Phẳng' => 580000],
        'Q2' => ['8K Siêu Trong/Mờ' => 500000, '8K Ultra Siêu Phẳng' => 600000],
        'Q3' => ['8K Siêu Trong/Mờ' => 650000, '8K Ultra Siêu Phẳng' => 700000],
        'Q4' => ['8K Siêu Trong/Mờ' => 750000, '8K Ultra Siêu Phẳng' => 800000],
    ],
    '80x120' => [
        'LT' => ['8K Siêu Trong/Mờ' => 650000, '8K Ultra Siêu Phẳng' => 800000],
        'Q1' => ['8K Siêu Trong/Mờ' => 700000, '8K Ultra Siêu Phẳng' => 850000],
        'Q2' => ['8K Siêu Trong/Mờ' => 800000, '8K Ultra Siêu Phẳng' => 950000],
        'Q3' => ['8K Siêu Trong/Mờ' => 850000, '8K Ultra Siêu Phẳng' => 1000000],
        'Q4' => ['8K Siêu Trong/Mờ' => 1000000, '8K Ultra Siêu Phẳng' => 1150000],
    ],
    '100x150' => [
        'LT' => ['8K Ultra Siêu Phẳng' => 1700000],
        'Q3' => ['8K Ultra Siêu Phẳng' => 1850000],
        'Q4' => ['8K Ultra Siêu Phẳng' => 1950000],
    ],
    '120x180' => [
        'LT' => ['8K Ultra Siêu Phẳng' => 2400000],
        'Q3' => ['8K Ultra Siêu Phẳng' => 2500000],
        'Q4' => ['8K Ultra Siêu Phẳng' => 2700000],
    ],
];

$buildQSeriesRows = static function (array $matrix) use ($token, $sizeOption, $priceRow): array {
    $rows = [];

    foreach ($matrix as $sizeLabel => $seriesPrices) {
        $size = $sizeOption($sizeLabel, $sizeLabel === '60x90' ? 'Hộp carton cứng.' : null);

        foreach ($seriesPrices as $seriesCode => $faces) {
            foreach ($faces as $faceLabel => $price) {
                $rows[] = $priceRow(
                    $size['code'],
                    $price,
                    $token($faceLabel),
                    $seriesCode === 'LT' ? 'LT' : 'Q',
                    $seriesCode
                );
            }
        }
    }

    return $rows;
};

$importMetalMatrix = [
    '40x60' => [
        'AL5' => ['8K Siêu Trong/Mờ' => 180000],
        'AL1_2_3_4' => ['8K Siêu Trong/Mờ' => 210000],
    ],
    '50x75' => [
        'AL5' => ['8K Siêu Trong/Mờ' => 200000],
        'AL1_2_3_4' => ['8K Siêu Trong/Mờ' => 240000],
    ],
    '60x90' => [
        'AL5' => ['8K Ultra Siêu Phẳng' => 295000, '8K Siêu Trong/Mờ' => 250000],
        'AL1_2_3_4' => ['8K Ultra Siêu Phẳng' => 350000, '8K Siêu Trong/Mờ' => 290000],
        'GLASS' => ['Kính cường lực dày 3mm' => 550000],
    ],
    '60x120' => [
        'AL5' => ['8K Ultra Siêu Phẳng' => 500000, '8K Siêu Trong/Mờ' => 400000],
        'AL1_2_3_4' => ['8K Ultra Siêu Phẳng' => 550000, '8K Siêu Trong/Mờ' => 450000],
    ],
    '74x100' => [
        'AL5' => ['8K Ultra Siêu Phẳng' => 500000, '8K Siêu Trong/Mờ' => 400000],
        'AL1_2_3_4' => ['8K Ultra Siêu Phẳng' => 550000, '8K Siêu Trong/Mờ' => 450000],
    ],
    '70x110' => [
        'AL5' => ['8K Siêu Trong/Mờ' => 450000],
        'AL1_2_3_4' => ['8K Ultra Siêu Phẳng' => 550000, '8K Siêu Trong/Mờ' => 500000],
    ],
    '80x120' => [
        'AL5' => ['8K Ultra Siêu Phẳng' => 750000],
        'AL1_2_3_4' => ['8K Ultra Siêu Phẳng' => 850000, '8K Siêu Trong/Mờ' => 800000],
        'GLASS' => ['Kính cường lực dày 3mm' => 1190000],
    ],
    '100x150' => [
        'AL5' => ['8K Ultra Siêu Phẳng' => 1600000],
        'AL1_2_3_4' => ['8K Ultra Siêu Phẳng' => 1800000],
    ],
    '120x180' => [
        'AL5' => ['8K Ultra Siêu Phẳng' => 2250000],
        'AL1_2_3_4' => ['8K Ultra Siêu Phẳng' => 2400000],
    ],
];

$buildImportMetalRows = static function (array $matrix) use ($token, $sizeOption, $priceRow): array {
    $rows = [];

    foreach ($matrix as $sizeLabel => $seriesPrices) {
        $size = $sizeOption($sizeLabel, in_array($sizeLabel, ['60x90', '60x120', '74x100'], true) ? 'Hộp carton cứng.' : null);

        foreach ($seriesPrices as $seriesCode => $faces) {
            foreach ($faces as $faceLabel => $price) {
                if ($seriesCode === 'GLASS') {
                    $rows[] = $priceRow($size['code'], $price, $token($faceLabel));

                    continue;
                }

                $rows[] = $priceRow(
                    $size['code'],
                    $price,
                    $token($faceLabel),
                    $seriesCode === 'AL5' ? 'AL5' : 'AL',
                    $seriesCode
                );
            }
        }
    }

    return $rows;
};

$photoOtherSizeOptions = array_map(
    static fn (string $label) => $sizeOption($label),
    array_keys($photoOtherMatrix)
);

$albumSizeOptions = array_map(
    static fn (string $label) => $sizeOption($label),
    array_keys($albumBaseMatrix)
);

$photoWoodPrices = [
    '15x21' => 25000,
    '20x30' => 30000,
    '25x38' => 45000,
    '30x45' => 65000,
    '35x50' => 75000,
    '40x60' => 85000,
    '50x75' => 110000,
    '60x90' => 160000,
];

$photoMekaPrices = [
    '15x21' => 35000,
    '20x30' => 35000,
    '25x38' => 55000,
    '30x45' => 75000,
    '35x50' => 90000,
    '40x60' => 110000,
    '50x75' => 140000,
    '60x90' => 180000,
    '70x110' => 340000,
];

$photoSuperClearPrices = [
    '15x21' => 30000,
    '20x30' => 35000,
    '25x38' => 50000,
    '30x45' => 70000,
    '35x50' => 80000,
    '40x60' => 95000,
    '50x75' => 125000,
    '60x90' => 175000,
    '70x110' => 320000,
    '80x120' => 420000,
    '90x130' => 790000,
    '100x150' => 950000,
    '120x180' => 1450000,
];

$ledWallPrices = [
    '60x90' => 1500000,
    '80x120' => 3500000,
    '100x150' => 7500000,
    '120x180' => 9500000,
    '120x240' => 14000000,
];

$nkAlRetailPrices = [
    '13x18' => 35000,
    '15x21' => 40000,
    '20x25' => 45000,
    '20x30' => 50000,
    '25x38' => 70000,
    '30x45' => 120000,
    '35x50' => 150000,
    '40x60' => 180000,
];

$bundleBasePrices = [
    'T1' => 250000,
    'T2' => 300000,
    'T3' => 350000,
    'T4' => 350000,
    'T5' => 400000,
    'T6' => 400000,
    'T7' => 450000,
    'T8' => 450000,
    'T9' => 500000,
    'T10' => 500000,
    'T11' => 550000,
    'T12' => 600000,
];

$bundleAl5Surcharge = [
    'T1' => 100000,
    'T2' => 100000,
    'T3' => 100000,
    'T4' => 100000,
    'T5' => 100000,
    'T6' => 100000,
    'T7' => 100000,
    'T8' => 100000,
    'T9' => 150000,
    'T10' => 150000,
    'T11' => 150000,
    'T12' => 150000,
];

$collections = [
    [
        'code' => 'PHOTO_OTHER',
        'name' => 'Ảnh in các cỡ',
        'type' => 'other',
        'description' => 'Bảng giá in ảnh các cỡ áp dụng từ 15/08/2025.',
        'sort_order' => 1,
        'image' => null,
        'glass_thickness_mm' => null,
        'face_options' => $photoOtherFaces,
        'size_options' => $photoOtherSizeOptions,
        'frame_groups' => [],
        'price_rows' => $buildFaceMatrixRows($photoOtherMatrix),
    ],
    [
        'code' => 'ALBUM_PHOTO',
        'name' => 'Hoàn thiện album',
        'type' => 'album',
        'description' => 'Bảng giá hoàn thiện album in giấy PP HD siêu nét, áp dụng từ 15/08/2025.',
        'sort_order' => 2,
        'image' => null,
        'glass_thickness_mm' => null,
        'face_options' => $albumFaces,
        'size_options' => $albumSizeOptions,
        'frame_groups' => $albumFrameGroups,
        'price_rows' => array_values(array_merge(
            ...array_map(function (string $sizeLabel) use ($albumBaseMatrix, $albumAddonMatrix, $albumAddonMap, $sizeOption, $token, $priceRow): array {
                $size = $sizeOption($sizeLabel);
                $rows = [];

                foreach ($albumBaseMatrix[$sizeLabel] as $sheetLabel => $price) {
                    $rows[] = $priceRow($size['code'], $price, $token($sheetLabel));
                }

                foreach ($albumAddonMatrix[$sizeLabel] ?? [] as $addonLabel => $price) {
                    $rows[] = $priceRow(
                        $size['code'],
                        $price,
                        null,
                        $albumAddonMap[$addonLabel]['group'],
                        $albumAddonMap[$addonLabel]['series']
                    );
                }

                return $rows;
            }, array_keys($albumBaseMatrix))
        )),
    ],
    [
        'code' => 'PHOTO_WOOD_9MM',
        'name' => 'Ảnh gỗ 9mm 8K bóng/mờ',
        'type' => 'frame',
        'description' => 'Ảnh gỗ viền nhựa gỗ 9mm.',
        'sort_order' => 3,
        'image' => null,
        'glass_thickness_mm' => null,
        'face_options' => [
            $faceOption('8K bóng'),
            $faceOption('8K mờ'),
        ],
        'size_options' => array_map(static fn (string $label) => $sizeOption($label), array_keys($photoWoodPrices)),
        'frame_groups' => [],
        'price_rows' => $buildUniformFaceRows($photoWoodPrices, ['8K bóng', '8K mờ']),
    ],
    [
        'code' => 'PHOTO_MEKA_12MM',
        'name' => 'Ảnh mika thường 12mm',
        'type' => 'frame',
        'description' => 'Ảnh mika thường viền nhựa gỗ 12mm.',
        'sort_order' => 4,
        'image' => null,
        'glass_thickness_mm' => null,
        'face_options' => [
            $faceOption('Ảnh mika thường', 'MIKA_THUONG'),
        ],
        'size_options' => array_map(static fn (string $label) => $sizeOption($label), array_keys($photoMekaPrices)),
        'frame_groups' => [],
        'price_rows' => array_map(
            static fn (string $sizeLabel, int $price) => $priceRow($sizeOption($sizeLabel)['code'], $price, 'MIKA_THUONG'),
            array_keys($photoMekaPrices),
            $photoMekaPrices
        ),
    ],
    [
        'code' => 'PHOTO_8K_SUPER_CLEAR_12MM',
        'name' => 'Ảnh 8K siêu trong 12mm',
        'type' => 'frame',
        'description' => 'Ảnh 8K siêu trong viền nhựa gỗ 12mm.',
        'sort_order' => 5,
        'image' => null,
        'glass_thickness_mm' => null,
        'face_options' => [
            $faceOption('8K Siêu Trong'),
        ],
        'size_options' => array_map(static fn (string $label) => $sizeOption($label), array_keys($photoSuperClearPrices)),
        'frame_groups' => [],
        'price_rows' => array_map(
            static fn (string $sizeLabel, int $price) => $priceRow($sizeOption($sizeLabel)['code'], $price, $token('8K Siêu Trong')),
            array_keys($photoSuperClearPrices),
            $photoSuperClearPrices
        ),
    ],
    [
        'code' => 'LED_WALL',
        'name' => 'Ảnh điện LED treo tường',
        'type' => 'led',
        'description' => 'Ảnh điện công nghệ mới siêu sáng, khung hợp kim.',
        'sort_order' => 6,
        'image' => null,
        'glass_thickness_mm' => 3,
        'face_options' => [
            $faceOption('LED'),
        ],
        'size_options' => array_map(static fn (string $label) => $sizeOption($label), array_keys($ledWallPrices)),
        'frame_groups' => [],
        'price_rows' => array_map(
            static fn (string $sizeLabel, int $price) => $priceRow($sizeOption($sizeLabel)['code'], $price, $token('LED')),
            array_keys($ledWallPrices),
            $ledWallPrices
        ),
    ],
    [
        'code' => 'Q_SERIES',
        'name' => 'Ảnh khung nhập khẩu Hàn Quốc',
        'type' => 'frame',
        'description' => 'Khung LT, Q1, Q2, Q3, Q4 theo bảng giá ngày 15/08/2025.',
        'sort_order' => 7,
        'image' => null,
        'glass_thickness_mm' => null,
        'face_options' => [
            $faceOption('8K Siêu Trong/Mờ'),
            $faceOption('8K Ultra Siêu Phẳng'),
        ],
        'size_options' => array_map(
            static fn (string $label) => $sizeOption($label, $label === '60x90' ? 'Hộp carton cứng.' : null),
            array_keys($qSeriesMatrix)
        ),
        'frame_groups' => $qSeriesFrameGroups,
        'price_rows' => $buildQSeriesRows($qSeriesMatrix),
    ],
    [
        'code' => 'FRAME_NK_AL5_RETAIL',
        'name' => 'Khung nhập khẩu lẻ NK, AL5',
        'type' => 'frame',
        'description' => 'Khung nhập khẩu lẻ NK, AL5 (gỗ 9mm), mặt ảnh in công nghệ 8K siêu trong/mờ.',
        'sort_order' => 8,
        'image' => null,
        'glass_thickness_mm' => null,
        'face_options' => [
            $faceOption('8K Siêu Trong/Mờ'),
        ],
        'size_options' => array_map(static fn (string $label) => $sizeOption($label), array_keys($nkAlRetailPrices)),
        'frame_groups' => $frameChoiceGroups,
        'price_rows' => array_values(array_merge(
            ...array_map(function (string $sizeLabel, int $price) use ($sizeOption, $token, $priceRow): array {
                $size = $sizeOption($sizeLabel);
                $faceCode = $token('8K Siêu Trong/Mờ');

                return [
                    $priceRow($size['code'], $price, $faceCode, 'NK', 'NK'),
                    $priceRow($size['code'], $price, $faceCode, 'AL', 'AL5'),
                ];
            }, array_keys($nkAlRetailPrices), $nkAlRetailPrices)
        )),
    ],
    [
        'code' => 'FRAME_IMPORT_METAL',
        'name' => 'Ảnh khung hợp kim nhập khẩu',
        'type' => 'frame',
        'description' => 'Khung hợp kim AL5, AL1-2-3-4 và ảnh in trên kính cường lực.',
        'sort_order' => 9,
        'image' => null,
        'glass_thickness_mm' => 3,
        'face_options' => [
            $faceOption('8K Ultra Siêu Phẳng'),
            $faceOption('8K Siêu Trong/Mờ'),
            $faceOption('Kính cường lực dày 3mm'),
        ],
        'size_options' => array_map(
            static fn (string $label) => $sizeOption($label, in_array($label, ['60x90', '60x120', '74x100'], true) ? 'Hộp carton cứng.' : null),
            array_keys($importMetalMatrix)
        ),
        'frame_groups' => $importMetalFrameGroups,
        'price_rows' => $buildImportMetalRows($importMetalMatrix),
    ],
];

foreach (array_values($bundleBasePrices) as $index => $basePrice) {
    $code = array_keys($bundleBasePrices)[$index];
    $surcharge = $bundleAl5Surcharge[$code];
    $faceCode = $token('8K Siêu Trong/Mờ');

    $collections[] = [
        'code' => $code,
        'name' => 'Bộ khung treo tường '.$code,
        'type' => 'bundle',
        'description' => 'Bộ khung '.$code.' theo bảng giá ngày 15/08/2025.',
        'sort_order' => 10 + $index,
        'image' => null,
        'glass_thickness_mm' => null,
        'face_options' => [
            $faceOption('8K Siêu Trong/Mờ'),
        ],
        'size_options' => [
            $sizeOption('Bộ tiêu chuẩn', null, 'STANDARD'),
        ],
        'frame_groups' => $frameChoiceGroups,
        'price_rows' => [
            $priceRow('STANDARD', $basePrice, $faceCode, 'NK', 'NK'),
            $priceRow('STANDARD', $basePrice + $surcharge, $faceCode, 'AL', 'AL5'),
        ],
    ];
}

return $collections;
