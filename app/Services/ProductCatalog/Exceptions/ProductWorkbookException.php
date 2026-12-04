<?php

namespace App\Services\ProductCatalog\Exceptions;

use App\Support\Xlsx\Exceptions\XlsxWorkbookException;

/**
 * Kế thừa `XlsxWorkbookException` để controller chỉ cần MỘT nhánh catch bắt được cả lỗi
 * nghiệp vụ (file sai cấu trúc/dữ liệu) lẫn lỗi hạ tầng do `SimpleXlsxWorkbook` ném ra.
 */
class ProductWorkbookException extends XlsxWorkbookException {}
