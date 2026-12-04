<?php

use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\OrderRecognitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * Ghim lại sự cố 03/09/2026: job có timeout 180 giây, lặp tuần tự qua từng ảnh và mỗi
 * ảnh gốc tốn 8–10 giây bên FastAPI nhận diện. Đơn 26013G có 108 ảnh nên chắc chắn vượt
 * mốc, mà job KHÔNG nhớ tiến độ ⇒ mỗi lượt retry làm lại từ ảnh số 1 ⇒ hết 3 lượt là
 * MaxAttemptsExceeded. Mất artifact của 4 đơn (26011V, 26011W, 26013G, 26013J), tức mất
 * chế độ dự phòng "tải ảnh lên để tìm đơn" khi QR ở xưởng rách/mờ.
 *
 * Vì vậy phép kiểm cốt lõi ở đây là ĐẾM SỐ LẦN gọi extract, không phải đo thời gian.
 */

/**
 * Service nhận diện giả: đếm lời gọi extract thay vì bắn HTTP sang máy xưởng.
 *
 * `tests/TestCase.php` bật `Http::preventStrayRequests()` nên mọi request thật sẽ nổ;
 * thay ở tầng service là cách duy nhất vừa an toàn vừa đếm được số lời gọi.
 */
function recognitionArtifactsFakeService(): OrderRecognitionService
{
    return new class extends OrderRecognitionService
    {
        /** @var array<int, string> Tên file của từng lời gọi extract, theo thứ tự. */
        public array $extractCalls = [];

        /** Khác null thì lời gọi extract ném lỗi với thông điệp này. */
        public ?string $throwMessage = null;

        /**
         * Rỗng thì `throwMessage` áp cho MỌI ảnh; có phần tử thì chỉ những tên file này
         * mới hỏng — dùng để dựng ca "một ảnh lỗi lẻ giữa đơn toàn ảnh lành".
         *
         * @var array<int, string>
         */
        public array $throwForFilenames = [];

        public function extractFromAbsolutePath(string $absolutePath, ?string $filename = null): array
        {
            $name = $filename ?: basename($absolutePath);
            $this->extractCalls[] = $name;

            $shouldThrow = $this->throwMessage !== null
                && ($this->throwForFilenames === [] || in_array($name, $this->throwForFilenames, true));

            if ($shouldThrow) {
                throw new RuntimeException($this->throwMessage);
            }

            return [
                'qr_payloads' => [],
                'image_fingerprint' => 'ffee00112233445566778899aabbccdd',
                'image_embedding' => [0.11, 0.22, 0.33, 0.44],
                'embedding_model' => 'google/siglip-base-patch16-224',
                'embedding_dimension' => 4,
                'width' => 9843,
                'height' => 6890,
                'normalized_width' => 224,
                'normalized_height' => 224,
                'photo_detected' => true,
                'normalization_mode' => 'crop',
                'normalized_preview_data_url' => null,
            ];
        }
    };
}

function recognitionArtifactsUser(): User
{
    return User::query()->create([
        'name' => 'Recognition User',
        'username' => 'recognition-'.fake()->unique()->numerify('####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0933000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function recognitionArtifactsProduct(): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'RCAT-'.fake()->unique()->numerify('###'),
        'name' => 'Recognition Category',
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create([
        'code' => 'R4K-'.fake()->unique()->numerify('##'),
        'name' => '4K',
        'is_active' => true,
    ]);

    $frameGroup = FrameGroup::query()->create([
        'code' => 'RHK-'.fake()->unique()->numerify('##'),
        'name' => 'Hop kim',
        'is_active' => true,
    ]);

    $frameType = FrameType::query()->create([
        'code' => 'RVN-'.fake()->unique()->numerify('##'),
        'name' => 'Vien nhua',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'RPROD-'.fake()->unique()->numerify('###'),
        'name' => 'Recognition Product',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 100000,
        'quantity' => 10,
        'extra_image_price' => 10000,
        'is_active' => true,
    ]);
}

/**
 * Dựng đơn 1 dòng đơn mang đúng $imageCount ảnh, file thật nằm trên disk public giả.
 *
 * @return array{0: Order, 1: OrderItem}
 */
function recognitionArtifactsOrder(int $imageCount, int $missingSequence = 0): array
{
    $product = recognitionArtifactsProduct();
    $order = Order::query()->create([
        'code' => 'OD2609'.fake()->unique()->numerify('####'),
        'user_id' => recognitionArtifactsUser()->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'paid',
        'total_amount' => 0,
    ]);

    $directory = 'September2026/03/recognition/'.$order->code.'/20x30';
    $images = [];

    for ($sequence = 1; $sequence <= $imageCount; $sequence++) {
        $path = $directory.'/20x30_'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT).'.jpg';
        $images[] = '/storage/'.$path;

        // Ảnh gốc bị `storage:cleanup-public` dọn mất được mô phỏng bằng cách KHÔNG ghi file.
        if ($sequence !== $missingSequence) {
            Storage::disk('public')->put($path, 'anh-goc-gia');
        }
    }

    $item = OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'width_cm' => $product->width_cm,
        'height_cm' => $product->height_cm,
        'base_price' => $product->price,
        'quantity' => 1,
        'included_quantity' => $product->quantity,
        'uploaded_quantity' => $imageCount,
        'extra_quantity' => 0,
        'extra_image_price' => $product->extra_image_price,
        'line_total' => $product->price,
        'images' => $images,
    ]);

    for ($sequence = 1; $sequence <= $imageCount; $sequence++) {
        OrderItemPhoto::query()->create([
            'order_item_id' => $item->id,
            'code' => $order->code.'-ITEM'.$item->id.'-IMG'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
            'group_qr_payload' => null,
            'sequence' => $sequence,
            'filename' => '20x30_'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT).'.jpg',
        ]);
    }

    return [$order, $item];
}

it('bỏ qua extract cho ảnh đã có artifact nhưng vẫn gán group_qr_payload cho MỌI ảnh', function () {
    Storage::fake('public');

    [$order, $item] = recognitionArtifactsOrder(3);

    // Mô phỏng lượt chạy trước đã làm xong ảnh số 2 rồi mới chết vì timeout.
    $done = $item->photos()->where('sequence', 2)->firstOrFail();
    $done->update([
        'image_fingerprint' => 'aaaa1111bbbb2222cccc3333dddd4444',
        'image_embedding' => [0.9, 0.8, 0.7, 0.6],
        'recognition_generated_at' => now()->subMinutes(5),
        'group_qr_payload' => null,
    ]);

    $service = recognitionArtifactsFakeService();
    app()->instance(OrderRecognitionService::class, $service);

    GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id);

    // Chỉ 2 ảnh còn thiếu artifact mới tốn tiền gọi FastAPI.
    expect($service->extractCalls)->toBe(['20x30_001.jpg', '20x30_003.jpg']);

    $expectedPayload = $order->code.'-ITEM'.$item->id;
    $photos = $item->photos()->orderBy('sequence')->get();

    expect($photos)->toHaveCount(3)
        ->and($photos->pluck('group_qr_payload')->all())
        ->toBe([$expectedPayload, $expectedPayload, $expectedPayload]);

    // Ảnh đã xong không bị đụng vào artifact cũ.
    expect($photos[1]->image_fingerprint)->toBe('aaaa1111bbbb2222cccc3333dddd4444')
        ->and($photos[1]->image_embedding)->toBe([0.9, 0.8, 0.7, 0.6]);

    // Hai ảnh còn lại được điền artifact mới.
    expect($photos[0]->image_fingerprint)->toBe('ffee00112233445566778899aabbccdd')
        ->and($photos[0]->recognition_generated_at)->not->toBeNull()
        ->and($photos[2]->image_fingerprint)->toBe('ffee00112233445566778899aabbccdd')
        ->and($photos[2]->recognition_generated_at)->not->toBeNull();
});

it('vẫn gán group_qr_payload cho ảnh đã mất file gốc trên đĩa', function () {
    Storage::fake('public');

    [$order, $item] = recognitionArtifactsOrder(2, missingSequence: 2);

    $service = recognitionArtifactsFakeService();
    app()->instance(OrderRecognitionService::class, $service);

    GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id);

    expect($service->extractCalls)->toBe(['20x30_001.jpg']);

    $expectedPayload = $order->code.'-ITEM'.$item->id;
    $photos = $item->photos()->orderBy('sequence')->get();

    // Mất ảnh gốc chỉ mất chế độ dò ảnh (Mode B); quét QR ở xưởng vẫn phải chạy được.
    expect($photos->pluck('group_qr_payload')->all())->toBe([$expectedPayload, $expectedPayload])
        ->and($photos[1]->recognition_generated_at)->toBeNull();
});

it('chạy lại toàn bộ artifact khi được yêu cầu force (đổi model SigLIP)', function () {
    Storage::fake('public');

    [$order, $item] = recognitionArtifactsOrder(2);

    $item->photos()->update([
        'image_fingerprint' => 'aaaa1111bbbb2222cccc3333dddd4444',
        'image_embedding' => json_encode([0.9, 0.8, 0.7, 0.6]),
        'recognition_generated_at' => now()->subDay(),
    ]);

    $service = recognitionArtifactsFakeService();
    app()->instance(OrderRecognitionService::class, $service);

    GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id, true);

    expect($service->extractCalls)->toBe(['20x30_001.jpg', '20x30_002.jpg'])
        ->and($item->photos()->orderBy('sequence')->first()->image_fingerprint)
        ->toBe('ffee00112233445566778899aabbccdd');
});

it('ném lại đúng lỗi gốc để orders:rescue-zerotier-stuck còn dò được failed_jobs', function () {
    Storage::fake('public');

    [$order, $item] = recognitionArtifactsOrder(1);

    $service = recognitionArtifactsFakeService();
    $service->throwMessage = 'Recognition service is unavailable.';
    app()->instance(OrderRecognitionService::class, $service);

    expect(fn () => GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id))
        ->toThrow(RuntimeException::class, 'Recognition service is unavailable.');

    // Lỗi extract KHÔNG được nuốt, nhưng payload nhóm vẫn phải kịp lưu.
    expect($item->photos()->first()->group_qr_payload)->toBe($order->code.'-ITEM'.$item->id);
});

it('dừng sớm sau 3 lần extract hỏng liên tiếp thay vì chờ timeout từng ảnh', function () {
    Storage::fake('public');

    [$order] = recognitionArtifactsOrder(6);

    $service = recognitionArtifactsFakeService();
    $service->throwMessage = 'cURL error 28: Operation timed out';
    app()->instance(OrderRecognitionService::class, $service);

    expect(fn () => GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id))
        ->toThrow(RuntimeException::class, 'cURL error 28: Operation timed out');

    expect($service->extractCalls)->toHaveCount(3);
});

it('có trần thời gian cao hơn hẳn mốc 180 giây cũ và đổi được qua cấu hình', function () {
    expect((new GenerateOrderRecognitionArtifactsJob(1))->timeout)->toBeGreaterThanOrEqual(900);

    config()->set('services.recognition.artifacts_timeout', 1500);

    expect((new GenerateOrderRecognitionArtifactsJob(1))->timeout)->toBe(1500);
});

it('chạy được payload cũ chưa có khoá force (job đã nằm trong jobs/failed_jobs lúc deploy)', function () {
    Storage::fake('public');
    config()->set('services.recognition.artifacts_timeout', 900);

    [$order, $item] = recognitionArtifactsOrder(2);

    $service = recognitionArtifactsFakeService();
    app()->instance(OrderRecognitionService::class, $service);

    // Payload đúng hình dạng dòng failed_jobs id=2380 trên production (đơn 1750/26018G):
    // CHỈ có `orderId`. `SerializesModels::__serialize()` bỏ qua thuộc tính đang bằng giá
    // trị mặc định ở phần khai báo, nên `tries`/`backoff`/`timeout` không bao giờ có mặt.
    $class = GenerateOrderRecognitionArtifactsJob::class;
    $legacyPayload = sprintf('O:%d:"%s":1:{s:7:"orderId";i:%d;}', strlen($class), $class, $order->id);

    $job = unserialize($legacyPayload);

    // Deserialize KHÔNG gọi constructor, còn `__unserialize()` thì `continue` khi khoá
    // vắng mặt. `force` mà khai bằng constructor property promotion (không có default ở
    // phần khai báo) sẽ ở trạng thái uninitialized, và job chết ngay dòng log đầu tiên
    // với "Typed property ... must not be accessed before initialization" — tệ hơn code
    // cũ, vốn ít nhất còn kịp làm ~24/108 ảnh trước khi timeout.
    expect($job)->toBeInstanceOf($class)
        ->and($job->force)->toBeFalse()
        ->and($job->timeout)->toBe(900);

    dispatch_sync($job);

    $expectedPayload = $order->code.'-ITEM'.$item->id;

    expect($service->extractCalls)->toBe(['20x30_001.jpg', '20x30_002.jpg'])
        ->and($item->photos()->orderBy('sequence')->pluck('group_qr_payload')->all())
        ->toBe([$expectedPayload, $expectedPayload]);

    // Chiều ngược lại: `force=false` bằng đúng mặc định nên payload MỚI vẫn y hệt payload
    // cũ. Nhờ vậy `orders:rescue-zerotier-stuck` (chạy `queue:retry` trên payload đã lưu)
    // đọc được cả hai chiều, không sinh ra dòng failed_jobs lệch hình dạng.
    expect(serialize(new GenerateOrderRecognitionArtifactsJob($order->id)))->toBe($legacyPayload);
});

it('một ảnh extract hỏng không chặn các ảnh còn lại', function () {
    Storage::fake('public');

    [$order, $item] = recognitionArtifactsOrder(4);

    $service = recognitionArtifactsFakeService();
    $service->throwMessage = 'Recognition service returned 422.';
    $service->throwForFilenames = ['20x30_002.jpg'];
    app()->instance(OrderRecognitionService::class, $service);

    expect(fn () => GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id))
        ->toThrow(RuntimeException::class, 'Recognition service returned 422.');

    // Một ảnh lỗi lẻ (file hỏng, FastAPI trả 422) không được phép chặn 3 ảnh còn lại.
    expect($service->extractCalls)
        ->toBe(['20x30_001.jpg', '20x30_002.jpg', '20x30_003.jpg', '20x30_004.jpg']);

    $photos = $item->photos()->orderBy('sequence')->get();

    // 3 ảnh lành phải có artifact, nếu không lượt retry sau lại làm lại từ đầu.
    expect($photos[0]->recognition_generated_at)->not->toBeNull()
        ->and($photos[1]->recognition_generated_at)->toBeNull()
        ->and($photos[2]->recognition_generated_at)->not->toBeNull()
        ->and($photos[3]->recognition_generated_at)->not->toBeNull();

    // Kể cả ảnh hỏng cũng phải có payload nhóm cho đường quét QR ở xưởng.
    $expectedPayload = $order->code.'-ITEM'.$item->id;
    expect($photos->pluck('group_qr_payload')->unique()->values()->all())->toBe([$expectedPayload]);
});

it('extract lại ảnh có mốc thời gian nhưng artifact rỗng', function () {
    Storage::fake('public');

    [$order, $item] = recognitionArtifactsOrder(2);

    // Một lượt extract trả về trắng vẫn đóng dấu `recognition_generated_at`. Hai kiểu
    // "rỗng" gặp ngoài đời: chuỗi/mảng rỗng, và NULL.
    $item->photos()->where('sequence', 1)->update([
        'image_fingerprint' => '',
        'image_embedding' => json_encode([]),
        'recognition_generated_at' => now()->subHour(),
    ]);
    $item->photos()->where('sequence', 2)->update([
        'image_fingerprint' => null,
        'image_embedding' => null,
        'recognition_generated_at' => now()->subHour(),
    ]);

    $service = recognitionArtifactsFakeService();
    app()->instance(OrderRecognitionService::class, $service);

    GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id);

    // Mốc thời gian KHÔNG phải bằng chứng có artifact: thiếu cả fingerprint lẫn embedding
    // thì `matchImageWithDiagnostics()` không chấm điểm được ⇒ coi như chưa làm.
    expect($service->extractCalls)->toBe(['20x30_001.jpg', '20x30_002.jpg']);
});

it('vẫn ghi log tiến độ ở lượt retry toàn ảnh đã có artifact', function () {
    Storage::fake('public');

    [$order, $item] = recognitionArtifactsOrder(20);

    $item->photos()->update([
        'image_fingerprint' => 'aaaa1111bbbb2222cccc3333dddd4444',
        'image_embedding' => json_encode([0.9, 0.8, 0.7, 0.6]),
        'recognition_generated_at' => now()->subDay(),
    ]);

    $service = recognitionArtifactsFakeService();
    app()->instance(OrderRecognitionService::class, $service);

    Log::spy();

    GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id);

    expect($service->extractCalls)->toBe([]);

    // Nhịp log phải đếm MỌI ảnh đi qua chứ không riêng ảnh extract thành công: lượt retry
    // gần như toàn "reused" mới đúng là lúc cần biết job đang ở đâu, mà đó lại là lượt sẽ
    // im lặng hoàn toàn nếu nhịp này nằm trong nhánh extract thành công.
    Log::shouldHaveReceived('info')
        ->withArgs(function (string $message, array $context): bool {
            return $message === '[OrderRecognition] artifacts.progress'
                && $context['processed'] === 20
                && $context['reused'] === 20
                && $context['extracted'] === 0;
        })
        ->once();
});
