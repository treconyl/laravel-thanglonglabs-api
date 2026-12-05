<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * DELETE /v1/user/upload: a customer deletes only drafts in its own draft folder. The folder used to be keyed
 * by `shop_name`, which the customer edits freely, so naming the shop "admin" or "December2026" opened the
 * catalog and every shop's December order photos to deletion.
 */
beforeEach(fn () => Storage::fake('public'));

function uploadOwnershipCustomer(string $shopName): User
{
    $user = User::forceCreate([
        'name' => 'Khach', 'username' => 'own-'.fake()->unique()->numerify('#####'), 'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER, 'shop_name' => $shopName,
    ]);
    Sanctum::actingAs($user);

    return $user;
}

it('cannot delete catalog or other shops order photos by renaming the shop', function (string $shopName, string $victim) {
    uploadOwnershipCustomer($shopName);
    Storage::disk('public')->put($victim, 'bytes');

    test()->deleteJson('/api/v1/user/upload', ['path' => '/storage/'.$victim])->assertJsonPath('status', false);

    Storage::disk('public')->assertExists($victim);
})->with([
    'catalog' => ['admin', 'admin/products/frame.jpg'],
    'order folder' => ['December2026', 'December2026/04/OTHER SHOP/2612007A/2612007A-01/35x50_khung_001_preview.webp'],
]);

it('answers a foreign file exactly like a missing one', function () {
    $user = uploadOwnershipCustomer('SHOP A');
    Storage::disk('public')->put('December2026/04/OTHER/2612007A/2612007A-01/a.jpg', 'bytes');

    $foreign = test()->deleteJson('/api/v1/user/upload', ['path' => '/storage/December2026/04/OTHER/2612007A/2612007A-01/a.jpg']);
    $missing = test()->deleteJson('/api/v1/user/upload', ['path' => '/storage/'.$user->draftFolder().'/orders/December2026/04/none.jpg']);

    expect($foreign->status())->toBe($missing->status())
        ->and($foreign->json())->toBe($missing->json());
});

it('uploads into a draft folder keyed by the account id and deletes it again', function () {
    $user = uploadOwnershipCustomer('admin');

    $path = test()->post('/api/v1/user/upload', ['file' => UploadedFile::fake()->image('a.jpg'), 'folder' => 'orders'])
        ->assertOk()->json('result');

    expect($path)->toStartWith('/storage/u'.$user->id.'/');

    test()->deleteJson('/api/v1/user/upload', ['path' => $path])->assertOk()->assertJsonPath('status', true);
    Storage::disk('public')->assertMissing(substr($path, strlen('/storage/')));
});
