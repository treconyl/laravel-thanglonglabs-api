<?php

namespace Modules\Admin\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateWalletRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'wallet_action' => 'sometimes|in:topup,deduct',
            'wallet_amount' => 'sometimes|required_with:wallet_action|numeric|min:0.01',
            'wallet_note' => 'required|string|max:255',
            'wallet_currency' => 'sometimes|string|size:3',
            'wallet_provider' => 'nullable|string|max:255',
            'wallet_reference' => 'nullable|string|max:255|unique:transactions,reference',
        ];
    }

    public function messages(): array
    {
        return [
            'wallet_action.in' => 'Hành động ví không hợp lệ.',
            'wallet_amount.required_with' => 'Số tiền là bắt buộc khi có hành động ví.',
            'wallet_amount.numeric' => 'Số tiền phải là một số hợp lệ.',
            'wallet_amount.min' => 'Số tiền phải lớn hơn 0.',
            'wallet_note.required' => 'Vui lòng nhập mô tả giao dịch.',
            'wallet_note.string' => 'Ghi chú phải là một chuỗi ký tự.',
            'wallet_note.max' => 'Ghi chú không được vượt quá 255 ký tự.',
            'wallet_currency.size' => 'Mã tiền tệ phải gồm 3 ký tự.',
            'wallet_provider.max' => 'Nhà cung cấp không được vượt quá 255 ký tự.',
            'wallet_reference.max' => 'Mã tham chiếu không được vượt quá 255 ký tự.',
            'wallet_reference.unique' => 'Mã tham chiếu giao dịch đã tồn tại.',
        ];
    }

    /**
     * Determine if the user is authorized to make this request.
     */
}
