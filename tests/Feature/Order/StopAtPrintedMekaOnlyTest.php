<?php

/**
 * "Dừng lại tại đây" (POST /v1/user/orders/{id}/stop-meka-only): a framed line with a matching
 * "Chỉ ép meka" size is re-priced through the shared pricing engine and its accessories dropped.
 */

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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function mekaProduct(int $categoryId, string $categoryName, string $code, int $price): Product
{
    // The controller looks the meka category up by id 21, so pin the id.
    $category = ProductCategory::query()->forceCreate(['id' => $categoryId, 'code' => 'C'.$categoryId, 'name' => $categoryName, 'is_active' => true]);
    $face = FaceType::query()->create(['code' => 'F'.$categoryId, 'name' => '4K', 'is_active' => true]);
    $group = FrameGroup::query()->create(['code' => 'G'.$categoryId, 'name' => 'Go', 'is_active' => true]);
    $type = FrameType::query()->create(['code' => 'T'.$categoryId, 'name' => 'Vien', 'is_active' => true]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $face->id,
        'frame_group_id' => $group->id,
        'frame_type_id' => $type->id,
        'code' => $code,
        'name' => $code,
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => $price,
        'quantity' => 1,
        'extra_image_price' => $price,
        'is_active' => true,
    ]);
}

it('đổi dòng khung sang "Chỉ ép meka" cùng cỡ: tính lại giá theo bảng giá, bỏ phụ kiện', function () {
    Bus::fake();
    Http::fake();
    Storage::fake('public');
    Storage::disk('public')->put('orders/meka/a.jpg', 'x');

    $framed = mekaProduct(5, 'Khung lẻ', 'KHUNG_2030', 250000);
    $meka = mekaProduct(21, 'Chỉ ép meka (4K)', 'MEKA_2030', 60000);

    $owner = User::query()->create([
        'name' => 'Meka Owner', 'username' => 'meka-owner', 'email' => 'meka-owner@example.com',
        'phone' => '0907770001', 'password' => Hash::make('password123'), 'status' => User::ACTIVE,
        'is_staff' => User::IS_USER, 'email_verified_at' => now(), 'allow_debt' => false, 'debt_limit' => 0,
    ]);
    $order = Order::query()->create([
        'code' => 'MK0001', 'user_id' => $owner->id, 'status' => Order::STATUS_PRINTED,
        'total_amount' => 300000, 'rush' => false, 'rush_surcharge' => 0,
    ]);
    $order->forceFill(['accountant_synced_at' => now()])->save();
    $item = OrderItem::query()->create([
        'order_id' => $order->id, 'product_id' => $framed->id, 'product_code' => $framed->code,
        'product_name' => $framed->name, 'width_cm' => 20, 'height_cm' => 30, 'base_price' => 250000,
        'quantity' => 1, 'included_quantity' => 1, 'uploaded_quantity' => 1, 'extra_image_price' => 250000,
        'has_stand' => true, 'stand_price' => 50000, 'line_total' => 300000,
        'images' => ['/storage/orders/meka/a.jpg'],
    ]);

    Sanctum::actingAs($owner);

    $this->postJson("/api/v1/user/orders/{$order->id}/stop-meka-only")
        ->assertOk()
        ->assertJsonPath('status', true);

    $item->refresh();
    expect($item->product_id)->toBe($meka->id)
        ->and($item->product_code)->toBe('MEKA_2030')
        ->and((int) $item->base_price)->toBe(60000)
        ->and((int) $item->line_total)->toBe(60000)
        ->and($item->has_stand)->toBeFalse()
        ->and((int) $item->stand_price)->toBe(0)
        ->and((int) $order->fresh()->total_amount)->toBe(60000);

    // API-21: a synced order is never re-sent from this flow (the job would exit on `accountant_synced_at`).
    Bus::assertNotDispatched(SyncOrderToAccountantJob::class);
});
