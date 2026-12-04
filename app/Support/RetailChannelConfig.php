<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Admin\Models\SettingField;
use RuntimeException;
use Throwable;

/**
 * Cấu hình Kênh Đặt Hàng Khách Lẻ (Đặt In Ảnh):
 * - Mặc định TẮT (`enabled = false`). Khi tắt: chữ "Đặt in ảnh" trên Header không có tác dụng
 *   và toàn bộ API upload/đặt đơn khách lẻ bị khóa cứng (HTTP 403).
 * - Hỗ trợ điều chỉnh tăng/giảm % giá bán lẻ tùy ý (`price_adjustment_percent`, từ -50% đến +200%).
 * - Hỗ trợ Super-Admin tự upload thay đổi ảnh Mã QR chuyển khoản (`qr_image_url` lưu tại `admin/retail_qr/`
 *   để được `CleanupPublicStorage` bảo vệ vĩnh viễn, đồng thời tự xóa file QR cũ khi upload QR mới).
 */
final class RetailChannelConfig
{
    public const CONFIG_FILENAME = 'retail_channel_config.json';
    public const SETTING_SLUG = 'retail_channel_config';
    public const QR_STORAGE_DIR = 'admin/retail_qr';
    public const MIN_PRICE_ADJUSTMENT = -50.0;
    public const MAX_PRICE_ADJUSTMENT = 200.0;
    public const MAX_QR_BYTES = 5242880; // 5 MB

    /**
     * @return array{
     *   enabled: bool,
     *   price_adjustment_percent: float,
     *   qr_image_url: ?string,
     *   bank_name: string,
     *   bank_code: string,
     *   bank_account_number: string,
     *   bank_account_name: string,
     *   updated_at: string,
     *   updated_by: string
     * }
     */
    public static function get(): array
    {
        $defaults = [
            'enabled' => false,
            'price_adjustment_percent' => 0.0,
            'qr_image_url' => null,
            'bank_name' => config('brand.bank_name'),
            'bank_code' => config('brand.bank_code'),
            'bank_account_number' => config('brand.bank_account_number'),
            'bank_account_name' => config('brand.bank_account_name'),
            'updated_at' => Carbon::now()->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'),
            'updated_by' => 'Super-Admin',
        ];

        $decoded = null;
        $localFile = storage_path('app/' . self::CONFIG_FILENAME);
        if (is_file($localFile)) {
            $raw = @file_get_contents($localFile);
            $parsed = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($parsed)) {
                $decoded = $parsed;
            }
        }

        if ($decoded === null) {
            try {
                $setting = SettingField::query()->where('slug', self::SETTING_SLUG)->value('value');
                if (is_string($setting) && $setting !== '') {
                    $parsed = json_decode($setting, true);
                    if (is_array($parsed)) {
                        $decoded = $parsed;
                    }
                }
            } catch (Throwable) {
                // Ignore if table not migrated in isolated unit test
            }
        }

        if (! is_array($decoded)) {
            return $defaults;
        }

        return [
            'enabled' => filter_var($decoded['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'price_adjustment_percent' => self::normalizePercent($decoded['price_adjustment_percent'] ?? 0),
            'qr_image_url' => ! empty($decoded['qr_image_url']) && is_string($decoded['qr_image_url'])
                ? trim($decoded['qr_image_url'])
                : null,
            'bank_name' => ! empty($decoded['bank_name']) && is_string($decoded['bank_name'])
                ? trim($decoded['bank_name'])
                : $defaults['bank_name'],
            'bank_code' => ! empty($decoded['bank_code']) && is_string($decoded['bank_code'])
                ? trim($decoded['bank_code'])
                : $defaults['bank_code'],
            'bank_account_number' => ! empty($decoded['bank_account_number']) && is_string($decoded['bank_account_number'])
                ? trim($decoded['bank_account_number'])
                : $defaults['bank_account_number'],
            'bank_account_name' => ! empty($decoded['bank_account_name']) && is_string($decoded['bank_account_name'])
                ? trim($decoded['bank_account_name'])
                : $defaults['bank_account_name'],
            'updated_at' => ! empty($decoded['updated_at']) && is_string($decoded['updated_at'])
                ? $decoded['updated_at']
                : $defaults['updated_at'],
            'updated_by' => ! empty($decoded['updated_by']) && is_string($decoded['updated_by'])
                ? $decoded['updated_by']
                : $defaults['updated_by'],
        ];
    }

    public static function isEnabled(): bool
    {
        return (bool) (self::get()['enabled'] ?? false);
    }

    public static function priceAdjustmentPercent(): float
    {
        return (float) (self::get()['price_adjustment_percent'] ?? 0.0);
    }

    public static function normalizePercent(mixed $raw): float
    {
        if (! is_numeric($raw)) {
            return 0.0;
        }

        $val = round((float) $raw, 2);
        if ($val < self::MIN_PRICE_ADJUSTMENT) {
            return self::MIN_PRICE_ADJUSTMENT;
        }
        if ($val > self::MAX_PRICE_ADJUSTMENT) {
            return self::MAX_PRICE_ADJUSTMENT;
        }

        return $val === 0.0 ? 0.0 : $val;
    }

    /**
     * @param  array<string, mixed>  $updates
     * @return array<string, mixed>
     */
    public static function save(array $updates, string $actorLabel = 'Super-Admin'): array
    {
        $current = self::get();

        if (array_key_exists('enabled', $updates)) {
            $current['enabled'] = filter_var($updates['enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('price_adjustment_percent', $updates)) {
            $current['price_adjustment_percent'] = self::normalizePercent($updates['price_adjustment_percent']);
        }

        if (array_key_exists('qr_image_url', $updates)) {
            $val = $updates['qr_image_url'];
            $current['qr_image_url'] = (is_string($val) && trim($val) !== '') ? trim($val) : null;
        }

        foreach (['bank_name', 'bank_code', 'bank_account_number', 'bank_account_name'] as $bankKey) {
            if (array_key_exists($bankKey, $updates) && is_string($updates[$bankKey]) && trim($updates[$bankKey]) !== '') {
                $current[$bankKey] = trim($updates[$bankKey]);
            }
        }

        $current['updated_at'] = Carbon::now()->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s');
        $current['updated_by'] = $actorLabel;

        $json = json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $localFile = storage_path('app/' . self::CONFIG_FILENAME);
        @file_put_contents($localFile, $json, LOCK_EX);
        @chmod($localFile, 0664);

        try {
            SettingField::query()->updateOrCreate(
                ['slug' => self::SETTING_SLUG],
                ['value' => (string) $json]
            );
        } catch (Throwable) {
            // Ignore in isolated tests without setting_fields table
        }

        return $current;
    }

    /**
     * Lưu ảnh Mã QR chuyển khoản từ chuỗi Base64 Data URL, kiểm tra magic-bytes ảnh thật
     * và xóa sạch file QR cũ để không chiếm dung lượng ổ cứng VPS.
     */
    public static function storeQrImageFromBase64(string $base64Input): string
    {
        $trimmed = trim($base64Input);
        if ($trimmed === '') {
            throw new RuntimeException('Dữ liệu ảnh mã QR trống.');
        }

        $rawBase64 = $trimmed;
        if (preg_match('/^data:image\/(?:png|jpeg|jpg|webp);base64,(.+)$/is', $trimmed, $matches)) {
            $rawBase64 = $matches[1];
        } elseif (str_starts_with($trimmed, 'data:')) {
            throw new RuntimeException('Định dạng ảnh mã QR không hợp lệ (chỉ chấp nhận PNG, JPG, WEBP).');
        }

        $binary = base64_decode(str_replace([' ', "\r", "\n"], ['+', '', ''], $rawBase64), true);
        if (! is_string($binary) || $binary === '') {
            throw new RuntimeException('Không thể giải mã dữ liệu ảnh mã QR.');
        }

        if (strlen($binary) > self::MAX_QR_BYTES) {
            throw new RuntimeException('Ảnh mã QR vượt quá dung lượng tối đa 5MB.');
        }

        $imageInfo = @getimagesizefromstring($binary);
        if (! is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
            throw new RuntimeException('Tệp tải lên không phải là hình ảnh hợp lệ.');
        }

        $imageType = (int) ($imageInfo[2] ?? 0);
        $ext = match ($imageType) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
            default => throw new RuntimeException('Chỉ hỗ trợ ảnh mã QR định dạng PNG, JPG hoặc WEBP.'),
        };

        $disk = Storage::disk('public');

        // Xóa ảnh QR cũ để không tích tụ rác trên VPS
        try {
            foreach ($disk->files(self::QR_STORAGE_DIR) as $oldFile) {
                $disk->delete($oldFile);
            }
        } catch (Throwable) {
            // Ignore if directory does not exist yet
        }

        $filename = self::QR_STORAGE_DIR . '/retail_qr_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6)) . '.' . $ext;
        if (! $disk->put($filename, $binary)) {
            throw new RuntimeException('Không thể lưu ảnh mã QR lên ổ đĩa.');
        }

        return '/storage/' . $filename;
    }

    /**
     * Dữ liệu công khai trả về cho Frontend Khách hàng (`HomeNav` & Trang `/dat-in`).
     *
     * @return array<string, mixed>
     */
    public static function publicPayload(): array
    {
        $cfg = self::get();

        return [
            'enabled' => (bool) $cfg['enabled'],
            'price_adjustment_percent' => (float) $cfg['price_adjustment_percent'],
            'qr_image_url' => $cfg['qr_image_url'],
            'bank_name' => $cfg['bank_name'],
            'bank_code' => $cfg['bank_code'],
            'bank_account_number' => $cfg['bank_account_number'],
            'bank_account_name' => $cfg['bank_account_name'],
        ];
    }
}
