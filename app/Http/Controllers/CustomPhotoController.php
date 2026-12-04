<?php

namespace App\Http\Controllers;

use App\Support\CustomPhotoConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomPhotoController extends Controller
{
    /**
     * Trả về cấu hình khung, chất liệu và khổ chuẩn cho giao diện người dùng và admin.
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data' => [
                'frame_limits' => CustomPhotoConfig::getFrameLimits(),
                'standard_pricing_sizes' => CustomPhotoConfig::STANDARD_PRICING_SIZES,
                'default_face_threshold' => '90x130',
            ],
        ]);
    }

    /**
     * API tính giá xem trước cho ảnh cỡ lẻ (tiện ích cho frontend xác thực).
     */
    public function pricing(Request $request): JsonResponse
    {
        $w = (float) $request->input('width_cm', 0);
        $h = (float) $request->input('height_cm', 0);

        if ($w <= 0 || $h <= 0) {
            return response()->json([
                'status' => false,
                'message' => 'Kích thước ngang và dọc phải lớn hơn 0.',
            ], 422);
        }

        $faceCode = trim((string) $request->input('face_code', ''));
        if ($faceCode === '') {
            $faceCode = CustomPhotoConfig::getDefaultFaceCode($w, $h);
        }

        $hasFrame = filter_var($request->input('has_frame', false), FILTER_VALIDATE_BOOLEAN);
        $frameCode = $hasFrame ? trim((string) $request->input('frame_code', '')) : null;
        $frameTypeCode = $hasFrame ? trim((string) $request->input('frame_type_code', '')) : null;
        $colorName = $hasFrame ? trim((string) $request->input('color_name', '')) : null;

        if ($hasFrame && $frameCode !== '') {
            if (!CustomPhotoConfig::isFrameEligible($w, $h, $frameCode)) {
                return response()->json([
                    'status' => false,
                    'message' => "Mã khung {$frameCode} không phù hợp với kích thước {$w}x{$h} cm.",
                ], 422);
            }
        }

        $pricingSize = CustomPhotoConfig::determinePricingSize($w, $h);
        $product = CustomPhotoConfig::resolveStandardProduct($pricingSize, $faceCode, $frameCode, $frameTypeCode, $colorName);

        if (!$product) {
            return response()->json([
                'status' => false,
                'message' => 'Không tìm thấy sản phẩm bảng giá phù hợp cho khổ này.',
            ], 404);
        }

        $prices = CustomPhotoConfig::calculateBreakdownPrices($product, $hasFrame && $frameCode !== '');

        return response()->json([
            'status' => true,
            'data' => [
                'actual_width_cm' => $w,
                'actual_height_cm' => $h,
                'pricing_size' => $pricingSize,
                'face_code' => $faceCode,
                'has_frame' => $hasFrame,
                'frame_code' => $frameCode,
                'frame_type_code' => $frameTypeCode,
                'color_name' => $colorName,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'base_price' => $prices['base_price'],
                'face_price' => $prices['face_price'],
                'frame_price' => $prices['frame_price'],
                'eligible_frames' => CustomPhotoConfig::getEligibleFrames($w, $h),
            ],
        ]);
    }
}
