<?php

/**
 * NÚT "Đồng bộ kế toán" trên màn Khách hàng — `POST /v1/admin/customer/sync-accountant`.
 *
 * Đẩy CẢ danh mục sang phần mềm kế toán trong một cú bấm. Vì cú bấm đó GHI ĐÈ tên / người
 * liên hệ / SĐT / email của đối tượng trùng mã trong sổ kế toán THẬT và không có nút hoàn
 * tác, ba thứ phải khoá lại:
 *
 *  1. QUYỀN. Nhóm route `/v1/admin` chỉ có `auth:sanctum`, token của khách hàng thường vẫn
 *     lọt qua tầng auth — thiếu `admin.permission:update-customer` là ai cũng tự châm được
 *     một lượt ghi đè hơn 100 dòng.
 *  2. DANH SÁCH BỊ GHI ĐÈ phải về tới màn hình, không chỉ con số đếm — đây là lý do endpoint
 *     chạy đồng bộ chứ không đẩy vào queue.
 *  3. Cùng TẬP KHÁCH với lịch `customer:push-accountant`: nhân viên (sub-account) dùng chung
 *     pháp nhân với chủ shop, đẩy sang là đẻ đối tượng thừa.
 */

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const SYNC_URL = '/api/v1/admin/customer/sync-accountant';

beforeEach(function () {
    config([
        'services.accountant_sync.enabled' => true,
        'services.accountant_sync.endpoint' => 'https://ketoan.test/api/order-sync',
        'services.accountant_sync.partner_endpoint' => null,
        'services.accountant_sync.token' => 'secret-hai-chieu',
        'services.accountant_sync.token_header' => 'X-WORKSHOP-TOKEN',
    ]);
});

function syncUser(string $suffix, string $isStaff = User::IS_USER, array $overrides = []): User
{
    return User::forceCreate(array_merge([
        'name' => 'Người '.$suffix,
        'username' => 'sync-'.$suffix,
        'email' => 'sync-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'shop_name' => 'Shop '.$suffix,
    ], $overrides));
}

/** Nhân sự nội bộ CÓ quyền `update-customer`. */
function syncAdmin(): User
{
    $admin = syncUser('admin', User::IS_STAFF);
    $perm = Permission::query()->firstOrCreate(['key' => 'update-customer'], ['name' => 'Sửa khách hàng']);
    $role = Role::query()->create(['name' => 'admin-sync', 'description' => 't']);
    $role->permissions()->attach($perm->id);
    $admin->roles()->attach($role->id);

    return $admin->fresh();
}

/**
 * Nguyên văn MỘT dòng bị kế toán từ chối, chép từ lượt chạy thật 06/09/2026.
 *
 * Dài, xuống dòng, có dấu ngoặc kép — và ĐÚNG như vậy mới có giá trị: đây là thứ kế toán
 * đọc để biết phải gộp mã nào. Test giữ nó nguyên văn để chứng minh endpoint không cắt cụt
 * bằng `…`, không `mb_substr`, không nuốt dấu.
 */
const REJECTED_MESSAGE = 'Mã "027007": danh mục đối tượng đang có 2 dòng chỉ khác nhau số 0 ở đầu — 027007 "HOÀNG CUNG TB" (0 chứng từ); 27007 "HOÀNG CUNG ( HĐ KO GIÁ)" (19 chứng từ). Danh mục đang có hai dòng cho cùng một khách — gộp/chốt một mã rồi hãy đồng bộ. Chưa gộp thì dòng này KHÔNG được ghi gì, vì ghi vào nhầm dòng là hỏng vĩnh viễn.';

/**
 * Kế toán trả lời theo ĐÚNG hợp đồng `PartnerSyncService::sync()`.
 *
 * 🚨 KHUÔN Ở ĐÂY PHẢI LÀ KHUÔN THẬT, không phải khuôn tiện cho test.
 * `PartnerSyncController::store()` bên kế toán trả `overwritten[] = ['code' => …,
 * 'changes' => ['name' => ['from' => …, 'to' => …]]]` — KHÔNG có khoá `old`/`new` ở cấp
 * dòng. Bản test trước bịa khuôn phẳng `['code','old','new']`, thế là nó chứng minh
 * `overwritesFrom()` đọc được đúng dữ liệu do chính nó bịa, trong khi với khuôn thật thì
 * hàm đó trả về chuỗi rỗng và bảng xem trước in "(kế toán không trả tên cũ)" cho mọi dòng.
 *
 * Mặc định khai ĐỦ 9 khoá của hợp đồng (kể cả khoá rỗng) chứ không chỉ mấy khoá đang dùng:
 * khoá vắng mặt và khoá rỗng là hai chuyện khác nhau, và bốn nhóm mới
 * (`filled`/`restored`/`matched_by_normalized_code`/`phone_kept`) vừa bị vứt bớt đúng vì
 * không ai fake chúng nên không ai thấy chúng biến mất.
 */
function fakeAccountant(array $result = []): void
{
    Http::fake(['ketoan.test/*' => Http::response([
        'status' => true,
        'message' => 'ok',
        'result' => array_merge([
            'dry_run' => false,
            'overwrite' => true,
            'created' => [],
            'updated' => ['24042'],
            'unchanged' => [],
            'errors' => [],
            'overwritten' => [
                ['code' => '24042', 'changes' => [
                    'name' => ['from' => 'SHOP MẪU B _OHĐ - Tỉnh X', 'to' => 'SHOP MẪU B'],
                    'phone' => ['from' => '0912000111', 'to' => '0900004117'],
                ]],
            ],
            'overwritten_codes' => ['24042'],
            'filled' => [],
            'restored' => [],
            'matched_by_normalized_code' => [],
            'phone_kept' => [],
        ], $result),
    ])]);
}

it('chưa đăng nhập thì KHÔNG gọi được', function () {
    Http::fake();

    $this->postJson(SYNC_URL)->assertUnauthorized();

    Http::assertNothingSent();
});

it('token của KHÁCH HÀNG bị chặn — nhóm /v1/admin chỉ có auth:sanctum', function () {
    Http::fake();
    Sanctum::actingAs(syncUser('khach-thuong'));

    $this->postJson(SYNC_URL)->assertForbidden();

    Http::assertNothingSent();
});

it('nhân sự KHÔNG có quyền update-customer cũng bị chặn', function () {
    Http::fake();
    Sanctum::actingAs(syncUser('staff-tay-khong', User::IS_STAFF));

    $this->postJson(SYNC_URL)->assertForbidden();

    Http::assertNothingSent();
});

it('trả về DANH SÁCH ô bị ghi đè theo đúng khuôn kế toán, không chỉ con số đếm', function () {
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    fakeAccountant();

    $this->postJson(SYNC_URL)
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.sent', 1)
        ->assertJsonPath('result.updated', ['24042'])
        ->assertJsonPath('result.overwritten.0.code', '24042')
        // CẢ BỐN ô đều có thể bị đè, không riêng tên: đo thật 05/09 thì số dòng bị thay
        // SĐT (99) gần bằng số dòng đổi tên (103).
        ->assertJsonPath('result.overwritten.0.changes.name.from', 'SHOP MẪU B _OHĐ - Tỉnh X')
        ->assertJsonPath('result.overwritten.0.changes.name.to', 'SHOP MẪU B')
        ->assertJsonPath('result.overwritten.0.changes.phone.from', '0912000111')
        ->assertJsonPath('result.overwritten.0.changes.phone.to', '0900004117')
        ->assertJsonPath('result.overwritten.0.fields', ['name', 'phone'])
        // `old`/`new` giữ lại làm bí danh của ô tên cho `describeOverwrittenCodes()` bên
        // admin — bỏ đi là toast mất phần mô tả trong im lặng.
        ->assertJsonPath('result.overwritten.0.old', 'SHOP MẪU B _OHĐ - Tỉnh X')
        ->assertJsonPath('result.overwritten.0.new', 'SHOP MẪU B')
        ->assertJsonPath('result.stopped_early', false)
        ->assertJsonPath('message', 'Đã đồng bộ 1 khách: ghi đè 1, điền thêm 0, tạo mới 0, giữ nguyên 0, TỪ CHỐI 0.');
});

it('nút này XIN GHI ĐÈ tường minh — overwrite=true, và không phải chạy thử', function () {
    // Công tắc ghi đè nằm ở CHỖ NGƯỜI TA BẤM. Nút "Đồng bộ kế toán" đứng sau quyền
    // `update-customer` và người bấm biết mình đang đồng bộ cả danh mục ⇒ overwrite=true.
    // Đường bấm Lưu MỘT khách thì ngược lại — xem CustomerPushOnSaveTest.
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    fakeAccountant();

    $this->postJson(SYNC_URL)->assertOk();

    Http::assertSent(function ($request) {
        expect($request->data()['overwrite'])->toBeTrue()
            ->and($request->data()['dry_run'])->toBeFalse();

        return true;
    });
});

it('kế toán chỉ trả mã trần thì vẫn liệt kê được mã, không nuốt mất dòng', function () {
    // Hai repo do hai người sửa song song — khuôn có thể lệch. Mất chi tiết thì chịu,
    // nhưng KHÔNG được mất luôn cái mã, vì đó là thứ duy nhất lần ngược được.
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    fakeAccountant(['overwritten' => ['24042']]);

    $this->postJson(SYNC_URL)
        ->assertOk()
        ->assertJsonPath('result.overwritten.0.code', '24042')
        ->assertJsonPath('result.overwritten.0.changes', []);
});

it('đẩy đúng tập khách của lịch cron — bỏ nhân viên và khách chưa gán mã', function () {
    $chu = syncUser('chu-shop', User::IS_USER, ['customer_code' => '24042']);
    withoutCustomerCode(syncUser('chua-co-ma'));
    syncUser('nhan-vien', User::IS_USER, ['customer_code' => '24999', 'parent_user_id' => $chu->id]);

    Sanctum::actingAs(syncAdmin());
    fakeAccountant();

    $this->postJson(SYNC_URL)->assertOk();

    Http::assertSent(function ($request) {
        expect(array_column($request->data()['customers'], 'code'))->toBe(['24042']);

        return true;
    });
});

it('kế toán sập thì báo thất bại chứ không nuốt lỗi', function () {
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    Http::fake(['ketoan.test/*' => Http::response(['status' => false, 'message' => 'toang'], 500)]);

    $this->postJson(SYNC_URL)
        ->assertOk()
        ->assertJsonPath('status', false);
});

it('thiếu cấu hình token thì dừng, không gọi đi đâu cả', function () {
    config(['services.accountant_sync.token' => '']);
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    Http::fake();

    $this->postJson(SYNC_URL)
        ->assertOk()
        ->assertJsonPath('status', false);

    Http::assertNothingSent();
});

/**
 * ====================================================================================
 * VẾ THỨ HAI: "CÁI GÌ KHÔNG GHI ĐƯỢC, VÌ SAO"
 *
 * Kế toán tính ra bốn nhóm nữa ngoài `overwritten`, và endpoint này từng vứt sạch cả
 * bốn. Hậu quả không có lỗi nào báo: người bấm nút thấy "đã đồng bộ 224 khách", trong
 * khi 43 khách bị TỪ CHỐI và không dòng nào của họ vào sổ (đo thật 06/09/2026).
 * ====================================================================================
 */
it('FORWARD ĐỦ bốn nhóm chi tiết mới, giữ nguyên hình dạng từng dòng', function () {
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    fakeAccountant([
        'updated' => ['24042', '210007'],
        'filled' => [
            ['code' => '210007', 'fields' => ['email', 'representative']],
        ],
        'restored' => [
            ['code' => '24028', 'name' => 'Áo Cưới Mẫu C', 'deleted_at' => '2026-09-05 03:54:00'],
        ],
        'matched_by_normalized_code' => [
            ['code' => '024003', 'matched_code' => '24003'],
        ],
        'phone_kept' => [
            ['code' => '24011', 'current' => '0912000111', 'incoming' => '0', 'reason' => 'Số bên bán hàng không đủ chữ số'],
        ],
    ]);

    $this->postJson(SYNC_URL)
        ->assertOk()
        // Ô ĐANG TRỐNG được điền thêm — không phải ghi đè, nhưng vẫn là sổ kế toán đổi.
        // Khoá `fields` là MẢNG tên cột, đừng để nó bị ép thành chuỗi.
        ->assertJsonPath('result.filled.0.code', '210007')
        ->assertJsonPath('result.filled.0.fields', ['email', 'representative'])
        // Đối tượng kế toán đã xoá mềm mà lượt đẩy làm sống lại. Không nói ra thì kế toán
        // xoá xong thấy nó quay về và không có cách nào biết vì sao (bẫy #15).
        ->assertJsonPath('result.restored.0.code', '24028')
        ->assertJsonPath('result.restored.0.name', 'Áo Cưới Mẫu C')
        ->assertJsonPath('result.restored.0.deleted_at', '2026-09-05 03:54:00')
        // Ghi được, nhưng ghi vào MÃ KHÁC mã đã gửi — phải nói ra cả hai mã.
        ->assertJsonPath('result.matched_by_normalized_code.0.code', '024003')
        ->assertJsonPath('result.matched_by_normalized_code.0.matched_code', '24003')
        // Đúng vế "KHÔNG đè được": SĐT kế toán giữ nguyên, kèm LÝ DO.
        ->assertJsonPath('result.phone_kept.0.code', '24011')
        ->assertJsonPath('result.phone_kept.0.current', '0912000111')
        ->assertJsonPath('result.phone_kept.0.incoming', '0')
        ->assertJsonPath('result.phone_kept.0.reason', 'Số bên bán hàng không đủ chữ số');
});

it('dòng bị TỪ CHỐI về tới màn hình NGUYÊN VĂN, không cắt cụt', function () {
    // Message của kế toán dài cả đoạn vì nó phải nêu ĐỦ: hai mã đang trùng, tên mỗi bên,
    // số chứng từ mỗi bên, và việc phải làm. Cắt bằng `…` là bỏ đúng phần kế toán cần đọc
    // để quyết định gộp mã nào — đó là lý do modal thay cho toast một dòng.
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    fakeAccountant(['errors' => [['code' => '027007', 'message' => REJECTED_MESSAGE]]]);

    $response = $this->postJson(SYNC_URL)
        ->assertOk()
        ->assertJsonPath('result.errors.0.code', '027007')
        ->assertJsonPath('result.errors.0.message', REJECTED_MESSAGE)
        // Có dòng bị từ chối thì lượt chạy KHÔNG được báo xanh trơn.
        ->assertJsonPath('status', false);

    expect($response->json('result.errors.0.message'))->not->toContain('…');
});

it('tóm tắt TÁCH ghi-đè khỏi điền-ô-trống, và nói cả phần không ghi được', function () {
    // "Cập nhật N" gộp hai việc khác hẳn nhau: đè lên dữ liệu kế toán tự khai (mất, không
    // hoàn tác) và điền vào ô đang trống (không mất gì). Đo thật 06/09: 181 = 105 + 76.
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    fakeAccountant([
        'updated' => ['24042', '210007'],
        'filled' => [['code' => '210007', 'fields' => ['email']]],
        'restored' => [['code' => '24028', 'name' => 'Áo Cưới Mẫu C', 'deleted_at' => null]],
        'matched_by_normalized_code' => [['code' => '024003', 'matched_code' => '24003']],
        'phone_kept' => [['code' => '24011', 'current' => '0912000111', 'incoming' => '0', 'reason' => 'quá ngắn']],
        'errors' => [['code' => '027007', 'message' => REJECTED_MESSAGE]],
    ]);

    $this->postJson(SYNC_URL)
        ->assertOk()
        ->assertJsonPath(
            'message',
            'Đã đồng bộ 1 khách: ghi đè 1, điền thêm 1, tạo mới 0, giữ nguyên 0, TỪ CHỐI 1.'
            .' Khôi phục 1 đối tượng kế toán đã xoá.'
            .' Giữ nguyên SĐT bên kế toán 1 dòng.'
            .' Khớp nhờ bỏ số 0 ở đầu 1 mã.',
        );
});

it('gộp chi tiết qua NHIỀU lô — lô sau không được xoá lô trước', function () {
    // `SYNC_CHUNK = 50` ⇒ 51 khách là đúng 2 lô. Lô thật ngoài prod là 5 lô, và một
    // `array_merge` bị quên ở nhóm nào thì nhóm đó chỉ còn dữ liệu của lô CUỐI — sai mà
    // trông vẫn hợp lý, vì danh sách nào cũng có vài dòng.
    for ($i = 1; $i <= 51; $i++) {
        syncUser('lo'.$i, User::IS_USER, ['customer_code' => 'M'.$i]);
    }

    Sanctum::actingAs(syncAdmin());

    $batch = 0;
    Http::fake(['ketoan.test/*' => function () use (&$batch) {
        $batch++;

        return Http::response([
            'status' => true,
            'message' => 'ok',
            'result' => [
                'created' => ['C'.$batch],
                'updated' => ['U'.$batch],
                'unchanged' => ['N'.$batch],
                'overwritten' => [['code' => 'O'.$batch, 'changes' => ['name' => ['from' => 'a', 'to' => 'b']]]],
                'filled' => [['code' => 'F'.$batch, 'fields' => ['email']]],
                'restored' => [['code' => 'R'.$batch, 'name' => 'n', 'deleted_at' => null]],
                'matched_by_normalized_code' => [['code' => '0'.$batch, 'matched_code' => (string) $batch]],
                'phone_kept' => [['code' => 'P'.$batch, 'current' => '1', 'incoming' => '2', 'reason' => 'r']],
                'errors' => [['code' => 'E'.$batch, 'message' => 'lỗi lô '.$batch]],
            ],
        ]);
    }]);

    $result = $this->postJson(SYNC_URL)->assertOk()->json('result');

    expect($result['sent'])->toBe(51)
        ->and($result['unchanged'])->toBe(2)
        ->and(array_column($result['created'], 0))->toBe([])
        ->and($result['created'])->toBe(['C1', 'C2'])
        ->and($result['updated'])->toBe(['U1', 'U2'])
        ->and(array_column($result['overwritten'], 'code'))->toBe(['O1', 'O2'])
        ->and(array_column($result['filled'], 'code'))->toBe(['F1', 'F2'])
        ->and(array_column($result['restored'], 'code'))->toBe(['R1', 'R2'])
        ->and(array_column($result['matched_by_normalized_code'], 'code'))->toBe(['01', '02'])
        ->and(array_column($result['phone_kept'], 'code'))->toBe(['P1', 'P2'])
        ->and(array_column($result['errors'], 'code'))->toBe(['E1', 'E2']);
});

it('lô hỏng giữa chừng KHÔNG được tính vào `sent` — đó là cảnh báo duy nhất', function () {
    // 🚨 `stopped_early` chỉ bật khi HẾT GIỜ. Lô hỏng vì kế toán trả 5xx thì vòng lặp ghi
    // một dòng lỗi rồi `continue` sang lô sau, cờ kia vẫn `false`. Lúc đó thứ DUY NHẤT nói
    // ra rằng có người chưa được gửi là `sent` nhỏ hơn `total` — cộng `$sent` ở nhánh hỏng
    // cho "tròn số" là xoá mất cảnh báo, màn hình đọc lên như đã chạy xong cả danh mục.
    for ($i = 1; $i <= 51; $i++) {
        syncUser('lo'.$i, User::IS_USER, ['customer_code' => 'M'.$i]);
    }

    Sanctum::actingAs(syncAdmin());

    $batch = 0;
    Http::fake(['ketoan.test/*' => function () use (&$batch) {
        $batch++;

        // Lô 1 (50 khách) hỏng, lô 2 (1 khách) chạy được.
        return $batch === 1
            ? Http::response(['status' => false, 'message' => 'toang'], 500)
            : Http::response(['status' => true, 'message' => 'ok', 'result' => ['unchanged' => ['M51']]]);
    }]);

    $result = $this->postJson(SYNC_URL)->assertOk()->json('result');

    expect($result['total'])->toBe(51)
        ->and($result['sent'])->toBe(1)
        ->and($result['stopped_early'])->toBeFalse();
});

it('dòng lỗi cả lô phải NÓI RA lô đó to bằng nào', function () {
    // Dòng này mang `code = "*"` nên bảng chi tiết trên màn hình không có cột nào khác chở
    // được số lượng. Không có con số ở đây thì người đọc thấy đúng MỘT dòng đỏ và tưởng
    // hỏng một khách, trong khi thực tế là 50 người chưa vào sổ.
    for ($i = 1; $i <= 51; $i++) {
        syncUser('lo'.$i, User::IS_USER, ['customer_code' => 'M'.$i]);
    }

    Sanctum::actingAs(syncAdmin());
    Http::fake(['ketoan.test/*' => Http::response(['status' => false, 'message' => 'toang'], 500)]);

    $errors = $this->postJson(SYNC_URL)->assertOk()->json('result.errors');

    expect($errors)->toHaveCount(2)
        ->and($errors[0]['code'])->toBe('*')
        ->and($errors[0]['message'])->toContain('Cả lô 50 khách')
        // Lý do gốc của kế toán phải còn nguyên, đừng nuốt để lấy chỗ cho câu của mình.
        ->and($errors[0]['message'])->toContain('toang')
        ->and($errors[1]['message'])->toContain('Cả lô 1 khách');
});

it('kế toán trả khuôn rác thì mất chi tiết chứ KHÔNG mất cả lượt bấm', function () {
    // `array_merge($errors, "")` là TypeError ⇒ HTTP 500 cho cả lượt, trong khi kế toán
    // ĐÃ ghi xong. Hai repo do hai người sửa song song nên khuôn lệch là chuyện sẽ xảy ra.
    syncUser('paris', User::IS_USER, ['customer_code' => '24042']);
    Sanctum::actingAs(syncAdmin());
    fakeAccountant([
        'errors' => '',
        'unchanged' => 'ba',
        'filled' => ['210007'],
        'phone_kept' => null,
    ]);

    $this->postJson(SYNC_URL)
        ->assertOk()
        ->assertJsonPath('result.errors', [])
        ->assertJsonPath('result.unchanged', 0)
        // Mã trần vẫn giữ lại được — mất mã là mất luôn đường lần ngược.
        ->assertJsonPath('result.filled.0.code', '210007')
        ->assertJsonPath('result.phone_kept', []);
});
