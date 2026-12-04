<?php

namespace App\Http\Requests\Accountant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;

/**
 * Cửa máy-gọi-máy nhận đối tượng do bên kế toán đẩy sang.
 *
 * FAIL-CLOSED, giống `AuthorizesOrderSyncToken` bên kế toán và CỐ Ý khác
 * `WorkshopCallbackRequest` (cái đó `return true` khi thiếu config). Endpoint này TẠO
 * tài khoản khách hàng và không có lớp auth nào khác đứng trước — thiếu biến .env lúc
 * deploy mà vẫn cho qua nghĩa là cả Internet đẻ được user, hỏng im lặng.
 */
class AccountantPartnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $expected = trim((string) config('services.accountant_sync.inbound_token'));

        if ($expected === '') {
            Log::error('[AccountantPartner] TỪ CHỐI request: chưa cấu hình `services.accountant_sync.inbound_token` (ACCOUNTANT_INBOUND_TOKEN hoặc ACCOUNTANT_SYNC_TOKEN).');

            return false;
        }

        $header = (string) config('services.accountant_sync.inbound_token_header', 'X-WORKSHOP-TOKEN');

        return hash_equals($expected, (string) $this->header($header, ''));
    }

    /**
     * Controller đọc `validated()`, nên khoá nào không khai ở đây sẽ bị LOẠI khỏi payload.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'partners' => ['required', 'array', 'min:1', 'max:500'],
            'partners.*.code' => ['required', 'string', 'max:50'],
            'partners.*.name' => ['required', 'string', 'max:255'],
            'partners.*.phone' => ['nullable', 'string', 'max:30'],
            'partners.*.address' => ['nullable', 'string', 'max:500'],
            'partners.*.tax_code' => ['nullable', 'string', 'max:20'],
            // Bên kế toán quyết có được đẻ tài khoản mới hay không: form "Thêm đối tượng"
            // gửi true, còn "Sửa đối tượng" gửi false để chỉ đồng bộ xuống user đã liên kết.
            'create_if_missing' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'partners.required' => 'Thiếu danh sách đối tượng.',
            'partners.max' => 'Mỗi lần đẩy tối đa 500 đối tượng.',
            'partners.*.code.required' => 'Đối tượng nào cũng phải có mã.',
            'partners.*.name.required' => 'Đối tượng nào cũng phải có tên.',
        ];
    }
}
