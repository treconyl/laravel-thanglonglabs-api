<?php

/**
 * ADMIN sửa FULL chi tiết đơn — `PUT /v1/admin/orders/{id}/items` và
 * `POST /v1/admin/orders/{id}/items/preview` (khách chốt 2026-09-05).
 *
 * Khoá 4 nhóm bất biến:
 *  1. Quyền: chỉ tài khoản có `update-order`; moderator/khách/sub-account bị chặn.
 *  2. Phạm vi: sửa mọi thuộc tính của dòng, THÊM và XOÁ dòng — nhưng KHÔNG chạm được
 *     field hệ thống (status, mốc xác nhận in) dù có nhét vào payload.
 *  3. Tiền: mọi thay đổi chạy lại đúng pricing engine — gồm luật copy-based
 *     (3 ảnh × 2 bản = 6) và luật Album 10/15/20 tờ = MỘT sản phẩm.
 *  4. Preview KHÔNG ghi DB, và con số preview phải trùng khít con số sau khi lưu.
 *  5. Ảnh: sửa lần hai TRONG CÙNG NGÀY (nguồn nằm sẵn trong thư mục đích) không được
 *     xoá hay đè lẫn ảnh của đơn — đơn 2602DT, 21/09/2026.
 */

use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Models\CustomerProductDiscount;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const FE_PRICE = 100000;
const FE_EXTRA = 20000;

function feUser(string $suffix, string $isStaff = User::IS_USER, ?int $parent = null): User
{
    return User::query()->create([
        'name' => 'FE '.$suffix,
        'username' => 'fe-'.$suffix,
        'email' => 'fe-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0931000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'parent_user_id' => $parent,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

function feAdmin(string $suffix): User
{
    $admin = feUser($suffix, User::IS_STAFF);
    $perm = Permission::query()->firstOrCreate(['key' => 'update-order'], ['name' => 'Sửa đơn hàng']);
    $role = Role::query()->create(['name' => 'admin-'.$suffix, 'description' => 't']);
    $role->permissions()->attach($perm->id);
    $admin->roles()->attach($role->id);

    return $admin->fresh();
}

function feProduct(string $categoryName = 'Ảnh Thường', int $included = 5, int $price = FE_PRICE): Product
{
    // Mã danh mục phụ chạy theo BỘ ĐẾM chứ không random: nhiều test dưới đây dựng 2 sản phẩm
    // trong cùng một test, mà `random_int(1000, 9999)` chỉ có 9000 giá trị ⇒ trùng UNIQUE
    // `face_types.code` chỉ là vấn đề thời gian (PriceAdjustmentTest đã đỏ đúng kiểu này
    // ngày 10/09/2026). Bộ đếm tăng suốt tiến trình, trùng là không thể.
    static $seq = 0;
    $seq++;

    $cat = ProductCategory::query()->create([
        'code' => 'FE'.$seq,
        'name' => $categoryName,
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $cat->id,
        'face_type_id' => FaceType::query()->create(['code' => 'FEF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'FEG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'FET'.$seq, 'name' => 'Khong khung', 'is_active' => true])->id,
        'code' => 'FEP'.$seq,
        'name' => $categoryName.' test',
        'width_cm' => 20, 'height_cm' => 30,
        'price' => $price,
        'quantity' => $included,
        'extra_image_price' => FE_EXTRA,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

/** Ảnh phải TỒN TẠI trên đĩa: `persistOrderItem()` ném lỗi nếu file đã biến mất. */
function feImage(User $owner, string $name): string
{
    $name = $owner->draftFolder().'/'.$name;
    Storage::disk('public')->put($name, 'x');

    return '/storage/'.$name;
}

function feOrder(User $owner, Product $product, array $images, int $qty = 1): Order
{
    $order = Order::query()->create([
        'code' => 'FE'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_PRINTING,
        'total_amount' => FE_PRICE,
        'rush' => false,
        'rush_surcharge' => 0,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'base_price' => $product->price,
        'quantity' => $qty,
        'included_quantity' => $product->quantity,
        'uploaded_quantity' => count($images),
        'extra_quantity' => 0,
        'extra_image_price' => FE_EXTRA,
        'line_total' => $product->price,
        'images' => $images,
    ]);

    return $order->fresh();
}

function fePut(Order $order, array $items)
{
    return test()->putJson('/api/v1/admin/orders/'.$order->id.'/items', ['items' => $items]);
}

function fePreview(Order $order, array $items)
{
    return test()->postJson('/api/v1/admin/orders/'.$order->id.'/items/preview', ['items' => $items]);
}

beforeEach(function () {
    Storage::fake('public');
    Bus::fake([GenerateOrderRecognitionArtifactsJob::class]);
});

// ── 1. QUYỀN ────────────────────────────────────────────────────────────────

it('khách và sub-account KHÔNG gọi được sửa FULL', function () {
    $owner = feUser('own-perm');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImage($owner, 'a.jpg')]);
    $body = [['id' => $order->items->first()->id, 'product_id' => $p->id, 'quantity' => 1, 'images' => [feImage($owner, 'a.jpg')]]];

    Sanctum::actingAs($owner);
    fePut($order, $body)->assertForbidden();

    Sanctum::actingAs(feUser('sub-perm', User::IS_USER, $owner->id));
    fePut($order, $body)->assertForbidden();
});

it('nhân sự KHÔNG có update-order bị chặn ở cả preview lẫn lưu', function () {
    $owner = feUser('own-mod');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImage($owner, 'a.jpg')]);
    $body = [['id' => $order->items->first()->id, 'product_id' => $p->id, 'quantity' => 1, 'images' => [feImage($owner, 'a.jpg')]]];

    Sanctum::actingAs(feUser('mod', User::IS_STAFF));

    fePut($order, $body)->assertForbidden();
    fePreview($order, $body)->assertForbidden();
});

// ── 2. PHẠM VI: sửa / thêm / xoá ────────────────────────────────────────────

it('đổi SẢN PHẨM thì mọi ảnh chụp (mã, khung, cỡ) chép lại theo sản phẩm mới', function () {
    $owner = feUser('own-swap');
    $old = feProduct('Ảnh Thường', 5, 100000);
    $new = feProduct('Ảnh Thường', 5, 250000);
    $order = feOrder($owner, $old, [feImage($owner, 'a.jpg')]);

    Sanctum::actingAs(feAdmin('swap'));

    fePut($order, [[
        'id' => $order->items->first()->id,
        'product_id' => $new->id,
        'quantity' => 1,
        'images' => [feImage($owner, 'a.jpg')],
    ]])->assertOk()->assertJsonPath('status', true);

    $item = $order->fresh()->items->first();
    expect($item->product_id)->toBe($new->id)
        ->and($item->product_code)->toBe($new->code)
        ->and((int) $item->base_price)->toBe(250000)
        ->and((int) $item->line_total)->toBe(250000);
});

it('THÊM một dòng sản phẩm mới và tính lại tổng đơn', function () {
    $owner = feUser('own-add');
    $p1 = feProduct('Ảnh Thường', 5, 100000);
    $p2 = feProduct('Ảnh Thường', 5, 300000);
    $order = feOrder($owner, $p1, [feImage($owner, 'a.jpg')]);

    Sanctum::actingAs(feAdmin('add'));

    fePut($order, [
        ['id' => $order->items->first()->id, 'product_id' => $p1->id, 'quantity' => 1, 'images' => [feImage($owner, 'a.jpg')]],
        ['product_id' => $p2->id, 'quantity' => 1, 'images' => [feImage($owner, 'b.jpg')]],
    ])->assertOk();

    $fresh = $order->fresh();
    expect($fresh->items()->count())->toBe(2)
        ->and((int) $fresh->total_amount)->toBe(400000);
});

it('XOÁ một dòng sản phẩm và tính lại tổng đơn', function () {
    $owner = feUser('own-del');
    $p1 = feProduct('Ảnh Thường', 5, 100000);
    $p2 = feProduct('Ảnh Thường', 5, 300000);
    $order = feOrder($owner, $p1, [feImage($owner, 'a.jpg')]);

    Sanctum::actingAs(feAdmin('del'));

    // Thêm dòng thứ hai trước…
    fePut($order, [
        ['id' => $order->items->first()->id, 'product_id' => $p1->id, 'quantity' => 1, 'images' => [feImage($owner, 'a.jpg')]],
        ['product_id' => $p2->id, 'quantity' => 1, 'images' => [feImage($owner, 'b.jpg')]],
    ])->assertOk();
    expect($order->fresh()->items()->count())->toBe(2);

    // …rồi bỏ dòng đầu đi (không nhắc tới trong payload = xoá).
    $keep = $order->fresh()->items->firstWhere('product_id', $p2->id);
    fePut($order, [
        ['id' => $keep->id, 'product_id' => $p2->id, 'quantity' => 1, 'images' => [feImage($owner, 'b.jpg')]],
    ])->assertOk();

    $fresh = $order->fresh();
    expect($fresh->items()->count())->toBe(1)
        ->and((int) $fresh->total_amount)->toBe(300000);
});

it('KHÔNG cho xoá hết sản phẩm của đơn', function () {
    $owner = feUser('own-empty');
    $order = feOrder($owner, feProduct(), [feImage($owner, 'a.jpg')]);

    Sanctum::actingAs(feAdmin('empty'));

    test()->putJson('/api/v1/admin/orders/'.$order->id.'/items', ['items' => []])
        ->assertStatus(422);
    expect($order->fresh()->items()->count())->toBe(1);
});

it('KHÔNG sửa được field hệ thống dù nhét vào payload', function () {
    $owner = feUser('own-sys');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImage($owner, 'a.jpg')]);
    $item = $order->items->first();

    Sanctum::actingAs(feAdmin('sys'));

    fePut($order, [[
        'id' => $item->id,
        'product_id' => $p->id,
        'quantity' => 1,
        'images' => [feImage($owner, 'a.jpg')],
        // Những khoá dưới đây phải bị `validated()` loại sạch.
        'status' => 'delivered',
        'print_confirmed_by' => 999,
        'line_total' => 1,
        'base_price' => 1,
        'order_id' => 12345,
    ]])->assertOk();

    $fresh = $order->fresh();
    $it = $fresh->items->first();
    expect($fresh->status)->toBe(Order::STATUS_PRINTING)
        ->and($it->print_confirmed_by)->toBeNull()
        ->and((int) $it->base_price)->toBe(FE_PRICE)
        ->and((int) $it->line_total)->toBe(FE_PRICE);
});

it('sửa được thuộc tính và ghi chú của dòng', function () {
    $owner = feUser('own-attr');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImage($owner, 'a.jpg')]);

    Sanctum::actingAs(feAdmin('attr'));

    fePut($order, [[
        'id' => $order->items->first()->id,
        'product_id' => $p->id,
        'quantity' => 1,
        'images' => [feImage($owner, 'a.jpg')],
        'orientation' => 'ngang',
        'crop_ratio' => '3:2',
        'bleed_mm' => '3',
        'cnc_note' => 'cat sat mep',
        'notes' => 'ghi chu cua nguoi dung',
    ]])->assertOk();

    $it = $order->fresh()->items->first();
    expect($it->orientation)->toBe('ngang')
        ->and($it->crop_ratio)->toBe('3:2')
        ->and($it->bleed_mm)->toBe('3')
        ->and($it->cnc_note)->toBe('cat sat mep')
        ->and($it->notes)->toBe('ghi chu cua nguoi dung');
});

// ── 3. TIỀN ────────────────────────────────────────────────────────────────

it('TIỀN: đổi số lượng trên hàng copy-based vẫn giữ 3 ảnh × 2 bản = 6', function () {
    $owner = feUser('own-copies');
    // Ảnh Phóng = copy-based, price == extra_image_price.
    $p = feProduct('Ảnh Phóng', 1, 16000);
    $p->update(['extra_image_price' => 16000]);
    $order = feOrder($owner, $p, [feImage($owner, 'a.jpg')]);

    Sanctum::actingAs(feAdmin('copies'));

    fePut($order, [[
        'id' => $order->items->first()->id,
        'product_id' => $p->id,
        'quantity' => 2,                                  // 2 bản mỗi ảnh
        'images' => [feImage($owner, 'a.jpg'), feImage($owner, 'b.jpg'), feImage($owner, 'c.jpg')],  // 3 ảnh
    ]])->assertOk();

    $it = $order->fresh()->items->first();
    expect((int) $it->extra_quantity)->toBe(4)
        ->and((int) $it->line_total)->toBe(6 * 16000);
});

it('TIỀN: đổi sang Album 15 tờ thì tính 1 sản phẩm, tờ vượt theo giá phát sinh', function () {
    $owner = feUser('own-alb');
    $p = feProduct('Ảnh Thường', 5, 100000);
    $album = feProduct('Album', 15, 1000000);
    $album->update(['extra_image_price' => 50000]);
    $order = feOrder($owner, $p, [feImage($owner, 'a.jpg')]);

    // Giảm 5.000đ/mã chuẩn cho album này.
    CustomerProductDiscount::query()->create([
        'user_id' => $owner->id, 'product_id' => $album->id,
        'discount_type' => 'fixed', 'discount_value' => 5000,
    ]);

    Sanctum::actingAs(feAdmin('alb'));

    // 15 tờ + 1 bìa = 16 ảnh kèm; gửi 18 ảnh ⇒ 2 tờ vượt.
    $imgs = [];
    for ($i = 1; $i <= 18; $i++) {
        $imgs[] = feImage($owner, "al{$i}.jpg");
    }

    fePut($order, [[
        'id' => $order->items->first()->id,
        'product_id' => $album->id,
        'quantity' => 1,
        'images' => $imgs,
    ]])->assertOk();

    $it = $order->fresh()->items->first();
    expect((int) $it->extra_quantity)->toBe(2)
        // giảm ĐÚNG MỘT LẦN theo mã chuẩn, tờ vượt không dính chiết khấu
        ->and((int) $it->discount_amount)->toBe(5000)
        ->and((int) $it->line_total)->toBe(1000000 - 5000 + 2 * 50000);
});

// ── 4. PREVIEW ─────────────────────────────────────────────────────────────

it('PREVIEW không ghi DB và ra ĐÚNG con số của bước lưu', function () {
    $owner = feUser('own-prev');
    $p1 = feProduct('Ảnh Thường', 5, 100000);
    $p2 = feProduct('Ảnh Thường', 5, 250000);
    $order = feOrder($owner, $p1, [feImage($owner, 'a.jpg')]);
    $itemId = $order->items->first()->id;

    Sanctum::actingAs(feAdmin('prev'));

    $body = [['id' => $itemId, 'product_id' => $p2->id, 'quantity' => 1, 'images' => [feImage($owner, 'a.jpg')]]];

    $preview = fePreview($order, $body)->assertOk();
    $totals = $preview->json('result.totals');

    expect($totals['before']['total_amount'])->toBe(100000)
        ->and($totals['after']['total_amount'])->toBe(250000)
        ->and($totals['delta'])->toBe(150000)
        ->and($preview->json('result.rows.0.change'))->toBe('updated');

    // Chưa ghi gì.
    expect((int) $order->fresh()->total_amount)->toBe(100000)
        ->and((int) $order->fresh()->items->first()->line_total)->toBe(100000);

    // Lưu thật ra đúng con số preview đã hứa.
    fePut($order, $body)->assertOk();
    expect((int) $order->fresh()->total_amount)->toBe(250000);
});

it('PREVIEW đánh dấu rõ dòng thêm / xoá', function () {
    $owner = feUser('own-mark');
    $p1 = feProduct('Ảnh Thường', 5, 100000);
    $p2 = feProduct('Ảnh Thường', 5, 300000);
    $order = feOrder($owner, $p1, [feImage($owner, 'a.jpg')]);

    Sanctum::actingAs(feAdmin('mark'));

    // Bỏ dòng cũ, thêm dòng mới.
    $res = fePreview($order, [
        ['product_id' => $p2->id, 'quantity' => 1, 'images' => [feImage($owner, 'b.jpg')]],
    ])->assertOk();

    $rows = collect($res->json('result.rows'));
    expect($rows->firstWhere('change', 'added'))->not->toBeNull()
        ->and($rows->firstWhere('change', 'removed'))->not->toBeNull()
        ->and($res->json('result.totals.delta'))->toBe(200000);
});

it('không sửa được đơn đã phát hành hoá đơn kế toán, kể cả ở preview', function () {
    $owner = feUser('own-inv');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImage($owner, 'a.jpg')]);
    $order->forceFill(['accountant_invoiced_at' => now()])->save();

    Sanctum::actingAs(feAdmin('inv'));

    $body = [['id' => $order->items->first()->id, 'product_id' => $p->id, 'quantity' => 2, 'images' => [feImage($owner, 'a.jpg')]]];

    fePreview($order, $body)->assertJsonPath('status', false);
    fePut($order, $body)->assertJsonPath('status', false);
    expect((int) $order->fresh()->items->first()->quantity)->toBe(1);
});

// ── 5. ẢNH: sửa lần hai TRONG CÙNG NGÀY (đơn 2602DT, 21/09/2026) ─────────────
//
// Lần sửa đầu dọn ảnh vào `{hôm nay}/{shop}/{mã đơn}/{mã đơn}-NN/`. Sửa tiếp trong
// ngày thì chính các file đó là NGUỒN: trước bản vá, chép-lên-chính-nó là no-op rồi
// bước dọn xoá "nguồn" ⇒ đơn còn URL mà hết ảnh, xưởng tải về 404.

function feImageWith(User $owner, string $name, string $content): string
{
    $name = $owner->draftFolder().'/'.$name;
    Storage::disk('public')->put($name, $content);

    return '/storage/'.$name;
}

/** Ảnh nằm SẴN trong thư mục của đơn (đường dẫn đầy đủ, không qua thư mục nháp). */
function feImageWithin(string $path, string $content): string
{
    Storage::disk('public')->put($path, $content);

    return '/storage/'.$path;
}

function feDisk(string $url): string
{
    return substr($url, strlen('/storage/'));
}

function feContent(string $url): ?string
{
    return Storage::disk('public')->exists(feDisk($url)) ? Storage::disk('public')->get(feDisk($url)) : null;
}

/** Thư mục tạm `.sua-don-*` còn sót trong thư mục đơn chứa ảnh `$url`. */
function feStagingLeftovers(string $url): array
{
    $orderDir = dirname(feDisk($url), 2);

    return array_values(array_filter(
        Storage::disk('public')->directories($orderDir),
        static fn (string $dir): bool => str_starts_with(basename($dir), '.sua-don-')
    ));
}

it('ẢNH: sửa LẦN HAI cùng ngày, giữ nguyên ảnh ⇒ ảnh của đơn KHÔNG bị xoá', function () {
    $owner = feUser('own-2nd');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImageWith($owner, 'a.jpg', 'ANH-A')]);
    $itemId = $order->items->first()->id;

    Sanctum::actingAs(feAdmin('2nd'));

    // Lần 1: ảnh nháp được dọn vào thư mục đơn của hôm nay.
    fePut($order, [['id' => $itemId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'lan 1', 'images' => ['/storage/'.$owner->draftFolder().'/a.jpg']]])
        ->assertOk()->assertJsonPath('status', true);
    $moved = $order->fresh()->items->first()->images;
    expect($moved)->toHaveCount(1)
        ->and($moved[0])->not->toBe('/storage/'.$owner->draftFolder().'/a.jpg')
        ->and(feContent($moved[0]))->toBe('ANH-A');

    // Lần 2, cùng ngày, admin chỉ sửa ghi chú: nguồn CHÍNH LÀ file đích.
    fePut($order, [['id' => $itemId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'lan 2', 'images' => $moved]])
        ->assertOk()->assertJsonPath('status', true);

    $item = $order->fresh()->items->first();
    expect($item->notes)->toBe('lan 2')
        ->and($item->images)->toBe($moved)
        ->and(feContent($moved[0]))->toBe('ANH-A')
        ->and(feStagingLeftovers($moved[0]))->toBe([]);
});

it('ẢNH: cặp preview + ảnh gốc sửa lần hai cùng ngày vẫn còn đủ cả hai, đúng nội dung', function () {
    $owner = feUser('own-pair');
    $p = feProduct();
    Storage::disk('public')->put($owner->draftFolder().'/nhap/p1.jpg', 'GOC-1');
    $order = feOrder($owner, $p, [feImageWith($owner, 'nhap/p1_preview.webp', 'XEM-1')]);
    $itemId = $order->items->first()->id;

    Sanctum::actingAs(feAdmin('pair'));

    fePut($order, [['id' => $itemId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'lan 1', 'images' => ['/storage/'.$owner->draftFolder().'/nhap/p1_preview.webp']]])
        ->assertOk()->assertJsonPath('status', true);
    $first = $order->fresh()->items->first();
    expect($first->images[0])->toEndWith('_preview.webp')
        ->and($first->original_images)->toHaveCount(1)
        ->and(feContent($first->original_images[0]))->toBe('GOC-1');

    fePut($order, [['id' => $itemId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'lan 2', 'images' => $first->images]])
        ->assertOk()->assertJsonPath('status', true);

    $item = $order->fresh()->items->first();
    expect($item->images)->toBe($first->images)
        ->and($item->original_images)->toBe($first->original_images)
        ->and(feContent($item->images[0]))->toBe('XEM-1')
        ->and(feContent($item->original_images[0]))->toBe('GOC-1');
});

it('ẢNH: thêm ảnh mới có tên xếp TRƯỚC ảnh cũ ⇒ mỗi ô vẫn đúng ảnh của nó, không file nào mất', function () {
    $owner = feUser('own-ins');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImageWith($owner, 'a.jpg', 'ANH-CU')]);
    $itemId = $order->items->first()->id;

    Sanctum::actingAs(feAdmin('ins'));

    fePut($order, [['id' => $itemId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'lan 1', 'images' => ['/storage/'.$owner->draftFolder().'/a.jpg']]])
        ->assertOk()->assertJsonPath('status', true);
    $moved = $order->fresh()->items->first()->images;

    // Engine xếp ảnh theo tên: '1' đứng trước '20x30_…_001' ⇒ ảnh MỚI lấy số 001 — đúng
    // tên file mà ảnh cũ đang chiếm — còn ảnh cũ lùi xuống 002.
    fePut($order, [['id' => $itemId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'lan 1',
        'images' => [$moved[0], feImageWith($owner, '1.jpg', 'ANH-MOI')]]])
        ->assertOk()->assertJsonPath('status', true);

    $images = $order->fresh()->items->first()->images;
    expect($images)->toHaveCount(2)
        ->and(array_map('feContent', $images))->toBe(['ANH-MOI', 'ANH-CU'])
        ->and(feStagingLeftovers($images[0]))->toBe([]);
});

it('ẢNH: đổi chỗ hai dòng cùng ngày — lưu được hay bị từ chối, ảnh mỗi dòng vẫn là của nó', function () {
    $owner = feUser('own-swaprow');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImageWith($owner, 'a.jpg', 'DONG-A')]);
    $aId = $order->items->first()->id;

    Sanctum::actingAs(feAdmin('swaprow'));

    // Lần 1: dọn ảnh dòng A vào thư mục -01 và thêm dòng B (cùng sản phẩm) vào -02.
    fePut($order, [
        ['id' => $aId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'A', 'images' => ['/storage/'.$owner->draftFolder().'/a.jpg']],
        ['product_id' => $p->id, 'quantity' => 1, 'notes' => 'B', 'images' => [feImageWith($owner, 'b.jpg', 'DONG-B')]],
    ])->assertOk()->assertJsonPath('status', true);
    $items = $order->fresh()->items;
    $b = $items->firstWhere('notes', 'B');
    $aImages = $items->firstWhere('id', $aId)->images;
    expect(basename($aImages[0]))->toBe(basename($b->images[0])); // TRÙNG tên, chỉ khác thư mục

    // Lần 2: đưa B lên trước A. Hiện bước này bị TỪ CHỐI (hai dòng tráo chỗ giành cùng mã
    // ảnh `<mã đơn>-01-001`, DB rollback) — nhưng trước bản vá nó kịp chép ảnh B đè lên file
    // của A rồi mới nổ: DB về như cũ còn ảnh của A thì mất. Lưu được hay bị từ chối, mỗi
    // dòng phải trỏ vào đúng ảnh của chính nó.
    fePut($order, [
        ['id' => $b->id, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'B', 'images' => $b->images],
        ['id' => $aId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'A', 'images' => $aImages],
    ])->assertOk();

    $fresh = $order->fresh()->items;
    $newA = $fresh->firstWhere('id', $aId)->images;
    $newB = $fresh->firstWhere('id', $b->id)->images;
    expect($newA)->not->toBe($newB)
        ->and(feContent($newA[0]))->toBe('DONG-A')
        ->and(feContent($newB[0]))->toBe('DONG-B')
        ->and(feStagingLeftovers($newA[0]))->toBe([]);
});

it('ẢNH: dòng KHÔNG đổi nhưng ảnh nằm trong thư mục mà dòng khác sắp ghi vào ⇒ không bị đè', function () {
    $owner = feUser('own-risk');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImage($owner, 'tam.jpg')]);
    $dir = now()->format('FY').'/'.now()->format('d').'/'.$owner->storageFolderSlug().'/'.$order->code;
    $name = '20x30_khong_khung_001.jpg';

    // Dựng thẳng trạng thái "thư mục lệch thứ tự": A (id nhỏ, đứng đầu) có ảnh ở -02, N ở -01.
    // Qua API không tạo ra được (dòng mới luôn bị xếp xuống cuối, đổi chỗ dòng thì bị từ chối)
    // nhưng đây là đúng thế trận mà luật "kéo dòng không đổi vào ghi lại" canh giữ.
    $a = $order->items->first();
    $a->update(['images' => [feImageWithin("{$dir}/{$order->code}-02/{$name}", 'DONG-A')]]);
    $n = OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $p->id,
        'product_code' => $p->code,
        'product_name' => $p->name,
        'base_price' => $p->price,
        'quantity' => 1,
        'included_quantity' => $p->quantity,
        'uploaded_quantity' => 1,
        'extra_quantity' => 0,
        'extra_image_price' => FE_EXTRA,
        'line_total' => $p->price,
        'notes' => 'N',
        'images' => [feImageWithin("{$dir}/{$order->code}-01/{$name}", 'DONG-N')],
    ]);

    Sanctum::actingAs(feAdmin('risk'));

    // Form hiện theo id (A trước) và admin chỉ sửa dòng N. A không đổi gì và đúng vị trí
    // theo id — nhưng ảnh của nó nằm trong -02, đúng chỗ N sắp ghi vào.
    fePut($order, [
        ['id' => $a->id, 'product_id' => $p->id, 'quantity' => 1, 'images' => $a->fresh()->images],
        ['id' => $n->id, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'N sua', 'images' => $n->images],
    ])->assertOk()->assertJsonPath('status', true);

    $fresh = $order->fresh()->items;
    $newA = $fresh->firstWhere('id', $a->id)->images;
    $newN = $fresh->firstWhere('id', $n->id)->images;
    expect($newA)->not->toBe($newN)
        ->and(feContent($newA[0]))->toBe('DONG-A')
        ->and(feContent($newN[0]))->toBe('DONG-N');
});

it('ẢNH: bỏ dòng đầu cùng ngày ⇒ dòng sau dồn lên -01, file cũ ở -02 vẫn được dọn như xưa nay', function () {
    $owner = feUser('own-shift');
    $p = feProduct();
    $order = feOrder($owner, $p, [feImageWith($owner, 'a.jpg', 'DONG-A')]);
    $aId = $order->items->first()->id;

    Sanctum::actingAs(feAdmin('shift'));

    fePut($order, [
        ['id' => $aId, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'A', 'images' => ['/storage/'.$owner->draftFolder().'/a.jpg']],
        ['product_id' => $p->id, 'quantity' => 1, 'notes' => 'B', 'images' => [feImageWith($owner, 'b.jpg', 'DONG-B')]],
    ])->assertOk()->assertJsonPath('status', true);
    $b = $order->fresh()->items->firstWhere('notes', 'B');
    $oldB = $b->images[0];

    fePut($order, [
        ['id' => $b->id, 'product_id' => $p->id, 'quantity' => 1, 'notes' => 'B', 'images' => $b->images],
    ])->assertOk()->assertJsonPath('status', true);

    $newB = $order->fresh()->items->first()->images;
    expect($newB[0])->not->toBe($oldB)
        ->and(feContent($newB[0]))->toBe('DONG-B')
        ->and(Storage::disk('public')->exists(feDisk($oldB)))->toBeFalse()
        ->and(Storage::disk('public')->directoryExists(dirname(feDisk($oldB))))->toBeFalse()
        ->and(feStagingLeftovers($newB[0]))->toBe([]);
});
