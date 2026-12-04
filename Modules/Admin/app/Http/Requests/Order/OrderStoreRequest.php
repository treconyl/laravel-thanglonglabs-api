<?php

namespace Modules\Admin\Http\Requests\Order;

use Modules\User\Http\Requests\Order\OrderStoreRequest as UserOrderStoreRequest;

/**
 * Đơn hàng do ADMIN tạo hộ khách (`POST /v1/admin/orders`).
 *
 * Kế thừa NGUYÊN bộ rule của form khách chứ không chép tay: `store()` truyền
 * `$request->validated()` xuống `OrderCreationService`, nên khoá nào thiếu rule
 * sẽ bị loại IM LẶNG — đơn vẫn tạo thành công nhưng thiếu tiền và không có lỗi
 * nào báo (ví dụ quên `items.*.album_box_type` là mất 130k tiền hộp mà tổng đơn
 * vẫn tự khớp). Rule của hai form thay đổi cùng nhau là điều bắt buộc.
 *
 * Chỉ thêm đúng hai thứ so với form khách:
 * - `target_user_id`: khách đứng tên đơn. Form khách không có ô này vì người đặt
 *   chính là người đăng nhập.
 * - Siết đường dẫn ảnh: phía khách chỉ validate `string`, nghĩa là payload trỏ
 *   được tới file bất kỳ trên public disk. Endpoint này do admin gọi — đụng được
 *   ảnh của MỌI cửa hàng — nên bắt buộc đường dẫn phải nằm trong `/storage/` và
 *   không chứa `..` (thoát thư mục).
 */
class OrderStoreRequest extends UserOrderStoreRequest
{
    /**
     * Ràng buộc dùng chung cho cả 3 danh sách ảnh (ảnh chính + 2 cỡ phụ của BKTC).
     *
     * Hai chỗ dễ viết sai, đã kiểm bằng đường dẫn thật trên đĩa:
     * - KHÔNG được dùng `\S+`: thư mục ảnh mang TÊN CỬA HÀNG chưa slug hoá
     *   (`User::storageFolderSlug()` chỉ thay ký tự cấm của filesystem), nên đường
     *   dẫn thật đầy khoảng trắng, dấu tiếng Việt và ngoặc — ví dụ
     *   `/storage/MR HẠNH PHÚC/August2026/08/covers/bia.jpg`. Chặn khoảng trắng là
     *   admin không tạo nổi đơn cho gần như mọi cửa hàng.
     * - `\z` chứ không phải `$`: trong PCRE `$` vẫn khớp khi chuỗi kết thúc bằng
     *   xuống dòng, đủ để lách kiểu `"/storage/a\n"`.
     *
     * Chặn thoát thư mục theo TỪNG ĐOẠN (`/../`) chứ không chặn mọi chuỗi `..`:
     * `..` nằm giữa tên file là hợp lệ, chặn tất là lại chặn nhầm ảnh thật.
     *
     * @var array<int, string>
     */
    private const IMAGE_PATH_RULES = [
        'string',
        'max:1024',
        'regex:/^\/storage\/[^\x00-\x1F\x7F]+\z/u',
        'not_regex:/(^|\/)\.\.(\/|\z)/',
    ];

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'target_user_id' => ['required', 'integer', 'exists:users,id'],
            'items.*.images.*' => self::IMAGE_PATH_RULES,
            'items.*.extra_images.*' => self::IMAGE_PATH_RULES,
            'items.*.extra_images_3.*' => self::IMAGE_PATH_RULES,
        ]);
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'target_user_id.required' => 'Vui lòng chọn khách hàng đứng tên đơn.',
            'target_user_id.integer' => 'Khách hàng không hợp lệ.',
            'target_user_id.exists' => 'Khách hàng không tồn tại.',
            'items.*.images.*.regex' => 'Đường dẫn ảnh không hợp lệ: ảnh phải được tải lên qua form tạo đơn.',
            'items.*.images.*.not_regex' => 'Đường dẫn ảnh không hợp lệ.',
            'items.*.images.*.max' => 'Đường dẫn ảnh quá dài.',
            'items.*.extra_images.*.string' => 'Đường dẫn ảnh không hợp lệ.',
            'items.*.extra_images.*.regex' => 'Đường dẫn ảnh không hợp lệ: ảnh phải được tải lên qua form tạo đơn.',
            'items.*.extra_images.*.not_regex' => 'Đường dẫn ảnh không hợp lệ.',
            'items.*.extra_images.*.max' => 'Đường dẫn ảnh quá dài.',
            'items.*.extra_images_3.*.string' => 'Đường dẫn ảnh không hợp lệ.',
            'items.*.extra_images_3.*.regex' => 'Đường dẫn ảnh không hợp lệ: ảnh phải được tải lên qua form tạo đơn.',
            'items.*.extra_images_3.*.not_regex' => 'Đường dẫn ảnh không hợp lệ.',
            'items.*.extra_images_3.*.max' => 'Đường dẫn ảnh quá dài.',
        ]);
    }
}
