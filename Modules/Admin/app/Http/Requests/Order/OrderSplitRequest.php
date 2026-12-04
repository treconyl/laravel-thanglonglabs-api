<?php

namespace Modules\Admin\Http\Requests\Order;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class OrderSplitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'order_item_ids' => ['required', 'array', 'min:1'],
            'order_item_ids.*' => ['integer', 'distinct', 'exists:order_items,id'],
            // A child is split off to ship separately: it may not start cancelled or delivered.
            'new_status' => ['nullable', 'string', 'in:'.implode(',', array_diff(Order::statusSequence(), [Order::STATUS_DELIVERED]))],
            'mark_rush' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'order_item_ids.required' => 'Vui lòng chọn ít nhất 1 item để tách.',
            'order_item_ids.array' => 'Danh sách item không hợp lệ.',
            'order_item_ids.min' => 'Vui lòng chọn ít nhất 1 item để tách.',
            'order_item_ids.*.exists' => 'Một item không tồn tại trong hệ thống.',
            'new_status.in' => 'Trạng thái đơn mới không hợp lệ.',
            'note.max' => 'Ghi chú tối đa 500 ký tự.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $orderId = (int) $this->route('id');
            if ($orderId <= 0) {
                return;
            }

            $order = Order::find($orderId);
            if (! $order) {
                $v->errors()->add('order', 'Không tìm thấy đơn hàng.');

                return;
            }

            $blockedStatuses = [
                Order::STATUS_DELIVERED,
                Order::STATUS_CANCELLED,
            ];

            if (in_array($order->status, $blockedStatuses, true)) {
                $v->errors()->add('order', sprintf(
                    'Không tách được đơn ở trạng thái "%s".',
                    $order->status,
                ));

                return;
            }

            /**
             * Đơn đã lên sổ kế toán chỉ tách được khi database đã có cột
             * `accountant_covered_by_order_id` — đó là thứ duy nhất đánh dấu "đơn con
             * không có chứng từ riêng". Thiếu cột thì đơn con sẽ tự sync thành SO thứ
             * hai khi đạt `checked` → doanh thu ghi HAI LẦN, và không có cảnh báo nào
             * bắt được vì mỗi SO đều tự khớp tổng của chính nó.
             * Thà chặn còn hơn ghi sai sổ.
             */
            if ($order->accountant_synced_at !== null && ! Order::accountantCoveredColumnExists()) {
                $v->errors()->add('order', 'Đơn đã đồng bộ sang kế toán nên chưa tách được: database còn thiếu cột "accountant_covered_by_order_id". Chạy migration rồi thử lại (tách lúc này sẽ ghi doanh thu hai lần).');

                return;
            }

            $itemIds = (array) $this->input('order_item_ids', []);
            if (empty($itemIds)) {
                return;
            }

            $belongCount = OrderItem::query()
                ->where('order_id', $order->id)
                ->whereIn('id', $itemIds)
                ->count();

            if ($belongCount !== count($itemIds)) {
                $v->errors()->add('order_item_ids', 'Một số items không thuộc đơn hàng này.');

                return;
            }

            $totalCount = OrderItem::query()->where('order_id', $order->id)->count();
            if ($belongCount >= $totalCount) {
                $v->errors()->add('order_item_ids', 'Phải giữ lại ít nhất 1 item ở đơn gốc.');
            }
        });
    }
}
