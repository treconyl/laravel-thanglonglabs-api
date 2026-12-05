<?php

/**
 * ADMIN sửa đơn ở trạng thái "Đang in" — `PUT /api/v1/admin/orders/{id}/items`.
 *
 * Khách hàng chốt 2026-09-05:
 *   - CHỈ tài khoản Admin (có quyền `update-order`) được sửa; không mở cho khách,
 *     nhân viên xưởng hay sub-account.
 *   - CHỈ trạng thái `printing`.
 *   - Đơn đã có `accountant_invoiced_at` thì KHOÁ (tránh lệch số liệu kế toán).
 *   - Sửa xong phải TÍNH LẠI TIỀN theo đúng logic đang chạy.
 *
 * Ca quan trọng nhất ở đây là ca cuối: sửa đơn copy-based 3 ảnh × 2 bản phải ra
 * 6 bản. Đó chính là bản vá deploy ngày 2026-09-03 (đơn #26013S) — nếu luồng admin
 * đi một đường tính tiền khác thì nó sẽ âm thầm quay về công thức cũ (4 bản).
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

const ADMIN_EDIT_UNIT_PRICE = 16000;

function makeAdminEditUser(string $suffix, string $isStaff, ?int $parentUserId = null): User
{
    return User::query()->create([
        'name' => 'AdminEdit '.$suffix,
        'username' => 'admin-edit-'.$suffix,
        'email' => 'admin-edit-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0919000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'parent_user_id' => $parentUserId,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

/** Nhân sự CÓ quyền `update-order` (đúng cấu hình mà production phải tạo). */
function makeAdminWithUpdateOrder(string $suffix): User
{
    $admin = makeAdminEditUser($suffix, User::IS_STAFF);

    $permission = Permission::query()->firstOrCreate(
        ['key' => 'update-order'],
        ['name' => 'Sửa đơn hàng'],
    );
    $role = Role::query()->create(['name' => 'Admin '.$suffix, 'description' => 'test']);
    $role->permissions()->attach($permission->id);
    $admin->roles()->attach($role->id);

    return $admin->fresh();
}

function makeAdminEditProduct(string $categoryName = 'Ảnh Phóng', int $includedQuantity = 1): Product
{
    // Mã danh mục phụ chạy theo BỘ ĐẾM chứ không random: hôm nay mỗi test chỉ gọi helper này
    // MỘT lần nên `random_int()` chưa kịp trùng, nhưng dải cũ của mã phụ chỉ có 90 giá trị
    // (`random_int(10, 99)`) — thêm lời gọi thứ hai vào cùng một test là vỡ UNIQUE
    // `face_types.code` với xác suất ~1%. PriceAdjustmentTest đã đỏ đúng kiểu này ngày
    // 10/09/2026. Bộ đếm tăng suốt tiến trình, trùng là không thể.
    static $seq = 0;
    $seq++;

    $category = ProductCategory::query()->create([
        'code' => 'AE'.$seq,
        'name' => $categoryName,
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create(['code' => '4K'.$seq, 'name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->create(['code' => 'KV'.$seq, 'name' => 'Khong vien', 'is_active' => true]);
    $frameType = FrameType::query()->create(['code' => 'KH'.$seq, 'name' => 'Khong khung', 'is_active' => true]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'AE_2030_4K'.$seq,
        'name' => 'Anh phong 20x30 4K',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => ADMIN_EDIT_UNIT_PRICE,
        'quantity' => $includedQuantity,
        'extra_image_price' => ADMIN_EDIT_UNIT_PRICE,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

/**
 * Dựng thẳng đơn ở trạng thái cần kiểm — đang test tầng SỬA đơn, không phải luồng tạo đơn.
 */
function makeAdminEditOrder(
    User $owner,
    Product $product,
    string $status = Order::STATUS_PRINTING,
    int $quantity = 1,
    array $images = ['a.jpg'],
    ?string $invoicedAt = null,
): Order {
    $order = Order::query()->create([
        'code' => 'AE'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => $status,
        'total_amount' => ADMIN_EDIT_UNIT_PRICE,
        'rush' => false,
        'rush_surcharge' => 0,
        'accountant_invoiced_at' => $invoicedAt,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'base_price' => ADMIN_EDIT_UNIT_PRICE,
        'quantity' => $quantity,
        'included_quantity' => 1,
        'uploaded_quantity' => count($images),
        'extra_quantity' => 0,
        'extra_image_price' => ADMIN_EDIT_UNIT_PRICE,
        'line_total' => ADMIN_EDIT_UNIT_PRICE,
        'images' => $images,
    ]);

    return $order->fresh();
}

/**
 * Ảnh phải TỒN TẠI trên đĩa và nằm trong `/storage/`: request siết đường dẫn (admin
 * chạm được ảnh của mọi cửa hàng) còn `persistOrderItem()` ném lỗi nếu file biến mất.
 */
function adminEditImage(User $owner, string $name): string
{
    $name = $owner->draftFolder().'/'.$name;
    Storage::disk('public')->put($name, 'x');

    return '/storage/'.$name;
}

/**
 * Payload sửa đơn theo hợp đồng FULL (khách chốt 2026-09-05): mỗi dòng phải mang
 * `product_id` + `quantity`, vì admin được đổi cả sản phẩm lẫn số lượng chứ không chỉ ảnh.
 */
function putAdminItems(Order $order, array $images, ?int $quantity = null)
{
    $item = $order->items()->first();

    return test()->putJson('/api/v1/admin/orders/'.$order->id.'/items', [
        'items' => [[
            'id' => $item->id,
            'product_id' => $item->product_id,
            'quantity' => $quantity ?? (int) $item->quantity,
            'images' => array_map(fn ($n) => adminEditImage($order->user, $n), $images),
        ]],
    ]);
}

beforeEach(function () {
    Storage::fake('public');
    Bus::fake([GenerateOrderRecognitionArtifactsJob::class]);
});

it('admin có quyền update-order sửa được đơn ĐANG IN', function () {
    $owner = makeAdminEditUser('owner-ok', User::IS_USER);
    $product = makeAdminEditProduct();
    $order = makeAdminEditOrder($owner, $product);

    Sanctum::actingAs(makeAdminWithUpdateOrder('ok'));

    $response = putAdminItems($order, ['a.jpg', 'b.jpg']);

    $response->assertOk()->assertJsonPath('status', true);
    expect($order->fresh()->items()->first()->uploaded_quantity)->toBe(2);
});

it('nhân sự KHÔNG có quyền update-order bị chặn 403', function () {
    $owner = makeAdminEditUser('owner-noperm', User::IS_USER);
    $order = makeAdminEditOrder($owner, makeAdminEditProduct());

    // Nhân sự xưởng: is_staff = staff nhưng không được gán quyền sửa đơn.
    Sanctum::actingAs(makeAdminEditUser('staff-noperm', User::IS_STAFF));

    putAdminItems($order, ['a.jpg', 'b.jpg'])->assertForbidden();
});

it('tài khoản KHÁCH gọi thẳng endpoint admin bị chặn 403', function () {
    $owner = makeAdminEditUser('owner-cust', User::IS_USER);
    $order = makeAdminEditOrder($owner, makeAdminEditProduct());

    Sanctum::actingAs($owner);

    putAdminItems($order, ['a.jpg', 'b.jpg'])->assertForbidden();
});

it('sub-account của shop cũng bị chặn 403', function () {
    $owner = makeAdminEditUser('owner-sub', User::IS_USER);
    $order = makeAdminEditOrder($owner, makeAdminEditProduct());

    Sanctum::actingAs(makeAdminEditUser('member-sub', User::IS_USER, $owner->id));

    putAdminItems($order, ['a.jpg', 'b.jpg'])->assertForbidden();
});

it('đơn KHÔNG ở trạng thái Đang in thì admin cũng không sửa được', function () {
    $owner = makeAdminEditUser('owner-created', User::IS_USER);
    $order = makeAdminEditOrder($owner, makeAdminEditProduct(), Order::STATUS_CREATED);

    Sanctum::actingAs(makeAdminWithUpdateOrder('created'));

    $response = putAdminItems($order, ['a.jpg', 'b.jpg']);

    $response->assertJsonPath('status', false);
    // `printing` is labelled "Chuẩn bị in" now (Order::statusMeta); "Đang in" is `printed`.
    expect($response->json('message'))->toContain('Chuẩn bị in');
    // Không được ghi gì vào đơn.
    expect($order->fresh()->items()->first()->uploaded_quantity)->toBe(1);
});

it('đơn ĐÃ phát hành hoá đơn kế toán thì KHOÁ sửa', function () {
    $owner = makeAdminEditUser('owner-invoiced', User::IS_USER);
    $order = makeAdminEditOrder(
        $owner,
        makeAdminEditProduct(),
        Order::STATUS_PRINTING,
        1,
        ['a.jpg'],
        now()->toDateTimeString(),
    );

    Sanctum::actingAs(makeAdminWithUpdateOrder('invoiced'));

    $response = putAdminItems($order, ['a.jpg', 'b.jpg']);

    $response->assertJsonPath('status', false);
    expect($response->json('message'))->toContain('kế toán');
    expect($order->fresh()->items()->first()->uploaded_quantity)->toBe(1);
});

it('TIỀN: admin sửa đơn copy-based 3 ảnh × 2 bản vẫn ra 6 bản — không phá bản vá 03/09', function () {
    $owner = makeAdminEditUser('owner-copies', User::IS_USER);
    // Ảnh Phóng = copy-based: `quantity` là SỐ BẢN in cho MỖI ảnh.
    $product = makeAdminEditProduct('Ảnh Phóng', 1);
    $order = makeAdminEditOrder($owner, $product, Order::STATUS_PRINTING, 2, ['a.jpg']);

    Sanctum::actingAs(makeAdminWithUpdateOrder('copies'));

    // Admin thêm ảnh cho khách: 1 → 3 ảnh, mỗi ảnh vẫn in 2 bản.
    putAdminItems($order, ['a.jpg', 'b.jpg', 'c.jpg'], 2)->assertOk();

    $item = $order->fresh()->items()->first();

    // included_total = 1 (copy-based KHÔNG nhân số bản ở yêu cầu upload)
    // ảnh vượt = 3 - 1 = 2 ảnh → BẢN vượt = 2 × 2 = 4
    expect($item->uploaded_quantity)->toBe(3)
        ->and($item->extra_quantity)->toBe(4);

    // Tổng bản = uploaded × quantity = 3 × 2 = 6 → 6 × 16.000 = 96.000
    // (công thức cũ sai sẽ ra 4 bản = 64.000)
    expect((int) $item->line_total)->toBe(6 * ADMIN_EDIT_UNIT_PRICE)
        ->and((int) $order->fresh()->total_amount)->toBe(6 * ADMIN_EDIT_UNIT_PRICE);
});

it('chiết khấu tra theo CHỦ SHOP của đơn, không phải tài khoản admin đang đăng nhập', function () {
    $owner = makeAdminEditUser('owner-disc', User::IS_USER);
    $product = makeAdminEditProduct('Ảnh Phóng', 1);
    $order = makeAdminEditOrder($owner, $product, Order::STATUS_PRINTING, 1, ['a.jpg']);

    $admin = makeAdminWithUpdateOrder('disc');

    // Chiết khấu 10% gắn cho ADMIN (không phải chủ shop). Nếu service lấy nhầm gốc
    // chiết khấu là người đang đăng nhập thì tiền sẽ bị giảm 10%.
    CustomerProductDiscount::query()->create([
        'user_id' => $admin->id,
        'product_id' => $product->id,
        'discount_type' => 'percent',
        'discount_value' => 10,
    ]);

    Sanctum::actingAs($admin);

    putAdminItems($order, ['a.jpg', 'b.jpg'])->assertOk();

    $item = $order->fresh()->items()->first();

    expect((int) $item->discount_amount)->toBe(0)
        ->and((int) $item->line_total)->toBe(2 * ADMIN_EDIT_UNIT_PRICE);
});
