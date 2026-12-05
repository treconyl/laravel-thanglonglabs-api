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
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Khâu DỌN ảnh vào thư mục đơn (`moveOrderItemImages`) từng có hai nhánh nuốt lỗi,
 * và cả hai đều cho đơn ra đời mang URL thư mục nháp — thứ mà `storage:cleanup-public`
 * sẽ dọn vài ngày sau, để lại đơn trỏ vào 404.
 *
 * Quét đĩa 31/08/2026 tìm thấy 7 đơn dính đúng lỗi này (2600LC, 2600LL, 2600QD,
 * 2600WK, 2600X6, 2600ZT). Mốc thời gian trùng đợt đĩa VPS đầy 100%: `Storage::copy()`
 * ném khi hết chỗ ghi, nhánh `catch` nuốt, đơn vẫn được tạo.
 *
 * Khác với `OrderImageFileMissingTest` (chặn TRƯỚC khi tạo, ở buildMissingImageFilesErrors),
 * file này phủ giai đoạn SAU đó — lúc đơn đã bắt đầu được ghi và đang dọn ảnh.
 */
function moveFailureCustomer(): User
{
    $user = User::query()->create([
        'name' => 'Khach don anh',
        'username' => 'move-fail-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0917000###'),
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

function moveFailureProduct(string $suffix): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'MOVE'.$suffix,
        'name' => 'Danh muc don anh '.$suffix,
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => '4K'.$suffix, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'HK'.$suffix, 'name' => 'Hop kim', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'VN'.$suffix, 'name' => 'Vien nhua', 'is_active' => true])->id,
        'code' => 'MOVE'.$suffix.'_VN_4K_01',
        'name' => 'San pham don anh '.$suffix,
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 200000,
        'quantity' => 1,
        'extra_image_price' => 10000,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

function fakeMoveFailureDisk(): void
{
    Bus::fake([
        ComposeOrderImagesJob::class,
        GenerateOrderRecognitionArtifactsJob::class,
        StartOrderProcessingJob::class,
        SendOrderPushJob::class,
        SyncOrderToAccountantJob::class,
        CreateAccountantInvoiceJob::class,
    ]);
    Storage::fake('public');
}

/**
 * @param  array<int, array<string, mixed>>  $items
 */
function postMoveFailureOrder(User $customer, array $items): TestResponse
{
    Sanctum::actingAs($customer);

    return test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'items' => $items,
    ]);
}

it('khong tao don khi copy anh that bai giua chung (dia day)', function () {
    fakeMoveFailureDisk();
    $customer = moveFailureCustomer();

    $relative = $customer->draftFolder().'/SHOP TEST/orders/August2026/31/anh1_preview.webp';
    Storage::disk('public')->put($relative, 'preview');

    // Đĩa đầy = `copy()` ném. Bọc đĩa fake lại để `exists()`/`files()`/`path()` vẫn
    // chạy thật (qua đó buildMissingImageFilesErrors vẫn thấy file), chỉ `copy()` hỏng.
    $disk = Mockery::mock(Storage::disk('public'))->makePartial();
    $disk->shouldReceive('copy')->andThrow(new RuntimeException('No space left on device'));
    Storage::set('public', $disk);

    $response = postMoveFailureOrder($customer, [
        ['product_id' => moveFailureProduct('A')->id, 'quantity' => 1, 'images' => ['/storage/'.$relative]],
    ]);

    // KHÔNG phải 422 "tải lại ảnh" — tải lại cũng hỏng khi đĩa đầy. Rơi vào nhánh
    // `catch (Throwable)` của controller: ghi Log::error kèm stack trace (để còn cảnh
    // báo được) rồi trả envelope apiResponse() với status=false.
    $response->assertOk()->assertJsonPath('status', false);
    expect($response->json('message'))->toContain('Không dọn được ảnh vào thư mục đơn')
        ->and($response->json('message'))->toContain('No space left on device');

    // Quan trọng nhất: transaction phải cuốn ngược, không để lại đơn NÀO. Trước bản vá,
    // đơn vẫn ra đời và mang URL thư mục nháp — thứ cleanup sẽ dọn vài ngày sau.
    expect(Order::query()->count())->toBe(0)
        ->and(OrderItem::query()->count())->toBe(0);
});

it('tao don duoc khi nhieu dong dung CHUNG mot file anh nhap', function () {
    fakeMoveFailureDisk();
    $customer = moveFailureCustomer();

    // Từ khi `OrderImageUploadService` khử trùng lặp theo nội dung, đây là ca BÌNH
    // THƯỜNG chứ không còn là lỗi: khách xếp cùng một tấm vào nhiều ô/nhiều dòng thì
    // mọi ô đều nhận về đúng một đường dẫn nháp.
    //
    // Test này trước đây khẳng định ngược lại (422 "ảnh không còn trên máy chủ") vì
    // vòng lặp xoá file nguồn ngay sau `copy()` đầu tiên. Nay nguồn được gom lại và
    // chỉ dọn MỘT LẦN sau khi commit, nên dòng thứ hai vẫn copy được.
    $shared = $customer->draftFolder().'/SHOP TEST/orders/August2026/31/dung_chung_preview.webp';
    Storage::disk('public')->put($shared, 'preview');

    $response = postMoveFailureOrder($customer, [
        ['product_id' => moveFailureProduct('B')->id, 'quantity' => 1, 'images' => ['/storage/'.$shared]],
        ['product_id' => moveFailureProduct('C')->id, 'quantity' => 1, 'images' => ['/storage/'.$shared]],
    ]);

    $response->assertOk()->assertJsonPath('status', true);

    $items = Order::query()->firstOrFail()->items()->orderBy('id')->get();

    // Mỗi dòng phải có bản sao RIÊNG trong thư mục đơn của nó — dùng chung nguồn
    // không có nghĩa là dùng chung đích.
    expect($items)->toHaveCount(2);

    $paths = [];
    foreach ($items as $item) {
        expect($item->images)->toHaveCount(1);

        $relative = ltrim((string) $item->images[0], '/');
        $relative = str_starts_with($relative, 'storage/') ? substr($relative, strlen('storage/')) : $relative;

        expect(Storage::disk('public')->exists($relative))->toBeTrue();
        $paths[] = $relative;
    }

    expect($paths[0])->not->toBe($paths[1]);

    // Nguồn nháp dọn đúng một lần, không sót.
    expect(Storage::disk('public')->exists($shared))->toBeFalse();
});

it('khong tao don khi anh bien mat giua luc dang don vao thu muc don', function () {
    fakeMoveFailureDisk();
    $customer = moveFailureCustomer();

    // Lưới an toàn của `moveOrderItemImages()` vẫn phải còn: ảnh qua được khâu kiểm
    // tra ban đầu nhưng biến mất giữa chừng (cleanup chạy song song, đĩa lỗi) thì
    // phải CHẶN đơn, đừng để đơn ra đời trỏ vào file không tồn tại.
    $shared = $customer->draftFolder().'/SHOP TEST/orders/August2026/31/bien_mat_preview.webp';
    Storage::disk('public')->put($shared, 'preview');

    $real = Storage::disk('public');
    $vanished = false;

    $disk = Mockery::mock($real)->makePartial();
    $disk->shouldReceive('copy')->andReturnUsing(function () use (&$vanished): bool {
        // Dọn xong dòng đầu thì file nguồn "bốc hơi" khỏi đĩa.
        $vanished = true;

        return true;
    });
    $disk->shouldReceive('exists')->andReturnUsing(function (string $path) use (&$vanished, $shared, $real): bool {
        if ($vanished && $path === $shared) {
            return false;
        }

        return $real->exists($path);
    });
    Storage::set('public', $disk);

    $response = postMoveFailureOrder($customer, [
        ['product_id' => moveFailureProduct('B')->id, 'quantity' => 1, 'images' => ['/storage/'.$shared]],
        ['product_id' => moveFailureProduct('C')->id, 'quantity' => 1, 'images' => ['/storage/'.$shared]],
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('errors.items.1.item_index', 1);

    expect($response->json('message'))->toContain('không còn trên máy chủ')
        ->and($response->json('errors.items.1.message'))->toContain('tải lại')
        ->and(Order::query()->count())->toBe(0);
});

it('van tao don binh thuong khi moi anh deu don duoc', function () {
    fakeMoveFailureDisk();
    $customer = moveFailureCustomer();

    $relative = $customer->draftFolder().'/SHOP TEST/orders/August2026/31/ok_preview.webp';
    Storage::disk('public')->put($relative, 'preview');

    $response = postMoveFailureOrder($customer, [
        ['product_id' => moveFailureProduct('D')->id, 'quantity' => 1, 'images' => ['/storage/'.$relative]],
    ]);

    $response->assertOk()->assertJsonPath('status', true);

    $item = Order::query()->firstOrFail()->items()->firstOrFail();

    expect($item->images)->toHaveCount(1)
        ->and($item->images[0])->not->toContain('/orders/August2026/')
        ->and(Storage::disk('public')->exists(ltrim($item->images[0], '/storage/')))->toBeTrue();
});
