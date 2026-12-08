<?php

use App\Jobs\CreateAccountantInvoiceJob;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Admin\Models\SettingField;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Pgsql');

// SO-payload tests written before the 18/11/2026 milestone (AccountantSyncMilestone): a successful SO now
// fires the HD signal at once, and their Http::assertSent closures read `items` off EVERY recorded request.
// HD has its own suite (CreateAccountantInvoiceJobTest); here only the follow-up dispatch is faked.
pest()->beforeEach(fn () => Bus::fake([CreateAccountantInvoiceJob::class]))->in(
    'Feature/SyncOrderToAccountantJobTest.php', // 🔒 locked, cannot carry the fake itself
    'Feature/SyncOrderAccessoryAndRushTest.php',
    'Feature/Order/DiscountExceedsLineTotalTest.php',
    'Feature/Order/DiscountOnExtraImagesTest.php',
);

// 🔒 ListAccountantBacklogTest asserts "no job at all" after creating fixture orders, but creating an
// order also rings staff (OrderObserver::created → SendOrderPushJob). Fixture orders are not new
// customer orders, so mute only that model event there.
pest()->beforeEach(fn () => Event::fake(['eloquent.created: '.Order::class]))->in('Feature/ListAccountantBacklogTest.php');

/**
 * Ghi giá trị cho một setting field trong test.
 *
 * Test chỉ chạy migration chứ KHÔNG chạy `SettingSeeder`, nên bảng `settings`
 * rỗng và mọi migration thêm setting field đều return sớm vì không tìm thấy group.
 * `setting_fields.group_id` lại là NOT NULL → tự tạo thẳng setting field sẽ nổ
 * `SQLSTATE[23000]`. Helper này dựng group cha trước rồi mới ghi field.
 *
 * @param  array<string, mixed>  $attributes  Ghi đè name/type/... nếu test cần
 */
function setSettingFieldValue(
    string $slug,
    string|int $value,
    array $attributes = [],
    string $groupSlug = 'product-settings',
): SettingField {
    $groupId = DB::table('settings')->where('slug', $groupSlug)->value('id')
        ?? DB::table('settings')->insertGetId([
            'name' => $groupSlug,
            'slug' => $groupSlug,
            'order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

    return SettingField::query()->updateOrCreate(
        ['slug' => $slug],
        array_merge([
            'group_id' => $groupId,
            'name' => $slug,
            'type' => 'text',
            'value' => (string) $value,
        ], $attributes),
    );
}

/** Give a staff test user a fresh role holding the given `permissions.key`s (what `admin.permission:<key>` checks). */
function grantPermissions(User $user, string ...$keys): User
{
    $role = Role::query()->create(['name' => 'test-role-'.$user->id.'-'.uniqid(), 'description' => 'test']);
    foreach ($keys as $key) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['key' => $key], ['name' => $key])->id);
    }
    $user->roles()->attach($role->id);

    return $user;
}

/** A customer row saved before codes were auto-assigned. */
function withoutCustomerCode(User $user): User
{
    DB::table('users')->where('id', $user->id)->update(['customer_code' => null]);

    return $user->refresh();
}
