<?php

use App\Models\User;
use App\Services\Order\MonthlyCustomerRevenueReportService;
use App\Support\RevenueSecurityGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;

// Identities of a client (owner, report recipient, department accounts, IPs) come only from config.
// Empty config = nobody matches (fail closed).

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->storageDir = sys_get_temp_dir().'/identity-'.uniqid();
    File::ensureDirectoryExists($this->storageDir.'/app');
    $this->app->useStoragePath($this->storageDir);
    config(['services.workshop.callback_token' => '', 'services.workshop.url' => '']);
});

afterEach(function () {
    File::deleteDirectory($this->storageDir);
});

function identityStaff(string $email, array $attrs = []): User
{
    return User::forceCreate($attrs + [
        'name' => 'Staff '.$email, 'username' => 'u-'.md5($email), 'email' => $email,
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]);
}

function deptAlert(string $source): int
{
    return DB::table('system_alerts')->insertGetId([
        'source' => $source, 'order_code' => 'OD1', 'title' => 't', 'status' => 'pending',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('refuses system-alert endpoints to an anonymous local caller', function () {
    // Requests in tests come from 127.0.0.1, which used to be allow-listed.
    $this->getJson('/api/admin/system-alerts/active')->assertUnauthorized();
    $this->postJson('/api/admin/system-alerts/mute-all')->assertUnauthorized();
    $this->postJson('/api/admin/system-alerts/'.deptAlert('SYSTEM').'/resolve')->assertUnauthorized();
});

it('lets nobody send or resolve department reminders when no department email is configured', function () {
    config(['brand.department_reminder_emails' => ['go' => '', 'khung_t' => '', 'album' => '', 'print_trung' => '']]);
    Sanctum::actingAs(identityStaff('go@example.com'));

    $this->postJson('/api/admin/orders/remind-department', ['order_code' => 'NOPE', 'department' => 'go'])->assertForbidden();
    $this->postJson('/api/admin/system-alerts/'.deptAlert('DEPT_REMIND_GO').'/resolve')->assertForbidden();
});

it('routes department reminders to the configured account only', function () {
    config(['brand.department_reminder_emails' => ['go' => 'Go@Example.com', 'khung_t' => '', 'album' => '', 'print_trung' => '']]);
    Sanctum::actingAs(identityStaff('go@example.com'));

    // Passes the department gate, then fails on the missing order.
    $this->postJson('/api/admin/orders/remind-department', ['order_code' => 'NOPE', 'department' => 'go'])->assertNotFound();
    $this->postJson('/api/admin/orders/remind-department', ['order_code' => 'NOPE', 'department' => 'album'])->assertForbidden();
    $this->postJson('/api/admin/system-alerts/'.deptAlert('DEPT_REMIND_GO').'/resolve')->assertOk()->assertJsonPath('success', true);
    $this->postJson('/api/admin/system-alerts/'.deptAlert('DEPT_REMIND_ALBUM').'/resolve')->assertForbidden();

    $visible = collect($this->getJson('/api/admin/system-alerts/active')->assertOk()->json('alerts'))->pluck('source');
    expect($visible)->not->toContain('DEPT_REMIND_ALBUM');
});

it('marks the revenue log owner only by the configured owner email', function () {
    $legacyOwner = identityStaff('legacy@example.com', ['username' => 'legacy-admin']);
    $owner = identityStaff('owner@example.com');
    $request = fn (User $u) => tap(Request::create('/x'), fn ($r) => $r->setUserResolver(fn () => $u));

    config(['brand.owner_user_email' => '']);
    RevenueSecurityGuard::appendLog($request($legacyOwner), $legacyOwner, 'unlock_success', 'S');
    RevenueSecurityGuard::appendLog($request($owner), $owner, 'unlock_success', 'S');
    expect(collect(RevenueSecurityGuard::getRecentLogs())->pluck('is_owner')->all())->toBe([false, false]);

    config(['brand.owner_user_email' => 'OWNER@example.com']);
    RevenueSecurityGuard::appendLog($request($owner), $owner, 'unlock_success', 'S');
    RevenueSecurityGuard::appendLog($request($legacyOwner), $legacyOwner, 'unlock_success', 'S');
    expect(collect(RevenueSecurityGuard::getRecentLogs(2))->pluck('is_owner')->all())->toBe([false, true])
        ->and(User::systemOwner()?->is($owner))->toBeTrue();
});

it('has no default monthly report recipient unless one is configured', function () {
    $boss = identityStaff('boss@example.com');

    config(['brand.revenue_report_admin_email' => '']);
    expect(app(MonthlyCustomerRevenueReportService::class)->getConfig()['recipients'])->toBe([]);

    File::delete(MonthlyCustomerRevenueReportService::configPath());
    config(['brand.revenue_report_admin_email' => 'boss@example.com']);
    $recipients = app(MonthlyCustomerRevenueReportService::class)->getConfig()['recipients'];
    expect($recipients)->toHaveCount(1)
        ->and($recipients[0]['admin_user_id'])->toBe($boss->id)
        ->and($recipients[0]['email'])->toBe('boss@example.com');
});

it('refuses monthly report links when APP_KEY is empty', function () {
    $service = app(MonthlyCustomerRevenueReportService::class);
    $token = $service->generateReportToken(2026, 5);
    expect($service->verifyReportToken($token))->toBe(['year' => 2026, 'month' => 5]);

    config(['app.key' => '']);
    expect($service->verifyReportToken($token))->toBeNull()
        ->and(fn () => $service->generateReportToken(2026, 5))->toThrow(RuntimeException::class);
});

it('gives the wood + T-frame pair only to configured usernames', function () {
    $user = identityStaff('prod@example.com', ['username' => 'prod-dual']);

    config(['brand.go_and_khung_t_usernames' => []]);
    expect($user->getProductionDepartments())->toBe([]);

    config(['brand.go_and_khung_t_usernames' => ['prod-dual']]);
    expect($user->getProductionDepartments())->toBe(['go', 'khung_t']);
});

it('grants counter rights by username only when the username is configured', function () {
    $user = identityStaff('counter@example.com', ['username' => 'Counter-One']);

    config(['brand.counter_staff_usernames' => []]);
    expect($user->canEditDeliveryInfo())->toBeFalse();

    config(['brand.counter_staff_usernames' => ['counter-one']]);
    expect($user->canEditDeliveryInfo())->toBeTrue();
});

it('resolves no in-house account when none is configured', function () {
    identityStaff('inhouse@example.com');

    config(['brand.inhouse_user_email' => '']);
    expect(User::inhouseUserId())->toBeNull();

    config(['brand.inhouse_user_email' => 'inhouse@example.com']);
    expect(User::inhouseUserId())->toBeInt();
});
