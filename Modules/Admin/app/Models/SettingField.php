<?php

namespace Modules\Admin\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SettingField extends Model
{
    use HasFactory;

    protected $table = 'setting_fields';

    protected $guarded = [];

    /**
     * `get_setting_from_cache()` đọc qua `Cache::rememberForever('settings')` —
     * cache KHÔNG bao giờ tự hết hạn. Trước đây không đường ghi nào xoá nó, nên
     * admin sửa giá trị trong trang cài đặt xong là lưu vào DB thật nhưng app
     * vẫn đọc giá trị cũ mãi mãi (phát hiện khi thêm địa chỉ công ty in trên
     * hoá đơn).
     *
     * Gắn ở model để phủ hết mọi đường ghi: SettingController::updateAll(),
     * migration, seeder, tinker.
     */
    protected static function booted(): void
    {
        static::saved(static function (): void {
            forget_settings_cache();
        });

        static::deleted(static function (): void {
            forget_settings_cache();
        });
    }
}
