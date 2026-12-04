<?php

namespace App\Services\CustomerDiscount;

use App\Models\CustomerProductDiscount;
use App\Services\CustomerDiscount\Exceptions\DiscountWorkbookException;
use App\Support\Xlsx\SimpleXlsxWorkbook;
use Illuminate\Http\UploadedFile;

class ImportDiscountWorkbookService
{
    private const SHEET_NAME = 'discounts';

    private const HEADERS = ['phone', 'product_code', 'discount_type', 'discount_value', 'note'];

    public function __construct(
        private readonly SimpleXlsxWorkbook $xlsxWorkbook
    ) {}

    /**
     * Đọc file và trả về danh sách dòng đã chuẩn hoá (chưa resolve user/product).
     *
     * @return array<int, array{row: int, phone: string, product_code: string, discount_type: string, discount_value: int, note: string|null}>
     */
    public function parse(UploadedFile $file): array
    {
        $worksheets = $this->xlsxWorkbook->read($file->getRealPath());

        $sheet = null;
        foreach ($worksheets as $name => $rows) {
            if (strtolower(trim((string) $name)) === self::SHEET_NAME) {
                $sheet = $rows;
                break;
            }
        }

        if ($sheet === null) {
            throw new DiscountWorkbookException('File import chưa đúng cấu trúc.', [
                'Thiếu sheet bắt buộc: discounts.',
            ]);
        }

        $headerRow = array_map(
            fn ($header) => strtolower(trim((string) $header)),
            array_values($sheet[0] ?? [])
        );

        $missing = array_values(array_diff(self::HEADERS, $headerRow));
        if ($missing !== []) {
            throw new DiscountWorkbookException('File import chưa đúng cấu trúc.', [
                'Sheet discounts thiếu cột: '.implode(', ', $missing).'.',
            ]);
        }

        $columnIndex = [];
        foreach (self::HEADERS as $header) {
            $columnIndex[$header] = array_search($header, $headerRow, true);
        }

        $errors = [];
        $parsed = [];
        $seen = [];

        foreach (array_values(array_slice($sheet, 1)) as $index => $rowValues) {
            $rowNumber = $index + 2;

            if ($this->isBlankRow($rowValues)) {
                continue;
            }

            $phone = $this->normalizePhone($rowValues[$columnIndex['phone']] ?? null);
            $productCode = $this->normalizeCode($rowValues[$columnIndex['product_code']] ?? null);
            $type = $this->normalizeType($rowValues[$columnIndex['discount_type']] ?? null);
            $value = $this->normalizeInteger($rowValues[$columnIndex['discount_value']] ?? null);
            $note = $this->normalizeString($rowValues[$columnIndex['note']] ?? null);

            if ($phone === null) {
                $errors[] = "Dòng {$rowNumber}: thiếu số điện thoại (phone).";

                continue;
            }

            if ($productCode === null) {
                $errors[] = "Dòng {$rowNumber}: thiếu mã sản phẩm (product_code).";

                continue;
            }

            if ($type === null) {
                $errors[] = "Dòng {$rowNumber}: discount_type phải là một trong ".
                    implode(', ', CustomerProductDiscount::TYPES).'.';

                continue;
            }

            if ($value === null) {
                $errors[] = "Dòng {$rowNumber}: discount_value phải là số nguyên >= 0.";

                continue;
            }

            if ($type === CustomerProductDiscount::TYPE_PERCENT && $value > 100) {
                $errors[] = "Dòng {$rowNumber}: chiết khấu phần trăm không được vượt quá 100.";

                continue;
            }

            $key = $phone.'|'.$productCode;
            if (isset($seen[$key])) {
                $errors[] = "Dòng {$rowNumber}: trùng cặp [phone + product_code] với dòng {$seen[$key]}.";

                continue;
            }
            $seen[$key] = $rowNumber;

            $parsed[] = [
                'row' => $rowNumber,
                'phone' => $phone,
                'product_code' => $productCode,
                'discount_type' => $type,
                'discount_value' => $value,
                'note' => $note,
            ];
        }

        if ($parsed === [] && $errors === []) {
            $errors[] = 'Sheet discounts không có dữ liệu hợp lệ.';
        }

        if ($errors !== []) {
            throw new DiscountWorkbookException('File import chưa đúng dữ liệu.', $errors);
        }

        return $parsed;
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

    private function normalizePhone(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = preg_replace('/[^0-9+]/', '', (string) $value);

        return ($normalized === null || $normalized === '') ? null : $normalized;
    }

    private function normalizeCode(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = strtoupper(trim((string) $value));

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeType(mixed $value): ?string
    {
        $normalized = strtolower(trim((string) $value));

        if (in_array($normalized, CustomerProductDiscount::TYPES, true)) {
            return $normalized;
        }

        return null;
    }

    private function normalizeString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeInteger(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $raw = str_replace([',', '.', ' '], '', (string) $value);

        if (! is_numeric($raw)) {
            return null;
        }

        $normalized = (int) round((float) $raw);

        return $normalized < 0 ? null : $normalized;
    }
}
