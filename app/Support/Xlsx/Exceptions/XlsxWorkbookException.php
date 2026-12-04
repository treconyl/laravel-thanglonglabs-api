<?php

namespace App\Support\Xlsx\Exceptions;

use RuntimeException;

/**
 * Lỗi ở tầng đọc/ghi file .xlsx — dùng chung cho mọi nghiệp vụ có Excel.
 *
 * `SimpleXlsxWorkbook` là class hạ tầng, không biết nó đang phục vụ sản phẩm hay chiết khấu,
 * nên nó phải ném đúng loại chung này. Trước đây nó ném
 * `App\Services\PrintCatalog\Exceptions\PrintCollectionWorkbookException` — một class đã bị xoá
 * cùng mô hình PrintCatalog cũ. `php -l` không phát hiện được (PHP chỉ resolve class lúc chạy),
 * nên mọi nhánh lỗi Excel đều nổ `Error: Class ... not found` thay vì exception dự kiến.
 *
 * `ProductWorkbookException` và `DiscountWorkbookException` **kế thừa** class này, nên
 * `catch (XlsxWorkbookException)` bắt được cả lỗi hạ tầng lẫn lỗi nghiệp vụ — controller chỉ
 * cần một nhánh catch duy nhất mà vẫn đọc được `errors()`.
 */
class XlsxWorkbookException extends RuntimeException
{
    /**
     * @param  array<int, string>  $errors
     */
    public function __construct(string $message, private readonly array $errors = [])
    {
        parent::__construct($message);
    }

    /**
     * @return array<int, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
