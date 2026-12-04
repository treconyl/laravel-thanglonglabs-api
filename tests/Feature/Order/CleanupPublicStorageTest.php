<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('cleans up public storage according to new rules', function () {
    Storage::fake('public');

    // Define paths
    // Previews (webp)
    $recentPreview = '2026/05/31/guest/ODTEST-01/test_preview.webp';
    $oldPreview = '2026/04/01/guest/ODTEST-01/old_preview.webp'; // > 62 days old

    // Order originals (starts with MonthYear folder like '2026/05' or contains 'ODTEST')
    $recentOrderOriginal = '2026/05/31/guest/ODTEST-01/test.jpg';
    $oldOrderOriginal = '2026/05/25/guest/ODTEST-01/old.jpg'; // > 24h old

    // Draft uploads
    $recentDraft = 'guest/uploads/2026/05/31/draft.jpg';
    // Ảnh nháp 2h: TRƯỚC 2026-08-20 bị xoá theo mốc 1h. Giờ ảnh có mốc riêng 48h
    // vì ảnh >50MP không có `_preview.webp` để guard hasSiblingPreview() giữ lại.
    $oldDraft = 'guest/uploads/2026/05/30/old_draft.jpg'; // 2h — trong hạn 48h
    $ancientDraft = 'guest/uploads/2026/05/20/ancient_draft.jpg'; // 3 ngày — quá hạn 48h
    $oldJunk = 'guest/uploads/2026/05/30/notes.txt'; // không phải ảnh → vẫn theo mốc 1h

    // Protected folder
    $protectedFile = '11_frames_representatives/frame.jpg';

    // Put files
    Storage::disk('public')->put($recentPreview, 'content');
    Storage::disk('public')->put($oldPreview, 'content');
    Storage::disk('public')->put($recentOrderOriginal, 'content');
    Storage::disk('public')->put($oldOrderOriginal, 'content');
    Storage::disk('public')->put($recentDraft, 'content');
    Storage::disk('public')->put($oldDraft, 'content');
    Storage::disk('public')->put($ancientDraft, 'content');
    Storage::disk('public')->put($oldJunk, 'content');
    Storage::disk('public')->put($protectedFile, 'content');

    // Manually modify file timestamps using touch
    $disk = Storage::disk('public');

    touch($disk->path($recentPreview), now()->getTimestamp());
    touch($disk->path($oldPreview), now()->subDays(63)->getTimestamp());

    touch($disk->path($recentOrderOriginal), now()->getTimestamp());
    touch($disk->path($oldOrderOriginal), now()->subDays(3)->getTimestamp());

    touch($disk->path($recentDraft), now()->getTimestamp());
    touch($disk->path($oldDraft), now()->subHours(2)->getTimestamp());
    touch($disk->path($ancientDraft), now()->subDays(3)->getTimestamp());
    touch($disk->path($oldJunk), now()->subHours(2)->getTimestamp());
    touch($disk->path($protectedFile), now()->subHours(24)->getTimestamp());

    // Run command
    $this->artisan('storage:cleanup-public --hours=1')
        ->assertExitCode(0);

    // Verify what is kept and what is deleted
    expect($disk->exists($recentPreview))->toBeTrue();        // Kept (recent preview < 62 days)
    expect($disk->exists($oldPreview))->toBeFalse();          // Deleted (old preview > 62 days)

    expect($disk->exists($recentOrderOriginal))->toBeTrue();  // Kept (recent order file < 24h)
    expect($disk->exists($oldOrderOriginal))->toBeFalse();    // Deleted (old order file > 24h)

    expect($disk->exists($recentDraft))->toBeTrue();          // Kept (recent draft < 1h)
    expect($disk->exists($oldDraft))->toBeFalse();            // Xoá: ảnh nháp quá 1h (chốt 09/09/2026)
    expect($disk->exists($ancientDraft))->toBeFalse();        // Xoá: ảnh nháp quá 1h
    expect($disk->exists($oldJunk))->toBeFalse();             // Xoá: không phải ảnh, vẫn mốc 1h

    expect($disk->exists($protectedFile))->toBeTrue();        // Kept (protected directory)
});

it('giữ nguyên tài sản catalog admin dù cũ (không có _preview.webp đi kèm)', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    // Ảnh khung/sản phẩm/bài viết của admin: không phải preview, không phải order
    // file, không có _preview.webp sibling -> trước đây rơi vào nhánh "draft" và
    // bị xoá sau 1h. Prefix "admin/" phải được bảo vệ.
    $adminFrame = 'admin/frame_types/July2026/17/vien_bac.png';
    $adminProduct = 'admin/products/July2026/17/anh_sp.jpg';
    $adminPost = 'admin/posts/July2026/17/bai_viet.jpg';

    $disk->put($adminFrame, 'content');
    $disk->put($adminProduct, 'content');
    $disk->put($adminPost, 'content');

    // Đặt mtime cũ hơn nhiều so với ngưỡng 1h.
    touch($disk->path($adminFrame), now()->subDays(10)->getTimestamp());
    touch($disk->path($adminProduct), now()->subDays(10)->getTimestamp());
    touch($disk->path($adminPost), now()->subDays(10)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($adminFrame))->toBeTrue();
    expect($disk->exists($adminProduct))->toBeTrue();
    expect($disk->exists($adminPost))->toBeTrue();
});

/*
 * Mốc giữ hiện hành (mặc định của lệnh = lịch chạy trong routes/console.php):
 * preview + ảnh đơn đã xong 62 ngày (2 tháng), ảnh gốc full-res 24h.
 */
it('giữ preview 62 ngày: xoá preview cũ hơn 62 ngày, giữ preview mới hơn', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    $keep3d = '2026/07/19/guest/ODKEEP-01/a_preview.webp';   // 61 ngày < 62 → giữ
    $del5d = '2026/07/14/guest/ODDEL-01/b_preview.webp';     // 63 ngày > 62 → xoá
    // Ảnh hiển thị >50MP (không phải _preview.webp) trong thư mục order item cũng theo mốc preview.
    $del5dBig = 'guest/ABCDEF-15/big_c.jpg';

    $disk->put($keep3d, 'x');
    $disk->put($del5d, 'x');
    $disk->put($del5dBig, 'x');

    touch($disk->path($keep3d), now()->subDays(61)->getTimestamp());
    touch($disk->path($del5d), now()->subDays(63)->getTimestamp());
    touch($disk->path($del5dBig), now()->subDays(63)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($keep3d))->toBeTrue();      // < 62 ngày → giữ
    expect($disk->exists($del5d))->toBeFalse();      // > 62 ngày → xoá
    expect($disk->exists($del5dBig))->toBeFalse();   // ảnh hiển thị > 62 ngày → xoá
});

it('cho phép chỉnh mốc preview qua --preview-days', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    $preview = '2026/07/14/guest/ODDEL-01/b_preview.webp';
    $disk->put($preview, 'x');
    // 63 ngày: mặc định 62 sẽ xoá, nới lên 90 thì phải còn.
    touch($disk->path($preview), now()->subDays(63)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1 --preview-days=90')->assertExitCode(0);

    expect($disk->exists($preview))->toBeTrue();
});

it('duyệt đệ quy được thư mục tên Unicode có khoảng trắng và không chết giữa chừng', function () {
    // Regression cho lỗi prod 24/07: thư mục người dùng "ĐÔNG NGÔ HẢI DƯƠNG"
    // khiến allFiles() ném UnableToListContents (khi bị xoá song song) làm lệnh
    // exit 1. Listing resilient phải: (1) vẫn tìm & xoá file cũ nằm sâu trong thư
    // mục Unicode, (2) không làm hỏng cả lệnh.
    Storage::fake('public');
    $disk = Storage::disk('public');

    $unicodeDraft = 'ĐÔNG NGÔ HẢI DƯƠNG/uploads/July2026/24/anh cũ.jpg';
    $otherOldDraft = 'guest/uploads/July2026/24/other_old.jpg';

    $disk->put($unicodeDraft, 'content');
    $disk->put($otherOldDraft, 'content');

    // 4 ngày: quá cả mốc 48h dành cho ảnh nháp, nên chắc chắn phải bị xoá —
    // bài test này soi khả năng DUYỆT tới file, không phải mốc thời gian.
    touch($disk->path($unicodeDraft), now()->subDays(4)->getTimestamp());
    touch($disk->path($otherOldDraft), now()->subDays(4)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    // File cũ trong thư mục Unicode vẫn được duyệt tới và xoá như mọi thư mục khác.
    expect($disk->exists($unicodeDraft))->toBeFalse();
    expect($disk->exists($otherOldDraft))->toBeFalse();
});

/**
 * Mốc ảnh nháp đi một vòng: 1h → 48h (2026-08-20, vì ảnh gốc bị dọn trước khi khách
 * kịp chốt đơn nên xưởng nhận bản preview) → **1h lại** (chốt 09/09/2026).
 *
 * Lần này 1h an toàn hơn lần trước nhờ đổi cách xoá: ảnh gốc và `_preview.webp` bị
 * dọn CÙNG LÚC. Khách chốt đơn muộn sẽ vấp `buildMissingImageFilesErrors()` và nhận
 * 422 "tải lại ảnh" — thay vì đơn vẫn ra đời với `original_images = null` rồi máy
 * upscale in từ bản 1600px mà không ai biết.
 */
it('xoá cả ảnh gốc lẫn preview của nháp sau 1h', function () {
    Storage::fake('public');

    $disk = Storage::disk('public');

    $fresh = 'SHOP TEST/orders/August2026/20/moi_tai.jpg';
    $freshPreview = 'SHOP TEST/orders/August2026/20/moi_tai_preview.webp';
    $stale = 'SHOP TEST/orders/August2026/20/qua_han.jpg';
    $stalePreview = 'SHOP TEST/orders/August2026/20/qua_han_preview.webp';

    foreach ([$fresh, $freshPreview, $stale, $stalePreview] as $path) {
        $disk->put($path, 'content');
    }

    touch($disk->path($fresh), now()->subMinutes(30)->getTimestamp());
    touch($disk->path($freshPreview), now()->subMinutes(30)->getTimestamp());
    touch($disk->path($stale), now()->subHours(3)->getTimestamp());
    touch($disk->path($stalePreview), now()->subHours(3)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($fresh))->toBeTrue()
        ->and($disk->exists($freshPreview))->toBeTrue()
        // Quan trọng nhất: preview PHẢI đi cùng ảnh gốc. Giữ preview lại là khách
        // vẫn thấy ảnh trên form, bấm tạo đơn vẫn lọt, rồi xưởng in bản 1600px.
        ->and($disk->exists($stale))->toBeFalse()
        ->and($disk->exists($stalePreview))->toBeFalse();
});

it('ảnh nháp >50MP (không có preview) cũng đi theo mốc 1h', function () {
    Storage::fake('public');

    $disk = Storage::disk('public');

    // >50MP bị bỏ qua khâu sinh preview (OrderImageUploadService::MAX_PREVIEW_PIXELS)
    // nên nằm trơ một mình — vẫn là ảnh nháp, không có ngoại lệ.
    $hugePhoto = 'SHOP TEST/orders/August2026/20/dsc06717.jpg';

    $disk->put($hugePhoto, 'content');
    touch($disk->path($hugePhoto), now()->subHours(5)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($hugePhoto))->toBeFalse();
});

it('KHÔNG nhầm ảnh trong thư mục ĐƠN thành ảnh nháp', function () {
    Storage::fake('public');

    $disk = Storage::disk('public');

    // Thư mục đơn dạng cũ: segment đầu là năm, không phải {Tháng}{Năm}. Nhận nhầm
    // thành nháp là xoá mất ảnh đơn sau 1 giờ.
    $orderPreview = '2026/07/19/guest/ODKEEP-01/a_preview.webp';
    $orderBigDisplay = 'guest/ABCDEF-15/big_c.jpg';

    $disk->put($orderPreview, 'x');
    $disk->put($orderBigDisplay, 'x');

    touch($disk->path($orderPreview), now()->subHours(5)->getTimestamp());
    touch($disk->path($orderBigDisplay), now()->subHours(5)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    // Cả hai quá 1h nhưng nằm trong thư mục hạng mục đơn → đi theo mốc preview 62 ngày.
    expect($disk->exists($orderPreview))->toBeTrue()
        ->and($disk->exists($orderBigDisplay))->toBeTrue();
});

it('cho phép chỉnh hạn giữ ảnh nháp qua --draft-image-hours', function () {
    Storage::fake('public');

    $disk = Storage::disk('public');
    $photo = 'SHOP TEST/orders/August2026/20/dsc06717.jpg';

    $disk->put($photo, 'content');
    touch($disk->path($photo), now()->subHours(5)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1 --draft-image-hours=2')->assertExitCode(0);

    expect($disk->exists($photo))->toBeFalse();
});

/**
 * Ảnh của một đơn CÒN TRA ĐƯỢC trong DB thì số phận do đơn quyết định, không do
 * tuổi file. Trước đây luật dọn dẹp không đọc bảng `orders` một dòng nào: đơn kẹt
 * quá hạn là mất ảnh giữa chừng, phải đi xin khách gửi lại.
 */
function seedCleanupOrder(string $code, string $status, int $daysAgo, int $hoursAgo = 0): Order
{
    Bus::fake();

    $owner = User::query()->create([
        'name' => 'Chu don '.$code,
        'username' => 'cleanup-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0921000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'email_verified_at' => now(),
    ]);

    $order = Order::query()->create([
        'code' => $code,
        'user_id' => $owner->id,
        'status' => $status,
        'sort_order' => 1,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'customer_name' => $owner->name,
        'customer_phone' => $owner->phone,
        'shop_name' => 'Shop Test',
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901111111',
        'delivery_address' => '123 Test Street',
        'rush' => false,
        'color_test' => false,
        'split_delivery' => false,
    ]);

    // `created_at` do timestamps tự đặt, phải ép lại sau khi tạo.
    $order->forceFill(['created_at' => now()->subDays($daysAgo)->subHours($hoursAgo)])->saveQuietly();

    return $order->fresh();
}

it('giữ ảnh của đơn chưa giao xong dù file đã rất cũ', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    seedCleanupOrder('2600KE', Order::STATUS_IN_PRODUCTION, 40);

    $original = 'August2026/01/shop/2600KE/2600KE-01/60x90_q2_001.jpg';
    $preview = 'August2026/01/shop/2600KE/2600KE-01/60x90_q2_001_preview.webp';

    $disk->put($original, 'content');
    $disk->put($preview, 'content');
    touch($disk->path($original), now()->subDays(40)->getTimestamp());
    touch($disk->path($preview), now()->subDays(40)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($original))->toBeTrue()
        ->and($disk->exists($preview))->toBeTrue();
});

it('xoá ảnh của đơn đã giao khi quá hạn tính từ ngày TẠO ĐƠN', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    seedCleanupOrder('2600KF', Order::STATUS_DELIVERED, 63);

    $original = 'August2026/10/shop/2600KF/2600KF-01/60x90_q2_001.jpg';
    $disk->put($original, 'content');
    // File mới tinh — nếu vẫn đếm theo tuổi FILE thì nó sẽ được giữ.
    touch($disk->path($original), now()->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($original))->toBeFalse();
});

it('giữ ảnh đơn đã giao còn trong hạn dù file mang mtime cũ', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    // Đơn tạo 2 tiếng trước: cả ảnh gốc (< 24h) lẫn preview (< 62 ngày) đều còn trong hạn.
    // mtime cũ 40 ngày ở đây là bẫy — luật phải đếm từ `orders.created_at`.
    seedCleanupOrder('2600KG', Order::STATUS_DELIVERED, 0, 2);

    $original = 'August2026/18/shop/2600KG/2600KG-01/60x90_q2_001.jpg';
    $preview = 'August2026/18/shop/2600KG/2600KG-01/60x90_q2_001_preview.webp';

    $disk->put($original, 'content');
    $disk->put($preview, 'content');
    touch($disk->path($original), now()->subDays(40)->getTimestamp());
    touch($disk->path($preview), now()->subDays(40)->getTimestamp());

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($original))->toBeTrue()
        ->and($disk->exists($preview))->toBeTrue();
});

it('xoá ảnh gốc của đơn đã xong sau 24 tiếng, giữ preview', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    // Mốc giữ ảnh gốc: 48h → 6h (09/09/2026) → nay 24h (lịch routes/console.php): bản
    // thật đã nằm ở ổ máy upscale dưới xưởng, bản trên VPS chỉ phòng khi gửi xuống hỏng.
    seedCleanupOrder('2600H6', Order::STATUS_DELIVERED, 1, 2);

    $original = 'September2026/09/shop/2600H6/2600H6-01/60x90_q2_001.jpg';
    $preview = 'September2026/09/shop/2600H6/2600H6-01/60x90_q2_001_preview.webp';

    $disk->put($original, 'content');
    $disk->put($preview, 'content');

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($original))->toBeFalse()
        // Preview vẫn phải sống tới mốc 62 ngày — admin/khách còn xem lại đơn.
        ->and($disk->exists($preview))->toBeTrue();
});

it('KHÔNG xoá ảnh gốc quá 24 tiếng khi đơn chưa chuyển xuống xưởng', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    // Ảnh gốc chỉ "hết vai trò" khi đơn đã giao xuống xưởng (`ai_dispatched_at`) hoặc
    // đã vào `printing` trở đi (CleanupPublicStorage::orderRetentionMap). Đơn còn ở
    // `created` chưa dispatch thì ảnh gốc phải giữ, dù bao lâu — xoá là phải xin lại khách.
    seedCleanupOrder('2600H7', Order::STATUS_CREATED, 3);

    $original = 'September2026/06/shop/2600H7/2600H7-01/60x90_q2_001.jpg';
    $preview = 'September2026/06/shop/2600H7/2600H7-01/60x90_q2_001_preview.webp';

    $disk->put($original, 'content');
    $disk->put($preview, 'content');

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($original))->toBeTrue();
});

it('--original-hours chỉnh được mốc, --original-days vẫn chạy như tên cũ', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    seedCleanupOrder('2600H8', Order::STATUS_DELIVERED, 1, 6);

    $original = 'September2026/09/shop/2600H8/2600H8-01/60x90_q2_001.jpg';
    $preview = 'September2026/09/shop/2600H8/2600H8-01/60x90_q2_001_preview.webp';

    $disk->put($original, 'content');
    $disk->put($preview, 'content');

    // Nới lên 48h thì ảnh gốc 30 tiếng tuổi phải còn.
    $this->artisan('storage:cleanup-public --hours=1 --original-hours=48')->assertExitCode(0);
    expect($disk->exists($original))->toBeTrue();

    // Tên cũ `--original-days` vẫn phải hiểu được, quy ra giờ.
    $this->artisan('storage:cleanup-public --hours=1 --original-days=2')->assertExitCode(0);
    expect($disk->exists($original))->toBeTrue();

    // Về mặc định 24h thì đi.
    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);
    expect($disk->exists($original))->toBeFalse();
});

it('xoá preview của đơn đã giao khi quá mốc 62 ngày dù ảnh gốc đã đi trước', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    seedCleanupOrder('2600KK', Order::STATUS_DELIVERED, 63);

    $original = 'August2026/26/shop/2600KK/2600KK-01/60x90_q2_001.jpg';
    $preview = 'August2026/26/shop/2600KK/2600KK-01/60x90_q2_001_preview.webp';

    $disk->put($original, 'content');
    $disk->put($preview, 'content');

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($original))->toBeFalse()
        ->and($disk->exists($preview))->toBeFalse();
});

it('xoá ảnh gốc của đơn đã sản xuất xong sau 48h nhưng giữ lại preview', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    // Đơn `produced`: xưởng đã in và đóng gói xong, ảnh gốc hết vai trò.
    // Luật cũ giữ vô thời hạn vì đơn chưa `delivered` — đó là chỗ đĩa bị đầy.
    seedCleanupOrder('2600KH', Order::STATUS_PRODUCED, 4);

    $original = 'August2026/27/shop/2600KH/2600KH-01/60x90_q2_001.jpg';
    $preview = 'August2026/27/shop/2600KH/2600KH-01/60x90_q2_001_preview.webp';

    $disk->put($original, 'content');
    $disk->put($preview, 'content');

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($original))->toBeFalse()
        ->and($disk->exists($preview))->toBeTrue();
});

it('giữ ảnh gốc của đơn CHƯA in xong dù đã quá mốc 48h', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    // `printing` = chưa in xong. Xoá ảnh gốc ở đây là phải đi xin khách gửi lại,
    // nên mốc 3 ngày phải kẹp theo TRẠNG THÁI chứ không thuần theo lịch.
    seedCleanupOrder('2600KI', Order::STATUS_PRINTING, 6);

    $original = 'August2026/25/shop/2600KI/2600KI-01/60x90_q2_001.jpg';
    $disk->put($original, 'content');

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($original))->toBeTrue();
});

it('cho phép chỉnh mốc xoá ảnh gốc qua --original-days', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    seedCleanupOrder('2600KJ', Order::STATUS_PRODUCED, 4);

    $original = 'August2026/27/shop/2600KJ/2600KJ-01/60x90_q2_001.jpg';
    $disk->put($original, 'content');

    $this->artisan('storage:cleanup-public --hours=1 --original-days=7')->assertExitCode(0);

    expect($disk->exists($original))->toBeTrue();
});

/**
 * Ảnh > 50MP bị bỏ qua khâu sinh preview (OrderImageUploadService::MAX_PREVIEW_PIXELS,
 * tránh PHP OOM) nên thư mục hạng mục chỉ có ĐÚNG MỘT file: nó vừa là ảnh hiển thị cho
 * admin/khách, vừa là nguồn cho máy upscale.
 *
 * Nhánh xoá ảnh gốc ở mốc 48h (thêm 31/08, commit 4ddbd77) cuốn luôn file đơn độc đó
 * vào — mất bản xem lại sớm 2 ngày mà không còn bản nào khác để dựng lại. Nhánh đơn mồ
 * côi (`$order === null`) đã né đúng tình huống này từ trước; guard chỉ bị sót ở nhánh
 * đơn còn tra được trong DB.
 */
it('giữ ảnh gốc đơn độc (>50MP, không có preview) của đơn đã sản xuất xong quá 48h', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    seedCleanupOrder('2600XK', Order::STATUS_PRODUCED, 4);

    // Không có `dsc06717_preview.webp` đi kèm → đây là bản DUY NHẤT của tấm ảnh.
    $lonePhoto = 'August2026/30/SHOP MAU C/2600XK/2600XK-02/dsc06717.jpg';
    $disk->put($lonePhoto, 'content');

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($disk->exists($lonePhoto))->toBeTrue();
});

it('vẫn xoá ảnh gốc CÓ preview đi kèm nằm chung thư mục với ảnh đơn độc', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    seedCleanupOrder('2600Y6', Order::STATUS_PRODUCED, 4);

    $directory = 'August2026/30/MIMOSA/2600Y6/2600Y6-04';
    $lonePhoto = $directory.'/dsc06717.jpg';                 // >50MP, không sinh được preview
    $normalPhoto = $directory.'/dsc00042.jpg';               // ảnh thường
    $normalPreview = $directory.'/dsc00042_preview.webp';

    $disk->put($lonePhoto, 'content');
    $disk->put($normalPhoto, 'content');
    $disk->put($normalPreview, 'content');

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    // Miễn trừ xét theo TỪNG FILE chứ không theo cả đơn: khoản chiếm 70 GB đĩa là
    // ảnh gốc thường, nó vẫn phải chết đúng mốc 48h.
    expect($disk->exists($lonePhoto))->toBeTrue()
        ->and($disk->exists($normalPhoto))->toBeFalse()
        ->and($disk->exists($normalPreview))->toBeTrue();
});

it('--original-days nới mốc cho ảnh gốc CÓ preview đi kèm', function () {
    Storage::fake('public');
    $disk = Storage::disk('public');

    seedCleanupOrder('2600WK', Order::STATUS_PRODUCED, 4);

    $original = 'August2026/30/shop/2600WK/2600WK-01/60x90_q2_001.jpg';
    $preview = 'August2026/30/shop/2600WK/2600WK-01/60x90_q2_001_preview.webp';

    $disk->put($original, 'content');
    $disk->put($preview, 'content');

    $this->artisan('storage:cleanup-public --hours=1 --original-days=7')->assertExitCode(0);

    expect($disk->exists($original))->toBeTrue();
});

/**
 * Regression cho lỗi prod 03/09: lệnh chết giữa chừng 3 lần (exit 1), cả 3 stack trace
 * đều dừng ở `deleteDirectory()` — lệnh này nằm HOÀN TOÀN ngoài try/catch, mà catch bên
 * trên lại chỉ bắt UnableToListContents.
 *
 * Bên trong Flysystem, deleteDirectory() duyệt lại cây thư mục
 * (listDirectoryRecursively → RecursiveDirectoryIterator, rồi SplFileInfo::getType()),
 * nên khi thư mục bị tiến trình khác xoá đúng lúc đang duyệt thì lỗi ném ra là
 * RuntimeException / UnexpectedValueException THÔ — không phải UnableToListContents,
 * cũng không phải UnableToDeleteDirectory (thứ duy nhất FilesystemAdapter nuốt hộ).
 *
 * Lệnh chết giữa chừng nghĩa là phần đĩa còn lại của lượt quét đó không ai dọn.
 */
it('không chết giữa chừng khi deleteDirectory vấp race thư mục biến mất', function () {
    $fake = Storage::fake('public');

    // Ảnh nháp quá hạn: bằng chứng vòng dọn FILE vẫn chạy trọn trước vòng dọn thư mục.
    $expiredDraft = 'guest/uploads/August2026/30/old_draft.jpg';
    $fake->put($expiredDraft, 'content');
    touch($fake->path($expiredDraft), now()->subDays(4)->getTimestamp());

    // Thư mục rỗng → chắc chắn lệnh sẽ gọi deleteDirectory() lên nó.
    $fake->makeDirectory('KHANH BAC NINH');

    $racyDisk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        /**
         * Mô phỏng đúng lỗi THÔ mà tầng SPL ném ra khi thư mục biến mất giữa lúc duyệt.
         */
        public function deleteDirectory($directory): bool
        {
            throw new RuntimeException('SplFileInfo::getType(): Lstat failed for '.$directory);
        }
    };

    Storage::set('public', $racyDisk);

    $this->artisan('storage:cleanup-public --hours=1')->assertExitCode(0);

    expect($fake->exists($expiredDraft))->toBeFalse();
});
