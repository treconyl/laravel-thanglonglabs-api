<?php

namespace Modules\Admin\Http\Requests\Product;

use App\Services\Accountant\ProductPushService;
use Illuminate\Validation\Rule;

class ProductUpdateRequest extends ProductPayloadRequest
{
    /** Trần độ dài mã đọc từ `ProductPushService::MAX_CODE_LENGTH` — xem `ProductStoreRequest`. */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'code' => ['required', 'string', 'max:'.ProductPushService::MAX_CODE_LENGTH, Rule::unique('products', 'code')->ignore($this->route('product') ?? $this->route('id'))],
        ]);
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'code.required' => 'Mã sản phẩm là bắt buộc.',
            'code.string' => 'Mã sản phẩm không hợp lệ.',
            'code.max' => 'Mã sản phẩm không được vượt quá '.ProductPushService::MAX_CODE_LENGTH.' ký tự (trần của danh mục vật tư bên kế toán).',
            'code.unique' => 'Mã sản phẩm đã tồn tại.',
        ]);
    }
}
