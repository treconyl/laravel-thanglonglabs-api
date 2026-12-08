<?php

namespace App\Services\Accountant;

use App\Models\Address;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * Nhận đối tượng bên kế toán đẩy sang và dựng/khớp hồ sơ khách bên bán hàng.
 *
 * CHIỀU NGƯỢC của `PushCustomersToAccountant`. Khoá khớp hai bên là
 * `users.customer_code` ↔ `partners.code` — cùng cái khoá mà `OrderSyncService` bên
 * kế toán dùng để bám chứng từ vào đối tượng, nên đẩy chiều nào cũng về một mối.
 *
 * NGUYÊN TẮC: hồ sơ khách là của BÊN BÁN HÀNG.
 * Khách đã tồn tại thì chỉ ĐIỀN Ô TRỐNG. Tên/SĐT ở đây là thứ khách tự khai và nhân
 * viên gọi hằng ngày; đè bằng tên trong danh mục kế toán (thường viết hoa, kèm ghi chú
 * kiểu "_OHĐ", "( HĐ KO GIÁ)") là làm hỏng danh bạ mà không ai đọc lại từng dòng.
 */
class AccountantPartnerService
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sync(array $payload): array
    {
        $partners = $payload['partners'] ?? [];
        $createIfMissing = (bool) ($payload['create_if_missing'] ?? true);

        $created = [];
        $updated = [];
        $unchanged = [];
        $skipped = [];
        $errors = [];

        foreach ($partners as $partner) {
            if (! is_array($partner)) {
                continue;
            }

            $code = trim((string) ($partner['code'] ?? ''));
            if ($code === '') {
                continue;
            }

            try {
                $action = DB::transaction(fn () => $this->upsert($code, $partner, $createIfMissing));
            } catch (Throwable $exception) {
                $errors[] = ['code' => $code, 'message' => $exception->getMessage()];

                continue;
            }

            match ($action) {
                'created' => $created[] = $code,
                'updated' => $updated[] = $code,
                'skipped' => $skipped[] = $code,
                default => $unchanged[] = $code,
            };
        }

        return [
            'status' => $errors === [] ? 'success' : 'partial',
            'message' => sprintf(
                'Tạo mới %d, bổ sung %d, giữ nguyên %d, bỏ qua %d, lỗi %d.',
                count($created), count($updated), count($unchanged), count($skipped), count($errors)
            ),
            'data' => [
                'created' => $created,
                'updated' => $updated,
                'unchanged' => $unchanged,
                'skipped' => $skipped,
                'errors' => $errors,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $partner
     */
    private function upsert(string $code, array $partner, bool $createIfMissing): string
    {
        $user = User::where('customer_code', $code)->first();

        $name = trim((string) ($partner['name'] ?? ''));
        $phone = $this->nullableString($partner['phone'] ?? null);
        $address = $this->nullableString($partner['address'] ?? null);
        $taxCode = $this->acceptableTaxCode($partner['tax_code'] ?? null);

        if ($user) {
            return $this->fillBlanks($user, $phone, $taxCode);
        }

        // Khách đã có tài khoản nhưng chưa gắn mã: khớp theo SĐT rồi GẮN MÃ, đừng đẻ
        // tài khoản thứ hai. `users.phone` đang UNIQUE nên khớp được là chắc chắn một người.
        if ($phone !== null && ($byPhone = User::where('phone', $phone)->first())) {
            // A sub-account trades under its owner's code and never carries one.
            if ($byPhone->parent_user_id !== null) {
                return 'skipped';
            }

            if ($byPhone->is_staff === User::IS_USER) {
                // The auto `KH-{id}` was chosen by nobody, so the accountant's code still replaces it.
                if (blank($byPhone->customer_code) || $byPhone->customer_code === $byPhone->defaultCustomerCode()) {
                    $byPhone->update(['customer_code' => $code]);
                    $this->fillBlanks($byPhone, $phone, $taxCode);

                    return 'updated';
                }

                // SĐT thuộc một khách đã mang mã KHÁC — hai danh mục đang mâu thuẫn, để
                // người thật xử. Tạo bừa ở đây là nhân đôi công nợ của cùng một cửa hàng.
                return 'skipped';
            }

            // SĐT đang thuộc tài khoản NỘI BỘ (admin/nhân viên). Vẫn dựng hồ sơ khách —
            // chỉ bỏ số đi, vì `users.phone` UNIQUE sẽ chặn.
            $phone = null;
        }

        if (! $createIfMissing) {
            return 'skipped';
        }

        $user = User::create([
            'name' => $name !== '' ? $name : $code,
            'shop_name' => $name !== '' ? $name : null,
            'customer_code' => $code,
            'tax_code' => $taxCode,
            'username' => $this->generateUsername(),
            'email' => $this->generateEmail($code),
            // SĐT trống hoặc đã thuộc tài khoản nội bộ thì để NULL: `users.phone` là UNIQUE,
            // cố ghi vào là ăn 1062 và mất luôn cả bản ghi khách.
            'phone' => $phone,
            'password' => Hash::make(Str::random(32)),
            'is_staff' => User::IS_USER,
            // Đánh dấu "không tự đăng ký" giống khách vãng lai tạo ở quầy — hồ sơ này do
            // kế toán khai, chưa ai xác minh email/SĐT.
            'is_walk_in' => true,
            'status' => User::ACTIVE,
            // Cùng mặc định với `CustomerController::store()` (`input('rush_limit', 5)`).
            'rush_limit' => 5,
        ]);

        if ($address !== null) {
            Address::create([
                'user_id' => $user->id,
                'name' => $name !== '' ? $name : $code,
                'phone' => $phone,
                'address_type' => 'other',
                // `addresses.address_line` là varchar(255) còn `partners.address` tới 500 —
                // cắt ở đây, nếu không cả bản ghi khách vừa tạo bị rollback vì một ô địa chỉ.
                'address_line' => mb_substr($address, 0, 255),
                'is_default' => true,
            ]);
        }

        return 'created';
    }

    /**
     * Chỉ điền ô đang trống, không bao giờ đè. `name`/`shop_name` KHÔNG đụng tới: tên bên
     * danh mục kế toán mang quy ước riêng ("_OHĐ", "( HĐ KO GIÁ)") không hợp để hiển thị
     * cho khách hay đọc lên khi gọi điện.
     */
    private function fillBlanks(User $user, ?string $phone, ?string $taxCode): string
    {
        $fill = [];

        // `users.phone` UNIQUE — chỉ điền khi số đó chưa thuộc về ai.
        if ($phone !== null && blank($user->phone) && ! User::where('phone', $phone)->exists()) {
            $fill['phone'] = $phone;
        }

        if ($taxCode !== null && blank($user->tax_code)) {
            $fill['tax_code'] = $taxCode;
        }

        if ($fill === []) {
            return 'unchanged';
        }

        $user->update($fill);

        return 'updated';
    }

    /**
     * Bên kế toán CỐ Ý lỏng hơn về mã số thuế (max 20, `-` tự do, xem `User::TAX_CODE_REGEX`).
     * Số không đúng khuôn của bên này thì BỎ QUA chứ không làm rớt cả đối tượng — mã số thuế
     * chỉ là một ô, còn hồ sơ khách là thứ cần dựng cho được.
     */
    private function acceptableTaxCode(mixed $value): ?string
    {
        $taxCode = $this->nullableString($value);

        if ($taxCode === null) {
            return null;
        }

        return preg_match(User::TAX_CODE_REGEX, $taxCode) === 1 ? $taxCode : null;
    }

    private function generateUsername(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = 'u_'.Str::random(8);

            if (! User::where('username', $candidate)->exists()) {
                return $candidate;
            }
        }

        return 'u_'.uniqid();
    }

    private function generateEmail(string $code): string
    {
        $slug = Str::lower((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
        $slug = $slug === '' ? Str::lower(Str::random(10)) : $slug;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = $attempt === 0
                ? 'kh+'.$slug.'@ketoan.'.config('brand.email_domain')
                : 'kh+'.$slug.'.'.Str::lower(Str::random(6)).'@ketoan.'.config('brand.email_domain');

            if (! User::where('email', $candidate)->exists()) {
                return $candidate;
            }
        }

        return 'kh+'.$slug.'.'.uniqid().'@ketoan.'.config('brand.email_domain');
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);

        return $text === '' ? null : $text;
    }
}
