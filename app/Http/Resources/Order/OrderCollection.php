<?php

namespace App\Http\Resources\Order;

use App\Models\User;
use App\Services\Order\PriorityCustomerService;
use App\Support\FinanceVisibility;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class OrderCollection extends JsonResource
{
    public function toArray($request): array
    {
        // Danh sách đơn là resource RIÊNG với `OrderResource` — giấu tiền ở đó mà quên
        // đây thì nhân viên vẫn đọc được tổng tiền từ màn danh sách.
        $money = FinanceVisibility::allowed($request->user());
        $owner = $this->user?->parentAccount ?? $this->user;
        $address = $this->resource->addressSource($owner?->relationLoaded('addresses') ? $owner->defaultHomeAddress() : null);

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'code' => $this->code,
            'status' => $this->status,
            'sort_order' => $this->sort_order,
            'total_amount' => $money ? $this->total_amount : null,
            'customer_name' => $this->customer_name,
            'shop_name' => $this->shop_name,
            'customer_phone' => $this->customer_phone,
            // Người thực sự bấm tạo đơn (nhân viên hoặc chính chủ) — để danh sách
            // đơn cho biết "đơn này của ai" khi chủ xem chung đơn của cả team.
            'user_name' => $this->whenLoaded('user', fn () => $this->user?->name),
            'user_phone' => $this->whenLoaded('user', fn () => $this->user?->phone),
            'delivery_name' => $this->delivery_name ?? $this->customer_name,
            'bride_name' => $this->bride_name,
            'groom_name' => $this->groom_name,
            // Đơn cũ (trước khi gộp thành couple_name) chưa có trường này thì ghép lại
            // từ groom/bride — giữ y hệt OrderResource để danh sách không lệch chi tiết.
            'couple_name' => $this->couple_name ?: (trim(implode(' & ', array_filter([$this->groom_name, $this->bride_name]))) ?: null),
            'delivery_phone' => $this->delivery_phone ?? $this->customer_phone,
            'delivery_address' => $this->delivery_address,
            'delivery_carrier' => $this->delivery_carrier,
            'carrier_assigned_at' => $this->carrier_assigned_at ? Carbon::parse($this->carrier_assigned_at)->format('Y-m-d H:i:s') : ($this->delivered_at ? Carbon::parse($this->delivered_at)->format('Y-m-d H:i:s') : null),
            'delivery_notes' => $this->delivery_notes,
            'package_count' => $this->package_count ? (int) $this->package_count : 1,
            'notes' => $this->notes,
            'cancel_reason' => $this->cancel_reason,
            // Processing error: the real text for staff, a fixed sentence for customers.
            'fail_reason' => $this->resource->failReasonFor($request->user()?->is_staff === User::IS_STAFF),
            'is_paused' => $this->resource->isPausedOrder(),
            'is_paused_editing' => $this->resource->isPausedForCustomerEdit(),
            'can_cancel' => $this->resource->canBeCancelledBy($request->user()),
            'delivery_user_id' => $this->delivery_user_id,
            'address_line' => trim((string) $address?->address_line) ?: null,
            'province' => trim((string) $address?->province) ?: null,
            'postal_code' => $this->postal_code,
            'expected_delivery_at' => $this->expected_delivery_at ? Carbon::parse($this->expected_delivery_at)->format('Y-m-d H:i:s') : null,
            'delivered_at' => $this->delivered_at ? Carbon::parse($this->delivered_at)->format('Y-m-d H:i:s') : null,
            'rush' => $this->rush,
            'is_staff_rush' => (bool) $this->is_staff_rush,
            'priority_mark' => PriorityCustomerService::resolvePriorityMark($this->resource),
            'color_test' => $this->color_test,
            'split_delivery' => $this->split_delivery,
            // Nhãn "🔴 CHỜ THANH TOÁN" trên bảng đơn admin — ẩn với tài khoản khách hàng.
            'payment_required_before_production' => ($request->user()?->is_staff === 'staff') ? (bool) $this->payment_required_before_production : false,
            'payment_confirmed' => ($request->user()?->is_staff === 'staff') ? (bool) $this->payment_confirmed : false,
            'awaiting_payment' => ($request->user()?->is_staff === 'staff') ? $this->resource->isAwaitingPayment() : false,
            'items_count' => $this->relationLoaded('items')
                ? (int) $this->items->sum(function ($it) {
                    $q = (int) ($it->uploaded_quantity ?: ($it->quantity + ($it->extra_quantity ?? 0)));

                    return $q > 0 ? $q : 1;
                })
                : ($this->items_count ?? null),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'delivery_proofs' => OrderDeliveryProofResource::collection($this->whenLoaded('deliveryProofs')),
            /**
             * TAI KHOAN DA GUI DON — nguoi bam nut tao, khong phai chu don.
             *
             * `user_name` o tren la `orders.user_id` = tai khoan DUNG TEN don; admin/
             * nhan vien dat ho thi do la ten KHACH, khong tra loi duoc "don nay tu tai
             * khoan nao gui". Nguoi bam nut nam o moc `created` cua `order_status_logs`
             * (xem `Order::creationLog`), khong can them cot moi.
             *
             * `whenLoaded` => endpoint nao khong eager-load quan he nay thi key bien mat
             * y nhu truoc, khong doi hop dong API cua danh sach don ben khach.
             */
            'created_by' => $this->whenLoaded('creationLog', function () {
                $log = $this->creationLog;
                $actor = $log?->user;

                if (! $actor) {
                    return null;
                }

                return [
                    'id' => $actor->id,
                    'name' => $actor->name,
                    'username' => $actor->username,
                    // 'staff' = nhan su noi bo (admin/tho), 'user' = tai khoan khach.
                    'is_staff' => $actor->is_staff === 'staff',
                    // true = chinh chu don tu bam tao (khong phai dat ho).
                    'is_owner' => (int) $actor->id === (int) $this->user_id,
                ];
            }),
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->format('Y-m-d H:i:s') : null,
            'updated_at' => $this->updated_at ? Carbon::parse($this->updated_at)->format('Y-m-d H:i:s') : null,
        ];
    }
}
