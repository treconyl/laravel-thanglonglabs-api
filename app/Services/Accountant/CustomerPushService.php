<?php

namespace App\Services\Accountant;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Đẩy hồ sơ khách sang danh mục đối tượng bên kế toán (`/api/partner-sync`).
 *
 * Dùng chung cho hai chỗ: admin thêm/sửa khách (đẩy ngay từng cái) và lệnh
 * `customer:push-accountant` (đẩy cả lô cho phần tồn).
 *
 * KHÔNG BAO GIỜ ném lỗi ra ngoài: admin bấm Lưu khách là việc của hệ thống bán hàng,
 * bên kế toán có sập hay không cũng không được phép chặn. Hỏng thì ghi log.
 *
 * ⚠️ GHI ĐÈ LÀ TUỲ TỪNG CHỖ GỌI, KHÔNG PHẢI CHẾ ĐỘ CỦA CẢ HỆ THỐNG.
 * Payload mang hai cờ TƯỜNG MINH, và mặc định của cả hai đều là an toàn:
 *
 *   `overwrite` (bool, mặc định FALSE) — cho phép kế toán THAY giá trị đang có của 4 ô
 *      "bán hàng là nguồn chuẩn": tên cửa hàng (`partners.name`), người liên hệ
 *      (`partners.representative`), SĐT, email. False = giữ nếp cũ "chỉ điền ô trống".
 *   `dry_run` (bool, mặc định FALSE) — kế toán tính hết rồi KHÔNG ghi gì, chỉ trả về
 *      `overwritten` để người vận hành xem trước cái sắp bị đè.
 *
 * Vì sao cờ nằm trong payload chứ không nằm ở .env: người bấm Lưu MỘT hồ sơ khách
 * (`CustomerController::store/quickStore/update`) không hề muốn ghi đè sổ kế toán, còn
 * người bấm nút "Đồng bộ kế toán" hay gõ `customer:push-accountant --apply` thì có. Gác
 * bằng một biến .env chung là hai ý định đó dùng chung một công tắc — bật cho việc này
 * là mở luôn việc kia, trong im lặng.
 *
 * Hệ quả của `overwrite = true` đã lường trước: tên kế toán tự đặt theo quy ước riêng
 * (`_OHĐ`, `( HĐ KO GIÁ)`) sẽ bị tên bên bán hàng thay thế — đo thật 05/09 là 103/224
 * dòng đổi tên, 46 dòng mất dấu `_OHĐ`. Bên kế toán ghi log từng dòng bị đè và trả danh
 * sách về trong `result.overwritten`.
 *
 * 🚨 HỢP ĐỒNG VỚI BÊN KẾ TOÁN — PHẢI FAIL-SAFE. Thiếu khoá `overwrite` ⇒ coi như FALSE
 * (không đè). Thiếu khoá `dry_run` ⇒ coi như FALSE. Bên kế toán KHÔNG được suy diễn
 * "gửi cả lô thì chắc là muốn đè".
 *
 * CỐ Ý không đọc `ACCOUNTANT_SYNC_ENABLED` ở đây: cờ đó gác luồng TỰ ĐỘNG (controller), còn
 * `customer:push-accountant` là lệnh người gõ tay để xử phần tồn — gõ rồi mà im lặng không gửi
 * vì một biến .env là kiểu hỏng khó chịu nhất.
 */
class CustomerPushService
{
    /**
     * Tên miền email TỰ SINH — không phải hộp thư của ai, KHÔNG được đẩy sang danh mục
     * kế toán. Kế toán hiện có đúng 0/816 đối tượng khai email, nên mọi địa chỉ ta gửi
     * sang là địa chỉ họ sẽ tin và bấm gửi thư.
     *
     *  - `walkin.<brand.email_domain>` — `CustomerController::generateWalkInEmail()` sinh cho
     *    khách lập ở quầy. Subdomain CỐ Ý không có bản ghi MX (29/224 khách có mã).
     *  - `ketoan.<brand.email_domain>` — `AccountantPartnerService::generateEmail()` sinh khi
     *    CHÍNH kế toán đẩy đối tượng sang đây. Đẩy ngược lại là bơm rác vòng tròn về đúng
     *    nơi đẻ ra nó.
     */
    /**
     * Bốn ô mà hệ bán hàng được coi là NGUỒN CHUẨN, tức bốn ô `overwrite = true` cho phép
     * kế toán thay giá trị đang có. Thứ tự ở đây là thứ tự hiển thị trong bảng xem trước.
     *
     * Tên khoá bám đúng tên cột bên `partners` (`representative`, không phải `contact`) —
     * đây là khoá của `result.overwritten[].changes` mà kế toán trả về.
     */
    public const OVERWRITABLE_FIELDS = ['name', 'representative', 'phone', 'email', 'address'];

    /** @return list<string> */
    private function placeholderEmailSuffixes(): array
    {
        $domain = (string) config('brand.email_domain');

        return ['@walkin.'.$domain, '@ketoan.'.$domain];
    }

    /**
     * Trần chờ kế toán trả lời, tính bằng giây.
     *
     * Mặc định 30 cho lệnh cron (chạy nền, chậm cũng không ai đợi). Đường NÚT BẤM phải
     * hạ xuống: PHP-FPM có `request_terminate_timeout = 100`, nên vài lô chậm liên tiếp
     * là request chết lặng giữa chừng, admin nhìn thấy "lỗi mạng" trong khi kế toán đã
     * ghi xong một phần.
     */
    private int $timeoutSeconds = 30;

    /**
     * Đẩy MỘT hồ sơ khách (admin bấm Lưu).
     *
     * `overwrite` mặc định FALSE và đừng đổi mặc định đó: nhân viên bán hàng sửa số điện
     * thoại một khách không phải là người đang xin phép ghi đè sổ kế toán.
     *
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    public function push(User $user, bool $overwrite = false): array
    {
        return $this->pushMany(collect([$user]), $overwrite);
    }

    /**
     * Không phải singleton (không bind ở service provider nào) nên `app()` luôn trả bản
     * mới — đổi trần chờ ở một call-site không ảnh hưởng call-site khác.
     */
    public function withTimeout(int $seconds): self
    {
        $this->timeoutSeconds = max(5, $seconds);

        return $this;
    }

    /**
     * @param  Enumerable<int, User>  $users
     * @param  bool  $overwrite  Cho phép kế toán THAY giá trị đang có của 4 ô nguồn-chuẩn.
     * @param  bool  $dryRun  Chỉ hỏi "chạy thật thì đè lên cái gì" — kế toán KHÔNG ghi gì.
     * @param  ?string  $previousCode  Single-customer code change: the accountant renames that partner.
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    public function pushMany(Enumerable $users, bool $overwrite = false, bool $dryRun = false, ?string $previousCode = null): array
    {
        $endpoint = $this->resolveEndpoint();
        $token = trim((string) config('services.accountant_sync.token'));

        if ($endpoint === null || $token === '') {
            Log::error('[AccountantSync] Chưa cấu hình ACCOUNTANT_SYNC_ENDPOINT / ACCOUNTANT_SYNC_TOKEN — không đẩy khách đi đâu được.');

            return $this->result(false, 'Chưa cấu hình đường đồng bộ sang kế toán.');
        }

        $payload = $users
            ->filter(fn (User $user) => $this->isPushable($user))
            ->map(fn (User $user) => [
                'code' => $this->resolveCode($user),
                'external_id' => $user->id,
                'name' => $user->name,
                'shop_name' => $user->shop_name,
                // Cùng một giá trị với `name`, gửi thêm dưới đúng cái tên mà bảng
                // `partners` gọi nó (`partners.representative ← users.name`). Kế toán đọc
                // khoá nào cũng ra `users.name`; khoá nào họ không khai trong
                // `PartnerSyncRequest::rules()` thì `validated()` tự loại, gửi thừa vô hại
                // còn gửi thiếu là rớt trường trong im lặng.
                'representative' => $user->name,
                'phone' => $user->phone,
                // `users` KHÔNG có cột `address` — địa chỉ thật nằm ở sổ địa chỉ.
                'address' => $this->resolveAddress($user),
                'tax_code' => $user->tax_code,
                'email' => $this->resolveEmail($user),
            ] + ($previousCode === null ? [] : ['previous_code' => $previousCode]))
            ->values()
            ->all();

        if ($payload === []) {
            // Trả kèm `dry_run` để `confirmedDryRun()` không báo động nhầm: không gửi gì
            // đi thì hiển nhiên kế toán chưa ghi gì, chứ không phải "kế toán im lặng".
            return $this->result(true, 'Không có khách nào thuộc diện đẩy sang kế toán.', ['dry_run' => $dryRun]);
        }

        $header = (string) config('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN');

        try {
            $response = Http::withHeaders([$header => $token])
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                // Hai cờ gửi TƯỜNG MINH kể cả khi bằng false: bên kế toán đọc `false`
                // rõ ràng hơn là đọc "không thấy khoá nào" rồi phải tự đoán.
                ->post($endpoint, [
                    'customers' => $payload,
                    'overwrite' => $overwrite,
                    'dry_run' => $dryRun,
                ]);
        } catch (Throwable $exception) {
            Log::error('[AccountantSync] Gọi danh mục đối tượng thất bại.', [
                'endpoint' => $endpoint,
                'codes' => array_column($payload, 'code'),
                'message' => $exception->getMessage(),
            ]);

            return $this->result(false, 'Không gọi được hệ thống kế toán: '.$exception->getMessage());
        }

        if (! $response->successful() || ! $response->json('status')) {
            Log::error('[AccountantSync] Kế toán từ chối danh sách khách.', [
                'http_status' => $response->status(),
                'codes' => array_column($payload, 'code'),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            return $this->result(false, (string) ($response->json('message') ?: 'Kế toán trả về HTTP '.$response->status()));
        }

        return $this->result(true, (string) $response->json('message'), (array) ($response->json('result') ?? []));
    }

    /**
     * An owner's code changed: move the SAME accountant partner (documents and debt) to the new code.
     * Call it inside the transaction that saves the new code and roll back on a non-null result.
     * A lost answer may hide a rename already done, so the same request is sent once more: the accountant
     * then finds no old partner and links the new code.
     *
     * @return ?string Vietnamese reason, or null when both sides agree.
     */
    public function renameCode(User $user, string $previousCode): ?string
    {
        // A legacy blank customer's implicit `KH-{id}` may be another account's real code: never rename that one.
        $ownedElsewhere = User::whereKeyNot($user->id)->where('customer_code', $previousCode)->exists();

        $send = fn (): array => $this->pushMany(collect([$user]), previousCode: $ownedElsewhere ? null : $previousCode);
        $result = $send();

        if (! $result['status'] && ! ($result = $send())['status']) {
            return $result['message'].' Kế toán có thể ĐÃ đổi mã: hãy lưu lại đúng mã '.$this->resolveCode($user).', đừng đổi sang mã khác.';
        }

        $errors = $this->detailRowsFrom($result['data'], 'errors');

        if ($errors !== []) {
            return (string) ($errors[0]['message'] ?? $result['message']);
        }

        // An accountant without rename support drops `previous_code` and opens a second partner, yet answers OK.
        if (! is_array($result['data']['code_renames'] ?? null)) {
            return 'Bản kế toán đang chạy chưa hỗ trợ đổi mã đối tượng (kiểm tra bên kế toán xem có đối tượng mới bị tạo thừa).';
        }

        return null;
    }

    /**
     * Nhân viên (sub-account) dùng chung pháp nhân với chủ shop — đồng bộ đơn luôn resolve
     * về chủ, nên đẩy nhân viên sang là đẻ đối tượng thừa trong danh mục kế toán.
     */
    private function isPushable(User $user): bool
    {
        return $user->is_staff === User::IS_USER && $user->parent_user_id === null;
    }

    /**
     * Bản TRUY VẤN của `isPushable()`, cộng luật về mã đối tượng.
     *
     * NGUỒN CHUẨN DUY NHẤT của câu hỏi "ai được đẩy sang kế toán" — lệnh cron
     * `customer:push-accountant` và nút "Đồng bộ kế toán" trên màn admin đều gọi hàm này.
     * Chép câu query ra hai nơi là sớm muộn nút bấm đẩy một tập, còn cron đẩy tập khác,
     * và không ai đối chiếu được vì sao số liệu hai lần chạy lệch nhau.
     *
     * Every owner gets a code when saved (`User::booted()`), the auto `KH-{id}` included, so
     * this is every owner customer. Blank codes are only rows not yet backfilled
     * (`customer:backfill-codes`) and stay out unless `$includeUnassigned`.
     */
    public function pushableQuery(bool $includeUnassigned = false): Builder
    {
        return User::query()
            ->with(['addresses' => fn ($q) => $q->where(fn ($inner) => $inner->whereNull('address_type')->orWhere('address_type', '!=', 'carrier'))->orderByDesc('is_default')->orderByDesc('updated_at')->orderByDesc('id')])
            ->where('is_staff', User::IS_USER)
            ->whereNull('parent_user_id')
            ->unless($includeUnassigned, fn (Builder $q) => $q
                ->whereNotNull('customer_code')
                // `''` is blank too, and `whereNotNull` alone lets it through.
                ->where('customer_code', '!=', '')
            )
            ->orderBy('id');
    }

    /**
     * Bóc danh sách mã ra khỏi `created` / `updated` của kế toán.
     *
     * Kế toán trả mảng chuỗi, nhưng chấp nhận cả `['code' => ...]` để khỏi vỡ nếu bên kia
     * đổi khuôn — hai repo do hai người sửa cùng lúc.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, string>
     */
    public function codesFrom(array $rows): array
    {
        $codes = [];

        foreach ($rows as $row) {
            if (is_string($row) || is_int($row)) {
                $codes[] = (string) $row;

                continue;
            }

            if (is_array($row) && isset($row['code'])) {
                $codes[] = (string) $row['code'];
            }
        }

        return $codes;
    }

    /**
     * Bóc danh sách "bị ghi đè" ra khỏi `result` của kế toán.
     *
     * 🚨 KHUÔN THẬT bên kế toán trả (`PartnerSyncController::store()` docblock) là:
     *
     *     overwritten: [ ['code' => '210007', 'changes' => [
     *                        'name'  => ['from' => 'SHOP A _OHĐ', 'to' => 'SHOP A'],
     *                        'phone' => ['from' => '',          'to' => '0900000000'],
     *                    ]] ]
     *
     * Bản trước của hàm này khớp nhánh `isset($row['code'])` rồi đi tìm `old`/`from` ở CẤP
     * DÒNG — không khoá nào trong đó tồn tại, nên mọi dòng đọc ra `old = new = ''` và bảng
     * xem trước in "(kế toán không trả tên cũ) → (kế toán không trả tên mới)" cho tất cả.
     * Đây là lưới an toàn số 1 của cả tính năng, hỏng đúng ở chỗ duy nhất nó có tác dụng.
     *
     * Vẫn đọc lỏng các khuôn cũ (chuỗi trần, `old`/`new` phẳng, mảng vị trí) vì hai repo do
     * hai người sửa cùng lúc — nhưng khuôn `changes` phải được thử TRƯỚC.
     *
     * Mỗi dòng trả về mang CẢ BỐN ô có thể bị đè, không chỉ tên; `old`/`new` giữ lại làm
     * bí danh của ô `name` (hoặc ô đầu tiên nếu tên không đổi) cho những chỗ đọc cũ —
     * `describeOverwrittenCodes()` bên admin và test hiện có.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array{code: string, changes: array<string, array{from: string, to: string}>, fields: array<int, string>, old: string, new: string}>
     */
    public function overwritesFrom(array $data): array
    {
        $rows = null;

        foreach (['overwritten', 'renamed', 'renames', 'name_overwrites'] as $key) {
            if (is_array($data[$key] ?? null) && $data[$key] !== []) {
                $rows = $data[$key];
                break;
            }
        }

        if ($rows === null) {
            return [];
        }

        $out = [];

        foreach ($rows as $row) {
            if (is_string($row) || is_int($row)) {
                $out[] = $this->overwriteRow((string) $row, []);

                continue;
            }

            if (! is_array($row)) {
                continue;
            }

            if (isset($row['code'])) {
                $out[] = $this->overwriteRow((string) $row['code'], $this->changesFrom($row));

                continue;
            }

            // Khuôn vị trí: [mã, tên cũ, tên mới].
            $values = array_values($row);

            if ($values === []) {
                continue;
            }

            $out[] = $this->overwriteRow(
                (string) $values[0],
                (isset($values[1]) || isset($values[2]))
                    ? ['name' => ['from' => (string) ($values[1] ?? ''), 'to' => (string) ($values[2] ?? '')]]
                    : [],
            );
        }

        return $out;
    }

    /**
     * Bóc MỘT nhóm chi tiết của `result` kế toán ra dạng danh sách dòng, GIỮ NGUYÊN hình
     * dạng từng dòng.
     *
     * Dùng cho năm nhóm mà modal "Đồng bộ kế toán" đọc thẳng, mỗi nhóm một khuôn riêng:
     *
     *   filled                     ['code' => '210007', 'fields' => ['email', 'representative']]
     *   restored                   ['code' => '24028', 'name' => …, 'deleted_at' => …]
     *   matched_by_normalized_code ['code' => '027007', 'matched_code' => '27007']
     *   phone_kept                 ['code' => …, 'current' => …, 'incoming' => …, 'reason' => …]
     *   errors                     ['code' => '027007', 'message' => 'Mã "027007": danh mục …']
     *
     * CỐ Ý không chuẩn hoá khoá và KHÔNG cắt bớt chuỗi: chuẩn hoá là phải biết trước từng
     * khuôn, nên khoá nào bên kế toán thêm sau này sẽ bị hàm này nuốt trong im lặng — mà đây
     * đúng là chỗ người vận hành đọc để biết dòng nào KHÔNG ghi được và vì sao. `message`
     * của một dòng bị từ chối dài cả đoạn (nêu cả hai mã trùng lẫn số chứng từ mỗi bên);
     * cắt cụt nó là bỏ đúng phần cần đọc.
     *
     * Việc duy nhất nó làm là chặn rác: `array_merge()` với một chuỗi là TypeError ⇒ HTTP
     * 500 cho CẢ lượt bấm nút, chỉ vì kế toán trả `"errors": ""` thay vì `[]`. Dòng vô hướng
     * (kế toán đổi khuôn, trả mã trần) được bọc thành `['code' => …]` chứ không vứt đi — mã
     * là thứ duy nhất lần ngược được, mất nó là mất luôn dòng.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    public function detailRowsFrom(array $data, string $key): array
    {
        $rows = $data[$key] ?? null;

        if (! is_array($rows)) {
            return [];
        }

        $out = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $row;

                continue;
            }

            if (is_string($row) || is_int($row)) {
                $out[] = ['code' => (string) $row];
            }
        }

        return $out;
    }

    /**
     * Kế toán có THẬT SỰ hiểu `dry_run` không.
     *
     * Câu hỏi này không thừa: `PartnerSyncRequest` bên kế toán dùng `$request->validated()`,
     * nên một khoá chưa khai trong `rules()` bị LOẠI trong im lặng — bản kế toán chưa vá sẽ
     * nhận `dry_run` rồi GHI THẬT mà vẫn trả HTTP 200 "ok". Không có xác nhận này thì lệnh
     * chạy thử là lệnh ghi đè, và người vận hành không có cách nào biết.
     *
     * Hợp đồng: kế toán ĐANG chạy chế độ chạy thử phải trả `result.dry_run = true`.
     *
     * @param  array<string, mixed>  $data
     */
    public function confirmedDryRun(array $data): bool
    {
        return filter_var($data['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Bóc `changes` của MỘT dòng, chấp nhận vài biến thể để khỏi vỡ nếu bên kia đổi khuôn.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, array{from: string, to: string}>
     */
    private function changesFrom(array $row): array
    {
        $changes = [];

        if (is_array($row['changes'] ?? null)) {
            foreach ($row['changes'] as $field => $change) {
                // Biến thể "chỉ trả giá trị mới": ['name' => 'SHOP A'].
                if (is_string($change) || is_int($change)) {
                    $changes[(string) $field] = ['from' => '', 'to' => (string) $change];

                    continue;
                }

                if (! is_array($change)) {
                    continue;
                }

                $changes[(string) $field] = [
                    'from' => (string) ($change['from'] ?? $change['old'] ?? $change['before'] ?? ''),
                    'to' => (string) ($change['to'] ?? $change['new'] ?? $change['after'] ?? ''),
                ];
            }
        }

        if ($changes !== []) {
            return $changes;
        }

        // Khuôn phẳng cũ: ['code' => .., 'old' => .., 'new' => ..] — chỉ nói về tên.
        $old = (string) ($row['old'] ?? $row['old_name'] ?? $row['from'] ?? $row['before'] ?? '');
        $new = (string) ($row['new'] ?? $row['new_name'] ?? $row['to'] ?? $row['after'] ?? '');

        return ($old === '' && $new === '') ? [] : ['name' => ['from' => $old, 'to' => $new]];
    }

    /**
     * @param  array<string, array{from: string, to: string}>  $changes
     * @return array{code: string, changes: array<string, array{from: string, to: string}>, fields: array<int, string>, old: string, new: string}
     */
    private function overwriteRow(string $code, array $changes): array
    {
        // Ô đại diện cho `old`/`new`: ưu tiên tên (thứ người ta nhìn đầu tiên), không có
        // thì lấy ô đầu tiên có thật — đừng để bí danh rỗng trong khi SĐT vừa bị thay.
        $primary = $changes['name'] ?? (reset($changes) ?: ['from' => '', 'to' => '']);

        return [
            'code' => $code,
            'changes' => $changes,
            'fields' => array_keys($changes),
            'old' => (string) ($primary['from'] ?? ''),
            'new' => (string) ($primary['to'] ?? ''),
        ];
    }

    /**
     * Mã đối tượng: `customer_code`; dòng cũ chưa backfill thì ngã về `KH-{id}`.
     *
     * ĐÚNG quy tắc `OrderSyncService::resolveOrCreatePartner()` bên kế toán, nên đẩy sớm ở
     * đây chỉ là làm trước cái mà đơn hàng đầu tiên sẽ làm — không đẻ ra loại mã thứ ba.
     *
     * PUBLIC vì bảng xem trước của `customer:push-accountant` phải in ĐÚNG mã sẽ đi. Chép
     * lại `?: 'KH-'.$id` ra chỗ khác là sớm muộn hai bản lệch nhau.
     */
    public function resolveCode(User $user): string
    {
        $code = trim((string) $user->customer_code);

        return $code !== '' ? $code : $user->defaultCustomerCode();
    }

    /**
     * Email THẬT của khách, hoặc `null`.
     *
     * `users.email` là NOT NULL + UNIQUE nên mọi tài khoản đều có một chuỗi trong ô đó —
     * nhưng 30/224 khách có mã đang mang địa chỉ do CHÍNH hệ thống bịa ra để lấp cột
     * (xem `placeholderEmailSuffixes()`). Gửi chúng sang là biến một danh mục sạch thành
     * danh mục đầy địa chỉ không gửi được thư, mà không dòng nào báo lỗi.
     *
     * Trả `null` thay vì chuỗi rỗng: kế toán khai `nullable|email`, chuỗi rỗng sẽ trượt
     * luật `email` và làm 422 CẢ LÔ chứ không chỉ một dòng.
     *
     * PUBLIC vì bảng xem trước của `customer:push-accountant` phải nói đúng thứ SẼ ĐI.
     * Chép danh sách tên miền ra chỗ khác là vi phạm — sửa một chỗ quên chỗ kia thì bảng
     * xem trước hứa một đằng, payload gửi một nẻo.
     */
    public function resolveEmail(User $user): ?string
    {
        $email = trim((string) $user->email);

        if ($email === '') {
            return null;
        }

        foreach ($this->placeholderEmailSuffixes() as $suffix) {
            if (str_ends_with(mb_strtolower($email), $suffix)) {
                return null;
            }
        }

        return mb_substr($email, 0, 255);
    }

    public function resolveAddress(User $user): ?string
    {
        $owner = $user->loadMissing('parentAccount')->parentAccount ?? $user;

        $address = $owner->addresses()
            ->where(fn ($q) => $q->whereNull('address_type')->orWhere('address_type', '!=', 'carrier'))
            ->orderByDesc('is_default')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        if (! $address) {
            return null;
        }

        // `addresses` chỉ có 2 cột địa lý: `address_line` + `province`.
        $line = rtrim(trim((string) $address->address_line), ', ');
        $province = trim((string) $address->province);
        if ($line === '.') {
            $line = '';
        }
        if ($province === '.') {
            $province = '';
        }

        $parts = array_filter([$line, $province], static fn (string $p): bool => $p !== '');

        return $parts === [] ? null : mb_substr(implode(', ', $parts), 0, 500);
    }

    /**
     * Suy ra endpoint danh mục từ endpoint đồng bộ đơn nếu chưa khai riêng — cùng cách
     * `CreateAccountantInvoiceJob` làm, để thiếu một dòng .env không làm hỏng lặng.
     */
    public function resolveEndpoint(): ?string
    {
        $explicit = trim((string) config('services.accountant_sync.partner_endpoint'));

        if ($explicit !== '') {
            return $explicit;
        }

        $orderEndpoint = trim((string) config('services.accountant_sync.endpoint'));

        if ($orderEndpoint === '') {
            return null;
        }

        return str_contains($orderEndpoint, '/order-sync')
            ? str_replace('/order-sync', '/partner-sync', $orderEndpoint)
            : rtrim($orderEndpoint, '/').'/../partner-sync';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    private function result(bool $status, string $message, array $data = []): array
    {
        return ['status' => $status, 'message' => $message, 'data' => $data];
    }
}
