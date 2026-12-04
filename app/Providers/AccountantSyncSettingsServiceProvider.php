<?php

namespace App\Providers;

use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Đổ hai công tắc của đồng bộ SẢN PHẨM từ bảng `setting_fields` đè lên `config()`.
 *
 * VÌ SAO ĐÈ LÊN CONFIG thay vì sửa từng chỗ đọc: hook trong `ProductController`, lịch
 * trong `routes/console.php` và bộ test đều đi qua `config()`; bộ test còn lái chúng
 * bằng `Config::set(...)`. Đổi sang `get_setting_from_cache()` là vừa sửa nhiều chỗ vừa
 * làm DB thắng `Config::set` trong test.
 *
 * QUY TẮC DỰ PHÒNG: chỉ đè khi ô cài đặt CÓ giá trị. Ô rỗng ⇒ rơi về đúng `env()` trong
 * `config/services.php`. Xoá trắng một ô trong trang quản trị không bao giờ làm tính năng
 * hỏng theo kiểu không đoán được.
 *
 * 🚨 `'false'` KHÔNG phải là rỗng — kiểm tra bằng `=== ''` chứ không phải `empty()`, nếu
 * không thì chọn "Tắt" bị coi là "chưa khai" rồi rơi về mặc định BẬT, tức là **không tắt
 * được**.
 *
 * WORKER: `queue:work` boot MỘT LẦN rồi sống hàng giờ. Nghe thêm `Looping` (chỉ worker
 * daemon bắn, queue `sync` trong test KHÔNG bắn) để nạp lại trước mỗi vòng lấy job — sửa
 * công tắc là có hiệu lực ngay, không phải restart worker.
 *
 * LỊCH CHẠY MỖI GIỜ thì không cần chốt đó: `schedule:run` là tiến trình mới mỗi phút nên
 * `boot()` luôn đọc giá trị mới nhất.
 */
class AccountantSyncSettingsServiceProvider extends ServiceProvider
{
    /**
     * slug trong `setting_fields` => [khoá config, kiểu ép].
     *
     * KHÔNG có `accountant_sync.enabled`: cờ đó gác CẢ đồng bộ đơn hàng và khách hàng,
     * đưa lên trang Cài đặt là mời người ta tắt nhầm đường đưa đơn vào sổ kế toán.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const MAP = [
        'accountant_item_auto_push' => ['services.accountant_sync.item_auto_push', 'bool'],
        'accountant_item_hourly_push' => ['services.accountant_sync.hourly_item_push', 'bool'],
    ];

    public function boot(): void
    {
        $this->apply();

        // PHẢI trả về void: `Worker::daemonShouldRun()` gọi `events->until(new Looping)`
        // và listener nào trả về `false` là worker TẠM DỪNG lấy job.
        Event::listen(Looping::class, function (): void {
            $this->apply();
        });
    }

    public function apply(): void
    {
        try {
            $settings = get_settings_from_cache();
        } catch (\Throwable) {
            // DB/cache chưa sẵn sàng: `artisan migrate` trên DB trắng, test bootstrap
            // trước khi RefreshDatabase chạy, Redis chớp tắt. Im lặng rơi về .env.
            return;
        }

        foreach (self::MAP as $slug => [$configKey, $cast]) {
            $raw = $settings[$slug] ?? null;

            if ($raw === null) {
                continue;
            }

            $raw = trim((string) $raw);

            if ($raw === '') {
                continue;
            }

            $value = match ($cast) {
                // FILTER_NULL_ON_FAILURE: giá trị lạ ⇒ null ⇒ bỏ qua, thay vì âm thầm hiểu
                // thành `false` và tắt mất tính năng.
                'bool' => filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
                default => $raw,
            };

            if ($value === null) {
                continue;
            }

            config([$configKey => $value]);
        }
    }
}
