<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\CustomPhotoConfig;
use App\Support\RetailChannelConfig;
use Illuminate\Http\JsonResponse;
use Modules\Admin\Models\SettingField;

class ConfigController extends Controller
{
    public function __construct() {}

    public function index(): JsonResponse
    {
        $keys = [
            'frame_stand_price',
            'album_box_standard_price',
            'album_box_premium_price',
            'photo_box_price',
            'album_lining_price',
            'album_lining_min_sheets',
        ];

        $settings = SettingField::whereIn('slug', $keys)
            ->get()
            ->pluck('value', 'slug')
            ->toArray();

        return $this->apiResponse(true, 'Lấy cấu hình thành công', [
            'frame_stand_price' => (int) ($settings['frame_stand_price'] ?? 20000),
            'album_box_standard_price' => (int) ($settings['album_box_standard_price'] ?? 130000),
            'album_box_premium_price' => (int) ($settings['album_box_premium_price'] ?? 150000),
            'photo_box_price' => (int) ($settings['photo_box_price'] ?? 0),
            'album_lining_price' => (int) ($settings['album_lining_price'] ?? 50000),
            'album_lining_min_sheets' => (int) ($settings['album_lining_min_sheets'] ?? 15),
            'custom_photo_disabled_frames' => CustomPhotoConfig::getDisabledFrames(),
            'retail_channel' => RetailChannelConfig::publicPayload(),
        ]);
    }
}
