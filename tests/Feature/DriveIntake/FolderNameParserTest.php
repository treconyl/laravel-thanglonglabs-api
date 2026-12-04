<?php

use App\Services\DriveIntake\DTO\ParsedFolderName;
use App\Services\DriveIntake\FolderNameParser;
use Illuminate\Support\Str;

/**
 * PHẢI nằm ở tests/Feature/ — `tests/Pest.php:18-20` chỉ bind `Tests\TestCase` cho
 * thư mục Feature. Bộ test này không cần DB (parser thuần chuỗi) nhưng vẫn để ở đây
 * cho nhất quán với các bộ khác của luồng intake.
 */
function parseFolder(string $name): ParsedFolderName
{
    return (new FolderNameParser)->parse($name);
}

it('tách được size + số lượng của quy ước chuẩn', function () {
    // Số lượng BẮT BUỘC có ký hiệu (=N, xN, nhân N, sl N) — FolderNameParser bước 12.
    $parsed = parseFolder('60x90_Vien_=2');

    expect($parsed->widthCm)->toBe(60)
        ->and($parsed->heightCm)->toBe(90)
        ->and($parsed->quantity)->toBe(2)
        ->and($parsed->quantityExplicit)->toBeTrue()
        ->and($parsed->description)->toBe('Vien')
        ->and($parsed->raw)->toBe('60x90_Vien_=2');
});

it('không lấy số trần cuối tên làm số lượng khi thiếu ký hiệu =', function () {
    $parsed = parseFolder('60x90_Vien_2');

    expect($parsed->quantity)->toBe(1)
        ->and($parsed->quantityExplicit)->toBeFalse();
});

it('khoan dung với mọi kiểu khách gõ tay: hoa thường, dấu sao, dấu nhân, khoảng trắng', function (string $name) {
    // Khách gõ trên điện thoại. Bốn dạng này PHẢI cho ra cùng một kết quả, nếu không
    // thì "sai chính tả một dấu gạch" cũng đủ đẩy cả mục sang hàng chờ khách tự thêm.
    $parsed = parseFolder($name);

    expect($parsed->widthCm)->toBe(60)
        ->and($parsed->heightCm)->toBe(90)
        ->and($parsed->quantity)->toBe(2);
})->with(['60x90_Vien_=2', '60X90 Vien =2', '60*90-vien-=2', '60 x 90 viền = 2', '60×90_Vien_=2']);

it('bắt được size 9x12 — lý do dùng \d{1,3} thay vì \d{2,3} của web', function () {
    // Web (`CreateOrderPageClient.tsx:811`) dùng `\d{2,3}` nên trượt HẲN nhóm 9x12,
    // mà catalog production có sản phẩm active cỡ đó.
    $parsed = parseFolder('9x12_AL1');

    expect($parsed->widthCm)->toBe(9)
        ->and($parsed->heightCm)->toBe(12)
        ->and($parsed->quantity)->toBe(1)
        ->and($parsed->description)->toBe('AL1');
});

it('đọc được số tờ và KHÔNG ăn "15to" làm số lượng', function () {
    $parsed = parseFolder('Album 30x30 15to da10');

    expect($parsed->sheets)->toBe(15)
        ->and($parsed->colorNumber)->toBe(10)
        ->and($parsed->quantity)->toBe(1)
        ->and($parsed->quantityExplicit)->toBeFalse();
});

it('đọc số tờ ở mọi cách viết: 15t, 15T, 15to, 15tờ, 15 tờ, 15 TỜ', function (string $name) {
    // Chốt 12/09/2026 sau đơn 2601S9: luật cũ chỉ nhận 'to'/'tờ', mà '15T' lại chính là
    // cách viết trong MÃ SẢN PHẨM (AB2535-15T-TK) ⇒ ba mã 10T/15T/20T đồng điểm ⇒ cả mục
    // album rơi khỏi đơn.
    $parsed = parseFolder($name);

    expect($parsed->sheets)->toBe(15)
        ->and($parsed->quantity)->toBe(1)
        ->and($parsed->quantityExplicit)->toBeFalse();
})->with([
    'album 25x35 15t bia tk',
    'album 25X35 15T bia tk',
    'Album_25x35_15to',
    'Album 25x35 15tờ',
    'Album 25x35 15 tờ bìa tk',
    'ALBUM 25X35 15 TỜ',
    'album 25x35 -15 tờ-bìa tk',
]);

it('đọc đủ tên thư mục album của đơn 2601S9', function () {
    $parsed = parseFolder('album 25X35 15T bia tk');

    expect($parsed->widthCm)->toBe(25)
        ->and($parsed->heightCm)->toBe(35)
        ->and($parsed->sheets)->toBe(15)
        ->and($parsed->quantity)->toBe(1)
        ->and($parsed->isCoverFolder)->toBeFalse();
});

it('không đọc nhầm thành số tờ', function (string $name) {
    expect(parseFolder($name)->sheets)->toBeNull();
})->with([
    'T2 SAN NK1',           // chữ T đứng TRƯỚC số là mã sản phẩm
    '60x90 8k al5v',
    '60x90 2 tấm',          // 'tấm' không phải 'tờ'
    'album 25x35 15 trang',
    'Album 25x35 1015t',    // không cắt đuôi một số dài hơn
]);

it('đọc được màu da ở dạng gạch dưới — vá lỗi \b của web', function () {
    // Web (`:827`) dùng `\b` mà trong JS `_` LÀ ký tự `\w`, nên `\bda` không khớp
    // `_da10` — tức trượt đúng dạng phổ biến nhất của quy ước đặt tên.
    expect(parseFolder('album_30x30_15to_da10')->colorNumber)->toBe(10);
});

it('không nhầm số có số 0 đứng đầu thành số lượng', function () {
    // 'T01' là mã sản phẩm, không phải "1 bộ". Regex đòi `[1-9]` ở đầu.
    $parsed = parseFolder('T01_bo_khung');

    expect($parsed->quantity)->toBe(1)
        ->and($parsed->quantityExplicit)->toBeFalse();
});

it('ép số lượng vô lý về 1 và ghi note thay vì tin con số', function () {
    $parsed = parseFolder('Anh_le_=500');

    expect($parsed->quantity)->toBe(1)
        ->and($parsed->quantityExplicit)->toBeTrue()
        ->and($parsed->notes)->toContain(ParsedFolderName::NOTE_QUANTITY_OUT_OF_RANGE);
});

it('nhận số lượng ở đúng trần', function () {
    expect(parseFolder('Anh_le_=99')->quantity)->toBe(99);
});

it('không đoán bừa khi tên không mang thông tin gì', function () {
    $parsed = parseFolder('Anh_le');

    expect($parsed->widthCm)->toBeNull()
        ->and($parsed->heightCm)->toBeNull()
        ->and($parsed->quantity)->toBe(1)
        ->and($parsed->isCoverFolder)->toBeFalse();
});

it('nhận diện thư mục bìa album', function (string $name) {
    expect(FolderNameParser::isCoverFolder($name))->toBeTrue()
        ->and(parseFolder($name)->isCoverFolder)->toBeTrue()
        ->and(parseFolder($name)->quantity)->toBe(1);
})->with([
    'bia', 'bìa', 'BIA', 'cover', 'Covers', 'Ảnh bìa', 'anh_bia', 'BÌA ALBUM',
    // "tk"/"thiết kế"/"tke" cùng nghĩa với bìa: ảnh bìa thiết kế (chốt 12/09/2026).
    'tk', 'TK', 'tke', 'thiết kế', 'THIẾT KẾ', 'Thiet_ke', 'bìa thiết kế', 'Bìa TK', 'ảnh bìa tk',
    // "anbum"/"abum" là chữ album gõ nhầm trên điện thoại (chốt 12/09/2026).
    'bìa anbum', 'BIA ABUM', 'ảnh bìa tk anbum',
]);

it('không coi thư mục chỉ BẮT ĐẦU bằng "bia" là thư mục bìa', function () {
    expect(FolderNameParser::isCoverFolder('bia_dep'))->toBeFalse()
        ->and(parseFolder('bia_dep')->isCoverFolder)->toBeFalse();
});

it('không coi chính thư mục album mang chữ bìa là thư mục bìa', function (string $name) {
    // Chữ album chỉ được đứng SAU từ khoá bìa. Cho nó đứng trước là thư mục 'Album bia TK'
    // thành thư mục bìa, cả cuốn album thành ảnh bìa.
    expect(FolderNameParser::isCoverFolder($name))->toBeFalse();
})->with([
    'album', 'Album bia TK', 'album 25X35 15T bia tk', 'thiết kế 2', 'TK01',
    'anbum', 'Anbum bia TK', 'abum 25x35 15t bia tk',
]);

it('nhận "anbum", "abum" là chữ album', function () {
    expect(FolderNameParser::ALBUM_WORDS)->toContain('album', 'anbum', 'abum');
});

it('đọc đuôi tên bìa theo đúng danh sách ALBUM_WORDS', function (string $word) {
    // Một danh sách cho parser — kiểm luôn đuôi tên bìa
    // đọc từ danh sách đó chứ không phải một bản liệt kê tay thứ hai.
    expect(FolderNameParser::isCoverFolder('bia '.$word))->toBeTrue()
        ->and(FolderNameParser::isCoverFolder(strtoupper($word).' bia tk'))->toBeFalse()
        ->and(FolderNameParser::isCoverFolder($word))->toBeFalse();
})->with(FolderNameParser::ALBUM_WORDS);

it('xếp hạng tên file ảnh bìa: chữ bìa trước, chữ thiết kế sau', function (string $fileName, ?int $rank) {
    expect(FolderNameParser::coverFileRank($fileName))->toBe($rank);
})->with([
    ['bia tk 55x40.jpg', FolderNameParser::COVER_RANK_EXPLICIT],   // đúng file của đơn 2601S9
    ['BÌA.jpg', FolderNameParser::COVER_RANK_EXPLICIT],
    ['bia1.jpg', FolderNameParser::COVER_RANK_EXPLICIT],
    ['Cover-02.png', FolderNameParser::COVER_RANK_EXPLICIT],
    ['anh bia truoc.jpg', FolderNameParser::COVER_RANK_EXPLICIT],
    ['TK_0001.jpg', FolderNameParser::COVER_RANK_DESIGN],
    ['thiet ke.jpg', FolderNameParser::COVER_RANK_DESIGN],
    ['THIẾT KẾ 55x40.jpg', FolderNameParser::COVER_RANK_DESIGN],
    ['tke.png', FolderNameParser::COVER_RANK_DESIGN],
    ['A01.jpg', null],
    ['tobias.jpg', null],                                          // chứa 'bia' mà không phải bìa
    ['album.jpg', null],
    ['DSC_0001.jpg', null],
]);

it('giữ literal covers đúng chữ để URL ảnh bìa có segment /covers/', function () {
    // `OrderImageUploadService.php:65` chạy Str::slug($subfolder,'_'). Truyền 'bìa'
    // ra 'bia' → URL không chứa '/covers/' → `OrderCreationService.php:1039` không
    // nhận ra ảnh bìa → album thiếu bìa → buildMinimumImagesErrors() chặn đơn với
    // một thông báo không hề nhắc tới đường dẫn (cạm bẫy #3).
    expect(FolderNameParser::COVER_UPLOAD_SUBFOLDER)->toBe('covers')
        ->and(Str::slug(FolderNameParser::COVER_UPLOAD_SUBFOLDER, '_'))->toBe('covers');
});
