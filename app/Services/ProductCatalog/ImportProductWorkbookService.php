<?php

namespace App\Services\ProductCatalog;

use App\Services\Accountant\ProductPushService;
use App\Services\ProductCatalog\Exceptions\ProductWorkbookException;
use App\Support\Xlsx\SimpleXlsxWorkbook;
use Illuminate\Http\UploadedFile;

class ImportProductWorkbookService
{
    private const REQUIRED_SHEETS = ['products', 'product_categories', 'lookup'];

    private const PRODUCT_HEADERS = [
        'code',
        'name',
        'category_code',
        'width_cm',
        'height_cm',
        'face_type_code',
        'frame_group_code',
        'frame_type_code',
        'price',
        'quantity',
        'display_sizes',
        'extra_image_price',
        'color_name',
        'size_summary',
        'orientation',
        'description',
        'is_active',
    ];

    private const CATEGORY_HEADERS = ['code', 'name'];

    public function __construct(
        private readonly SimpleXlsxWorkbook $xlsxWorkbook
    ) {}

    /**
     * @return array{categories: array<int, array<string, mixed>>, face_types: array<int, array<string, mixed>>, frame_groups: array<int, array<string, mixed>>, frame_types: array<int, array<string, mixed>>, products: array<int, array<string, mixed>>}
     */
    public function parse(UploadedFile $file): array
    {
        $worksheets = $this->xlsxWorkbook->read($file->getRealPath());
        $sheetRows = $this->normalizeSheetRows($worksheets);
        $errors = [];

        foreach (self::REQUIRED_SHEETS as $sheetName) {
            if (! isset($sheetRows[$sheetName])) {
                $errors[] = "Thiếu sheet bắt buộc: {$sheetName}.";
            }
        }

        if ($errors !== []) {
            throw new ProductWorkbookException('File import chưa đúng cấu trúc.', $errors);
        }

        $productHeaders = $sheetRows['products']['headers'] ?? [];
        $missingProductHeaders = array_values(array_diff(self::PRODUCT_HEADERS, $productHeaders));
        if ($missingProductHeaders !== []) {
            $errors[] = 'Sheet products thiếu cột: '.implode(', ', $missingProductHeaders).'.';
        }

        $categoryHeaders = $sheetRows['product_categories']['headers'] ?? [];
        $missingCategoryHeaders = array_values(array_diff(self::CATEGORY_HEADERS, $categoryHeaders));
        if ($missingCategoryHeaders !== []) {
            $errors[] = 'Sheet product_categories thiếu cột: '.implode(', ', $missingCategoryHeaders).'.';
        }

        $lookupHeaderRow = $worksheets['lookup'][0] ?? [];
        if (($lookupHeaderRow[0] ?? null) !== 'face_type_code' || ($lookupHeaderRow[1] ?? null) !== 'face_type_name' || ($lookupHeaderRow[3] ?? null) !== 'frame_group_code' || ($lookupHeaderRow[4] ?? null) !== 'frame_group_name' || ($lookupHeaderRow[6] ?? null) !== 'frame_type_code' || ($lookupHeaderRow[7] ?? null) !== 'frame_type_name') {
            $errors[] = 'Sheet lookup chưa đúng mẫu cột chuẩn.';
        }

        if ($errors !== []) {
            throw new ProductWorkbookException('File import chưa đúng cấu trúc.', $errors);
        }

        $categories = [];
        foreach ($sheetRows['product_categories']['rows'] as $row) {
            $code = $this->normalizeCode($row['values']['code'] ?? null);
            if ($code === null) {
                continue;
            }

            if (isset($categories[$code])) {
                $errors[] = 'Sheet product_categories dòng '.$row['row'].': code bị trùng.';

                continue;
            }

            $name = $this->normalizeString($row['values']['name'] ?? null);
            if ($name === null) {
                $errors[] = 'Sheet product_categories dòng '.$row['row'].': thiếu name.';

                continue;
            }

            $categories[$code] = [
                'code' => $code,
                'name' => $name,
                'is_active' => true,
            ];
        }

        $lookupRows = array_values(array_slice($worksheets['lookup'], 1));
        $faceTypes = [];
        $frameGroups = [];
        $frameTypes = [];

        foreach ($lookupRows as $index => $row) {
            $rowNumber = $index + 2;

            $faceCode = $this->normalizeCode($row[0] ?? null);
            $faceName = $this->normalizeString($row[1] ?? null);
            if ($faceCode !== null || $faceName !== null) {
                if ($faceCode === null || $faceName === null) {
                    $errors[] = "Sheet lookup dòng {$rowNumber}: face_type thiếu code hoặc name.";
                } elseif (isset($faceTypes[$faceCode])) {
                    $errors[] = "Sheet lookup dòng {$rowNumber}: face_type code bị trùng.";
                } else {
                    $faceTypes[$faceCode] = [
                        'code' => $faceCode,
                        'name' => $faceName,
                        'is_active' => true,
                    ];
                }
            }

            $frameGroupCode = $this->normalizeCode($row[3] ?? null);
            $frameGroupName = $this->normalizeString($row[4] ?? null);
            if ($frameGroupCode !== null || $frameGroupName !== null) {
                if ($frameGroupCode === null || $frameGroupName === null) {
                    $errors[] = "Sheet lookup dòng {$rowNumber}: frame_group thiếu code hoặc name.";
                } elseif (isset($frameGroups[$frameGroupCode])) {
                    $errors[] = "Sheet lookup dòng {$rowNumber}: frame_group code bị trùng.";
                } else {
                    $frameGroups[$frameGroupCode] = [
                        'code' => $frameGroupCode,
                        'name' => $frameGroupName,
                        'is_active' => true,
                    ];
                }
            }

            $frameCode = $this->normalizeCode($row[6] ?? null);
            $frameName = $this->normalizeString($row[7] ?? null);
            if ($frameCode !== null || $frameName !== null) {
                if ($frameCode === null || $frameName === null) {
                    $errors[] = "Sheet lookup dòng {$rowNumber}: frame_type thiếu code hoặc name.";
                } elseif (isset($frameTypes[$frameCode])) {
                    $errors[] = "Sheet lookup dòng {$rowNumber}: frame_type code bị trùng.";
                } else {
                    $frameTypes[$frameCode] = [
                        'code' => $frameCode,
                        'name' => $frameName,
                        'is_active' => true,
                    ];
                }
            }
        }

        if ($categories === []) {
            $errors[] = 'Sheet product_categories không có dữ liệu hợp lệ.';
        }

        if ($faceTypes === []) {
            $errors[] = 'Sheet lookup chưa có face_type hợp lệ.';
        }

        if ($frameGroups === []) {
            $errors[] = 'Sheet lookup chưa có frame_group hợp lệ.';
        }

        if ($frameTypes === []) {
            $errors[] = 'Sheet lookup chưa có frame_type hợp lệ.';
        }

        $products = [];
        foreach ($sheetRows['products']['rows'] as $row) {
            $code = $this->normalizeCode($row['values']['code'] ?? null);
            if ($code === null) {
                continue;
            }

            if (isset($products[$code])) {
                $errors[] = 'Sheet products dòng '.$row['row'].': code bị trùng.';

                continue;
            }

            // 🚨 Mã dài hơn trần của kế toán (`items.code` varchar(50)) KHÔNG chỉ là "một
            // dòng không đồng bộ được": `ProductPushService::isPushable()` loại nó khỏi
            // payload ⇒ lượt quét mã thừa không còn phủ trọn danh mục ⇒ cờ
            // `deactivate_missing` bị HẠ vĩnh viễn ⇒ 144 mã chết bên kế toán ở lại trong ô
            // chọn lập chứng từ, và không ai nối được hai việc đó với nhau. Form thêm/sửa
            // chặn ở `ProductStoreRequest`; đường nhập Excel tới 08/09/2026 thì KHÔNG chặn
            // gì cả (`normalizeCode()` chỉ `strtoupper` + `trim`), nên nó là cửa hậu duy
            // nhất còn lại. Đo cùng ngày: 0/2.404 mã hiện có quá 50 ký tự.
            if (mb_strlen($code) > ProductPushService::MAX_CODE_LENGTH) {
                $errors[] = 'Sheet products dòng '.$row['row'].': code dài '.mb_strlen($code).' ký tự, vượt trần '.ProductPushService::MAX_CODE_LENGTH.' ký tự của danh mục vật tư bên kế toán.';

                continue;
            }

            $name = $this->normalizeString($row['values']['name'] ?? null);
            $categoryCode = $this->normalizeCode($row['values']['category_code'] ?? null);
            $faceTypeCode = $this->normalizeCode($row['values']['face_type_code'] ?? null);
            $frameGroupCode = $this->normalizeCode($row['values']['frame_group_code'] ?? null);
            $frameTypeCode = $this->normalizeCode($row['values']['frame_type_code'] ?? null);
            $width = $this->normalizeInteger($row['values']['width_cm'] ?? null);
            $height = $this->normalizeInteger($row['values']['height_cm'] ?? null);
            $price = $this->normalizeInteger($row['values']['price'] ?? null);
            $quantity = $this->normalizeInteger($row['values']['quantity'] ?? null);
            $displaySizes = $this->normalizeDisplaySizes($row['values']['display_sizes'] ?? null, $width, $height, $quantity);
            $extraImagePrice = $this->normalizeInteger($row['values']['extra_image_price'] ?? null);
            $colorName = $this->normalizeString($row['values']['color_name'] ?? null);

            if ($name === null || $categoryCode === null || $faceTypeCode === null || $frameGroupCode === null || $frameTypeCode === null || $width === null || $height === null || $price === null || $quantity === null || $extraImagePrice === null) {
                $errors[] = 'Sheet products dòng '.$row['row'].': thiếu dữ liệu bắt buộc.';

                continue;
            }

            if (! isset($categories[$categoryCode])) {
                $errors[] = 'Sheet products dòng '.$row['row'].': category_code không tồn tại trong sheet product_categories.';
            }

            if (! isset($faceTypes[$faceTypeCode])) {
                $errors[] = 'Sheet products dòng '.$row['row'].': face_type_code không tồn tại trong sheet lookup.';
            }

            if (! isset($frameGroups[$frameGroupCode])) {
                $errors[] = 'Sheet products dòng '.$row['row'].': frame_group_code không tồn tại trong sheet lookup.';
            }

            if (! isset($frameTypes[$frameTypeCode])) {
                $errors[] = 'Sheet products dòng '.$row['row'].': frame_type_code không tồn tại trong sheet lookup.';
            }

            $products[$code] = [
                'code' => $code,
                'name' => $name,
                'category_code' => $categoryCode,
                'face_type_code' => $faceTypeCode,
                'frame_group_code' => $frameGroupCode,
                'frame_type_code' => $frameTypeCode,
                'width_cm' => $width,
                'height_cm' => $height,
                'price' => $price,
                'quantity' => $quantity,
                'display_sizes' => $displaySizes,
                'extra_image_price' => $extraImagePrice,
                'color_name' => $colorName,
                'size_summary' => $this->normalizeString($row['values']['size_summary'] ?? null),
                'orientation' => $this->normalizeString($row['values']['orientation'] ?? null),
                'description' => $this->normalizeString($row['values']['description'] ?? null),
                'is_active' => $this->normalizeBoolean($row['values']['is_active'] ?? null, true),
            ];
        }

        if ($products === []) {
            $errors[] = 'Sheet products không có dữ liệu hợp lệ.';
        }

        if ($errors !== []) {
            throw new ProductWorkbookException('File import chưa đúng dữ liệu.', $errors);
        }

        return [
            'categories' => array_values($categories),
            'face_types' => array_values($faceTypes),
            'frame_groups' => array_values($frameGroups),
            'frame_types' => array_values($frameTypes),
            'products' => array_values($products),
        ];
    }

    /**
     * @param  array<string, array<int, array<int, bool|string|null>>>  $worksheets
     * @return array<string, array{headers: array<int, string>, rows: array<int, array{row: int, values: array<string, bool|string|null>}>}>
     */
    private function normalizeSheetRows(array $worksheets): array
    {
        $normalized = [];

        foreach ($worksheets as $sheetName => $rows) {
            $normalizedName = strtolower(trim((string) $sheetName));
            $headerRow = $rows[0] ?? [];
            $headers = array_map(
                fn ($header) => strtolower(trim((string) $header)),
                array_values(array_filter($headerRow, fn ($value) => $value !== null && $value !== ''))
            );

            $normalizedRows = [];
            foreach (array_values(array_slice($rows, 1)) as $rowIndex => $rowValues) {
                if ($this->isBlankRow($rowValues)) {
                    continue;
                }

                $values = [];
                foreach ($headers as $columnIndex => $header) {
                    $values[$header] = $rowValues[$columnIndex] ?? null;
                }

                $normalizedRows[] = [
                    'row' => $rowIndex + 2,
                    'values' => $values,
                ];
            }

            $normalized[$normalizedName] = [
                'headers' => $headers,
                'rows' => $normalizedRows,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<int, bool|string|null>  $row
     */
    private function isBlankRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function normalizeCode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtoupper(trim($value));

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = trim($value);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeInteger(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $normalized = (int) round((float) $value);

        return $normalized < 0 ? null : $normalized;
    }

    private function normalizeBoolean(mixed $value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, ['1', 'true', 'yes', 'y'], true);
    }

    /**
     * @return array<int, array{width_cm: int, height_cm: int, quantity: int}>
     */
    private function normalizeDisplaySizes(mixed $value, ?int $fallbackWidth, ?int $fallbackHeight, ?int $fallbackQuantity): array
    {
        if (is_string($value) && trim($value) !== '') {
            $sizes = collect(preg_split('/\s*;\s*/', trim($value)) ?: [])
                ->map(function (string $segment) {
                    if (! preg_match('/^(?<quantity>\d+)\s*@\s*(?<width>\d+)\s*x\s*(?<height>\d+)$/i', trim($segment), $matches)) {
                        return null;
                    }

                    return [
                        'width_cm' => (int) $matches['width'],
                        'height_cm' => (int) $matches['height'],
                        'quantity' => (int) $matches['quantity'],
                    ];
                })
                ->filter()
                ->values();

            if ($sizes->isNotEmpty()) {
                return $sizes->all();
            }
        }

        if ($fallbackWidth && $fallbackHeight && $fallbackQuantity) {
            return [[
                'width_cm' => $fallbackWidth,
                'height_cm' => $fallbackHeight,
                'quantity' => $fallbackQuantity,
            ]];
        }

        return [];
    }
}
