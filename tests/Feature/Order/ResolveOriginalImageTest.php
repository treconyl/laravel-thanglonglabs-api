<?php

use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Jobs\Order\SendOrderPushJob;
use App\Jobs\Order\StartOrderProcessingJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Support\ResolvesOriginalImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const RESOLVE_DIR = 'SHOP TEST/orders/August2026/20';

/**
 * Trait dùng method `protected`, nên bọc qua một lớp vô danh để gọi thẳng.
 */
function originalResolver(): object
{
    return new class
    {
        use ResolvesOriginalImage;

        public function resolve(string $previewPath): ?string
        {
            return $this->resolveOriginalPathFromPreview($previewPath);
        }
    };
}

/**
 * Khách tải `1.jpg` lần hai → `OrderImageUploadService::store()` dedupe thành
 * `1_1.jpg`. Cả hai đều "bắt đầu bằng" 1, nên khớp lỏng có thể trả về ảnh của lần
 * tải kia — và không chỗ nào phát hiện được, vì `moveOrderItemImages()` chép nó vào
 * thư mục đơn dưới đúng tên chuẩn rồi xưởng in ra ảnh sai.
 */
it('never hands back a deduped neighbour when the real original is gone', function () {
    Storage::fake('public');

    // Chỉ còn ảnh của LẦN TẢI KHÁC. Khớp lỏng trả `1_1.jpg`; đúng ra phải là "không có".
    Storage::disk('public')->put(RESOLVE_DIR.'/1_1.jpg', 'anh cua lan tai khac');
    Storage::disk('public')->put(RESOLVE_DIR.'/1_preview.webp', 'preview');

    expect(originalResolver()->resolve(RESOLVE_DIR.'/1_preview.webp'))->toBeNull();
});

it('picks the exactly matching original when both candidates sit side by side', function () {
    Storage::fake('public');

    Storage::disk('public')->put(RESOLVE_DIR.'/1.jpg', 'dung');
    Storage::disk('public')->put(RESOLVE_DIR.'/1_1.jpg', 'sai');
    Storage::disk('public')->put(RESOLVE_DIR.'/1_preview.webp', 'preview');

    expect(originalResolver()->resolve(RESOLVE_DIR.'/1_preview.webp'))
        ->toBe(RESOLVE_DIR.'/1.jpg');
});

it('still resolves the deduped pair itself', function () {
    Storage::fake('public');

    Storage::disk('public')->put(RESOLVE_DIR.'/1.jpg', 'dung');
    Storage::disk('public')->put(RESOLVE_DIR.'/1_1.jpg', 'cung dung, cua cap _1');
    Storage::disk('public')->put(RESOLVE_DIR.'/1_1_preview.webp', 'preview');

    expect(originalResolver()->resolve(RESOLVE_DIR.'/1_1_preview.webp'))
        ->toBe(RESOLVE_DIR.'/1_1.jpg');
});

it('resolves order-folder names carrying the copies suffix and the cover label', function () {
    Storage::fake('public');

    $dir = 'August2026/20/SHOP TEST/2600LC/2600LC-01';
    Storage::disk('public')->put($dir.'/60x90_q2_001_x2.jpg', 'ban in x2');
    Storage::disk('public')->put($dir.'/60x90_q2_001_x2_preview.webp', 'preview');
    Storage::disk('public')->put($dir.'/20x30_nk4b_ANH-BIA.png', 'anh bia');
    Storage::disk('public')->put($dir.'/20x30_nk4b_ANH-BIA_preview.webp', 'preview bia');

    expect(originalResolver()->resolve($dir.'/60x90_q2_001_x2_preview.webp'))
        ->toBe($dir.'/60x90_q2_001_x2.jpg')
        ->and(originalResolver()->resolve($dir.'/20x30_nk4b_ANH-BIA_preview.webp'))
        ->toBe($dir.'/20x30_nk4b_ANH-BIA.png');
});

it('returns null for a path that is not a preview at all', function () {
    Storage::fake('public');

    Storage::disk('public')->put(RESOLVE_DIR.'/1.jpg', 'dung');

    expect(originalResolver()->resolve(RESOLVE_DIR.'/1.jpg'))->toBeNull();
});

function createResolveCustomer(): User
{
    $user = User::query()->create([
        'name' => 'Khach resolve',
        'username' => 'resolve-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0919000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    $user->wallet()->update(['balance' => 10000000]);

    return $user->fresh();
}

function createResolveProduct(): Product
{
    return Product::query()->create([
        'product_category_id' => ProductCategory::query()->create([
            'code' => 'RESA4', 'name' => 'Anh A4 resolve', 'is_active' => true,
        ])->id,
        'face_type_id' => FaceType::query()->create(['code' => '4K', 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'HK', 'name' => 'Hop kim', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'VN', 'name' => 'Vien nhua', 'is_active' => true])->id,
        'code' => 'RESA4_VN_4K_01',
        'name' => 'Anh A4 resolve 1 anh',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 200000,
        'quantity' => 1,
        'extra_image_price' => 10000,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

/**
 * Đây là hậu quả thật của khớp lỏng: ảnh của lần tải khác bị chép vào thư mục đơn
 * dưới đúng tên chuẩn, rồi xưởng in ra ảnh sai mà không có lỗi nào để lần theo.
 */
it('does not copy a neighbour photo into the order folder as the original', function () {
    Bus::fake([
        ComposeOrderImagesJob::class,
        GenerateOrderRecognitionArtifactsJob::class,
        StartOrderProcessingJob::class,
        SendOrderPushJob::class,
        SyncOrderToAccountantJob::class,
        CreateAccountantInvoiceJob::class,
    ]);
    Storage::fake('public');

    $customer = createResolveCustomer();
    $dir = $customer->draftFolder().'/'.RESOLVE_DIR;

    Storage::disk('public')->put($dir.'/1_1.jpg', 'ANH CUA LAN TAI KHAC');
    Storage::disk('public')->put($dir.'/1_preview.webp', 'preview');

    Sanctum::actingAs($customer);

    test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'items' => [[
            'product_id' => createResolveProduct()->id,
            'quantity' => 1,
            'images' => ['/storage/'.$dir.'/1_preview.webp'],
        ]],
    ])->assertOk();

    $item = Order::query()->firstOrFail()->items()->firstOrFail();

    // Không có ảnh gốc thật → thà để trống còn hơn nhận nhầm ảnh người khác.
    expect($item->original_images)->toBeNull()
        // Ảnh hàng xóm phải nằm im tại chỗ, không bị lôi vào đơn.
        ->and(Storage::disk('public')->exists($dir.'/1_1.jpg'))->toBeTrue();

    // Không file nào NGOÀI thư mục nháp được mang nội dung của ảnh hàng xóm.
    foreach (Storage::disk('public')->allFiles() as $file) {
        if (str_starts_with($file, $dir)) {
            continue;
        }

        expect(Storage::disk('public')->get($file))->not->toBe('ANH CUA LAN TAI KHAC', "Ảnh hàng xóm bị chép thành {$file}");
    }
});
