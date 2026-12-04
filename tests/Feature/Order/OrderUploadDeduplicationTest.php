<?php

use App\Models\User;
use App\Services\Upload\OrderImageUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Khử trùng lặp ảnh tải lên theo NỘI DUNG.
 *
 * Quét đĩa VPS 09/09/2026: thư mục nháp giữ 26,77 GB ảnh gốc thì 14,55 GB (2.044
 * file) là bản y hệt từng byte — có tấm tới 17 bản. Nguyên nhân: `store()` chỉ so
 * TÊN file, gặp trùng thì đặt `_1`, `_2`… rồi ghi thêm một bản đầy đủ. Frontend tải
 * lên mỗi ô album một lần, nên khách xếp cùng một tấm vào 10 trang là 10 bản gốc.
 *
 * So theo tên KHÔNG đủ: cùng một tấm còn vào dưới tên gốc khác hẳn (`20x25_4.jpg`
 * và `333331596_1.jpg` cùng md5), nên khoá phải là vân tay nội dung.
 *
 * ⚠️ 11/09/2026: khử trùng ở ĐĨA, KHÔNG ở ĐƯỜNG DẪN. Bản 09/09 trả lại chung một
 * đường dẫn cho ảnh trùng, mà ô tải ảnh của cả hai frontend gộp URL trùng ⇒ admin tải
 * đủ 10 tờ album cho shop ROMANTIC (5 tấm trùng nội dung 5 tấm kia) thì form báo
 * "5/10 tờ — còn thiếu 5 tờ", không gửi được đơn. Nay mỗi lượt tải có đường dẫn
 * riêng, cùng trỏ một inode (liên kết cứng) — nên "số bản trên đĩa" phải đếm INODE;
 * đếm tên file là đếm liên kết.
 */
function dedupCustomer(): User
{
    $user = User::query()->create([
        'name' => 'Khach dedup',
        'username' => 'dedup-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0918000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    return $user->fresh();
}

/**
 * Ảnh JPEG thật (Intervention phải giải mã được để dựng preview), nội dung quyết
 * định bởi `$seed` nên hai seed khác nhau = hai tấm ảnh khác nhau.
 */
function dedupImage(string $name, int $seed): UploadedFile
{
    $image = imagecreatetruecolor(40, 40);
    imagefill($image, 0, 0, imagecolorallocate($image, $seed % 255, ($seed * 7) % 255, ($seed * 13) % 255));

    $tmp = tempnam(sys_get_temp_dir(), 'dedup').'.jpg';
    imagejpeg($image, $tmp, 90);
    imagedestroy($image);

    return new UploadedFile($tmp, $name, 'image/jpeg', null, true);
}

/** Đếm TÊN ảnh gốc (không tính `_preview.webp`) trên disk public — mỗi liên kết một tên. */
function dedupOriginalCount(): int
{
    $files = Storage::disk('public')->allFiles();

    return count(array_filter($files, static fn (string $f): bool => ! str_ends_with($f, '_preview.webp')));
}

/** Đếm bản gốc THẬT SỰ nằm trên đĩa: các liên kết cứng cùng inode chỉ tính một. */
function dedupOriginalInodes(): int
{
    $disk = Storage::disk('public');
    $inodes = [];

    foreach ($disk->allFiles() as $file) {
        if (str_ends_with($file, '_preview.webp')) {
            continue;
        }

        $inodes[fileinode($disk->path($file))] = true;
    }

    return count($inodes);
}

/** `/storage/a/b.jpg` → `a/b.jpg` (đường dẫn trên disk public). */
function dedupRelative(string $url): string
{
    return ltrim(substr($url, strlen('/storage/')), '/');
}

it('tai len cung mot tam anh nhieu lan: moi lan mot duong dan RIENG, dia chi giu MOT ban', function () {
    Storage::fake('public');

    $service = app(OrderImageUploadService::class);
    $owner = dedupCustomer();

    $first = $service->store(dedupImage('anh_cuoi.jpg', 11), $owner, 'orders', null, $reusedFirst);
    $second = $service->store(dedupImage('anh_cuoi.jpg', 11), $owner, 'orders', null, $reusedSecond);

    $disk = Storage::disk('public');

    // Mỗi thẻ trên form là một tờ ⇒ hai đường dẫn khác nhau, nhưng cùng một inode.
    expect($second)->not->toBe($first)
        ->and($first)->toEndWith('_preview.webp')
        ->and($second)->toEndWith('_preview.webp')
        ->and($reusedFirst)->toBeFalse()
        ->and($reusedSecond)->toBeTrue()
        ->and(dedupOriginalCount())->toBe(2)
        ->and(dedupOriginalInodes())->toBe(1)
        ->and(fileinode($disk->path($second)))->toBe(fileinode($disk->path($first)));
});

it('nhan ra anh trung ke ca khi ten file goc khac han', function () {
    Storage::fake('public');

    $service = app(OrderImageUploadService::class);
    $owner = dedupCustomer();

    // Đúng ca đã thấy trên đĩa production: cùng md5, hai tên hoàn toàn khác nhau.
    $first = $service->store(dedupImage('20x25_4.jpg', 23), $owner, 'orders');
    $second = $service->store(dedupImage('333331596_1.jpg', 23), $owner, 'orders', null, $reused);

    // Lượt hai mang TÊN CỦA CHÍNH NÓ — `sortImagesByOriginalName()` đánh số tờ theo tên
    // này; dùng chung tên lượt đầu là tờ trùng bị kéo dồn lên cạnh tờ kia.
    expect($second)->not->toBe($first)
        ->and(basename($second))->toStartWith('333331596_1_')
        ->and($reused)->toBeTrue()
        ->and(dedupOriginalInodes())->toBe(1);
});

it('van giu rieng hai tam anh KHAC nhau du trung ten file', function () {
    Storage::fake('public');

    $service = app(OrderImageUploadService::class);
    $owner = dedupCustomer();

    // Bảo vệ mục đích ban đầu của vòng lặp `_1`, `_2`: trùng tên mà khác nội dung
    // thì tuyệt đối không được ghi đè lên nhau.
    $first = $service->store(dedupImage('anh.jpg', 31), $owner, 'orders');
    $second = $service->store(dedupImage('anh.jpg', 77), $owner, 'orders');

    expect($second)->not->toBe($first)
        ->and(dedupOriginalCount())->toBe(2)
        ->and(dedupOriginalInodes())->toBe(2);
});

it('endpoint upload cua khach tra URL RIENG cho moi lan tai anh trung', function () {
    Storage::fake('public');

    Sanctum::actingAs(dedupCustomer());

    $first = test()->postJson('/api/v1/user/upload', [
        'file' => dedupImage('bia.jpg', 41),
        'folder' => 'orders',
    ]);
    $second = test()->postJson('/api/v1/user/upload', [
        'file' => dedupImage('bia.jpg', 41),
        'folder' => 'orders',
    ]);

    $first->assertOk()->assertJsonPath('status', true);
    $second->assertOk()->assertJsonPath('status', true);

    // `result` là CHUỖI URL trần — hợp đồng này frontend đang dựa vào, đừng đổi.
    // URL phải KHÁC nhau: `buildUploadedUrls` của form gộp URL trùng làm một tờ.
    expect($second->json('result'))->toBeString()
        ->and($second->json('result'))->not->toBe($first->json('result'))
        ->and(dedupOriginalInodes())->toBe(1);
});

it('album 10 to co 5 tam trung noi dung van ra DU 10 duong dan (ca 11/09)', function () {
    Storage::fake('public');

    $service = app(OrderImageUploadService::class);
    $owner = dedupCustomer();

    // Tái hiện đơn admin tạo hộ shop ROMANTIC: tờ 6..10 là bản chép y hệt từng byte
    // của tờ 1..5, chỉ khác tên. Bản 09/09 trả về 5 đường dẫn ⇒ form báo "5/10 tờ".
    $paths = [];
    for ($page = 1; $page <= 10; $page++) {
        $seed = 100 + (($page - 1) % 5);
        $paths[] = $service->store(dedupImage(sprintf('trang-%02d.jpg', $page), $seed), $owner, 'orders');
    }

    expect(array_unique($paths))->toHaveCount(10)
        ->and(dedupOriginalInodes())->toBe(5);
});

it('go mot the anh trung khong xoa mat anh cua the kia', function () {
    Storage::fake('public');

    Sanctum::actingAs(dedupCustomer());

    $first = test()->postJson('/api/v1/user/upload', [
        'file' => dedupImage('a.jpg', 51),
        'folder' => 'orders',
    ])->json('result');
    $second = test()->postJson('/api/v1/user/upload', [
        'file' => dedupImage('b.jpg', 51),
        'folder' => 'orders',
    ])->json('result');

    // Khách bấm X trên thẻ đầu ⇒ app gọi DELETE với đường dẫn preview của thẻ đó.
    test()->deleteJson('/api/v1/user/upload', ['path' => $first])->assertOk();

    $disk = Storage::disk('public');

    // Bản 09/09 dùng chung một file ⇒ xoá thẻ này là thẻ kia trỏ vào file đã chết,
    // tạo đơn báo "ảnh không còn trên máy chủ".
    $disk->assertMissing(dedupRelative($first));
    $disk->assertExists(dedupRelative($second));
    expect(dedupOriginalInodes())->toBe(1);
});

it('ban dau bi don di van nhan ra trung qua lien ket con lai', function () {
    Storage::fake('public');

    $service = app(OrderImageUploadService::class);
    $owner = dedupCustomer();
    $disk = Storage::disk('public');

    $first = $service->store(dedupImage('anh.jpg', 61), $owner, 'orders');
    $second = $service->store(dedupImage('anh.jpg', 61), $owner, 'orders');

    // Trùng cả tên lẫn nội dung ⇒ số đếm chen TRƯỚC vân tay, `_{vân tay}.` vẫn sát đuôi.
    expect(basename($second))->toMatch('/^anh_1_[0-9a-f]{12}_preview\.webp$/');

    // Dọn cặp đầu như `purgeConsumedDraftSources()` sau khi một đơn tạo xong.
    $firstBase = substr(basename($first), 0, -strlen('_preview.webp'));
    $disk->delete([$first, dirname($first).'/'.$firstBase.'.jpg']);

    $third = $service->store(dedupImage('khac.jpg', 61), $owner, 'orders', null, $reused);

    expect($reused)->toBeTrue()
        ->and(fileinode($disk->path($third)))->toBe(fileinode($disk->path($second)))
        ->and(dedupOriginalInodes())->toBe(1);
});

it('he tep khong cho lien ket cung thi luu ban rieng, van duong dan rieng', function () {
    Storage::fake('public');

    $service = new class extends OrderImageUploadService
    {
        protected function hardLink(string $from, string $to): bool
        {
            return false;
        }
    };
    $owner = dedupCustomer();

    $first = $service->store(dedupImage('anh.jpg', 71), $owner, 'orders');
    $second = $service->store(dedupImage('anh.jpg', 71), $owner, 'orders', null, $reused);

    // Tốn thêm một bản như trước 09/09, nhưng tuyệt đối không trả chung đường dẫn
    // và không ghi đè lên file của lượt đầu.
    expect($second)->not->toBe($first)
        ->and($second)->toEndWith('_preview.webp')
        ->and($reused)->toBeFalse()
        ->and(Storage::disk('public')->exists($first))->toBeTrue()
        ->and(Storage::disk('public')->exists($second))->toBeTrue()
        ->and(dedupOriginalInodes())->toBe(2);
});
