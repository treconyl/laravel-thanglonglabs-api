<?php

namespace App\Observers;

use Illuminate\Support\Facades\Cache;
use Modules\Admin\Models\SettingField;

class SettingFieldObserver
{
    public function created(SettingField $setting): void
    {
        Cache::forget('settings');
    }

    public function updated(SettingField $setting): void
    {
        Cache::forget('settings');
    }

    public function deleted(SettingField $setting): void
    {
        Cache::forget('settings');
    }
}
