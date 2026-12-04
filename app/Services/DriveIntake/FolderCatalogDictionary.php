<?php

namespace App\Services\DriveIntake;

use App\Services\DriveIntake\Text\FolderText;

/**
 * Từ điển và quy tắc chuẩn hoá danh mục cho khâu phân tích tên thư mục ảnh.
 *
 * Quản lý:
 *  - Kích thước hợp lệ trên hệ thống.
 *  - Chất liệu: 4K, 4K Mờ (4km, 4k mo), 8K, Sần (3d, 3d sần, san).
 *  - Hoàn thiện bọc viền nhựa: bọc viền, nẹp viền; màu trắng (MT), bạc (MB).
 *  - 8 Bộ khung T có sẵn: T1 đến T8.
 *  - Ảnh bàn: từ khóa bàn, kích thước 13x18 đến 20x30.
 *  - Bộ khung tự chọn (BKTC): thư mục cha khung/khung treo, 2 đến 3 kích thước con.
 *  - Mã khung hợp lệ & bí danh: NK1, NK2A (bí danh NK2), NK3A, NK3C, NK4A, AL5...
 */
final class FolderCatalogDictionary
{
    /**
     * Danh mục kích thước hợp lệ trên toàn hệ thống (dựa theo database products).
     *
     * @var array<int,string>
     */
    public const SYSTEM_SIZES = [
        '9x12', '10x15', '13x18', '15x21', '16x21', '20x20', '20x25', '20x30',
        '25x25', '25x30', '25x35', '30x30', '25x38', '30x40', '30x45', '35x50',
        '40x60', '50x70', '50x75', '60x85', '60x90', '60x120', '70x110', '80x120',
        '90x130', '90x140', '100x150', '120x180', '120x200', '120x240',
    ];

    /**
     * Danh sách mã khung đang kích hoạt trong DB.
     *
     * @var array<int,string>
     */
    public const VALID_FRAME_CODES = [
        'NK1', 'NK1B', 'NK2A', 'NK3A', 'NK3C', 'NK4A', 'NK4B',
        'AL1V', 'AL1X', 'AL2V', 'AL2B',
        'AL5V', 'AL5X', 'AL5B', 'AL5D',
        'Q1', 'Q2', 'Q3', 'Q4A', 'Q4B', 'Q4C', 'Q4D',
        'LT1A', 'LT1B', 'LT2A', 'LT2B', 'LT3', 'LT4A', 'LT4B', 'LT5',
    ];

    /**
     * Bí danh mã khung khách hay gõ (ví dụ NK2 đã thay thế bằng NK2A trong DB).
     *
     * @var array<string,string>
     */
    public const FRAME_CODE_ALIASES = [
        'NK2' => 'NK2A',
        'NK3' => 'NK3A',
        'NK4' => 'NK4A',
        'K4A' => 'NK4A',
        'AL1' => 'AL1V',
        'AL2' => 'AL2V',
        'AL5' => 'AL5V',
        'AL01' => 'AL1V',
        'AL01V' => 'AL1V',
        'AL01X' => 'AL1X',
        'AL02' => 'AL2V',
        'AL02V' => 'AL2V',
        'AL02B' => 'AL2B',
        'AL05' => 'AL5V',
        'AL05V' => 'AL5V',
        'AL05X' => 'AL5X',
        'AL05B' => 'AL5B',
        'AL05D' => 'AL5D',
        'Q4' => 'Q4A',
        'LT1' => 'LT1A',
        'LT2' => 'LT2A',
        'LT4' => 'LT4A',
    ];

    /**
     * Mã màu viền nhựa: trắng (MT), bạc (MB).
     */
    public const EDGE_COLOR_WHITE = 'MT';

    public const EDGE_COLOR_SILVER = 'MB';

    public const PRINT_FINISH_IN_BONG = 'IN';      // In, In bóng

    public const PRINT_FINISH_LUA_MIN = 'LM';      // Lụa mịn, Lụa (mặc định)

    public const PRINT_FINISH_LUA_BONG = 'LB';     // Lụa bóng

    public const PRINT_FINISH_PLASTIC = 'PLASTIC'; // Plastic, Plactic

    public const PRINT_FINISH_PP = 'GPP';          // Giấy PP

    /**
     * Danh s?ch 10 chuy?n m?c B? ph?n t?ch ph? ki?n ch?n:
     * ?nh b?n (5), ?nh in gi?y b?ng (7), Led (10), K?nh v? c?c (11),
     * Standee (13), Meka nguy?n t?m (14), V?t t? (19), S?a t? album (20),
     * Ch? ?p meka (21), L?ng trong (23).
     */
    public const STAND_EXCLUDED_CATEGORY_IDS = [
        5,  // ?nh b?n (AB)
        7,  // ?nh in gi?y b?ng (AIN)
        10, // ?nh LED (LED)
        11, // ?NH K?NH V? C?C (K?NH)
        13, // STANDEE (STD)
        14, // MEKA NGUY?N T?M (MEKA 3LY)
        19, // V?T T? (V?T T?)
        20, // S?a T? Album (S?A T? ALBUM)
        21, // Ch? ?p Meka (CH? ?P MEKA)
        23, // L?ng Trong (L?NG TRONG)
        25, // Ảnh ép lụa và plastic (ẢNH ÉP LỤA VÀ PLASTIC)
    ];

    /**
     * Kiểm tra kích thước có thuộc danh mục hợp lệ của hệ thống không (hỗ trợ xoay ngang/dọc).
     */
    public static function isValidSystemSize(int $w, int $h): bool
    {
        $k1 = "{$w}x{$h}";
        $k2 = "{$h}x{$w}";

        return in_array($k1, self::SYSTEM_SIZES, true) || in_array($k2, self::SYSTEM_SIZES, true);
    }

    /**
     * Lọc bỏ các ký tự khách nhỡ tay gõ thêm (., -, (), [], {}, ,, ;, :...)
     * thành khoảng trắng sau khi đã bảo toàn mã khung gạch ngang (NK3-C, AL5-V...) và dấu +/=.
     */
    public static function sanitizeNoisePunctuation(string $raw): string
    {
        if (trim($raw) === '') {
            return '';
        }

        $s = self::normalizeALFramePhrases($raw);
        $s = (string) preg_replace('/(^|[^a-z0-9])([48])[._\-()]+(k)(?=$|[^a-z0-9])/iu', '$1$2$3', $s);
        $s = (string) preg_replace('/(^|[^a-z0-9])(3)[._\-()]+(d)(?=$|[^a-z0-9])/iu', '$1$2$3', $s);
        $s = (string) preg_replace('/(^|[^a-z0-9])(t)[._\-()]+(0*[1-8])(?=$|[^a-z0-9])/iu', '$1$2$3', $s);
        $s = (string) preg_replace('/[\s_.\-()[\]{},;:!?"\'`~@#$%^&*|\\\\\/]+/u', ' ', $s);

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * Nhận diện ký hiệu nhân hình: (=2a, =2, = 2 ảnh, = 2 anh, =3...)
     * BẮT BUỘC có dấu =. Nếu không có dấu = thì bỏ qua, kể cả có số tự nhiên.
     *
     * @return array{multiplier:int,matched_str:string,cleaned:string}|null
     */
    public static function parseMultiplier(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);
        $ext = '';
        if (preg_match('/\.([a-zA-Z0-9]{2,5})$/u', $trimmed, $extMatch)) {
            $ext = $extMatch[0];
            $base = trim(substr($trimmed, 0, -strlen($ext)));
        } else {
            $base = $trimmed;
        }
        $base = (string) preg_replace('/(?:[\s_.\-,;:]+|\(\s*\)|\[\s*\])+$/u', '', $base);

        $units = '(?:a|anh|ảnh|h|hinh|hình|tam|tấm|cai|cái|ban|bản|to|tờ|bo|bộ)';
        $kwMult = '(?:nh[aâ]n|sl|s[oố]\s*l[uư][oợ]ng)';
        $startPattern = '/^(?:(\(\s*(?:[=xX×]|'.$kwMult.')\s*([1-9]\d{0,2})\s*'.$units.'?\s*\)|(?:=)'.'\s*([1-9]\d{0,2})\s*'.$units.'?|'.$kwMult.'[\s:.\-]*([1-9]\d{0,2})\s*'.$units.'?)(?:[\s_.]+|$)|(([xX×])\s*([1-9]\d{0,2})\s*'.$units.'?)(?:\s+|$))/iu';
        $endPatternParen = '/(?:[-_\s]+)?\(\s*(?:[=xX×]|'.$kwMult.')\s*([1-9]\d{0,2})\s*('.$units.')?\s*\)\s*$/iu';
        $endPatternEqual = '/(?:[-_\s]+)?(?:=|\b'.$kwMult.'[\s:.\-]*)\s*([1-9]\d{0,2})\s*('.$units.')?\s*$/iu';
        $endPatternX = '/(?:[-_\s]+)[xX×]\s*([1-9]\d{0,2})\s*('.$units.')?\s*$/iu';

        // 1. Kiểm tra ở ĐẦU chuỗi (cho phép dấu cách, gạch dưới _ hoặc dấu chấm . sau =N / (=N) / nhân N / sl N, còn xN bắt buộc có dấu cách)
        if (preg_match($startPattern, $base, $m)) {
            $num = ! empty($m[2])
                ? (int) $m[2]
                : (! empty($m[3])
                    ? (int) $m[3]
                    : (! empty($m[4]) ? (int) $m[4] : (int) ($m[7] ?? 1)));
            $matchedToken = ! empty($m[1]) ? (string) $m[1] : (string) ($m[5] ?? '');
            $cleanedBase = trim(substr($base, strlen($m[0])));
            $cleaned = trim($cleanedBase.$ext);

            return [
                'multiplier' => max(1, $num),
                'matched_str' => $matchedToken,
                'cleaned' => (string) preg_replace('/\s+/u', ' ', $cleaned),
                'position' => 'start',
            ];
        }

        // 2. Kiểm tra ở CUỐI chuỗi
        // 2a. Dạng ngoặc tròn: (x2), (=2), (x2 ảnh), (nhân 2), (sl 2)...
        if (preg_match($endPatternParen, $base, $m)) {
            $num = (int) $m[1];
            $unit = $m[2] ?? '';
            $cleanedBase = trim(substr($base, 0, strlen($base) - strlen($m[0])));
            // Chống nhận nhầm kích thước đơn lẻ dạng (x 90) hoặc Ảnh 60 (x 90)
            if ($unit === '' && self::isIncompleteDimensionBeforeX($cleanedBase, $num)) {
                return null;
            }
            $cleaned = trim($cleanedBase.$ext);

            return [
                'multiplier' => max(1, $num),
                'matched_str' => trim((string) $m[0]),
                'cleaned' => (string) preg_replace('/\s+/u', ' ', $cleaned),
                'position' => 'end',
            ];
        }

        // 2b. Dạng dấu = hoặc nhân / sl: =2, =2 ảnh, nhân 2, sl 2...
        if (preg_match($endPatternEqual, $base, $m)) {
            $num = (int) $m[1];
            $cleanedBase = trim(substr($base, 0, strlen($base) - strlen($m[0])));
            $cleaned = trim($cleanedBase.$ext);

            return [
                'multiplier' => max(1, $num),
                'matched_str' => trim((string) $m[0]),
                'cleaned' => (string) preg_replace('/\s+/u', ' ', $cleaned),
                'position' => 'end',
            ];
        }

        // 2c. Dạng chữ x/X/×: Hỗ trợ x 2 ảnh, x 2 anh, x2anh, x2 anh, x 2anh, 60x90_X2...
        if (preg_match($endPatternX, $base, $m)) {
            $num = (int) $m[1];
            $unit = $m[2] ?? '';
            $cleanedBase = trim(substr($base, 0, strlen($base) - strlen($m[0])));
            // BẢO VỆ KÍCH THƯỚC: Chỉ chặn nếu phần trước + x$num tạo thành kích thước WxH (ví dụ "60 x 90" hoặc "Ảnh 60 x 90"),
            // còn khi phần trước đã là kích thước WxH hoàn chỉnh (ví dụ "60x90" trong "60x90_X2") thì nhận diện là hệ số nhân!
            if ($unit === '' && self::isIncompleteDimensionBeforeX($cleanedBase, $num)) {
                return null;
            }
            $cleaned = trim($cleanedBase.$ext);

            return [
                'multiplier' => max(1, $num),
                'matched_str' => trim((string) $m[0]),
                'cleaned' => (string) preg_replace('/\s+/u', ' ', $cleaned),
                'position' => 'end',
            ];
        }

        // 3. Kiểm tra ở GIỮA chuỗi cho TẤT CẢ khách hàng:
        // Hỗ trợ: "fong  =2 fong _KOO9689", "60-90  X2_N06883", "fong (=2) _KOO9689", "fong (x2) _KOO9689", "fong nhan 2 _KOO9689", "fong sl 2 _KOO9689", "fong in 2 tấm _KOO9689"...
        $midPattern = '/^(.*?)(?:^|[\s_.\-]+)(\(\s*(?:[=xX×]|'.$kwMult.')\s*([2-9]|[1-9][0-9])\s*(?:'.$units.')?\s*\)|=\s*([2-9]|[1-9][0-9])(?:\s*'.$units.')?|'.$kwMult.'[\s:.\-]*([2-9]|[1-9][0-9])(?:\s*'.$units.')?|(?:in|l[aà]m)\s+([2-9]|[1-9][0-9])\s+'.$units.'|[xX×]\s*([2-9]|[1-9][0-9])(?:\s*'.$units.')?)(?=[\s_.\-(\[]+[^\s_.\-]+)(.*)$/iu';
        if (preg_match($midPattern, $base, $mm)) {
            $numStr = '';
            for ($gi = 3; $gi <= 7; $gi++) {
                if (! empty($mm[$gi])) {
                    $numStr = (string) $mm[$gi];
                    break;
                }
            }
            $num = (int) $numStr;
            $isBareMidX = ! empty($mm[7]);
            if ($num >= 2 && $num <= 99) {
                $prefix = trim((string) $mm[1]);
                if ($isBareMidX && self::isIncompleteDimensionBeforeX($prefix, $num)) {
                    return null;
                }
                $leftPart = rtrim((string) $mm[1]);
                $rightPart = ltrim((string) $mm[8]);
                if (preg_match('/^[_.\-]+(?=[a-zA-Z0-9])/u', $rightPart) === 1 && ! preg_match('/^_(?:KOO|DSC|IMG|DJI|MVI|SAM)/iu', $rightPart)) {
                    $rightPart = ltrim($rightPart, "_.- \t");
                }
                $cleanBase = trim($leftPart.' '.$rightPart);
                $cleaned = trim(($cleanBase !== '' ? $cleanBase : $base).$ext);

                return [
                    'multiplier' => $num,
                    'matched_str' => trim((string) $mm[2]),
                    'cleaned' => (string) preg_replace('/\s+/u', ' ', $cleaned),
                    'position' => 'middle',
                ];
            }
        }

        return null;
    }

    /**
     * Kiểm tra xem chuỗi đứng trước ký hiệu "x $num" có phải là chiều rộng đang viết dở của kích thước WxH hay không.
     */
    private static function isIncompleteDimensionBeforeX(string $cleanedBase, int $num): bool
    {
        if (preg_match('/^\d{1,3}$/u', $cleanedBase) === 1) {
            return true;
        }
        if (preg_match('/\d{1,3}\s*[xX×*.\-]\s*\d{1,3}$/u', $cleanedBase) === 1) {
            return false;
        }
        if (preg_match('/(?:^|[^0-9])(\d{1,3})$/u', $cleanedBase, $pm) === 1) {
            $prevNum = (int) $pm[1];
            if (self::isValidSystemSize($prevNum, $num)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tách kích thước từ chuỗi gốc.
     *
     * Hỗ trợ x, X, ×, * và cho phép có hoặc không có khoảng trắng.
     *
     * @return array{w:int,h:int,is_valid:bool,offset:int,length:int,matched_str:string}|null
     */
    public static function parseDimensions(string $raw): ?array
    {
        // 1. Kích thước chuẩn dạng WxH (ví dụ 60x90, 13x18, 60*90, 60×90, (25x35), 25 - x - 35)
        if (preg_match('/(?<![0-9])(\d{1,3})[\s_.\-()[\]]*[x×*][\s_.\-()[\]]*(\d{1,3})(?![0-9])/iu', $raw, $m, PREG_OFFSET_CAPTURE) === 1) {
            $w = (int) $m[1][0];
            $h = (int) $m[2][0];

            if ($w > 0 && $h > 0) {
                return [
                    'w' => $w,
                    'h' => $h,
                    'is_valid' => self::isValidSystemSize($w, $h),
                    'offset' => (int) $m[0][1],
                    'length' => strlen((string) $m[0][0]),
                    'matched_str' => (string) $m[0][0],
                ];
            }
        }

        // 1b. Kích thước ngăn cách bằng dấu chấm hoặc gạch ngang (ví dụ 25-35, 15.21, 60-90, (25-35)) thuộc SYSTEM_SIZES
        if (preg_match_all('/(?<![0-9a-zA-Z])(?<!\d[.\-\/])(\d{1,3})[\s()]*[.\-][\s.\-()]*(\d{1,3})(?![.\-\/]\d)(?![0-9a-zA-Z])/iu', $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches as $m) {
                $w = (int) $m[1][0];
                $h = (int) $m[2][0];
                if ($w > 0 && $h > 0 && self::isValidSystemSize($w, $h)) {
                    return [
                        'w' => $w,
                        'h' => $h,
                        'is_valid' => true,
                        'offset' => (int) $m[0][1],
                        'length' => strlen((string) $m[0][0]),
                        'matched_str' => (string) $m[0][0],
                    ];
                }
            }
        }

        // 1c. Kích thước viết liền 4-6 chữ số không có chữ x (ví dụ 6090, 4060, 5075, 3045, 2030, 1521, 1318, 80120...) thuộc SYSTEM_SIZES
        if (preg_match('/^\s*\d+(?:\.[a-zA-Z0-9]{2,5})?\s*$/', $raw) === 0
            && preg_match_all('/(?<![0-9a-zA-Z])(?<!\d[.\-\/])(\d{4,6})(?![.\-\/]\d)(?![0-9a-zA-Z])/iu', $raw, $fusedMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($fusedMatches as $fm) {
                $digits = (string) $fm[1][0];
                $offset = (int) $fm[1][1];
                if ($digits === '2025') {
                    continue;
                }
                $beforeSlice = substr($raw, 0, $offset);
                if (preg_match('/(?:^|[^a-zA-Z])(?:img|dscf?|dji|mvi|sam)[\s_.\-]*$/i', $beforeSlice) === 1) {
                    continue;
                }
                $len = strlen($digits);
                $splits = match ($len) {
                    4 => [[substr($digits, 0, 2), substr($digits, 2, 2)]],
                    5 => [
                        [substr($digits, 0, 2), substr($digits, 2, 3)],
                        [substr($digits, 0, 3), substr($digits, 3, 2)],
                    ],
                    6 => [[substr($digits, 0, 3), substr($digits, 3, 3)]],
                    default => [],
                };
                foreach ($splits as [$sw, $sh]) {
                    if (str_starts_with($sw, '0') || str_starts_with($sh, '0')) {
                        continue;
                    }
                    $w = (int) $sw;
                    $h = (int) $sh;
                    if ($w > 0 && $h > 0 && self::isValidSystemSize($w, $h)) {
                        return [
                            'w' => $w,
                            'h' => $h,
                            'is_valid' => true,
                            'offset' => $offset,
                            'length' => $len,
                            'matched_str' => $digits,
                        ];
                    }
                }
            }
        }

        // 2. Kích thước quy ước dạng CP (Lab ảnh):
        // cp12 = 30x45, cp10 = 25x38, cp6 = 20x30, cp3 = 15x21, cp2 = 13x18, cp1 = 10x15, cp = 9x12
        if (preg_match('/(?:^|[^a-z0-9])(cp[\s_.-]*(12|10|6|3|2|1))(?![0-9])/iu', $raw, $m, PREG_OFFSET_CAPTURE) === 1) {
            $matchedStr = (string) $m[1][0];
            $num = (string) $m[2][0];
            $cpSizes = [
                '12' => [30, 45],
                '10' => [25, 38],
                '6' => [20, 30],
                '3' => [15, 21],
                '2' => [13, 18],
                '1' => [10, 15],
            ];
            [$w, $h] = $cpSizes[$num];

            return [
                'w' => $w,
                'h' => $h,
                'is_valid' => self::isValidSystemSize($w, $h),
                'offset' => (int) $m[1][1],
                'length' => strlen($matchedStr),
                'matched_str' => $matchedStr,
            ];
        }

        if (preg_match('/(?:^|[^a-z0-9])(cp)(?![\s_.-]*[0-9])(?:$|[^a-z0-9])/iu', $raw, $m, PREG_OFFSET_CAPTURE) === 1) {
            $matchedStr = (string) $m[1][0];

            return [
                'w' => 9,
                'h' => 12,
                'is_valid' => self::isValidSystemSize(9, 12),
                'offset' => (int) $m[1][1],
                'length' => strlen($matchedStr),
                'matched_str' => $matchedStr,
            ];
        }

        return null;
    }

    /**
     * Nhận diện chất liệu: 4K, 4K Mờ, 8K, Sần.
     *
     * Ưu tiên cụm từ dài trước cụm từ ngắn:
     *  - `4k mờ`, `4km`, `4k mo` -> 4K MO (không để nhầm thành 4K).
     *  - `3d sần`, `3d san`, `3d`, `sần`, `san` -> SAN.
     *  - `8k`, `untral`, `ultra`, `siêu phẳng`, `sieu phang` -> 8K.
     *  - `4k`, `siêu trong`, `sieu trong` -> 4K.
     *
     * @return array{material:?string,material_name:?string,conflicts:array<int,string>}
     */
    public static function parseMaterials(string $raw): array
    {
        $raw = self::sanitizeNoisePunctuation($raw);
        $found = [];

        // 1. Kiểm tra 4K Mờ trước: 4k mờ, 4km, 4 km, 4k m, 4 k m, 4k mo, 4kmo, 4 k mo
        if (preg_match('/(?:^|[^a-z0-9])4\s*k\s*m[oờ](?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])4\s*k\s*m(?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])4\s*kmo(?:$|[^a-z0-9])/iu', $raw) === 1) {
            $found['4K MO'] = '4K mờ';
        }

        // 2. Kiểm tra Sần: 3d sần, 3d san, 3d, sần, san
        if (preg_match('/(?:^|[^a-z0-9])3d\s*s[aầ]n(?:$|[^a-z0-9])/iu', $raw) === 1) {
            $found['SAN'] = 'Sần';
        } elseif (preg_match('/(?:^|[^a-z0-9])3d(?:$|[^a-z0-9])/iu', $raw) === 1) {
            $found['SAN'] = 'Sần';
        } elseif (preg_match('/(?:^|[^a-z0-9])s[aầ]n(?:$|[^a-z0-9])/iu', $raw) === 1) {
            $found['SAN'] = 'Sần';
        }

        // 3. Kiểm tra 8K: 8k, untral, ultra, siêu phẳng, sieu phang
        $folded = FolderText::fold($raw);
        if (preg_match('/(?:^|[^a-z0-9])8k(?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])ultra(?:l)?(?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])untral(?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])sieu\s*phang(?:$|[^a-z0-9])/i', $folded) === 1
            || preg_match('/(?:^|[^a-z0-9])si[eêéèẻẽẹ]u\s*ph[aăâáàảãạắằẳẵặấầẩẫậ]ng(?:$|[^a-z0-9])/iu', $raw) === 1) {
            $found['8K'] = '8K';
        }

        // 4. Kiểm tra 4K: 4k, siêu trong, sieu trong (chỉ nhận khi không bị trùng token với 4K Mờ)
        // Không nhận "meka"/"mica" thành chất liệu 4K nếu đây là Bìa Meka của Album.
        $rawSheets = preg_match('/(?<![0-9])(\d{1,3})\s*to?(?![a-z0-9])/i', $folded, $sm) === 1 ? (int) $sm[1] : null;
        $rawColorNum = preg_match('/(?:^|[^a-z0-9])da[\s_.\-]*(?:so[\s_.\-]*)?(\d{1,2})(?![0-9])/i', $folded, $cm) === 1 ? (int) $cm[1] : null;
        $isMekaAlbumCover = FolderNameParser::looksLikeAlbum($raw, $rawSheets, $rawColorNum)
            || preg_match('/(?:^|[^a-z0-9])(?:bia[\s_.\-]*m[ei][kc]a|m[ei][kc]a[\s_.\-]*(?:tran|da))(?:$|[^a-z0-9])/i', $folded) === 1;

        $hasMeka = ! $isMekaAlbumCover && preg_match('/(?:^|[^a-z0-9])m[ei][kc]a(?:$|[^a-z0-9])/iu', $raw) === 1;
        $hasSieuTrong = preg_match('/(?:^|[^a-z0-9])si[eêéèẻẽẹ]u\s*trong(?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])sieu\s*trong(?:$|[^a-z0-9])/i', $folded) === 1;
        if (! isset($found['4K MO'])) {
            if (preg_match('/(?:^|[^a-z0-9])4k(?:$|[^a-z0-9])/iu', $raw) === 1 || $hasSieuTrong || $hasMeka) {
                $found['4K'] = '4K';
            }
        } else {
            // Nếu đã có 4K MO nhưng có thêm token 4k hoặc siêu trong độc lập khác (ví dụ "4km 4k")
            $count4k = preg_match_all('/(?:^|[^a-z0-9])4\s*k(?!\s*m)(?:$|[^a-z0-9])/iu', $raw);
            if ($count4k >= 1 || $hasSieuTrong) {
                $found['4K'] = '4K';
            }
        }

        $materials = array_keys($found);
        $conflicts = [];
        if (count($materials) > 1) {
            $conflicts[] = 'multiple_materials';
        }

        return [
            'material' => count($materials) === 1 ? $materials[0] : null,
            'material_name' => count($materials) === 1 ? $found[$materials[0]] : null,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * Nhận diện hoàn thiện bọc viền nhựa, không bọc viền & màu sắc.
     *
     * Hỗ trợ:
     *  - Không viền: không viền, ko viền, không bọc viền, kbv, kv
     *  - Viền bạc: vien bac, viền bạc, vb, boc vien bac, bo vien bac, nep vien bac...
     *  - Viền trắng: vien trang, viền trắng, vt, boc vien trang, bo vien trang, nep vien trang...
     *  - Viền chung chung: viền, vien, boc vien, bo vien, nep vien (thiếu màu)
     *
     * @return array{is_edge:bool,is_no_edge:bool,color:?string,missing_color:bool}
     */
    /**
     * Chuẩn hóa các lỗi gõ nhầm / dư ký tự Telex / lặp chữ trong cụm từ bọc viền trên chuỗi đã fold không dấu
     * (ví dụ: "bo viền bacjc", "bọc viền bacjc", "bo vien baacc", "bo viền trắnng", "bọc viền tráng", "vien trawngs"...).
     * BẮT BUỘC có từ khóa chỉ viền/cạnh (viền, cạnh, bo viền, bọc viền, nẹp viền...) đi kèm màu
     * để tuyệt đối không nhận nhầm tên cô dâu chú rể ("Hiếu Trang", "Hùng Trang"...).
     */
    public static function normalizeEdgeWrappingTypos(string $folded): string
    {
        if (trim($folded) === '') {
            return '';
        }

        $edgeVerb = '(?:b+o+[cjfsrx]*c*|n+e+p+[jfsrx]*)';
        $edgeNoun = '(?:v+i+[eia]*n+[gfsrxj]*n*|c+a+n+h+[jfsrx]*h*)';
        $edgePhrase = '(?:(?:'.$edgeVerb.'[\s_.\-]*)?'.$edgeNoun.'|'.$edgeVerb.'[\s_.\-]*v+e+n+[gfsrxj]*n*)';
        $edgeMod = '(?:[\s_.\-]*n+h+u+a+[jfsrx]*)?(?:[\s_.\-]*m+a+u+[fsrxj]*)?';
        $silverTok = '(?:b+a+[jfsrxw]*[cv]+[jfsrxzvdhknm]*[cv]*|b+[jfsrx]+a+c+[jfsrx]*c*|s+i+l+v+e+r+)';
        $whiteTok = '(?:(?:t+r+|c+h+|t+)a+[awfsrxj]*(?:n+[wfsrxj]*g*|g+)[ghwfsrxj]*|w+h+i+t+e+)';

        // 1. Phủ định: không bọc viền / ko viền (kể cả lỗi lặp chữ/Telex ở từ viền/bọc)
        $s = (string) preg_replace(
            '/(^|[^a-z0-9])(?:kh+o+n+g+[fsrxj]*|k+o+|k+h+g+|k)[\s_.\-]*'.$edgePhrase.'(?=$|[^a-z0-9])/iu',
            '$1khong boc vien',
            $folded
        );

        // 2. Cụm từ viền/cạnh + màu bạc (hoặc lỗi gõ bacjc, baacc, bacc, bạcj...)
        $s = (string) preg_replace(
            '/(^|[^a-z0-9])'.$edgePhrase.$edgeMod.'[\s_.\-]*'.$silverTok.'(?=$|[^a-z0-9])/iu',
            '$1boc vien bac',
            $s
        );

        // 3. Cụm từ viền/cạnh + màu trắng (hoặc lỗi gõ trắnng, tráng, trawngs, trangw, trăg...)
        $s = (string) preg_replace(
            '/(^|[^a-z0-9])'.$edgePhrase.$edgeMod.'[\s_.\-]*'.$whiteTok.'(?=$|[^a-z0-9])/iu',
            '$1boc vien trang',
            $s
        );

        // 4. Cụm từ bọc/bo/nẹp + viền/cạnh chung chung bị dư ký tự (ví dụ: "bocc vienn", "bo vienf")
        $s = (string) preg_replace(
            '/(^|[^a-z0-9])(?<!khong\s)'.$edgePhrase.'(?:[\s_.\-]*n+h+u+a+[jfsrx]*)?(?!\s+(?:bac|trang))(?=$|[^a-z0-9])/iu',
            '$1boc vien',
            $s
        );

        // 5. Nếu trong chuỗi đã có "boc vien" (nhưng màu đứng tách rời bởi từ khác), chuẩn hóa thêm token màu bạc/trắng bị gõ nhầm
        if (preg_match('/(?:^|[^a-z0-9])boc\s+vien(?:$|[^a-z0-9])/iu', $s) === 1
            && preg_match('/(?:^|[^a-z0-9])boc\s+vien\s+(?:bac|trang)(?:$|[^a-z0-9])/iu', $s) === 0) {
            $s = (string) preg_replace('/(^|[^a-z0-9])'.$silverTok.'(?=$|[^a-z0-9])/iu', '$1bac', $s);
            $s = (string) preg_replace('/(^|[^a-z0-9])'.$whiteTok.'(?=$|[^a-z0-9])/iu', '$1trang', $s);
        }

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    public static function parseEdgeWrapping(string $raw): array
    {
        $raw = self::sanitizeNoisePunctuation($raw);
        if ($raw === '') {
            return [
                'is_edge' => false,
                'is_no_edge' => false,
                'color' => null,
                'missing_color' => false,
            ];
        }

        $folded = self::normalizeEdgeWrappingTypos(FolderText::fold($raw));

        // 1. Phủ định rõ ràng: không viền, khong vien, ko vien, khong boc vien, không bọc viền, ko bọc viền, ko boc vien, kbv, kv
        if (preg_match('/(?:^|[^a-z0-9])(?:khong|ko|k)[\s_.\-]*(?:boc[\s_.\-]*)?vien(?:$|[^a-z0-9])/iu', $folded) === 1
            || preg_match('/(?:^|[^a-z0-9])(?:kbv|kv)(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return [
                'is_edge' => false,
                'is_no_edge' => true,
                'color' => null,
                'missing_color' => false,
            ];
        }

        // 2. Viền bạc: vien bac, viền bạc, vb (bao gồm cả các biến thể gõ nhầm đã qua normalizeEdgeWrappingTypos)
        if (preg_match('/(?:^|[^a-z0-9])(?:(?:boc|nep|bo)[\s_.\-]*)?(?:vien|canh)(?:[\s_.\-]*nhua)?(?:[\s_.\-]*mau)?[\s_.\-]*bac(?:$|[^a-z0-9])/iu', $folded) === 1
            || preg_match('/(?:^|[^a-z0-9])vb(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return [
                'is_edge' => true,
                'is_no_edge' => false,
                'color' => self::EDGE_COLOR_SILVER,
                'missing_color' => false,
            ];
        }

        // 3. Viền trắng: vien trang, viền trắng, vt (bao gồm cả các biến thể gõ nhầm đã qua normalizeEdgeWrappingTypos)
        if (preg_match('/(?:^|[^a-z0-9])(?:(?:boc|nep|bo)[\s_.\-]*)?(?:vien|canh)(?:[\s_.\-]*nhua)?(?:[\s_.\-]*mau)?[\s_.\-]*trang(?:$|[^a-z0-9])/iu', $folded) === 1
            || preg_match('/(?:^|[^a-z0-9])vt(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return [
                'is_edge' => true,
                'is_no_edge' => false,
                'color' => self::EDGE_COLOR_WHITE,
                'missing_color' => false,
            ];
        }

        // 4. Bọc viền chung chung: boc vien, bọc viền, nẹp viền, bo viền, viền, vien
        if (preg_match('/(?:^|[^a-z0-9])(?:(?:boc|nep|bo)[\s_.\-]*(?:vien|canh)(?:[\s_.\-]*nhua)?|(?:vien|canh)[\s_.\-]*nhua|vien)(?:$|[^a-z0-9])/iu', $folded) === 1) {
            if (preg_match('/(?:^|[^a-z0-9])(?:trang|white)(?:$|[^a-z0-9])/iu', $folded) === 1) {
                return [
                    'is_edge' => true,
                    'is_no_edge' => false,
                    'color' => self::EDGE_COLOR_WHITE,
                    'missing_color' => false,
                ];
            }
            if (preg_match('/(?:^|[^a-z0-9])(?:bac|silver)(?:$|[^a-z0-9])/iu', $folded) === 1) {
                return [
                    'is_edge' => true,
                    'is_no_edge' => false,
                    'color' => self::EDGE_COLOR_SILVER,
                    'missing_color' => false,
                ];
            }

            return [
                'is_edge' => true,
                'is_no_edge' => false,
                'color' => null,
                'missing_color' => true,
            ];
        }

        return [
            'is_edge' => false,
            'is_no_edge' => false,
            'color' => null,
            'missing_color' => false,
        ];
    }

    /**
     * Nhận diện 8 bộ khung T có sẵn: T1 đến T8.
     *
     * Không phân biệt hoa thường, thứ tự xuất hiện.
     */
    public static function parseTFrameSet(string $raw): ?string
    {
        $raw = self::sanitizeNoisePunctuation($raw);
        if (preg_match('/(?:^|[^a-z0-9])t[\s_.-]*(0*)([1-8])(?:$|[^a-z0-9])/iu', $raw, $m) === 1) {
            $leadingZeros = (string) ($m[1] ?? '');
            $num = (string) $m[2];

            // Chặn nhận nhầm "T01".."T08" (Tháng 01..Tháng 08 trong tên dâu rể như "hung phuong T03")
            // thành Bộ khung T1..T8 khi chuỗi có thêm từ khác nhưng không có chất liệu hay mã khung.
            if ($leadingZeros !== '') {
                $onlyToken = preg_match('/^\s*t[\s_.-]*0*[1-8]\s*$/iu', $raw) === 1;
                $hasMaterial = self::parseMaterials($raw)['material'] !== null;
                $hasFrame = self::parseFrameCodes($raw)['frame_code'] !== null;
                if (! $onlyToken && ! $hasMaterial && ! $hasFrame) {
                    return null;
                }
            }

            return 'T'.$num;
        }

        return null;
    }

    /**
     * Nhận diện từ khóa ảnh bàn: bàn, ban, để bàn, de ban, ảnh bàn, anh ban.
     */
    public static function parseTablePhotoKeyword(string $raw): bool
    {
        $raw = self::sanitizeNoisePunctuation($raw);

        return preg_match('/(?:^|[^a-z0-9])(?:(?:anh\s*)?(?:de\s*)?b[aà]n)(?:$|[^a-z0-9])/iu', $raw) === 1;
    }

    /**
     * Nhận diện từ khóa thư mục cha BKTC: khung, khung treo.
     */
    public static function parseBKTCParentKeyword(string $raw): bool
    {
        $folded = FolderText::fold($raw);

        return preg_match('/^(?:khung|khung\s*treo|bo\s*khung|bo\s*khung\s*treo|bktc|bo\s*khung\s*tu\s*chon)$/iu', $folded) === 1
            || ((str_contains($folded, 'khung') || str_contains($folded, 'bktc') || str_contains($folded, 'tu chon')) && self::parseTFrameSet($raw) === null);
    }

    /**
     * Chuẩn hóa các cụm từ tên màu khung AL thành mã khung chuẩn:
     *  - al5 vàng = al5v, al5 xanh = al5x, al5 đen = al5d, al5 bạc = al5b
     *  - al1 vàng = al1v, al1 xanh = al1x
     *  - al2 vàng = al2v, al2 bạc = al2b
     */
    public static function normalizeALFramePhrases(string $raw): string
    {
        $patterns = [
            '/(?:^|[^a-z0-9])al[\s_.\-()[\]]*0?5[\s_.\-()[\]]*v[aàáảãạ]ng(?![a-z0-9])/iu' => ' AL5V ',
            '/(?:^|[^a-z0-9])al[\s_.\-()[\]]*0?5[\s_.\-()[\]]*xanh(?![a-z0-9])/iu' => ' AL5X ',
            '/(?:^|[^a-z0-9])al[\s_.\-()[\]]*0?5[\s_.\-()[\]]*(?:đ|d)[eêéèẻẽẹ]n(?![a-z0-9])/iu' => ' AL5D ',
            '/(?:^|[^a-z0-9])al[\s_.\-()[\]]*0?5[\s_.\-()[\]]*b[aạáàảã]c(?![a-z0-9])/iu' => ' AL5B ',
            '/(?:^|[^a-z0-9])al[\s_.\-()[\]]*0?1[\s_.\-()[\]]*v[aàáảãạ]ng(?![a-z0-9])/iu' => ' AL1V ',
            '/(?:^|[^a-z0-9])al[\s_.\-()[\]]*0?1[\s_.\-()[\]]*xanh(?![a-z0-9])/iu' => ' AL1X ',
            '/(?:^|[^a-z0-9])al[\s_.\-()[\]]*0?2[\s_.\-()[\]]*v[aàáảãạ]ng(?![a-z0-9])/iu' => ' AL2V ',
            '/(?:^|[^a-z0-9])al[\s_.\-()[\]]*0?2[\s_.\-()[\]]*b[aạáàảã]c(?![a-z0-9])/iu' => ' AL2B ',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $raw = preg_replace($pattern, $replacement, $raw) ?? $raw;
        }

        $raw = (string) preg_replace_callback(
            '/(^|[^a-z0-9])(nk[1-4]|al[125]|lt[124]|q4)[\s_.\-()[\]]+([a-dxv])(?=$|[^a-z0-9])/iu',
            static function (array $m): string {
                $combined = strtoupper($m[2].$m[3]);
                if (isset(self::FRAME_CODE_ALIASES[$combined])) {
                    $combined = self::FRAME_CODE_ALIASES[$combined];
                }
                if (in_array($combined, self::VALID_FRAME_CODES, true)) {
                    return $m[1].$combined;
                }

                return $m[0];
            },
            $raw,
        );

        return $raw;
    }

    /**
     * Nhận diện mã khung hợp lệ và bí danh.
     *
     * @return array{frame_code:?string,conflicts:array<int,string>}
     */
    public static function parseFrameCodes(string $raw): array
    {
        $normalizedRaw = self::normalizeALFramePhrases($raw);
        $tokens = preg_split('/[\s_.\-+()[\]{},;:!?"\'`~@#$%^&*|\\\\\/]+/u', mb_strtoupper($normalizedRaw, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $found = [];

        foreach ($tokens as $token) {
            $upper = strtoupper($token);
            if (isset(self::FRAME_CODE_ALIASES[$upper])) {
                $upper = self::FRAME_CODE_ALIASES[$upper];
            }
            if (in_array($upper, self::VALID_FRAME_CODES, true)) {
                $found[$upper] = true;
            }
        }

        $frames = array_keys($found);
        $conflicts = [];
        if (count($frames) > 1) {
            $conflicts[] = 'multiple_frame_codes';
        }

        return [
            'frame_code' => count($frames) === 1 ? $frames[0] : null,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * Nhận diện yêu cầu lắp/thêm chân đế:
     * (+ chân, lắp chân, thêm chân, chân, chân đế, có chân, kèm chân...).
     * Bỏ qua nếu là "chân dung" (ảnh chân dung).
     */
    public static function parseStandKeyword(string $raw): bool
    {
        $raw = self::sanitizeNoisePunctuation($raw);
        // Loại bỏ cụm "chân dung" / "chan dung" trước khi kiểm tra
        $cleaned = preg_replace('/(?:^|[^a-z0-9])ch[aâ]n\s*dung(?:$|[^a-z0-9])/iu', ' ', $raw) ?? $raw;

        // 1. Cụm có tiền tố: + chân, lắp chân, thêm chân, có chân, kèm chân
        if (preg_match('/(?:\+|l[aắ]p|th[eê]m|c[oó]|k[eè]m)\s*ch[aâ]n(?:\s*đ[eế])?/iu', $cleaned) === 1) {
            return true;
        }

        // 2. Cụm "chân đế"
        if (preg_match('/ch[aâ]n\s*đ[eế]/iu', $cleaned) === 1) {
            return true;
        }

        // 3. Từ đơn "chân" hoặc "chan" đứng riêng biệt (ví dụ hậu tố cuối câu: "15x21 nk1 chan", "20x30 4k - chan", "(chân)")
        if (preg_match('/(?:^|[^a-z0-9])ch[aâ]n(?:$|[^a-z0-9])/iu', $cleaned) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Nhận diện yêu cầu thêm hộp đựng cho ảnh phóng 4K / 4KM:
     * (+ hộp, +hộp, + hop, +hop, kèm hộp, thêm hộp, có hộp...).
     * Bỏ qua phủ định: "không hộp", "ko hộp", "kohop".
     */
    public static function parsePhotoBoxKeyword(string $raw): bool
    {
        $raw = self::sanitizeNoisePunctuation($raw);
        $normalized = FolderText::fold($raw);

        // 0. Bỏ qua phủ định: không hộp, ko hộp, kohop, khong hop
        if (preg_match('/(?:khong|ko|khg)\s*hop/iu', $normalized) === 1) {
            return false;
        }

        // 1. Cụm có tiền tố: + hộp, thêm hộp, kèm hộp, có hộp, lấy hộp, mua hộp
        if (preg_match('/(?:\+|th[eê]m|k[eè]m|c[oó]|l[aấ]y|mua)\s*h[oộ]p/iu', $raw) === 1) {
            return true;
        }
        if (preg_match('/(?:\+|them|kem|co|lay|mua)\s*hop/iu', $normalized) === 1) {
            return true;
        }

        // 2. Từ đơn "hộp" hoặc "hop" đứng riêng biệt (ví dụ: "60x90 4k vb hop", "(+hộp)", "[- hop]")
        if (preg_match('/(?:^|[\s_.\-\(\[])h[oộ]p(?:$|[\s_.\-\)\]])/iu', $raw) === 1) {
            return true;
        }
        if (preg_match('/(?:^|[\s_.\-\(\[])hop(?:$|[\s_.\-\)\]])/iu', $normalized) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Nhận diện nhóm Ảnh In (Chuyên mục 7 - AIN):
     *  - Lụa bóng: lụa bóng, in lụa bóng, ép lụa bóng, lua bong
     *  - Lụa mịn: lụa mịn, in lụa mịn, ép lụa mịn, lua min
     *  - Lụa (mặc định lụa mịn theo yêu cầu): lụa, lua, in lụa, ép lụa, ep lua
     *  - Plastic: ép plastic, plastic, ép plactic, plactic, ep plastic, ep plactic
     *  - Giấy PP: pp, in pp, giấy pp, giay pp (bỏ qua nếu thư mục là album)
     *  - In / In bóng: in bóng, in bong, giấy bóng, giay bong, bóng, bong, in
     *
     * @return array{is_print:bool,finish:string}|null
     */
    public static function parsePrintPhoto(string $raw, bool $looksLikeAlbum = false): ?array
    {
        $rawInput = $raw;
        $raw = self::sanitizeNoisePunctuation($raw);
        // 1. Lụa bóng (ưu tiên kiểm tra trước lụa mịn / lụa)
        if (preg_match('/(?:^|[^a-z0-9])(?:(?:in|ep|ép)\s*(?:và\s*ep\s*|va\s*ep\s*)?)?l[uụ]a\s*b[oó]ng(?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])luabong(?:$|[^a-z0-9])/iu', $raw) === 1) {
            return [
                'is_print' => true,
                'finish' => self::PRINT_FINISH_LUA_BONG,
            ];
        }

        // 2. Lụa mịn
        if (preg_match('/(?:^|[^a-z0-9])(?:(?:in|ep|ép)\s*(?:và\s*ep\s*|va\s*ep\s*)?)?l[uụ]a\s*m[iị]n(?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])luamin(?:$|[^a-z0-9])/iu', $raw) === 1) {
            return [
                'is_print' => true,
                'finish' => self::PRINT_FINISH_LUA_MIN,
            ];
        }

        // 3. Plastic / Plactic
        if (preg_match('/(?:^|[^a-z0-9])(?:(?:in|ep|ép)\s*(?:và\s*ep\s*|va\s*ep\s*)?)?pla(?:s|c)tic(?:$|[^a-z0-9])/iu', $raw) === 1
            || preg_match('/(?:^|[^a-z0-9])plas(?:$|[^a-z0-9])/iu', $raw) === 1) {
            return [
                'is_print' => true,
                'finish' => self::PRINT_FINISH_PLASTIC,
            ];
        }

        // 4. Giấy PP (BỎ QUA NẾU LÀ ALBUM)
        if (! $looksLikeAlbum) {
            if (preg_match('/(?:^|[^a-z0-9])(?:(?:in|gi[aấ]y)\s*)?pp(?:$|[^a-z0-9])/iu', $raw) === 1) {
                return [
                    'is_print' => true,
                    'finish' => self::PRINT_FINISH_PP,
                ];
            }
        }

        // 5. Lụa / Ép lụa / In lụa chung chung -> Mặc định gán Lụa mịn theo yêu cầu
        if (preg_match('/(?:^|[^a-z0-9])(?:(?:in|ep|ép)\s*(?:và\s*ep\s*|va\s*ep\s*)?)?l[uụ]a(?:$|[^a-z0-9])/iu', $raw) === 1) {
            return [
                'is_print' => true,
                'finish' => self::PRINT_FINISH_LUA_MIN,
            ];
        }

        // 6. In bóng / Giấy bóng / Bóng
        if (preg_match('/(?:^|[^a-z0-9])(?:(?:in|gi[aấ]y)\s*)?b[oó]ng(?:$|[^a-z0-9])/iu', $raw) === 1) {
            return [
                'is_print' => true,
                'finish' => self::PRINT_FINISH_IN_BONG,
            ];
        }

        // 7. Từ đơn "in" (ví dụ: "13x18 in", "in 13x18", "ảnh in", "in ảnh")
        // Loại trừ từ "in" nằm trong ghi chú giao hàng / tên thợ gửi in (vd: "hung in", "chuyển in", "gửi in", "in gấp", chuỗi "---...---hung in")
        $candidateForBareIn = $rawInput;
        if (preg_match('/-{2,}/u', $candidateForBareIn) === 1) {
            $segments = preg_split('/-{2,}/u', $candidateForBareIn) ?: [];
            $keptSegments = [];
            foreach ($segments as $seg) {
                $segFolded = FolderText::fold($seg);
                if (
                    self::parseDimensions($seg) !== null
                    || preg_match('/(?:^|[^a-z0-9])(?:anh\s+in|in\s+anh|in\s+giay|giay\s+in|hinh\s+in|in\s+hinh)(?:$|[^a-z0-9])/iu', $segFolded) === 1
                ) {
                    $keptSegments[] = $seg;
                }
            }
            $candidateForBareIn = implode(' ', $keptSegments);
        }

        $foldedForBareIn = FolderText::fold($candidateForBareIn);
        $foldedForBareIn = (string) preg_replace(
            '/(?:^|[^a-z0-9])(?:'
            .'(?:chuyen|gui|nho|can|cho|dat|nhan|tho|khach|don|file|bai|xuong|tiem|shop|studio)\s+in'
            .'|in\s+(?:gap|giup|ho|nhe|nha|luon|ngay|som|truoc|sau|dum|gium|em|chi|shop|xuong|cho)'
            .'|(?:hung|tai|tuan|quan|minh|linh|nam|duc|thien|long|cuong|thang|huyen|thoa|trang|huong|phuong|thao|ha|hieu|uy|dung|tung|trung|kien|hien|tien|chien|quyen|hoang|quang|giang|khang|sang|dang|hang|cong|dong|hong|nhung|tam|lam|phuc|loc|ngoc|quoc|bac|dat|phat|nhat)\s+in'
            .')(?=$|[^a-z0-9])/iu',
            ' ',
            $foldedForBareIn
        );

        if (preg_match('/(?:^|[^a-z0-9])in(?:$|[^a-z0-9])/iu', $foldedForBareIn) === 1) {
            $hasDimensions = self::parseDimensions($candidateForBareIn) !== null;
            $hasExplicitPrintNoun = preg_match('/(?:^|[^a-z0-9])(?:anh\s+in|in\s+anh|in\s+giay|giay\s+in|hinh\s+in|in\s+hinh)(?:$|[^a-z0-9])/iu', $foldedForBareIn) === 1;
            $isPurePrintCategoryHeader = false;
            if (! $hasDimensions) {
                $headerTokens = array_values(array_filter(preg_split('/[^a-z0-9]+/i', $foldedForBareIn) ?: []));
                $allowedHeaderTokens = ['in', 'anh', 'hinh', 'giay', 'le', 'roi'];
                $isPurePrintCategoryHeader = $headerTokens !== [];
                foreach ($headerTokens as $ht) {
                    if (preg_match('/^\d+(?:a|anh|tam|cai|to)?$/i', $ht) === 1) {
                        continue;
                    }
                    if (! in_array(strtolower($ht), $allowedHeaderTokens, true)) {
                        $isPurePrintCategoryHeader = false;
                        break;
                    }
                }
            }

            if ($hasDimensions || $hasExplicitPrintNoun || $isPurePrintCategoryHeader) {
                return [
                    'is_print' => true,
                    'finish' => self::PRINT_FINISH_IN_BONG,
                ];
            }
        }

        // 8. Ký hiệu CP (ví dụ: "cp", "cp1", "cp2"...)
        if (preg_match('/(?:^|[^a-z0-9])cp\d{0,2}(?:$|[^a-z0-9])/iu', $raw) === 1) {
            return [
                'is_print' => true,
                'finish' => self::PRINT_FINISH_IN_BONG,
            ];
        }

        return null;
    }

    /**
     * Nhận diện từ khóa Ảnh LED: led, ảnh led, anh led, ảnh điện, tranh điện, ảnh phóng ... điện...
     */
    public static function parseLedPhotoKeyword(string $raw): bool
    {
        $folded = FolderText::fold($raw);

        if (preg_match('/(?:^|[^a-z0-9])(?:(?:anh|hinh|tranh|phong|fong)\s*(?:phong\s*|fong\s*)?(?:led|dien)|led)(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return true;
        }

        $hasConflictingNonLedSpec = preg_match(
            '/(?:^|[^a-z0-9])(?:4k|4km|8k|3d|san|ep\s*go|pha\s*le|phale|trang\s*guong|guong|tg|hd|lua|plastic|plas|meka|mica|kinh|album|anbum|abum)(?:$|[^a-z0-9])/iu',
            $folded
        ) === 1;

        if (! $hasConflictingNonLedSpec) {
            $normDim = FolderText::fold(self::normalizeDimensionString($raw));
            if (
                preg_match(
                    '/(?:^|[^a-z0-9])(?:'
                    .'\d{1,3}\s*[xX*]\s*\d{1,3}\s*(?:(?:anh|hinh|tranh|phong|fong|khung|vien)\s+)*dien'
                    .'|dien\s*(?:(?:anh|hinh|tranh|phong|fong|khung|vien)\s+)*\d{1,3}\s*[xX*]\s*\d{1,3}'
                    .'|(?:anh|hinh|tranh|phong|fong)(?:\s+(?:anh|hinh|tranh|phong|fong|\d{1,3}\s*[xX*]\s*\d{1,3}|\d+\s*(?:anh|hinh|tam|cai|a)?))*\s+dien'
                    .')(?:$|[^a-z0-9])/iu',
                    $normDim
                ) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nhận diện từ khóa Ảnh Kính / Kính vô cực: kính, kinh, kính vô cực, kinh vo cuc, ảnh kính...
     */
    public static function parseGlassPhotoKeyword(string $raw): bool
    {
        $folded = FolderText::fold($raw);

        return preg_match('/(?:^|[^a-z0-9])(?:anh\s*)?(?:kinh\s*vo\s*cuc|kinh)(?:$|[^a-z0-9])/iu', $folded) === 1;
    }

    /**
     * Nhận diện từ khóa Standee (hỗ trợ cả các cách viết tắt / gõ nhầm phổ biến: scde, stde, stande, stendee, stander, stender, std...).
     */
    public static function parseStandeeKeyword(string $raw): bool
    {
        $folded = FolderText::fold($raw);

        return preg_match('/(?:^|[^a-z0-9])(?:standee|stande|stendee|stende|stander|stender|scde|stde|std)(?:$|[^a-z0-9])/iu', $folded) === 1;
    }

    /**
     * Kiểm tra kích thước có thuộc khổ Standee chuẩn (60x160 hoặc 80x180) không.
     */
    public static function isStandeeSize(?int $w, ?int $h): bool
    {
        if ($w === null || $h === null) {
            return false;
        }

        return ($w === 60 && $h === 160)
            || ($w === 160 && $h === 60)
            || ($w === 80 && $h === 180)
            || ($w === 180 && $h === 80);
    }

    /**
     * Ki?m tra t?n th? m?c ho?c t? kh?a c? thu?c danh s?ch 10 m?c kh?ng ph?n t?ch ph? ki?n ch?n:
     * ?nh b?n, Led, ?nh in gi?y b?ng, k?nh v? c?c, ch? ?p meka, l?ng trong, meka nguy?n t?m, standee, s?a t? album v? v?t t?.
     */
    public static function isStandExcludedKeyword(string $raw): bool
    {
        $folded = FolderText::fold($raw);

        // 1. ?nh b?n
        if (self::parseTablePhotoKeyword($raw)
            || preg_match('/(?:^|[^a-z0-9])(?:anh\s*)?(?:ban|de\s*ban|anh\s*ban)(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return true;
        }

        // 2. Led
        if (self::parseLedPhotoKeyword($raw)) {
            return true;
        }

        // 3. ?nh in gi?y b?ng & ?nh ?p l?a v? plastic
        if (self::parsePrintPhoto($raw, false) !== null
            || preg_match('/(?:^|[^a-z0-9])(?:anh\s*)?(?:in\s*bong|giay\s*bong|anh\s*in|in\s*anh|ep\s*lua|lua\s*min|lua\s*bong|luamin|luabong|pla(?:s|c)tic|plas)(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return true;
        }

        // 4. K?nh v? c?c
        if (self::parseGlassPhotoKeyword($raw)) {
            return true;
        }

        // 5. Ch? ?p meka
        if (preg_match('/(?:^|[^a-z0-9])(?:chi\s*)?ep\s*(?:meka|mica)(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return true;
        }

        // 6. L?ng trong
        if (preg_match('/(?:^|[^a-z0-9])long\s*trong(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return true;
        }

        // 7. Meka nguy?n t?m
        if (preg_match('/(?:^|[^a-z0-9])(?:meka|mica)\s*(?:nguyen\s*tam|3ly)(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return true;
        }

        // 8. Standee
        if (self::parseStandeeKeyword($raw)) {
            return true;
        }

        // 9. S?a t? album
        if (preg_match('/(?:^|[^a-z0-9])sua\s*to(?:\s*album)?(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return true;
        }

        // 10. V?t t?
        if (preg_match('/(?:^|[^a-z0-9])vat\s*tu(?:$|[^a-z0-9])/iu', $folded) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Ki?m tra chuy?n m?c c? thu?c 10 m?c b? ph?n t?ch ph? ki?n ch?n hay kh?ng.
     */
    public static function isStandExcludedCategory(int|string|null $categoryId, ?string $code = null, ?string $name = null): bool
    {
        $id = (int) $categoryId;
        if (in_array($id, self::STAND_EXCLUDED_CATEGORY_IDS, true)) {
            return true;
        }
        $upperCode = strtoupper(trim((string) $code));
        if (in_array($upperCode, [
            'AB', 'AIN', 'LED', 'KINH', 'KÍNH', 'KCL', 'STD', 'STANDEE',
            'MEKA 3LY', 'VẬT TƯ', 'VAT TU', 'SỬA TỜ ALBUM', 'SUA TO ALBUM',
            'CHỈ ÉP MEKA', 'CHI EP MEKA', 'LỒNG TRONG', 'LONG TRONG',
            'ẢNH ÉP LỤA VÀ PLASTIC', 'ANH EP LUA VA PLASTIC',
        ], true)) {
            return true;
        }
        $folded = FolderText::fold((string) $name);

        return str_contains($folded, 'anh ban')
            || str_contains($folded, 'de ban')
            || str_contains($folded, 'led')
            || str_contains($folded, 'anh in')
            || str_contains($folded, 'in anh')
            || str_contains($folded, 'giay bong')
            || str_contains($folded, 'ep lua')
            || str_contains($folded, 'plastic')
            || str_contains($folded, 'kinh vo cuc')
            || str_contains($folded, 'kinh')
            || str_contains($folded, 'chi ep meka')
            || str_contains($folded, 'ep meka')
            || str_contains($folded, 'chi ep mica')
            || str_contains($folded, 'ep mica')
            || str_contains($folded, 'long trong')
            || str_contains($folded, 'meka nguyen tam')
            || str_contains($folded, 'mica nguyen tam')
            || str_contains($folded, 'meka 3ly')
            || str_contains($folded, 'mica 3ly')
            || str_contains($folded, 'standee')
            || str_contains($folded, 'sua to album')
            || str_contains($folded, 'sua to')
            || str_contains($folded, 'vat tu');
    }

    public static function normalizeDimensionString(string $val): string
    {
        $s = (string) preg_replace('/(\d+)[.*](\d+)/u', '$1x$2', $val);
        $s = (string) preg_replace_callback(
            '/(?<![0-9a-zA-Z])(\d{1,3})\s*-\s*(\d{1,3})(?![0-9a-zA-Z])/u',
            static function (array $m): string {
                $w = (int) $m[1];
                $h = (int) $m[2];

                return self::isValidSystemSize($w, $h) ? "{$w}x{$h}" : $m[0];
            },
            $s
        );

        return (string) preg_replace('/(\d+x\d+)([a-zA-Z])/u', '$1 $2', $s);
    }
}
