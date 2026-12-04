<?php

namespace App\Services\DriveIntake;

use App\Services\DriveIntake\DTO\ParsedFolderName;
use App\Services\DriveIntake\Text\FolderText;

/**
 * Tách tên thư mục Drive của khách thành:
 *  - Kích thước chuẩn hoá (đối chiếu danh mục hợp lệ).
 *  - Chất liệu chuẩn hoá (4K, 4K Mờ, 8K, Sần).
 *  - Hoàn thiện bọc viền nhựa và màu viền (Trắng, Bạc).
 *  - 8 bộ khung T có sẵn (T1..T8).
 *  - Ảnh bàn (từ khóa bàn + dải cỡ 13x18 đến 20x30).
 *  - Bộ khung tự chọn (BKTC).
 *  - Mã khung hợp lệ & xung đột/thiếu thông tin.
 *  - Số tờ, màu da album, số lượng bộ.
 */
final class FolderNameParser
{
    /** Tên mang chữ "bìa"/"cover" — nói thẳng là ảnh bìa. */
    public const COVER_RANK_EXPLICIT = 1;

    /** Tên chỉ mang chữ "tk"/"tke"/"thiết kế" — bìa thiết kế (mã `TK` của album). */
    public const COVER_RANK_DESIGN = 2;

    /**
     * Mọi cách khách gõ chữ "album", đã bỏ dấu và thường hoá: 'album', 'anbum', 'abum', 'ab'.
     *
     * @var array<int,string>
     */
    public const ALBUM_WORDS = ['album', 'ablum', 'albm', 'anbum', 'abum', 'ab'];

    private const COVER_NAME_PATTERN = '/^(?:anh)?(bia|covers?)?(tk|tke|thietke|tapchi)?(?:%s)?$/';

    public const COVER_UPLOAD_SUBFOLDER = 'covers';

    public const MAX_QUANTITY = 99;

    private const SHEETS_PATTERN = '/(?<![0-9])(\d{1,3})\s*to?(?![a-z0-9])/';

    private const COLOR_PATTERN = '/(?:^|[^a-z0-9])da[\s_.\-]*(?:so[\s_.\-]*)?(\d{1,2})(?![0-9]|\s*to?(?:$|[^a-z0-9]))/';

    private const SEPARATOR_TRIM_CHARS = " \t\n\r\0\x0B_.-()[]{},;:";

    public function parse(string $rawFolderName): ParsedFolderName
    {
        $raw = $rawFolderName;

        // 1. Thư mục bìa: trả về sớm, KHÔNG tách size/số lượng
        if (self::isCoverFolder($raw)) {
            return new ParsedFolderName(
                raw: $raw,
                widthCm: null,
                heightCm: null,
                quantity: 1,
                quantityExplicit: false,
                sheets: null,
                colorNumber: null,
                description: trim($raw, self::SEPARATOR_TRIM_CHARS),
                isCoverFolder: true,
            );
        }

        $notes = [];

        // 2. KÍCH THƯỚC — nhận diện độc lập qua FolderCatalogDictionary
        $widthCm = null;
        $heightCm = null;
        $working = $raw;

        $dimInfo = FolderCatalogDictionary::parseDimensions($raw);
        if ($dimInfo !== null) {
            $widthCm = $dimInfo['w'];
            $heightCm = $dimInfo['h'];

            $offset = $dimInfo['offset'];
            $length = $dimInfo['length'];
            $working = substr($raw, 0, $offset).substr($raw, $offset + $length);
        }

        $folded = FolderText::fold($raw);
        $foldedWithoutDim = FolderText::fold($working);

        // 3. SỐ TỜ album (bóc trên chuỗi đã tách kích thước để tránh "60x90_T" bị nhầm thành 90t).
        $sheets = null;
        if (preg_match(self::SHEETS_PATTERN, $foldedWithoutDim, $sheetsMatch) === 1) {
            $sheets = (int) $sheetsMatch[1];
        }

        // 4. MÀU DA album.
        $colorNumber = null;
        if (preg_match(self::COLOR_PATTERN, $folded, $colorMatch) === 1) {
            $colorNumber = (int) $colorMatch[1];
        }

        // 5. CHẤT LIỆU
        $matInfo = FolderCatalogDictionary::parseMaterials($raw);
        $material = $matInfo['material'];
        $materialName = $matInfo['material_name'];

        // 6. HOÀN THIỆN BỌC VIỀN NHỰA
        $edgeInfo = FolderCatalogDictionary::parseEdgeWrapping($raw);
        $isEdgeWrapping = $edgeInfo['is_edge'];
        $isNoEdge = $edgeInfo['is_no_edge'];
        $edgeColor = $edgeInfo['color'];
        $missingEdgeColor = $edgeInfo['missing_color'];

        // 7. 8 BỘ KHUNG T
        $tFrameSet = FolderCatalogDictionary::parseTFrameSet($raw);

        // 8. TỪ KHÓA ẢNH BÀN & THƯ MỤC CHA BKTC
        $isTablePhotoKeyword = FolderCatalogDictionary::parseTablePhotoKeyword($raw);
        $isBKTCParentKeyword = FolderCatalogDictionary::parseBKTCParentKeyword($raw);

        // 9. MÃ KHUNG
        $frameInfo = FolderCatalogDictionary::parseFrameCodes($raw);
        $frameCode = $frameInfo['frame_code'];

        // 9.1. ẢNH IN (Chuyên mục 7 - AIN)
        $isAlbum = self::looksLikeAlbum($raw, $sheets, $colorNumber);
        $printInfo = FolderCatalogDictionary::parsePrintPhoto($raw, $isAlbum);
        $isPrintPhoto = false;
        $printFinish = null;

        if ($printInfo !== null
            && $frameCode === null
            && ! $isEdgeWrapping
            && ! $isNoEdge
            && $tFrameSet === null
            && ! $isTablePhotoKeyword
            && ! $isAlbum) {
            $isPrintPhoto = true;
            $printFinish = $printInfo['finish'];
        }

        // 9.2. ẢNH LED & ẢNH KÍNH (Chuyên mục 10 - LED & 11 - KÍNH)
        $isLedPhoto = FolderCatalogDictionary::parseLedPhotoKeyword($raw);
        $isGlassPhoto = ! $isLedPhoto && FolderCatalogDictionary::parseGlassPhotoKeyword($raw);

        // 10. XUNG ĐỘT & THIẾU THÀNH PHẦN
        $conflicts = array_merge($matInfo['conflicts'], $frameInfo['conflicts']);
        $missingComponents = [];

        if ($tFrameSet !== null) {
            if ($material === null) {
                $missingComponents[] = 'chất liệu';
            }
            if ($frameCode === null) {
                $missingComponents[] = 'mã khung';
            }
        } elseif ($isTablePhotoKeyword) {
            if ($widthCm === null || $heightCm === null) {
                $missingComponents[] = 'kích thước';
            }
            if ($material === null) {
                $missingComponents[] = 'chất liệu';
            }
            if ($frameCode === null) {
                $missingComponents[] = 'mã khung hoặc viền';
            }
        } elseif ($isEdgeWrapping && $missingEdgeColor) {
            if ($widthCm === null || $heightCm === null) {
                $missingComponents[] = 'kích thước';
            }
            $missingComponents[] = 'màu viền (trắng hoặc bạc)';
        } elseif ($widthCm !== null && $heightCm !== null && $sheets === null && ! $isAlbum) {
            $isStandee = FolderCatalogDictionary::parseStandeeKeyword($raw)
                || FolderCatalogDictionary::isStandeeSize($widthCm, $heightCm);
            if ($frameCode === null && ! $isEdgeWrapping && ! $isNoEdge && ! $isPrintPhoto && ! $isGlassPhoto && ! $isLedPhoto && ! $isStandee) {
                $missingComponents[] = 'khung hoặc bọc viền';
            }
            if ($frameCode !== null && $material === null && ! $isGlassPhoto && ! $isLedPhoto && ! $isStandee) {
                $missingComponents[] = 'chất liệu';
            }
        } elseif (($widthCm === null || $heightCm === null) && $sheets === null && ! $isAlbum && ! $isBKTCParentKeyword) {
            $isStandee = FolderCatalogDictionary::parseStandeeKeyword($raw);
            if (! $isStandee && ($material !== null || $frameCode !== null || $isEdgeWrapping || $isNoEdge || $isGlassPhoto || $isLedPhoto)) {
                $missingComponents[] = 'kích thước';
                if ($material === null && ! $isGlassPhoto && ! $isLedPhoto) {
                    $missingComponents[] = 'chất liệu';
                }
                if ($frameCode === null && ! $isEdgeWrapping && ! $isNoEdge && ! $isGlassPhoto && ! $isLedPhoto) {
                    $missingComponents[] = 'mã khung';
                }
            }
        }

        // 11. CHÂN ĐẾ
        $hasStand = FolderCatalogDictionary::parseStandKeyword($raw);
        if ($hasStand) {
            // Xóa các pattern chân đế khỏi $working để không ảnh hưởng bóc tách số lượng và mô tả
            $working = (string) preg_replace('/(?:\+|l[aắ]p|th[eê]m|c[oó]|k[eè]m)\s*ch[aâ]n(?:\s*đ[eế])?/iu', ' ', $working);
            $working = (string) preg_replace('/ch[aâ]n\s*đ[eế]/iu', ' ', $working);
            $working = (string) preg_replace('/(?:^|[^a-z0-9])ch[aâ]n(?!\s*dung)(?:$|[^a-z0-9])/iu', ' ', $working);
        }
        if ($isTablePhotoKeyword || $isPrintPhoto || $isGlassPhoto || $isLedPhoto || FolderCatalogDictionary::isStandExcludedKeyword($raw)) {
            $hasStand = false;
        }

        // 11b. HỘP ĐỰNG ẢNH PHÓNG (+ hộp, +hộp, + hop, +hop...)
        $hasPhotoBox = FolderCatalogDictionary::parsePhotoBoxKeyword($raw);
        if ($hasPhotoBox) {
            // Xóa pattern hộp khỏi $working để không ảnh hưởng bóc tách mô tả
            $working = (string) preg_replace('/(?:\+|th[eê]m|k[eè]m|c[oó]|l[aấ]y|mua)\s*h[oộ]p/iu', ' ', $working);
            $working = (string) preg_replace('/(?:^|[\s_.\-\(\[])h[oộ]p(?:$|[\s_.\-\)\]])/iu', ' ', $working);
        }

        // 12. SỐ LƯỢNG NHÂN HÌNH — BẮT BUỘC có ký hiệu = (ví dụ =2a, =2, = 2 ảnh, = 2 anh, =3...)
        // Nếu không có dấu = thì bỏ qua, kể cả có số tự nhiên mà thiếu dấu =.
        $quantity = 1;
        $quantityExplicit = false;

        $multInfo = FolderCatalogDictionary::parseMultiplier($raw);
        if ($multInfo !== null) {
            $quantityExplicit = true;
            $parsedQuantity = $multInfo['multiplier'];

            if ($parsedQuantity > self::MAX_QUANTITY) {
                $notes[] = ParsedFolderName::NOTE_QUANTITY_OUT_OF_RANGE;
            } else {
                $quantity = max(1, $parsedQuantity);
            }

            // Xóa ký hiệu nhân hình khỏi $working để không ảnh hưởng mô tả
            $working = (string) preg_replace(
                '/'.preg_quote($multInfo['matched_str'], '/').'/iu',
                ' ',
                $working,
                1
            );
        }

        // 13. Phần còn lại → mô tả (chỉ để hiển thị).
        $description = trim($working, self::SEPARATOR_TRIM_CHARS);
        $description = (string) preg_replace('/[\s_.\-]{2,}/u', ' ', $description);

        return new ParsedFolderName(
            raw: $raw,
            widthCm: $widthCm,
            heightCm: $heightCm,
            quantity: $quantity,
            quantityExplicit: $quantityExplicit,
            sheets: $sheets,
            colorNumber: $colorNumber,
            description: $description,
            isCoverFolder: false,
            notes: $notes,
            material: $material,
            materialName: $materialName,
            frameCode: $frameCode,
            isEdgeWrapping: $isEdgeWrapping,
            isNoEdge: $isNoEdge,
            edgeColor: $edgeColor,
            missingEdgeColor: $missingEdgeColor,
            tFrameSet: $tFrameSet,
            isTablePhotoKeyword: $isTablePhotoKeyword,
            isBKTCParentKeyword: $isBKTCParentKeyword,
            conflicts: $conflicts,
            missingComponents: $missingComponents,
            hasStand: $hasStand,
            isPrintPhoto: $isPrintPhoto,
            printFinish: $printFinish,
            isGlassPhoto: $isGlassPhoto,
            isLedPhoto: $isLedPhoto,
            hasPhotoBox: $hasPhotoBox,
        );
    }

    public static function looksLikeAlbum(string $raw, ?int $sheets = null, ?int $colorNumber = null): bool
    {
        if ($sheets !== null || $colorNumber !== null) {
            return true;
        }

        $tokens = FolderText::tokens($raw);

        return array_intersect(self::ALBUM_WORDS, $tokens) !== [];
    }

    public static function isCoverFolder(string $rawFolderName): bool
    {
        return self::coverFolderRank($rawFolderName) !== null;
    }

    public static function coverFolderRank(string $rawFolderName): ?int
    {
        return self::coverNameRank(FolderText::compress($rawFolderName));
    }

    public static function coverFileRank(string $fileName): ?int
    {
        $baseName = (string) pathinfo($fileName, PATHINFO_FILENAME);
        $compressedBase = rtrim(FolderText::compress($baseName), '0123456789');
        if (
            $compressedBase !== ''
            && preg_match(
                '/^(?:anh)?(?:bia|covers?)?(?:mat)?(truoc|sau|front|back)(?:album|anbum|abum|ab)?$/',
                $compressedBase
            ) === 1
        ) {
            return self::COVER_RANK_EXPLICIT;
        }

        $words = FolderText::tokens($baseName);
        $best = null;

        foreach ($words as $index => $word) {
            $word = rtrim($word, '0123456789');
            $next = isset($words[$index + 1]) ? rtrim($words[$index + 1], '0123456789') : '';

            if ($word === 'thiet' && $next === 'ke') {
                $word = 'thietke';
            } elseif ($word === 'tap' && $next === 'chi') {
                $word = 'tapchi';
            }

            $rank = self::coverNameRank($word);

            if ($rank !== null && ($best === null || $rank < $best)) {
                $best = $rank;
            }
        }

        return $best;
    }

    /**
     * X?c ??nh m?t tr??c ('front') hay m?t sau ('back') t? t?n file ?nh b?a.
     */
    public static function coverFileSide(string $fileName): ?string
    {
        $baseName = (string) pathinfo($fileName, PATHINFO_FILENAME);
        $tokens = FolderText::tokens($baseName);
        $compressed = FolderText::compress($baseName);

        if (
            in_array('truoc', $tokens, true)
            || in_array('front', $tokens, true)
            || str_contains($compressed, 'mattruoc')
            || str_contains($compressed, 'biatruoc')
            || preg_match('/(?:bia|cover)[\s_.\-]*0*1(?![0-9])/i', $baseName) === 1
        ) {
            return 'front';
        }

        if (
            in_array('sau', $tokens, true)
            || in_array('back', $tokens, true)
            || str_contains($compressed, 'matsau')
            || str_contains($compressed, 'biasau')
            || preg_match('/(?:bia|cover)[\s_.\-]*0*2(?![0-9])/i', $baseName) === 1
        ) {
            return 'back';
        }

        return null;
    }

    private static function coverNameRank(string $compressed): ?int
    {
        $pattern = sprintf(self::COVER_NAME_PATTERN, implode('|', self::ALBUM_WORDS));

        if ($compressed === '' || preg_match($pattern, $compressed, $match) !== 1) {
            return null;
        }

        if (($match[1] ?? '') !== '') {
            return self::COVER_RANK_EXPLICIT;
        }

        return ($match[2] ?? '') !== '' ? self::COVER_RANK_DESIGN : null;
    }
}
