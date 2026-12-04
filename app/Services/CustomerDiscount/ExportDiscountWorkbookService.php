<?php

namespace App\Services\CustomerDiscount;

use App\Models\CustomerProductDiscount;
use App\Support\Xlsx\SimpleXlsxWorkbook;
use Illuminate\Support\Collection;

class ExportDiscountWorkbookService
{
    public function __construct(
        private readonly SimpleXlsxWorkbook $xlsxWorkbook
    ) {}

    public function createTemplateFile(): string
    {
        $path = $this->makeTemporaryPath('customer-discounts-import-template');

        $this->xlsxWorkbook->write([
            ['name' => 'discounts', 'rows' => $this->discountRows(collect([]), true)],
            ['name' => 'huong_dan', 'rows' => $this->guideRows()],
        ], $path);

        return $path;
    }

    public function createExportFile(Collection $discounts): string
    {
        $path = $this->makeTemporaryPath('customer-discounts-export');

        $this->xlsxWorkbook->write([
            ['name' => 'discounts', 'rows' => $this->discountRows($discounts, false)],
            ['name' => 'huong_dan', 'rows' => $this->guideRows()],
        ], $path);

        return $path;
    }

    /**
     * @param  Collection<int, CustomerProductDiscount>  $discounts
     * @return array<int, array<int, bool|float|int|string|null>>
     */
    private function discountRows(Collection $discounts, bool $withSample): array
    {
        $rows = [[
            'phone',
            'product_code',
            'discount_type',
            'discount_value',
            'note',
        ]];

        foreach ($discounts as $discount) {
            if (! $discount instanceof CustomerProductDiscount) {
                continue;
            }

            $rows[] = [
                $discount->user?->phone,
                $discount->product?->code,
                $discount->discount_type,
                (int) $discount->discount_value,
                $discount->note,
            ];
        }

        if ($withSample) {
            $rows[] = ['0912345678', 'AP801208KAL5V', 'percent', 10, 'Giảm 10% cho khách VIP'];
            $rows[] = ['0987654321', 'AP801208KAL5V', 'fixed', 50000, 'Giảm 50.000đ mỗi ảnh in ra'];
            $rows[] = ['0912345679', 'AP801208KAL5V', 'add_percent', 5, 'Tăng 5%'];
            $rows[] = ['0987654322', 'AP801208KAL5V', 'add_fixed', 20000, 'Tăng giá trị 20.000đ'];
        }

        return $rows;
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function guideRows(): array
    {
        return [
            ['cot', 'y_nghia'],
            ['phone', 'Số điện thoại khách hàng (chủ shop) đã đăng ký trong hệ thống.'],
            ['product_code', 'Mã sản phẩm (code) cần chiết khấu khi khách đặt đơn.'],
            ['discount_type', 'Kiểu điều chỉnh: percent (Giảm %), fixed (Giảm VND), add_percent (Tăng %), add_fixed (Tăng giá trị VND).'],
            ['discount_value', 'Giá trị: percent/add_percent thì 0-100, fixed/add_fixed thì số tiền VND (>= 0).'],
            ['', 'Album và Bộ khung T: khoản tăng/giảm VND áp 1 lần theo mã chuẩn; phần vượt chỉ tính giá phát sinh.'],
            ['note', 'Ghi chú (không bắt buộc).'],
            ['', 'Mỗi cặp [phone + product_code] chỉ nên có 1 dòng. Import lại sẽ cập nhật dòng cũ.'],
        ];
    }

    private function makeTemporaryPath(string $prefix): string
    {
        $basePath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);

        return $basePath.'/'.$prefix.'-'.uniqid('', true).'.xlsx';
    }
}
