<?php

namespace App\Services\Order;

use App\Models\Address;
use App\Models\Order;
use App\Models\OrderDeliveryProof;
use App\Models\OrderStatusLog;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * "Khách hàng xe quen" (`users.is_familiar_carrier_customer`): đơn ở `delivering` quá
 * 1 tiếng tự nhận nhà xe đã lưu của khách và chuyển sang `delivered`.
 */
class FamiliarCarrierService
{
    private const AUTO_NOTE = 'Tự động gán số xe có sẵn và chuyển Đã giao sau 1 tiếng (Khách hàng xe quen).';

    public static function savedCarrierDisplay(Address $address): string
    {
        $line = trim((string) $address->address_line, " \t\n\r\0\x0B.,;-_");
        $name = trim((string) $address->name, " \t\n\r\0\x0B.,;-_");
        $phone = trim((string) $address->phone);

        $main = $line !== '' ? $line : $name;
        if ($main === '') {
            return $phone !== '' ? "SĐT xe: {$phone}" : 'Nhà xe mặc định';
        }

        if ($phone !== '' && ! str_contains($main, $phone)) {
            return "{$main} ({$phone})";
        }

        return $main;
    }

    public function autoAssignForOrder(Order $order): bool
    {
        $order = $order->fresh(['user.parentAccount']);
        if (! $order || $order->status !== Order::STATUS_DELIVERING) {
            return false;
        }

        if ($order->requiresPaymentConfirmation()) {
            return false;
        }

        $user = $order->user;
        if (! $user) {
            return false;
        }

        $owner = ($user->parent_user_id && $user->parentAccount)
            ? $user->parentAccount
            : ($user->parent_user_id ? User::find($user->parent_user_id) : $user);

        if (! $owner || ! $owner->is_familiar_carrier_customer) {
            return false;
        }

        /** @var ?Address $savedAddress */
        $savedAddress = Address::query()
            ->where('user_id', $owner->id)
            ->where('address_type', 'carrier')
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->first();

        $carrierText = trim((string) $order->delivery_carrier);
        if ($carrierText === '' && $savedAddress !== null) {
            $carrierText = self::savedCarrierDisplay($savedAddress);
        }

        $proofImageUrl = ($savedAddress !== null && trim((string) $savedAddress->image) !== '')
            ? trim((string) $savedAddress->image)
            : null;

        if ($carrierText === '' && $proofImageUrl === null) {
            return false;
        }

        $assignedAt = now();
        $actorId = (int) ($order->delivery_user_id ?: $owner->id);

        if ($proofImageUrl !== null) {
            $exists = OrderDeliveryProof::query()
                ->where('order_id', $order->id)
                ->where('url', $proofImageUrl)
                ->exists();

            if (! $exists) {
                OrderDeliveryProof::create([
                    'order_id' => $order->id,
                    'user_id' => $actorId,
                    'url' => $proofImageUrl,
                    'media_type' => 'image',
                    'note' => $carrierText !== '' ? mb_substr($carrierText, 0, 255) : null,
                ]);
            }
        }

        if ($carrierText !== '') {
            $order->delivery_carrier = mb_substr($carrierText, 0, 255);
        }
        $order->carrier_assigned_at = $order->carrier_assigned_at ?: $assignedAt;
        $order->delivered_at = $order->delivered_at ?: $assignedAt;

        if (! (new ProductionStatusSync)->walkTo($order, Order::STATUS_DELIVERED)) {
            $order->status = Order::STATUS_DELIVERED;
            $order->save();

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => Order::STATUS_DELIVERED,
                'user_id' => $order->delivery_user_id,
                'note' => self::AUTO_NOTE,
            ]);
        } else {
            $order->save();
            OrderStatusLog::query()
                ->where('order_id', $order->id)
                ->where('status', Order::STATUS_DELIVERED)
                ->orderByDesc('id')
                ->limit(1)
                ->update([
                    'user_id' => $order->delivery_user_id,
                    'note' => self::AUTO_NOTE,
                ]);
        }

        Log::info('[FamiliarCarrierCustomer] Đã tự động gán số xe có sẵn và chuyển Đã giao sau 1 tiếng', [
            'order_id' => $order->id,
            'order_code' => $order->code,
            'owner_id' => $owner->id,
            'delivery_carrier' => $order->delivery_carrier,
        ]);

        return true;
    }

    /**
     * Quét đơn `delivering` quá $minutes phút của mọi khách xe quen, hoặc chỉ của $owner
     * (gọi ngay khi khách vừa được thêm vào danh sách).
     */
    public function autoAssignOverdue(int $minutes = 60, ?User $owner = null): int
    {
        if ($owner !== null) {
            $ownerIds = [(int) ($owner->parent_user_id ?: $owner->id)];
        } else {
            $ownerIds = User::query()
                ->where('is_staff', User::IS_USER)
                ->whereNull('parent_user_id')
                ->where('is_familiar_carrier_customer', true)
                ->pluck('id')
                ->all();

            if ($ownerIds === []) {
                return 0;
            }
        }

        $userIds = User::query()
            ->whereIn('parent_user_id', $ownerIds)
            ->pluck('id')
            ->merge($ownerIds)
            ->unique()
            ->values()
            ->all();

        $cutoff = now()->subMinutes($minutes);
        $count = 0;
        $orders = Order::query()
            ->whereIn('user_id', $userIds)
            ->where('status', Order::STATUS_DELIVERING)
            ->get();

        foreach ($orders as $order) {
            if ($this->isDeliveringOverdue($order, $cutoff) && $this->autoAssignForOrder($order)) {
                $count++;
            }
        }

        return $count;
    }

    private function isDeliveringOverdue(Order $order, CarbonInterface $cutoff): bool
    {
        $deliveringLogTime = OrderStatusLog::query()
            ->where('order_id', $order->id)
            ->where('status', Order::STATUS_DELIVERING)
            ->orderByDesc('id')
            ->value('created_at');

        $referenceTime = $deliveringLogTime ? Carbon::parse($deliveringLogTime) : $order->updated_at;

        return $referenceTime !== null && $referenceTime->lessThanOrEqualTo($cutoff);
    }
}
