<?php

namespace App\Http\Resources\Order;

use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Services\Order\PriorityCustomerService;
use App\Support\FinanceVisibility;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class OrderResource extends JsonResource
{
    public function toArray($request): array
    {
        // Xem `OrderItemResource`: nhân viên cửa hàng không được trả về tiền của đơn.
        $money = FinanceVisibility::allowed($request->user());

        $this->eagerLoadItemRelations();

        $isPausedOrder = $this->resource->isPausedOrder();
        $isPausedEditing = $this->resource->isPausedForCustomerEdit();

        $owner = $this->user?->parentAccount ?? $this->user;
        $customerCode = $owner?->customer_code;
        $address = $this->resource->addressSource($owner?->defaultHomeAddress());

        return [
            'id' => $this->id,
            'code' => $this->code,
            'status' => $this->status,
            'status_label' => Order::statusLabel($this->status),
            'status_note' => Order::getStatusNote($this->status),
            'sort_order' => $this->sort_order,
            'total_amount' => $money ? $this->total_amount : null,
            'customer_name' => $this->customer_name,
            // Chủ sở hữu đơn. Màn ADMIN cần con số này để tải ảnh khi sửa đơn:
            // `POST /v1/admin/orders/upload` đòi `target_user_id` để ảnh rơi vào đúng
            // thư mục mang tên shop của KHÁCH, không phải của admin đang đăng nhập.
            // Với khách thì đây chính là id của họ nên không lộ thêm thông tin gì.
            'user_id' => $this->user_id,
            'shop_name' => $this->shop_name,
            'customer_phone' => $this->customer_phone,
            'delivery_name' => $this->delivery_name ?? $this->customer_name,
            'bride_name' => $this->bride_name,
            'groom_name' => $this->groom_name,
            'couple_name' => $this->couple_name ?: (trim(implode(' & ', array_filter([$this->groom_name, $this->bride_name]))) ?: null),
            'rush_surcharge' => $money ? (int) $this->rush_surcharge : null,
            'delivery_phone' => $this->delivery_phone ?? $this->customer_phone,
            'delivery_address' => $this->delivery_address,
            'delivery_carrier' => $this->delivery_carrier,
            'carrier_assigned_at' => $this->carrier_assigned_at ? Carbon::parse($this->carrier_assigned_at)->format('Y-m-d H:i:s') : ($this->delivered_at ? Carbon::parse($this->delivered_at)->format('Y-m-d H:i:s') : null),
            'delivery_notes' => $this->delivery_notes,
            'package_count' => $this->package_count ? (int) $this->package_count : 1,
            'delivery_user_id' => $this->delivery_user_id,
            'delivery_user_name' => $this->whenLoaded('deliveryUser', fn () => $this->deliveryUser?->name),
            'customer_code' => $customerCode,
            'has_accountant_link' => ! empty($customerCode),
            'address_line' => trim((string) $address?->address_line) ?: null,
            'province' => trim((string) $address?->province) ?: null,
            'postal_code' => $this->postal_code,
            'expected_delivery_at' => $this->expected_delivery_at ? Carbon::parse($this->expected_delivery_at)->format('Y-m-d H:i:s') : null,
            'received_at' => $this->received_at ? Carbon::parse($this->received_at)->format('Y-m-d H:i:s') : null,
            'delivered_at' => $this->delivered_at ? Carbon::parse($this->delivered_at)->format('Y-m-d H:i:s') : null,
            'rush' => $this->rush,
            'is_staff_rush' => (bool) $this->is_staff_rush,
            'priority_mark' => PriorityCustomerService::resolvePriorityMark($this->resource),
            'color_test' => $this->color_test,
            'split_delivery' => $this->split_delivery,
            'parent_order_id' => $this->parent_order_id,
            'parent_order_code' => $this->whenLoaded('parentOrder', fn () => $this->parentOrder?->code),
            'child_orders' => $this->whenLoaded('childOrders', fn () => $this->childOrders->map(fn ($child) => [
                'id' => $child->id,
                'code' => $child->code,
                'status' => $child->status,
                'total_amount' => (int) $child->total_amount,
            ])->values()),
            'notes' => $this->notes,
            'cancel_reason' => $this->cancel_reason,
            'fail_reason' => $this->resource->failReasonFor(self::viewerIsStaff($request)),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'delivery_proofs' => OrderDeliveryProofResource::collection($this->whenLoaded('deliveryProofs')),
            'status_logs' => $this->whenLoaded('statusLogs', function () {
                $logs = $this->statusLogs->values();

                return $logs->map(function ($log, $index) use ($logs) {
                    $nextLog = $logs->get($index + 1);

                    return [
                        'id' => $log->id,
                        'status' => $log->status,
                        'status_label' => Order::statusLabel((string) $log->status),
                        'user_id' => $log->user_id,
                        'user_name' => $this->resolveStatusLogActorName($log),
                        'note' => $log->note,
                        'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
                        'ended_at' => $nextLog?->created_at?->format('Y-m-d H:i:s'),
                    ];
                })->values();
            }),
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->format('Y-m-d H:i:s') : null,
            'updated_at' => $this->updated_at ? Carbon::parse($this->updated_at)->format('Y-m-d H:i:s') : null,
            'can_edit' => $this->resource->isEditable(),
            'can_cancel' => $this->resource->canBeCancelledBy($request->user()),
            'is_paused' => $isPausedOrder,
            'is_paused_editing' => $isPausedEditing,
            'accountant_synced_at' => $this->accountant_synced_at ? Carbon::parse($this->accountant_synced_at)->format('Y-m-d H:i:s') : null,
            'ai_dispatched_at' => $this->ai_dispatched_at ? Carbon::parse($this->ai_dispatched_at)->format('Y-m-d H:i:s') : null,
            // Null cả khi production chưa chạy migration thêm cột — FE coi như "chưa tạo HD".
            'accountant_invoiced_at' => $this->accountant_invoiced_at ? Carbon::parse($this->accountant_invoiced_at)->format('Y-m-d H:i:s') : null,
            /**
             * Khác null = đơn con do tách, chứng từ kế toán (SO/HD) nằm ở đơn gốc này
             * và đã bao trọn cả phần này. FE nên hiện "Chứng từ ở đơn gốc {code}" thay
             * vì nút "Đồng bộ Kế Toán"/"Tạo hoá đơn" — hai nút đó sẽ bị từ chối.
             * Null cả khi production chưa chạy migration thêm cột.
             */
            'accountant_covered_by_order_id' => $this->resource->accountantCoveredByOrderId(),
            /**
             * Chính sách "thanh toán trước khi sản xuất" (13/09/2026). `awaiting_payment` =
             * nhãn "🔴 CHỜ THANH TOÁN": đơn đứng ở "Nhận in" cho tới khi nhân viên bấm "Đã
             * nhận tiền". Trả cả cho khách (đọc được trạng thái đơn của mình) — chỉ là cờ,
             * không có số tiền.
             */
            'payment_required_before_production' => self::viewerIsStaff($request) ? (bool) $this->payment_required_before_production : false,
            'payment_confirmed' => self::viewerIsStaff($request) ? (bool) $this->payment_confirmed : false,
            'awaiting_payment' => self::viewerIsStaff($request) ? $this->resource->isAwaitingPayment() : false,
            // % điều chỉnh giá chép lúc đặt + ai/lúc nào/bao nhiêu khi xác nhận nhận tiền: CHỈ
            // nhân sự nội bộ. Khách không cần biết mình bị cộng bao nhiêu % so với giá web, và
            // nhân viên cửa hàng không được thấy tiền (`FinanceVisibility`).
            $this->mergeWhen(self::viewerIsStaff($request), fn () => [
                'price_adjustment_applied' => $this->resource->priceAdjustmentPercent(),
                'payment_confirmation' => $this->paymentConfirmation(),
            ]),
        ];
    }

    /**
     * Tên hiển thị cạnh mỗi mốc timeline (dashboard admin render thành "bởi {tên}").
     *
     * Mốc `created` mang nhãn "Nhận và xử lý ảnh" — gộp việc nhận đơn với việc AI xử
     * lý ảnh (`StartOrderProcessingJob` → Workshop) — nên gắn tên khách vào đó đọc như
     * thể khách tự xử lý ảnh. Khách tự đặt (người bấm === chủ đơn) và log do hệ thống
     * ghi (`user_id` null, ví dụ `markFailed`) đều hiện "Hệ thống".
     *
     * `order_status_logs.user_id` vẫn giữ nguyên người bấm nút — đó là dấu vết duy
     * nhất truy vấn được để biết đơn nào do admin tạo hộ — nên trường hợp tạo hộ vẫn
     * trả tên admin thật.
     */
    private function resolveStatusLogActorName(OrderStatusLog $log): ?string
    {
        if ($log->status === Order::STATUS_DELIVERED) {
            if ($log->user && $log->user->isShipper()) {
                return $log->user->name;
            }
            if ($this->relationLoaded('deliveryUser') && $this->deliveryUser && $this->deliveryUser->isShipper()) {
                return $this->deliveryUser->name;
            }
            if ($this->relationLoaded('deliveryProofs')) {
                $proofShipper = $this->deliveryProofs
                    ->map(fn ($p) => $p->user)
                    ->filter(fn ($u) => $u instanceof User && $u->isShipper())
                    ->first();
                if ($proofShipper) {
                    return $proofShipper->name;
                }
            }

            return $log->user?->name ?? ($this->relationLoaded('deliveryUser') ? $this->deliveryUser?->name : null);
        }

        if ($log->status !== Order::STATUS_CREATED) {
            return $log->user?->name;
        }

        if ($log->user_id === null || (int) $log->user_id === (int) $this->user_id) {
            return 'Hệ thống';
        }

        return $log->user?->name;
    }

    /**
     * `OrderItemResource` reads the confirmers and (via `ProductResource`) the product's catalog
     * relations: load them once for all items instead of once per item.
     * `product` itself is never added here, so the JSON keys stay as the caller loaded them.
     */
    private function eagerLoadItemRelations(): void
    {
        if (! $this->resource->relationLoaded('items')) {
            return;
        }

        $items = $this->resource->items;
        $items->loadMissing(['printConfirmedByUser', 'cncConfirmedByUser']);

        if ($items->every(fn ($item) => $item->relationLoaded('product'))) {
            $items->loadMissing(['product.category', 'product.faceType', 'product.frameGroup', 'product.frameType']);
        }
    }

    /** Người xem là nhân sự nội bộ (admin/xưởng) — không phải khách hay nhân viên cửa hàng. */
    private static function viewerIsStaff($request): bool
    {
        $viewer = $request->user();

        return $viewer instanceof User && $viewer->is_staff === User::IS_STAFF;
    }

    /**
     * Dấu vết "Đã nhận tiền" (quy tắc 5): ai bấm, lúc nào, hình thức/số tiền/ghi chú nếu nhân
     * viên có nhập. `null` = chưa xác nhận. Tên nhân viên đọc qua `paymentConfirmedByUser`
     * (màn chi tiết admin có nạp sẵn).
     *
     * @return array<string, mixed>|null
     */
    private function paymentConfirmation(): ?array
    {
        if (! $this->payment_confirmed) {
            return null;
        }

        return [
            'confirmed_by' => $this->payment_confirmed_by,
            'confirmed_by_name' => $this->resource->paymentConfirmedByUser?->name,
            'confirmed_at' => $this->payment_confirmed_at?->format('Y-m-d H:i:s'),
            'method' => $this->payment_method,
            'method_label' => Order::PAYMENT_METHODS[$this->payment_method ?? ''] ?? null,
            'amount' => $this->payment_amount,
            'note' => $this->payment_note,
        ];
    }
}
