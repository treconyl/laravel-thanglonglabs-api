<?php

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Models\Address;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Khách chưa lưu địa chỉ nào vẫn đặt được đơn: web gửi các trường giao hàng là null. */
it('khách không có địa chỉ vẫn tạo được đơn, các trường giao hàng để trống', function (bool $asSubaccount) {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');

    $customer = User::query()->create([
        'name' => 'Khach Khong Dia Chi',
        'shop_name' => 'Shop Khong Dia Chi',
        'username' => 'noaddr-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => '0900000321',
        'password' => Hash::make('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
    if ($asSubaccount) {
        $owner = $customer;
        $customer = User::query()->create([
            'parent_user_id' => $owner->id,
            'name' => 'Nhan Vien',
            'username' => 'noaddr-staff-'.fake()->unique()->numerify('###'),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '0900000322',
            'password' => Hash::make('password'),
            'status' => User::ACTIVE,
            'is_staff' => User::IS_USER,
            'email_verified_at' => now(),
        ]);
    }
    expect(Address::query()->count())->toBe(0);

    $category = ProductCategory::query()->create(['code' => 'NA1', 'name' => 'Hang test', 'is_active' => true]);
    $product = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => 'NAF', 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'NAG', 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'NAT', 'name' => 'Khong khung', 'is_active' => true])->id,
        'code' => 'NAP1',
        'name' => 'San pham test',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 100000,
        'quantity' => 1,
        'extra_image_price' => 0,
        'is_active' => true,
    ]);

    Sanctum::actingAs($customer);
    $folder = $customer->draftFolder();
    Storage::disk('public')->put($folder.'/uploads/a.jpg', 'image');

    $this->postJson('/api/v1/user/orders', [
        'delivery_name' => null,
        'delivery_phone' => null,
        'address_line' => null,
        'province' => null,
        'couple_name' => null,
        'delivery_notes' => null,
        'rush' => false,
        'items' => [[
            'product_id' => $product->id,
            'quantity' => 1,
            'images' => ['/storage/'.$folder.'/uploads/a.jpg'],
        ]],
    ])->assertOk()->assertJsonPath('status', true);

    $order = Order::query()->where('user_id', $customer->id)->firstOrFail();
    expect($order->address_line)->toBeNull()->and($order->province)->toBeNull();
})->with(['customer' => [false], 'sub-account of a customer' => [true]]);
