<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Files on the public disk are served by extension. The upload used to keep the client's extension, so JPEG
 * bytes named `x.html` (which pass `mimes:jpg`) came back as text/html on the api domain: stored XSS.
 */
beforeEach(fn () => Storage::fake('public'));

function extensionUser(string $isStaff = User::IS_USER): User
{
    return User::forceCreate([
        'name' => 'Ext', 'username' => 'ext-'.$isStaff, 'email' => "ext-{$isStaff}@example.com", 'password' => bcrypt('x'),
        'status' => User::ACTIVE, 'is_staff' => $isStaff, 'shop_name' => 'Shop ext',
    ]);
}

/** Real JPEG bytes under a name of the caller's choosing. */
function jpegNamed(string $clientName): UploadedFile
{
    $fake = UploadedFile::fake()->image('real.jpg');
    $path = tempnam(sys_get_temp_dir(), 'jpg');
    copy($fake->getRealPath(), $path);

    return new UploadedFile($path, $clientName, 'image/jpeg', null, true);
}

function htmlNamed(string $clientName): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'html');
    file_put_contents($path, '<!doctype html><html><body><script>alert(1)</script></body></html>');

    return new UploadedFile($path, $clientName, 'image/jpeg', null, true);
}

it('names the stored file after its bytes, not the client extension', function () {
    Sanctum::actingAs(extensionUser());

    $path = test()->withHeaders(['Accept' => 'application/json'])->post('/api/v1/user/upload', ['file' => jpegNamed('x.html'), 'folder' => 'uploads'])
        ->assertOk()->assertJsonPath('status', true)->json('result');

    expect($path)->toEndWith('.jpg');
    expect(collect(Storage::disk('public')->allFiles())->filter(fn ($f) => str_ends_with($f, '.html')))->toBeEmpty();
});

it('refuses a non-image delivery proof', function () {
    Sanctum::actingAs(extensionUser(User::IS_STAFF));
    $order = Order::query()->create(['code' => 'EXT0001', 'user_id' => extensionUser()->id, 'status' => Order::STATUS_CANCELLED, 'total_amount' => 0, 'rush' => false, 'rush_surcharge' => 0]);

    test()->post("/api/v1/admin/orders/{$order->id}/delivery-proof", ['image' => htmlNamed('proof.html')], ['Accept' => 'application/json'])
        ->assertStatus(422);

    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});
