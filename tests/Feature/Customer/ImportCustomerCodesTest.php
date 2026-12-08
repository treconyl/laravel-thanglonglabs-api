<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * `customer:import-codes` — nạp mã khách hàng do kế toán chốt.
 *
 * Mã đã cấp là khoá sổ cái bên kế toán, ghi nhầm rồi sửa lại là chứng từ nằm rải ở hai
 * đối tượng. Nên lệnh mặc định CHẠY THỬ, và bất kỳ dòng lỗi nào cũng chặn ghi CẢ FILE.
 */
function importCodeShop(string $suffix, array $overrides = []): User
{
    return User::forceCreate(array_merge([
        'name' => 'Shop '.$suffix,
        'username' => 'ic-'.$suffix,
        'email' => 'ic-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'shop_name' => 'Shop '.$suffix,
    ], $overrides));
}

/**
 * @param  array<int, array{0: int|string, 1: string}>  $rows
 */
function importCodeCsv(array $rows, bool $withBom = true): string
{
    $path = tempnam(sys_get_temp_dir(), 'codes').'.csv';
    $handle = fopen($path, 'w');
    if ($withBom) {
        fwrite($handle, "\xEF\xBB\xBF");
    }
    fputcsv($handle, ['ID', 'Tên cửa hàng', 'MÃ CHỐT']);
    foreach ($rows as $row) {
        fputcsv($handle, [$row[0], 'x', $row[1]]);
    }
    fclose($handle);

    return $path;
}

it('chạy thử thì KHÔNG ghi gì', function () {
    $shop = importCodeShop('thu');

    $this->artisan('customer:import-codes', ['file' => importCodeCsv([[$shop->id, '24042']])])
        ->assertSuccessful();

    expect($shop->fresh()->customer_code)->toBe('KH-'.$shop->id);
});

it('ghi khi có --apply', function () {
    $a = importCodeShop('a');
    $b = importCodeShop('b');

    $this->artisan('customer:import-codes', [
        'file' => importCodeCsv([[$a->id, '24042'], [$b->id, '221025']]),
        '--apply' => true,
    ])->assertSuccessful();

    expect($a->fresh()->customer_code)->toBe('24042')
        ->and($b->fresh()->customer_code)->toBe('221025');
});

it('đọc được file có BOM của Excel', function () {
    // Không cắt BOM thì tên cột đầu là "\xEF\xBB\xBFID", lệnh báo thiếu cột và bỏ cả file.
    $shop = importCodeShop('bom');

    $this->artisan('customer:import-codes', [
        'file' => importCodeCsv([[$shop->id, '228017']], withBom: true),
        '--apply' => true,
    ])->assertSuccessful();

    expect($shop->fresh()->customer_code)->toBe('228017');
});

it('bỏ qua dòng để trống mã, không xoá mã cũ', function () {
    $giu = importCodeShop('giu', ['customer_code' => '24042']);
    $trong = importCodeShop('trong');

    $this->artisan('customer:import-codes', [
        'file' => importCodeCsv([[$giu->id, ''], [$trong->id, '']]),
        '--apply' => true,
    ])->assertSuccessful();

    expect($giu->fresh()->customer_code)->toBe('24042')
        ->and($trong->fresh()->customer_code)->toBe('KH-'.$trong->id);
});

it('một dòng lỗi thì chặn ghi CẢ FILE', function () {
    // Nạp nửa vời còn tệ hơn không nạp: người chạy tưởng xong, thực tế thiếu khách.
    $tot = importCodeShop('tot');
    $file = importCodeCsv([[$tot->id, '24042'], [999999, '24043']]);

    $this->artisan('customer:import-codes', ['file' => $file, '--apply' => true])
        ->assertFailed();

    expect($tot->fresh()->customer_code)->toBe('KH-'.$tot->id);
});

it('chặn hai dòng trong cùng file dùng chung một mã', function () {
    $a = importCodeShop('trung-a');
    $b = importCodeShop('trung-b');

    $this->artisan('customer:import-codes', [
        'file' => importCodeCsv([[$a->id, '24042'], [$b->id, '24042']]),
        '--apply' => true,
    ])->assertFailed();

    expect($a->fresh()->customer_code)->toBe('KH-'.$a->id)
        ->and($b->fresh()->customer_code)->toBe('KH-'.$b->id);
});

it('chặn mã đang thuộc về khách khác', function () {
    importCodeShop('chu-cu', ['customer_code' => '24042']);
    $moi = importCodeShop('nguoi-moi');

    $this->artisan('customer:import-codes', [
        'file' => importCodeCsv([[$moi->id, '24042']]),
        '--apply' => true,
    ])->assertFailed();

    expect($moi->fresh()->customer_code)->toBe('KH-'.$moi->id);
});

it('không đè mã cũ nếu thiếu --force', function () {
    $shop = importCodeShop('da-co', ['customer_code' => '24042']);
    $file = importCodeCsv([[$shop->id, '24099']]);

    $this->artisan('customer:import-codes', ['file' => $file, '--apply' => true])
        ->assertFailed();

    expect($shop->fresh()->customer_code)->toBe('24042');

    $this->artisan('customer:import-codes', ['file' => $file, '--apply' => true, '--force' => true])
        ->assertSuccessful();

    expect($shop->fresh()->customer_code)->toBe('24099');
});

it('chặn đặt mã lên tài khoản nhân viên', function () {
    // Sync luôn resolve về chủ shop nên mã đặt ở nhân viên không bao giờ được dùng —
    // im lặng nhận vào là để người ta tưởng đã cấp mã rồi.
    $chu = importCodeShop('chu');
    $nv = importCodeShop('nv', ['parent_user_id' => $chu->id]);

    $this->artisan('customer:import-codes', [
        'file' => importCodeCsv([[$nv->id, '24042']]),
        '--apply' => true,
    ])->assertFailed();

    expect($nv->fresh()->customer_code)->toBeNull();
});

it('từ chối mã sai định dạng', function () {
    $shop = importCodeShop('sai');

    $this->artisan('customer:import-codes', [
        'file' => importCodeCsv([[$shop->id, '24 042']]),
        '--apply' => true,
    ])->assertFailed();

    expect($shop->fresh()->customer_code)->toBe('KH-'.$shop->id);
});

it('báo lỗi khi file thiếu cột MÃ CHỐT', function () {
    $path = tempnam(sys_get_temp_dir(), 'codes').'.csv';
    file_put_contents($path, "ID,Ten\n1,abc\n");

    $this->artisan('customer:import-codes', ['file' => $path])->assertFailed();
});

it('đổi mã thì bảo kế toán đổi tên đối tượng, và không ghi dòng bị từ chối', function () {
    config([
        'services.accountant_sync.enabled' => true,
        'services.accountant_sync.endpoint' => 'https://ketoan.test/api/order-sync',
        'services.accountant_sync.token' => 'secret',
    ]);
    $ok = importCodeShop('duoc');
    $refused = importCodeShop('bi-tu-choi');

    Http::fake(['ketoan.test/*' => fn ($request) => Http::response(['status' => true, 'result' => [
        'code_renames' => [],
        'errors' => $request['customers'][0]['code'] === '24043' ? [['code' => '24043', 'message' => 'Đã thuộc đối tượng khác.']] : [],
    ]])]);

    $this->artisan('customer:import-codes', ['file' => importCodeCsv([[$ok->id, '24042'], [$refused->id, '24043']]), '--apply' => true])
        ->expectsOutputToContain('Đã thuộc đối tượng khác.')
        ->assertFailed();

    expect($ok->fresh()->customer_code)->toBe('24042')
        ->and($refused->fresh()->customer_code)->toBe('KH-'.$refused->id);
    Http::assertSent(fn ($request) => $request['customers'][0]['previous_code'] === 'KH-'.$ok->id);
});
