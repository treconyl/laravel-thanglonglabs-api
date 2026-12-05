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
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Creating or editing an order copies every listed image into the order folder and then DELETES the source.
 * Only the owner's own drafts (or files of the very order being edited) may be taken; anything else is
 * someone else's photo and is answered exactly like a missing file.
 */
const VICTIM_FILE = 'December2026/04/SHOP B/2612007A/2612007A-01/35x50_khung_001_preview.webp';

beforeEach(function () {
    Storage::fake('public');
    Bus::fake([
        ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class, StartOrderProcessingJob::class,
        SendOrderPushJob::class, SyncOrderToAccountantJob::class, CreateAccountantInvoiceJob::class,
    ]);
});

function ownershipCustomer(string $key): User
{
    $user = User::forceCreate([
        'name' => 'Khach '.$key, 'username' => 'img-own-'.$key, 'email' => "img-own-{$key}@example.com", 'password' => bcrypt('x'),
        'status' => User::ACTIVE, 'is_staff' => User::IS_USER, 'shop_name' => 'SHOP '.$key, 'allow_debt' => false, 'debt_limit' => 0,
    ]);
    $user->wallet()->update(['balance' => 10000000]);

    return $user->fresh();
}

function ownershipProduct(): Product
{
    return Product::query()->create([
        'product_category_id' => ProductCategory::query()->create(['code' => 'OWN', 'name' => 'Anh kiem tra', 'is_active' => true])->id,
        'face_type_id' => FaceType::query()->create(['code' => 'O4K', 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'OHK', 'name' => 'Hop kim', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'OVN', 'name' => 'Vien nhua', 'is_active' => true])->id,
        'code' => 'OWN_1', 'name' => 'Anh 1 tam', 'width_cm' => 20, 'height_cm' => 30, 'price' => 100000, 'quantity' => 1,
        'extra_image_price' => 10000, 'color_name' => 'AL1A', 'is_active' => true,
    ]);
}

function ownershipOrderPayload(Product $product, array $images): array
{
    return [
        'delivery_name' => 'Nguoi nhan', 'delivery_phone' => '0901234567', 'delivery_address' => '123 Test Street',
        'couple_name' => 'A & B', 'items' => [['product_id' => $product->id, 'quantity' => 1, 'images' => $images]],
    ];
}

it('refuses to take another customers photo into a new order', function (string $victimPath) {
    $victim = ownershipCustomer('b');
    $attacker = ownershipCustomer('a');
    $victimPath = str_replace(['{victimDraft}', '{attackerDraft}'], [$victim->draftFolder(), $attacker->draftFolder()], $victimPath);
    $storedAt = str_contains($victimPath, '/../') ? VICTIM_FILE : $victimPath;
    Storage::disk('public')->put($storedAt, 'victim');
    Sanctum::actingAs($attacker);

    test()->postJson('/api/v1/user/orders', ownershipOrderPayload(ownershipProduct(), ['/storage/'.$victimPath]))
        ->assertStatus(422)->assertJsonPath('errors.items.0.missing_quantity', 1);

    Storage::disk('public')->assertExists($storedAt);
    expect(Order::query()->count())->toBe(0);
})->with([
    'order folder' => [VICTIM_FILE],
    'draft folder' => ['{victimDraft}/orders/December2026/04/x_preview.webp'],
    'traversal out of own drafts' => ['{attackerDraft}/../'.VICTIM_FILE],
]);

it('answers a foreign photo exactly like a missing one', function () {
    Storage::disk('public')->put(VICTIM_FILE, 'victim');
    Sanctum::actingAs($customer = ownershipCustomer('a'));
    $product = ownershipProduct();

    $foreign = test()->postJson('/api/v1/user/orders', ownershipOrderPayload($product, ['/storage/'.VICTIM_FILE]));
    $missing = test()->postJson('/api/v1/user/orders', ownershipOrderPayload($product, ['/storage/'.$customer->draftFolder().'/orders/gone_preview.webp']));

    expect($foreign->status())->toBe(422)
        ->and($foreign->json())->toBe($missing->json());
});

it('still builds the order from the customers own drafts', function () {
    Sanctum::actingAs($customer = ownershipCustomer('a'));
    $draft = $customer->draftFolder().'/orders/December2026/04/mine_preview.webp';
    Storage::disk('public')->put($draft, 'mine');

    test()->postJson('/api/v1/user/orders', ownershipOrderPayload(ownershipProduct(), ['/storage/'.$draft]))->assertOk();

    Storage::disk('public')->assertMissing($draft);
    expect(Order::query()->firstOrFail()->items()->first()->images[0])->toContain('/'.Order::query()->value('code').'/');
});

it('refuses a foreign photo when an admin edits an order', function () {
    $owner = ownershipCustomer('a');
    $product = ownershipProduct();
    $order = Order::query()->create(['code' => 'OWN0001', 'user_id' => $owner->id, 'status' => Order::STATUS_PRINTING, 'total_amount' => 100000, 'rush' => false, 'rush_surcharge' => 0]);
    $item = $order->items()->create([
        'product_id' => $product->id, 'product_code' => $product->code, 'product_name' => $product->name, 'base_price' => 100000,
        'quantity' => 1, 'included_quantity' => 1, 'uploaded_quantity' => 1, 'extra_quantity' => 0, 'extra_image_price' => 10000,
        'line_total' => 100000, 'images' => ['/storage/December2026/01/SHOP a/OWN0001/OWN0001-01/old_preview.webp'],
    ]);
    Storage::disk('public')->put(VICTIM_FILE, 'victim');

    $admin = User::forceCreate(['name' => 'Ad', 'username' => 'img-own-admin', 'email' => 'img-own-admin@example.com', 'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF]);
    $role = Role::query()->create(['name' => 'editor-own', 'description' => 't']);
    $role->permissions()->attach(Permission::query()->firstOrCreate(['key' => 'update-order'], ['name' => 'x'])->id);
    $admin->roles()->attach($role->id);
    Sanctum::actingAs($admin);

    test()->putJson("/api/v1/admin/orders/{$order->id}/items", ['items' => [[
        'id' => $item->id, 'product_id' => $product->id, 'quantity' => 1, 'images' => ['/storage/'.VICTIM_FILE],
    ]]])->assertJsonPath('status', false);

    Storage::disk('public')->assertExists(VICTIM_FILE);
    expect($item->fresh()->images)->toBe(['/storage/December2026/01/SHOP a/OWN0001/OWN0001-01/old_preview.webp']);
});

it('lets an admin edit a line whose photos sit outside the order folder', function (array $onLine, array $sent) {
    $owner = ownershipCustomer('a');
    $product = ownershipProduct();
    $parent = Order::query()->create(['code' => 'PARENT01', 'user_id' => $owner->id, 'status' => Order::STATUS_PRINTING, 'total_amount' => 0, 'rush' => false, 'rush_surcharge' => 0]);
    $child = Order::query()->create(['code' => 'CHILD01', 'user_id' => $owner->id, 'parent_order_id' => $parent->id, 'status' => Order::STATUS_PRINTING, 'total_amount' => 100000, 'rush' => false, 'rush_surcharge' => 0]);
    foreach (array_unique([...$onLine, ...$sent]) as $photo) {
        Storage::disk('public')->put($photo, 'mine');
    }
    $item = $child->items()->create([
        'product_id' => $product->id, 'product_code' => $product->code, 'product_name' => $product->name, 'base_price' => 100000,
        'quantity' => 1, 'included_quantity' => 1, 'uploaded_quantity' => count($onLine), 'extra_quantity' => 0, 'extra_image_price' => 10000,
        'line_total' => 100000, 'images' => array_map(fn ($p) => '/storage/'.$p, $onLine),
    ]);

    $admin = User::forceCreate(['name' => 'Ad', 'username' => 'img-own-admin', 'email' => 'img-own-admin@example.com', 'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF]);
    grantPermissions($admin, 'update-order');
    Sanctum::actingAs($admin);

    test()->putJson("/api/v1/admin/orders/{$child->id}/items", ['items' => [[
        'id' => $item->id, 'product_id' => $product->id, 'quantity' => 2, 'images' => array_map(fn ($p) => '/storage/'.$p, $sent),
    ]]])->assertOk()->assertJsonPath('status', true);

    expect($item->fresh()->quantity)->toBe(2)
        ->and($item->fresh()->images)->toHaveCount(count($sent))
        ->each->toContain('/CHILD01/');
})->with([
    'split child keeps its parent photo' => [
        ['December2026/01/SHOP a/PARENT01/PARENT01-02/old_preview.webp'],
        ['December2026/01/SHOP a/PARENT01/PARENT01-02/old_preview.webp'],
    ],
    'legacy draft already on the line' => [
        ['SHOP a/orders/December2026/01/legacy_preview.webp'],
        ['SHOP a/orders/December2026/01/legacy_preview.webp'],
    ],
]);

it('refuses to pull another parent-order photo into a split child, so the parent keeps its file', function () {
    $owner = ownershipCustomer('a');
    $product = ownershipProduct();
    $parent = Order::query()->create(['code' => 'PARENT01', 'user_id' => $owner->id, 'status' => Order::STATUS_PRINTING, 'total_amount' => 0, 'rush' => false, 'rush_surcharge' => 0]);
    $child = Order::query()->create(['code' => 'CHILD01', 'user_id' => $owner->id, 'parent_order_id' => $parent->id, 'status' => Order::STATUS_PRINTING, 'total_amount' => 100000, 'rush' => false, 'rush_surcharge' => 0]);
    $own = 'December2026/01/SHOP a/PARENT01/PARENT01-02/old_preview.webp';
    $parentPhoto = 'December2026/01/SHOP a/PARENT01/PARENT01-01/other_preview.webp';
    Storage::disk('public')->put($own, 'mine');
    Storage::disk('public')->put($parentPhoto, 'parent');
    $item = $child->items()->create([
        'product_id' => $product->id, 'product_code' => $product->code, 'product_name' => $product->name, 'base_price' => 100000,
        'quantity' => 1, 'included_quantity' => 1, 'uploaded_quantity' => 1, 'extra_quantity' => 0, 'extra_image_price' => 10000,
        'line_total' => 100000, 'images' => ['/storage/'.$own],
    ]);

    $admin = User::forceCreate(['name' => 'Ad', 'username' => 'img-own-admin', 'email' => 'img-own-admin@example.com', 'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF]);
    grantPermissions($admin, 'update-order');
    Sanctum::actingAs($admin);

    test()->putJson("/api/v1/admin/orders/{$child->id}/items", ['items' => [[
        'id' => $item->id, 'product_id' => $product->id, 'quantity' => 2, 'images' => ['/storage/'.$own, '/storage/'.$parentPhoto],
    ]]])->assertJsonPath('status', false);

    Storage::disk('public')->assertExists($parentPhoto);
});
