<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * POST /v1/admin/upload (catalog images) used to keep the client's extension and allowed svg, so an svg with a
 * script, or any image bytes named `.svg`, was served from the api origin as image/svg+xml: stored XSS.
 */
beforeEach(function () {
    Storage::fake('public');
    Sanctum::actingAs(User::forceCreate([
        'name' => 'Staff', 'username' => 'img-staff', 'email' => 'img-staff@example.com', 'password' => bcrypt('x'),
        'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]));
});

function adminUploadFile(string $bytes, string $clientName, string $clientMime): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'adm');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $clientName, $clientMime, null, true);
}

it('refuses an svg upload', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.domain)</script></svg>';

    test()->post('/api/v1/admin/upload', ['image' => adminUploadFile($svg, 'logo.svg', 'image/svg+xml'), 'folder' => 'products'], ['Accept' => 'application/json'])
        ->assertJsonPath('status', false);

    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});

it('names a catalog image after its bytes, not the client extension', function () {
    $fake = UploadedFile::fake()->image('real.jpg');

    $path = test()->post('/api/v1/admin/upload', ['image' => adminUploadFile(file_get_contents($fake->getRealPath()), 'frame.svg', 'image/svg+xml'), 'folder' => 'products'], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('status', true)->json('result');

    expect($path)->toStartWith('/storage/admin/products/')->toEndWith('frame.jpg');
});
