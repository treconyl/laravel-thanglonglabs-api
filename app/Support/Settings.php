<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

if (! function_exists('get_settings_from_cache')) {
    /**
     * Toàn bộ bảng `setting_fields` dưới dạng slug => value, đọc qua một lượt cache.
     *
     * Tách ra khỏi `get_setting_from_cache()` để nơi nào cần NHIỀU slug một lúc
     * (các *SettingsServiceProvider đọc nhiều slug mỗi lần boot) không phải gọi cache
     * nhiều lần cho cùng một mảng.
     *
     * @return array<string, string|null>
     */
    function get_settings_from_cache(): array
    {
        return Cache::rememberForever('settings', function () {
            return DB::table('setting_fields')
                ->select('slug', 'value')
                ->pluck('value', 'slug')
                ->toArray();
        });
    }
}

if (! function_exists('get_setting_from_cache')) {
    function get_setting_from_cache(string $key, $default = null)
    {
        $all = get_settings_from_cache();

        return $all[$key] ?? $default;
    }
}

if (! function_exists('forget_settings_cache')) {
    function forget_settings_cache(): void
    {
        Cache::forget('settings');
    }
}
