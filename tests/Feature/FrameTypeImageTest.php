<?php

use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function actingAsAdmin(string $username): User
{
    $user = User::factory()->create([
        'username' => $username,
        'is_staff' => User::IS_STAFF,
        'status' => User::ACTIVE,
    ]);
    Sanctum::actingAs($user);

    return $user;
}

it('stores and updates the image on a frame type', function () {
    actingAsAdmin('admin-frame-type-image');

    $this->postJson('/api/v1/admin/frame-types', [
        'code' => 'vn',
        'name' => 'Vien nhua',
        'image' => '/storage/admin/frame-types/July2026/17/vien-nhua.webp',
        'is_active' => true,
    ])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.code', 'VN')
        ->assertJsonPath('result.image', '/storage/admin/frame-types/July2026/17/vien-nhua.webp');

    $frameType = FrameType::query()->where('code', 'VN')->firstOrFail();

    $this->putJson('/api/v1/admin/frame-types/'.$frameType->id, [
        'code' => 'VN',
        'name' => 'Vien nhua',
        'image' => null,
        'is_active' => true,
    ])
        ->assertOk()
        ->assertJsonPath('result.image', null);

    expect($frameType->fresh()->image)->toBeNull();
});

it('ignores an image sent to a frame group', function () {
    actingAsAdmin('admin-frame-group-no-image');

    $this->postJson('/api/v1/admin/frame-groups', [
        'code' => 'hk',
        'name' => 'Hop kim',
        'image' => '/storage/admin/frame-groups/July2026/17/hop-kim.webp',
        'is_active' => true,
    ])
        ->assertOk()
        ->assertJsonPath('result.code', 'HK')
        ->assertJsonPath('result.image', null);

    expect(FrameGroup::query()->where('code', 'HK')->firstOrFail()->getAttributes())
        ->not->toHaveKey('image');
});
