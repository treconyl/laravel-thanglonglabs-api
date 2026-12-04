<?php

namespace App\Console\Commands;

use App\Models\Order;
use Illuminate\Console\Command;

/**
 * Backfill thông tin cửa hàng + địa chỉ cho các đơn CŨ bị rỗng.
 *
 * Bối cảnh: trước đây nhân viên (sub-account) đặt đơn thì `shop_name` / địa chỉ /
 * `customer_*` được snapshot theo chính nhân viên (rỗng) thay vì theo tài khoản chủ.
 * App / web chỉ hiển thị dữ liệu API trả về, nên các đơn này hiện "—" và
 * "Chưa có địa chỉ". Lệnh này quét đơn có người đặt là sub-account và điền các ô
 * còn trống theo tài khoản chủ (parentAccount).
 *
 * An toàn: CHỈ điền ô đang trống, không ghi đè dữ liệu đã có; dùng `saveQuietly()`
 * để không kích hoạt observer/event (tránh re-sync kế toán hay phát sinh thông báo).
 */
class BackfillOrderShopInfo extends Command
{
    protected $signature = 'orders:backfill-shop-info {--dry-run : Chỉ in số đơn sẽ cập nhật, không ghi DB}';

    protected $description = 'Điền tên cửa hàng + địa chỉ + thông tin khách theo tài khoản chủ cho các đơn cũ do nhân viên đặt bị rỗng.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $updated = 0;
        $scanned = 0;

        Order::query()
            ->with(['user.parentAccount.addresses'])
            ->whereHas('user', fn ($query) => $query->whereNotNull('parent_user_id'))
            ->where(function ($query) {
                $query->whereNull('shop_name')->orWhere('shop_name', '')
                    ->orWhereNull('delivery_address')->orWhere('delivery_address', '')
                    ->orWhereNull('customer_name')->orWhere('customer_name', '');
            })
            ->chunkById(200, function ($orders) use (&$updated, &$scanned, $dryRun) {
                foreach ($orders as $order) {
                    $scanned++;

                    $owner = $order->user?->parentAccount;
                    if (! $owner) {
                        continue;
                    }

                    $address = $owner->defaultHomeAddress();

                    $changes = [];

                    if (blank($order->shop_name) && filled($owner->shop_name)) {
                        $changes['shop_name'] = $owner->shop_name;
                    }
                    if (blank($order->customer_name) && filled($owner->name)) {
                        $changes['customer_name'] = $owner->name;
                    }
                    if (blank($order->customer_phone) && filled($owner->phone)) {
                        $changes['customer_phone'] = $owner->phone;
                    }

                    // Only an order with no address of its own takes the owner's, as a whole.
                    if ($address && $order->addressSource($address) === $address) {
                        if (filled($address->address_line)) {
                            $changes['address_line'] = $address->address_line;
                        }
                        if (filled($address->province)) {
                            $changes['province'] = $address->province;
                        }
                        if (blank($order->postal_code) && filled($address->postal_code)) {
                            $changes['postal_code'] = $address->postal_code;
                        }

                        $formatted = collect([$address->address_line, $address->province])
                            ->filter()
                            ->implode(', ');
                        if (blank($order->delivery_address) && filled($formatted)) {
                            $changes['delivery_address'] = $formatted;
                        }
                    }

                    if ($changes === []) {
                        continue;
                    }

                    $updated++;
                    if (! $dryRun) {
                        $order->forceFill($changes)->saveQuietly();
                    }
                }
            });

        $this->info(($dryRun ? '[DRY-RUN] ' : '').'Quét '.$scanned.' đơn của nhân viên, cập nhật '.$updated.' đơn.');

        return self::SUCCESS;
    }
}
