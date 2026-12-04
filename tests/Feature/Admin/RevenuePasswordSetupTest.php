<?php

use App\Models\Role;
use App\Models\User;
use App\Support\RevenueSecurityGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The guard keeps its config in storage/app: point it at a throw-away folder.
    $this->storageDir = sys_get_temp_dir().'/revenue-'.uniqid();
    File::ensureDirectoryExists($this->storageDir.'/app');
    $this->app->useStoragePath($this->storageDir);
});

afterEach(function () {
    File::deleteDirectory($this->storageDir);
});

function revenueStaff(string $role): User
{
    $user = User::forceCreate([
        'name' => 'Revenue '.$role, 'username' => 'rev-'.$role, 'email' => "rev-{$role}@example.com",
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]);
    $user->roles()->sync([Role::query()->firstOrCreate(['name' => $role], ['display_name' => $role, 'description' => $role])->id]);

    return $user;
}

function revenueSetup(string $password, ?string $confirmation = null)
{
    return test()->postJson('/api/v1/admin/overview', [
        'action' => 'setup', 'password' => $password, 'password_confirmation' => $confirmation ?? $password,
    ]);
}

it('has no default password on a fresh install', function () {
    Sanctum::actingAs(revenueStaff(User::ROLE_SUPER_ADMIN));

    $this->getJson('/api/v1/admin/overview')->assertForbidden()
        ->assertJsonPath('code', 'REVENUE_LOCKED')->assertJsonPath('password_set', false);
    $this->postJson('/api/v1/admin/overview', ['password' => 'anything-at-all'])
        ->assertStatus(409)->assertJsonPath('code', 'REVENUE_PASSWORD_NOT_SET');

    expect(RevenueSecurityGuard::isConfigured())->toBeFalse()
        ->and(File::exists(RevenueSecurityGuard::configPath()))->toBeFalse();
});

it('lets a super-admin set the first password, stored as bcrypt, and unlocks with it', function () {
    Sanctum::actingAs(revenueStaff(User::ROLE_SUPER_ADMIN));

    revenueSetup('short7c')->assertUnprocessable();
    revenueSetup('long-enough-1', 'different-2')->assertUnprocessable();
    $token = revenueSetup('long-enough-1')->assertOk()->assertJsonPath('status', true)->json('revenue_token');

    expect(Hash::info(RevenueSecurityGuard::getConfig()['password_hash'])['algoName'])->toBe('bcrypt')
        ->and(RevenueSecurityGuard::verifyPassword('long-enough-1'))->toBeTrue();
    $this->withHeader('X-Revenue-Token', $token)->getJson('/api/v1/admin/overview')->assertOk();
});

it('refuses a second setup once a password exists', function () {
    Sanctum::actingAs(revenueStaff(User::ROLE_SUPER_ADMIN));
    revenueSetup('long-enough-1')->assertOk();

    revenueSetup('another-pass-2')->assertStatus(409)->assertJsonPath('code', 'REVENUE_PASSWORD_ALREADY_SET');
    expect(RevenueSecurityGuard::verifyPassword('another-pass-2'))->toBeFalse();
});

it('does not let an admin who is not super-admin set it', function () {
    Sanctum::actingAs(revenueStaff(User::ROLE_ADMIN));

    revenueSetup('long-enough-1')->assertForbidden();
    expect(RevenueSecurityGuard::isConfigured())->toBeFalse();
});

it('still accepts a legacy plain-text password and re-stores it as bcrypt', function () {
    File::put(RevenueSecurityGuard::configPath(), json_encode(['password' => 'legacy-plain', 'version' => 3]));
    Sanctum::actingAs(revenueStaff(User::ROLE_SUPER_ADMIN));

    $this->postJson('/api/v1/admin/overview', ['password' => 'wrong-guess'])->assertForbidden();
    $this->postJson('/api/v1/admin/overview', ['password' => 'legacy-plain'])->assertOk()->assertJsonPath('status', true);

    $config = RevenueSecurityGuard::getConfig();
    expect(Hash::info($config['password_hash'])['algoName'])->toBe('bcrypt')
        ->and($config['version'])->toBe(3);
});
