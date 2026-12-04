<?php

use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Fields the admin "Tin hàng ngày" tab reads: `payment_confirmed` on order rows and
 * `last_order_id` on the inactive-customer rows (to open the order).
 */
function drfUser(string $isStaff = User::IS_USER, ?string $roleName = null): User
{
    $user = User::query()->create([
        'name' => 'U '.fake()->unique()->numerify('####'),
        'username' => 'drf-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ]);

    if ($roleName !== null) {
        $user->roles()->attach(Role::query()->firstOrCreate(['name' => $roleName], ['description' => $roleName])->id);
    }

    return $user->fresh();
}

it('returns payment_confirmed on sample orders and last_order_id on inactive customers', function () {
    Http::fake();

    $sample = Order::forceCreate([
        'user_id' => drfUser()->id,
        'code' => 'DRF000001',
        'status' => Order::STATUS_CREATED,
        'total_amount' => 100000,
        'notes' => 'in mẫu',
        'payment_confirmed' => true,
    ]);

    $idle = drfUser();
    $old = Order::forceCreate([
        'user_id' => $idle->id,
        'code' => 'DRF000002',
        'status' => Order::STATUS_DELIVERED,
        'total_amount' => 50000,
    ]);
    $old->forceFill(['created_at' => now()->subDays(10)])->saveQuietly();

    Sanctum::actingAs(drfUser(User::IS_STAFF, 'admin'));
    $result = $this->getJson('/api/v1/admin/daily-reports')->assertOk()->assertJsonPath('status', true)->json('result.daily_news');

    $sampleRow = collect($result['sample_orders']['items'])->firstWhere('id', $sample->id);
    $idleRow = collect($result['inactive_7_days'])->firstWhere('user_id', $idle->id);

    expect($sampleRow['payment_confirmed'])->toBeTrue()
        ->and($idleRow['last_order_id'])->toBe($old->id);
});
