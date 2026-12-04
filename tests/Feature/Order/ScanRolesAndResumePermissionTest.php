<?php

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ResumeOrderPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * API-18 / API-21: scan and resume decide by real roles / the `resume-order` permission,
 * never by guessing from a username or a role-name substring.
 */
beforeEach(function () {
    Http::fake();
    Bus::fake([ComposeOrderImagesJob::class, SyncOrderToAccountantJob::class]);
});

function srpStaff(string $username, ?string $roleName = null, array $permissionKeys = []): User
{
    $user = User::query()->create([
        'name' => 'U '.fake()->unique()->numerify('####'),
        'username' => $username,
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);

    if ($roleName !== null) {
        $role = Role::query()->firstOrCreate(['name' => $roleName], ['description' => $roleName]);
        foreach ($permissionKeys as $key) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['key' => $key], ['name' => $key])->id]);
        }
        $user->roles()->attach($role->id);
    }

    return $user->fresh();
}

function srpOrder(string $status): Order
{
    return Order::forceCreate([
        'user_id' => srpStaff('srp-customer')->id,
        'code' => 'SRP'.fake()->unique()->numerify('######'),
        'status' => $status,
        'total_amount' => 100000,
    ]);
}

it('hands a produced order over only for a delivery role, not for a lookalike username or role name', function (string $username, ?string $roleName) {
    $order = srpOrder(Order::STATUS_PRODUCED);
    Sanctum::actingAs(srpStaff($username, $roleName));

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $order->code]);

    expect($order->fresh()->status)->not->toBe(Order::STATUS_DELIVERING);
})->with([
    'username contains quay' => ['quay-desk', null],
    'username contains ship' => ['ship-desk', 'warehouse'],
    'role name contains Quầy' => ['srp-a', 'Quầy lễ tân'],
]);

it('hands a produced order over for every exact counter role name', function (string $roleName) {
    $order = srpOrder(Order::STATUS_PRODUCED);
    Sanctum::actingAs(srpStaff('srp-counter', $roleName));

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $order->code])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.is_delivering', true)
        ->assertJsonMissingPath('result.is_delivered');

    expect($order->fresh()->status)->toBe(Order::STATUS_DELIVERING);
})->with(['Quầy', 'quầy', 'Quay', 'quay']);

it('never hands over for a printing (In) account, even with a counter role too', function () {
    $order = srpOrder(Order::STATUS_PRODUCED);
    $user = srpStaff('srp-in', 'In');
    $user->roles()->attach(Role::query()->firstOrCreate(['name' => 'Quầy'], ['description' => 'Quầy'])->id);
    Sanctum::actingAs($user->fresh());

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $order->code]);

    expect($order->fresh()->status)->not->toBe(Order::STATUS_DELIVERING);
});

/** Same state a fresh `db:seed` leaves: roles + permissions from PermissionSeeder (it attaches users 1-3 to roles). */
function srpSeedRoles(): void
{
    foreach (range(1, 3) as $i) {
        srpStaff("srp-filler-{$i}");
    }
    test()->seed(PermissionSeeder::class);
}

it('resume-to-printing after a fresh seed: moderator may, a role without the permission gets 403', function () {
    srpSeedRoles();
    $order = srpOrder(Order::STATUS_CANCELLED);

    Sanctum::actingAs(srpStaff('srp-editor', 'editor'));
    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")
        ->assertForbidden()
        ->assertJsonPath('status', false);
    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELLED);

    Sanctum::actingAs(srpStaff('srp-moderator', User::ROLE_MODERATOR));
    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")->assertOk()->assertJsonPath('status', true);
    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTING);
});

it('resume-to-printing on an existing server: the seeder the migration runs grants the Quầy role, a custom role needs the permission', function () {
    $order = srpOrder(Order::STATUS_CANCELLED);
    Role::query()->create(['name' => 'Quầy', 'description' => 'Quầy']);
    (new ResumeOrderPermissionSeeder)->run();

    Sanctum::actingAs(srpStaff('srp-warehouse', 'warehouse'));
    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")->assertForbidden();

    Sanctum::actingAs(srpStaff('srp-counter2', 'Quầy'));
    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")->assertOk();
    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTING);
});

it('resume-to-printing: any role holding the permission may resume', function () {
    $order = srpOrder(Order::STATUS_CANCELLED);

    Sanctum::actingAs(srpStaff('srp-granted', 'counter', [User::PERMISSION_RESUME_ORDER]));
    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")->assertOk()->assertJsonPath('status', true);
    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTING);
});

it('resume-to-printing does not re-dispatch the SO of an already synced order (API-21)', function () {
    $order = srpOrder(Order::STATUS_CANCELLED);
    $order->forceFill(['accountant_synced_at' => now()])->save();
    Sanctum::actingAs(srpStaff('srp-admin2', User::ROLE_ADMIN));

    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")->assertOk();

    Bus::assertNotDispatched(SyncOrderToAccountantJob::class);
});

it('resume-to-printing: a username containing quay is not enough', function () {
    $order = srpOrder(Order::STATUS_CANCELLED);
    Sanctum::actingAs(srpStaff('quay-desk'));

    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")->assertForbidden();
    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELLED);
});

it('resume-to-printing: admins keep working without any permission row', function () {
    $order = srpOrder(Order::STATUS_CANCELLED);
    Sanctum::actingAs(srpStaff('srp-admin', User::ROLE_ADMIN));

    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")->assertOk();
    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTING);
});

it('the migration creates the resume-order permission', function () {
    expect(Permission::query()->where('key', User::PERMISSION_RESUME_ORDER)->exists())->toBeTrue();
});
