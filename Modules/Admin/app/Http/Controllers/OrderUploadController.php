<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Upload\OrderImageUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Modules\Admin\Http\Requests\Order\OrderImageUploadRequest;
use Throwable;

/**
 * Tải ảnh đơn hàng khi ADMIN đặt đơn hộ khách — `POST /v1/admin/orders/upload`.
 *
 * Dùng chung `OrderImageUploadService` với `/v1/user/upload`, chỉ khác chỗ chủ
 * sở hữu ảnh là khách được chọn trên form (`target_user_id`) chứ không phải
 * admin đang đăng nhập → ảnh nằm đúng thư mục mang tên shop của khách.
 *
 * KHÔNG dùng lại `/v1/admin/upload` (ImageController) cho ảnh đơn hàng:
 * - nó lưu vào prefix `admin/` vốn được `CleanupPublicStorage` bảo vệ tuyệt
 *   đối → ảnh của đơn bỏ dở nằm lại vĩnh viễn trên đĩa;
 * - nó không sinh `_preview.webp` → ảnh rơi vào nhánh không có preview và bị
 *   dọn theo hạn 48h thay vì 7 ngày.
 */
class OrderUploadController extends Controller
{
    public function __construct(private OrderImageUploadService $orderImageUploadService) {}

    public function upload(OrderImageUploadRequest $request): JsonResponse
    {
        // Lọc is_staff = IS_USER: admin chỉ được tải ảnh hộ KHÁCH (kể cả nhân
        // viên của shop khách), không phải hộ một admin khác.
        $owner = User::where('is_staff', User::IS_USER)
            ->find((int) $request->input('target_user_id'));

        if (! $owner) {
            return $this->apiResponse(false, 'Khách hàng không hợp lệ.');
        }

        try {
            $file = $request->file('file') ?? $request->file('image') ?? $request->file('files');

            // Endpoint này chỉ phục vụ ảnh đơn hàng nên ép folder = 'orders':
            // đó là điều kiện để service sinh bản `_preview.webp`. `subfolder`
            // vẫn nhận từ client vì ảnh bìa album cần `covers`.
            $path = $this->orderImageUploadService->store(
                $file,
                $owner,
                'orders',
                $request->input('subfolder')
            );

            return $this->apiResponse(true, 'Tạo thành công', '/storage/'.$path);
        } catch (Throwable $exception) {
            Log::error('admin_order_image_upload_error', [
                'target_user_id' => $owner->id,
                'subfolder' => $request->input('subfolder'),
                'error' => $exception->getMessage(),
            ]);

            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }
}
