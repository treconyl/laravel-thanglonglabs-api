<?php

namespace Modules\Admin\Http\Requests\FrameCombo;

use App\Models\CustomerFrameCombo;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FrameComboUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'code' => [
                'required',
                'string',
                'max:32',
                Rule::unique('customer_frame_combos', 'code')->ignore($this->route('combo')),
            ],
            'name' => ['required', 'string', 'max:191'],
            'price' => ['required', 'integer', 'min:0', 'max:99999999'],
            'match_mode' => ['nullable', 'string', 'in:strict,flexible'],
            'allow_surplus' => ['nullable', 'boolean'],
            'max_surplus' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'allow_shortage' => ['nullable', 'boolean'],
            'max_shortage' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:'.CustomerFrameCombo::MAX_ITEMS],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('code')) {
            $this->merge(['code' => mb_strtoupper(trim((string) $this->input('code')))]);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            FrameComboProductRule::assertAllBelongToCustomFrameSet($validator, $this->input('items'));
        });
    }

    public function messages(): array
    {
        return FrameComboProductRule::messages();
    }

    public function attributes(): array
    {
        return FrameComboProductRule::attributes();
    }
}