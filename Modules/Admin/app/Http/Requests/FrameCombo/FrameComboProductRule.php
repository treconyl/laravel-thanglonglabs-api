<?php

namespace Modules\Admin\Http\Requests\FrameCombo;

use App\Models\CustomerFrameCombo;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Contracts\Validation\Validator;

/**
 * Phần luật dùng chung của hai FormRequest tạo/sửa combo.
 *
 * Gom lại một chỗ vì đây là luật DUY NHẤT chặn admin dựng combo chết; hai bản sao lệch
 * nhau thì đường "sửa" lại cho qua đúng thứ đường "tạo" đã chặn.
 */
final class FrameComboProductRule
{
    /**
     * Mọi mã khung trong combo phải thuộc chuyên mục "Bộ khung tự chọn".
     *
     * Combo chỉ được so khớp bên trong nhánh BKTC của engine tính giá, nên một mã của
     * chuyên mục khác (In ảnh, Album…) tạo ra combo không bao giờ khớp đơn nào — không lỗi,
     * không log, admin ngồi chờ mãi một mức giá không bao giờ áp.
     *
     * @param  mixed  $items
     */
    public static function assertAllBelongToCustomFrameSet(Validator $validator, $items): void
    {
        if (! is_array($items)) {
            return;
        }

        $productIds = [];
        foreach ($items as $item) {
            if (is_array($item) && isset($item['product_id'])) {
                $productIds[] = (int) $item['product_id'];
            }
        }

        if ($productIds === []) {
            return;
        }

        $products = Product::query()
            ->with('category:id,code,name')
            ->whereIn('id', array_unique($productIds))
            ->get()
            ->keyBy('id');

        foreach ($items as $index => $item) {
            if (! is_array($item) || ! isset($item['product_id'])) {
                continue;
            }

            $product = $products->get((int) $item['product_id']);
            if (! $product) {
                continue;
            }

            if (! ProductCategory::isCustomFrameSetName($product->category?->code, $product->category?->name)) {
                $validator->errors()->add(
                    "items.{$index}.product_id",
                    'Mã "'.$product->code.'" không thuộc chuyên mục Bộ khung tự chọn nên không thể đưa vào combo.'
                );
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'user_id.required' => 'Vui lòng chọn khách hàng được áp dụng combo.',
            'user_id.exists' => 'Khách hàng không tồn tại.',
            'code.required' => 'Vui lòng nhập mã combo.',
            'code.unique' => 'Mã combo này đã được dùng.',
            'code.max' => 'Mã combo không được vượt quá 32 ký tự.',
            'name.required' => 'Vui lòng nhập tên combo.',
            'price.required' => 'Vui lòng nhập giá combo.',
            'price.min' => 'Giá combo không được là số âm.',
            'items.required' => 'Combo phải có ít nhất một cỡ ảnh.',
            'items.min' => 'Combo phải có ít nhất một cỡ ảnh.',
            'items.max' => 'Một bộ khung tự chọn chỉ nhận tối đa '.CustomerFrameCombo::MAX_ITEMS.' cỡ ảnh, nên combo nhiều hơn sẽ không bao giờ khớp đơn nào.',
            'items.*.product_id.required' => 'Vui lòng chọn mã khung cho từng dòng.',
            'items.*.product_id.exists' => 'Mã khung không tồn tại.',
            'items.*.product_id.distinct' => 'Mỗi mã khung chỉ được khai một dòng — hãy cộng dồn số lượng.',
            'items.*.quantity.required' => 'Vui lòng nhập số ảnh cho từng cỡ.',
            'items.*.quantity.min' => 'Số ảnh của mỗi cỡ phải từ 1 trở lên.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'user_id' => 'khách hàng',
            'code' => 'mã combo',
            'name' => 'tên combo',
            'price' => 'giá combo',
            'items' => 'danh sách cỡ ảnh',
            'items.*.product_id' => 'mã khung',
            'items.*.quantity' => 'số ảnh',
        ];
    }
}
