<?php

use App\Services\CustomerDiscount\Exceptions\DiscountWorkbookException;
use App\Services\ProductCatalog\Exceptions\ProductWorkbookException;
use App\Support\Xlsx\Exceptions\XlsxWorkbookException;
use App\Support\Xlsx\SimpleXlsxWorkbook;

/**
 * `SimpleXlsxWorkbook` từng ném `App\Services\PrintCatalog\Exceptions\PrintCollectionWorkbookException`
 * ở 5 nhánh lỗi, nhưng class đó đã bị xoá cùng mô hình PrintCatalog cũ.
 *
 * `php -l` không bắt được vì PHP chỉ resolve class lúc CHẠY — nên bug nằm im cho tới khi một
 * nhánh lỗi xảy ra thật, lúc đó nổ `Error: Class ... not found` thay vì exception dự kiến. Hệ
 * quả thấy được ở người dùng: 4 endpoint export/import-template (sản phẩm + chiết khấu) không
 * có try/catch nào ⇒ trả 500 trắng, còn 2 endpoint import thì rơi xuống `catch (Throwable)` và
 * mất mảng `errors` dành cho người dùng.
 *
 * Điểm mấu chốt của các test dưới đây: `Error` **KHÔNG** phải `Exception` (cả hai chỉ chung
 * `Throwable`), nên `expect(...)->toThrow(XlsxWorkbookException::class)` sẽ đỏ nếu bug quay lại.
 */
function makeTempXlsxPath(string $suffix): string
{
    return sys_get_temp_dir().'/xlsx-test-'.$suffix.'-'.uniqid('', true).'.xlsx';
}

it('ném XlsxWorkbookException khi không mở được file Excel', function () {
    $path = makeTempXlsxPath('corrupt');
    // File có đuôi .xlsx nhưng ruột là rác ⇒ ZipArchive::open() thất bại.
    file_put_contents($path, 'day khong phai file zip');

    try {
        expect(fn () => (new SimpleXlsxWorkbook)->read($path))
            ->toThrow(XlsxWorkbookException::class, 'Không thể mở file Excel.');
    } finally {
        @unlink($path);
    }
});

it('ném XlsxWorkbookException khi file .xlsx thiếu workbook', function () {
    $path = makeTempXlsxPath('no-workbook');

    // Zip hợp lệ nhưng không có `xl/workbook.xml` ⇒ readSheetMappings() phải ném đúng loại.
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('khong-lien-quan.txt', 'noi dung');
    $zip->close();

    try {
        expect(fn () => (new SimpleXlsxWorkbook)->read($path))
            ->toThrow(XlsxWorkbookException::class, 'File Excel không hợp lệ: thiếu workbook.');
    } finally {
        @unlink($path);
    }
});

it('ném XlsxWorkbookException khi không tạo được file Excel để ghi', function () {
    // Đích ghi lại là một THƯ MỤC đang tồn tại ⇒ ZipArchive::open() trả mã lỗi.
    // Chọn nhánh này thay vì nhánh mkdir vì `mkdir()` còn phát ra PHP warning
    // "Not a directory" — test sẽ pass nhưng kèm cảnh báo gây nhiễu output.
    $directory = sys_get_temp_dir().'/xlsx-test-dir-'.uniqid('', true);
    mkdir($directory.'/dich-la-thu-muc', 0777, true);

    try {
        expect(fn () => (new SimpleXlsxWorkbook)->write(
            [['name' => 'sheet1', 'rows' => [['a']]]],
            $directory.'/dich-la-thu-muc'
        ))->toThrow(XlsxWorkbookException::class, 'Không thể tạo file Excel.');
    } finally {
        @rmdir($directory.'/dich-la-thu-muc');
        @rmdir($directory);
    }
});

it('không bao giờ nổ Error class-not-found ở các nhánh lỗi', function () {
    // Chốt trực diện chính con bug: trước bản vá, đây là `Error`, không phải `Exception`.
    $path = makeTempXlsxPath('not-error');
    file_put_contents($path, 'rac');

    try {
        (new SimpleXlsxWorkbook)->read($path);
        $thrown = null;
    } catch (Throwable $exception) {
        $thrown = $exception;
    } finally {
        @unlink($path);
    }

    expect($thrown)->not->toBeNull('Nhánh lỗi phải ném ra thứ gì đó.')
        ->and($thrown)->not->toBeInstanceOf(Error::class, 'Vẫn đang nổ Error — class exception lại biến mất.')
        ->and($thrown)->toBeInstanceOf(Exception::class)
        ->and($thrown)->toBeInstanceOf(XlsxWorkbookException::class);
});

it('cho phép controller bắt một nhánh cha mà vẫn tóm được lỗi nghiệp vụ', function (string $domainException) {
    // Đây là hợp đồng khiến `catch (XlsxWorkbookException)` ở ProductController/DiscountController
    // vừa bắt được lỗi hạ tầng (SimpleXlsxWorkbook ném class cha) vừa bắt được lỗi nghiệp vụ.
    // Gãy kế thừa này thì lỗi file sai dữ liệu rơi xuống `catch (Throwable)` và mất `errors`.
    $exception = new $domainException('File import chưa đúng dữ liệu.', ['Dòng 2: thiếu mã sản phẩm.']);

    expect($exception)->toBeInstanceOf(XlsxWorkbookException::class)
        ->and($exception)->toBeInstanceOf(RuntimeException::class)
        ->and($exception->errors())->toBe(['Dòng 2: thiếu mã sản phẩm.']);
})->with([
    ProductWorkbookException::class,
    DiscountWorkbookException::class,
]);
