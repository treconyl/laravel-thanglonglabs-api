<?php

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createRecognitionUser(): User
{
    return User::query()->create([
        'name' => 'Recognition User',
        'username' => 'recognition-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0911000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function createRecognitionProduct(): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'CAT-'.fake()->unique()->numerify('###'),
        'name' => 'Recognition Category',
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create([
        'code' => '4K-'.fake()->unique()->numerify('##'),
        'name' => '4K',
        'is_active' => true,
    ]);

    $frameGroup = FrameGroup::query()->create([
        'code' => 'HK-'.fake()->unique()->numerify('##'),
        'name' => 'Hop kim',
        'is_active' => true,
    ]);

    $frameType = FrameType::query()->create([
        'code' => 'VN-'.fake()->unique()->numerify('##'),
        'name' => 'Vien nhua',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'PROD-'.fake()->unique()->numerify('###'),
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
 * @return array{order: Order, item: OrderItem, photo: OrderItemPhoto}
 */
function createRecognizablePhoto(User $user, array $overrides = []): array
{
    $product = createRecognitionProduct();
    $order = Order::query()->create([
        'code' => $overrides['order_code'] ?? 'OD260322ABC1',
        'user_id' => $user->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'paid',
        'total_amount' => 0,
    ]);

    $item = OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'width_cm' => $product->width_cm,
        'height_cm' => $product->height_cm,
        'face_type_name' => $product->faceType?->name,
        'frame_group_name' => $product->frameGroup?->name,
        'frame_type_name' => $product->frameType?->name,
        'color_name' => $product->color_name,
        'base_price' => $product->price,
        'quantity' => 1,
        'included_quantity' => $product->quantity,
        'uploaded_quantity' => 1,
        'extra_quantity' => 0,
        'extra_image_price' => $product->extra_image_price,
        'line_total' => $product->price,
        'images' => ['/storage/test/order/item_001.jpg'],
    ]);

    $groupQr = $order->code.'-ITEM'.$item->id;
    $photoCode = $groupQr.'-IMG001';

    $photo = OrderItemPhoto::query()->create([
        'order_item_id' => $item->id,
        'code' => $photoCode,
        'group_qr_payload' => $groupQr,
        'sequence' => 1,
        'filename' => 'item_001.jpg',
        'image_fingerprint' => $overrides['image_fingerprint'] ?? 'ff00ff00ff00ff00',
        'image_embedding' => $overrides['image_embedding'] ?? [1.0, 0.0, 0.0, 0.0],
        'recognition_generated_at' => now(),
    ]);

    return compact('order', 'item', 'photo');
}

it('identifies a photo qr payload as an exact photo match', function () {
    $user = createRecognitionUser();
    ['order' => $order, 'item' => $item, 'photo' => $photo] = createRecognizablePhoto($user);
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/user/orders/identify', [
        'qr_payload' => $photo->code,
    ])->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.order_id', $order->id)
        ->assertJsonPath('result.item_id', $item->id)
        ->assertJsonPath('result.photo_id', $photo->id)
        ->assertJsonPath('result.match_method', 'qr_photo')
        ->assertJsonPath('result.photo_qr_payload', $photo->code);
});

it('identifies a group qr payload at item level', function () {
    $user = createRecognitionUser();
    ['order' => $order, 'item' => $item, 'photo' => $photo] = createRecognizablePhoto($user);
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/user/orders/identify', [
        'qr_payload' => $photo->group_qr_payload,
    ])->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.order_id', $order->id)
        ->assertJsonPath('result.item_id', $item->id)
        ->assertJsonPath('result.photo_id', null)
        ->assertJsonPath('result.match_method', 'qr_group');
});

it('identifies an uploaded image by recognition artifacts', function () {
    Storage::fake('public');

    $user = createRecognitionUser();
    ['order' => $order, 'item' => $item, 'photo' => $photo] = createRecognizablePhoto($user, [
        'image_fingerprint' => 'ff00ff00ff00ff00',
        'image_embedding' => [1.0, 0.0, 0.0, 0.0],
    ]);
    Sanctum::actingAs($user);

    Http::fake([
        'http://127.0.0.1:8011/api/extract' => Http::response([
            'qr_payloads' => [],
            'image_fingerprint' => 'ff00ff00ff00ff00',
            'image_embedding' => [1.0, 0.0, 0.0, 0.0],
            'embedding_model' => 'google/siglip-base-patch16-224',
            'embedding_dimension' => 4,
            'width' => 400,
            'height' => 600,
            'normalized_width' => 360,
            'normalized_height' => 520,
            'photo_detected' => true,
            'normalization_mode' => 'quad_warp',
        ], 200),
    ]);

    $response = $this->post('/api/v1/user/orders/identify', [
        'image_file' => UploadedFile::fake()->image('match.jpg', 400, 600),
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.order_id', $order->id)
        ->assertJsonPath('result.item_id', $item->id)
        ->assertJsonPath('result.photo_id', $photo->id)
        ->assertJsonPath('result.needs_manual_review', false)
        ->assertJsonPath('result.diagnostics.embedding_model', 'google/siglip-base-patch16-224')
        ->assertJsonPath('result.diagnostics.embedding_dimension', 4)
        ->assertJsonPath('result.diagnostics.photo_detected', true)
        ->assertJsonPath('result.diagnostics.normalization_mode', 'quad_warp');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'http://127.0.0.1:8011/api/extract';
    });
});

it('flags low-margin image matches for manual review', function () {
    $user = createRecognitionUser();
    createRecognizablePhoto($user, [
        'order_code' => 'OD260322AAA1',
        'image_fingerprint' => 'ff00ff00ff00ff00',
        'image_embedding' => [0.98, 0.02, 0.0, 0.0],
    ]);
    createRecognizablePhoto($user, [
        'order_code' => 'OD260322AAA2',
        'image_fingerprint' => 'ff00ff00ff00ff10',
        'image_embedding' => [0.97, 0.03, 0.0, 0.0],
    ]);
    Sanctum::actingAs($user);

    Http::fake([
        'http://127.0.0.1:8011/api/extract' => Http::response([
            'qr_payloads' => [],
            'image_fingerprint' => 'ff00ff00ff00ff00',
            'image_embedding' => [0.975, 0.025, 0.0, 0.0],
            'embedding_model' => 'google/siglip-base-patch16-224',
            'embedding_dimension' => 4,
            'width' => 400,
            'height' => 600,
        ], 200),
    ]);

    $this->post('/api/v1/user/orders/identify', [
        'image_file' => UploadedFile::fake()->image('manual-review.jpg', 400, 600),
    ])->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.needs_manual_review', true);
});

it('logs diagnostics when image matching does not find a suitable photo', function () {
    $user = createRecognitionUser();
    createRecognizablePhoto($user, [
        'image_fingerprint' => 'ff00ff00ff00ff00',
        'image_embedding' => [1.0, 0.0, 0.0, 0.0],
    ]);
    Sanctum::actingAs($user);
    Log::spy();

    Http::fake([
        'http://127.0.0.1:8011/api/extract' => Http::response([
            'qr_payloads' => [],
            'image_fingerprint' => '0000000000000000',
            'image_embedding' => [0.0, 1.0, 0.0, 0.0],
            'embedding_model' => 'google/siglip-base-patch16-224',
            'embedding_dimension' => 4,
            'width' => 400,
            'height' => 600,
            'normalized_width' => 330,
            'normalized_height' => 480,
            'photo_detected' => false,
            'normalization_mode' => 'best_rect_crop',
        ], 200),
    ]);

    $this->post('/api/v1/user/orders/identify', [
        'image_file' => UploadedFile::fake()->image('no-match.jpg', 400, 600),
    ])->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Không đủ tự tin để nhận diện tự động. Hãy chọn ảnh gần đúng nhất.')
        ->assertJsonPath('result.diagnostics.normalization_mode', 'best_rect_crop');

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context) {
            return $message === '[OrderRecognition] identify.match.failed'
                && ($context['failure_reason'] ?? null) === 'confidence_below_threshold'
                && ($context['candidate_count'] ?? 0) >= 1;
        })
        ->once();
});

it('returns candidate matches when confidence is below automatic threshold', function () {
    $user = createRecognitionUser();
    ['order' => $order, 'item' => $item, 'photo' => $photo] = createRecognizablePhoto($user, [
        'image_fingerprint' => 'ff00ff00ff00ff00',
        'image_embedding' => [1.0, 0.0, 0.0, 0.0],
    ]);
    Sanctum::actingAs($user);

    Http::fake([
        'http://127.0.0.1:8011/api/extract' => Http::response([
            'qr_payloads' => [],
            'image_fingerprint' => '0000000000000000',
            'image_embedding' => [0.6, 0.8, 0.0, 0.0],
            'embedding_model' => 'google/siglip-base-patch16-224',
            'embedding_dimension' => 4,
            'width' => 400,
            'height' => 600,
        ], 200),
    ]);

    $this->post('/api/v1/user/orders/identify', [
        'image_file' => UploadedFile::fake()->image('candidate.jpg', 400, 600),
    ])->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('result.candidates.0.order_id', $order->id)
        ->assertJsonPath('result.candidates.0.item_id', $item->id)
        ->assertJsonPath('result.candidates.0.photo_id', $photo->id)
        ->assertJsonPath('result.candidates.0.photo_qr_payload', $photo->code)
        ->assertJsonPath('result.candidates.0.needs_manual_review', true)
        ->assertJsonPath('result.diagnostics.failure_reason', 'confidence_below_threshold');
});
