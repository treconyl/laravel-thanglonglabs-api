<?php

namespace Modules\Admin\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Payload ADMIN sửa FULL chi tiết đơn (khách chốt 2026-09-05) — dùng chung cho cả
 * bước Preview lẫn bước ghi thật.
 *
 * ⚠️ **Thiếu rule là MẤT DỮ LIỆU IM LẶNG.** Controller truyền `$request->validated()`
 * xuống service, nên khoá nào không có rule sẽ bị loại mà không một lỗi nào báo — đơn
 * vẫn lưu, tổng tiền vẫn tự khớp với chính nó. Đây là cách đơn từng mất 130k tiền hộp
 * vì quên `items.*.album_box_type` (xem docblock `OrderStoreRequest`). Danh sách dưới
 * đây phải phủ ĐỦ mọi field mà `resolveOrderItemsForPricing()` đọc.
 *
 * CỐ Ý KHÔNG nhận:
 * - `print_note` — do engine tự sinh; nhận từ client là nối chồng ghi chú mỗi lần sửa.
 *   Ghi chú của người dùng nằm ở `notes`.
 * - `product_code` / `frame_group_name` / `width_cm` / `base_price` / `line_total`… —
 *   đều là ẢNH CHỤP hoặc số do engine tính. Cho sửa tay là mở đường ghi đè giá bằng tay.
 *   Muốn đổi mã sản phẩm / mã khung / loại / kích thước thì đổi `product_id`.
 * - `status`, `print_confirmed_*`, `cnc_confirmed_*`, `order_id`, `id` của đơn — field
 *   hệ thống, khách chốt không cho sửa trực tiếp.
 *
 * `items.*.id` để TRỐNG = dòng THÊM MỚI. Dòng đang có mà payload không nhắc tới = XOÁ.
 */
class AdminOrderUpdateItemsRequest extends FormRequest
{
    /**
     * Ràng buộc đường dẫn ảnh — sao y `Modules\Admin\...\OrderStoreRequest`.
     *
     * Endpoint này do admin gọi nên đụng được ảnh của MỌI cửa hàng: bắt buộc đường dẫn
     * nằm trong `/storage/` và không thoát thư mục. KHÔNG dùng `\S+` vì thư mục mang tên
     * cửa hàng có khoảng trắng và dấu tiếng Việt; `\z` chứ không `$` vì `$` vẫn khớp khi
     * chuỗi kết thúc bằng xuống dòng.
     *
     * @var array<int, string>
     */
    private const IMAGE_PATH_RULES = [
        'string',
        'max:1024',
        'regex:/^\/storage\/[^\x00-\x1F\x7F]+\z/u',
        'not_regex:/(^|\/)\.\.(\/|\z)/',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer', 'exists:order_items,id'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.is_custom_size' => ['nullable', 'boolean'],
            'items.*.custom_width_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'items.*.custom_height_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'items.*.custom_material' => ['nullable', 'string', 'max:20'],
            'items.*.custom_frame_code' => ['nullable', 'string', 'max:50'],
            'items.*.custom_frame_color' => ['nullable', 'string', 'max:50'],
            'items.*.custom_has_edge' => ['nullable', 'boolean'],
            'items.*.custom_edge_color' => ['nullable', 'string', 'max:50'],
            'items.*.pricing_size_label' => ['nullable', 'string', 'max:50'],
            'items.*.face_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.frame_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.orientation' => ['nullable', 'string', 'max:20'],
            'items.*.crop_ratio' => ['nullable', 'string', 'max:50'],
            'items.*.bleed_mm' => ['nullable', 'string', 'max:50'],
            'items.*.has_stand' => ['nullable', 'boolean'],
            'items.*.has_hook' => ['nullable', 'boolean'],
            'items.*.album_box' => ['nullable', 'boolean'],
            'items.*.album_box_type' => ['nullable', 'string', 'in:standard,premium,photo'],
            'items.*.album_lining' => ['nullable', 'boolean'],
            'items.*.cnc_note' => ['nullable', 'string'],
            'items.*.notes' => ['nullable', 'string'],
            'items.*.images' => ['array'],
            'items.*.images.*' => self::IMAGE_PATH_RULES,
            'items.*.extra_images' => ['nullable', 'array'],
            'items.*.extra_images.*' => self::IMAGE_PATH_RULES,
            'items.*.extra_images_3' => ['nullable', 'array'],
            'items.*.extra_images_3.*' => self::IMAGE_PATH_RULES,
            'items.*.client_filenames' => ['nullable', 'array'],
            'items.*.client_filenames.*' => ['nullable', 'string'],
            'items.*.extra_client_filenames' => ['nullable', 'array'],
            'items.*.extra_client_filenames.*' => ['nullable', 'string'],
            'items.*.extra_client_filenames_3' => ['nullable', 'array'],
            'items.*.extra_client_filenames_3.*' => ['nullable', 'string'],
            'items.*.extra_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.extra_product_id_3' => ['nullable', 'integer', 'exists:products,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Đơn hàng phải còn ít nhất 1 sản phẩm.',
            'items.min' => 'Đơn hàng phải còn ít nhất 1 sản phẩm.',
            'items.*.id.exists' => 'Sản phẩm không tồn tại.',
            'items.*.product_id.required' => 'Vui lòng chọn sản phẩm cho từng dòng.',
            'items.*.product_id.exists' => 'Sản phẩm không tồn tại.',
            'items.*.quantity.required' => 'Vui lòng nhập số lượng.',
            'items.*.quantity.min' => 'Số lượng phải từ 1 trở lên.',
            'items.*.album_box_type.in' => 'Loại hộp không hợp lệ.',
            'items.*.images.*.regex' => 'Đường dẫn ảnh không hợp lệ: ảnh phải được tải lên qua form.',
            'items.*.images.*.not_regex' => 'Đường dẫn ảnh không hợp lệ.',
            'items.*.extra_images.*.regex' => 'Đường dẫn ảnh không hợp lệ: ảnh phải được tải lên qua form.',
            'items.*.extra_images_3.*.regex' => 'Đường dẫn ảnh không hợp lệ: ảnh phải được tải lên qua form.',
        ];
    }
}
