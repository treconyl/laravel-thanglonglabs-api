<?php

namespace App\Support;

use App\Models\User;

/**
 * Ai được NHÌN THẤY tiền của đơn (giá, đơn giá, chiết khấu, thành tiền).
 *
 * Khách chốt 2026-09-05: **nhân viên của cửa hàng (sub-account) KHÔNG được xem tiền**.
 * Họ chỉ thao tác những thông tin cần thiết để tạo đơn; giá và chiết khấu là chuyện của
 * CHỦ shop. Backend vẫn tính và lưu đủ như cũ — chỉ là không TRẢ RA cho nhân viên.
 *
 * ⚠️ Ẩn ở giao diện là chưa đủ: nhân viên gõ thẳng URL API vẫn đọc được số. Vì thế lớp
 * chặn thật nằm ở Resource (xem `OrderResource` / `OrderItemResource`) — đúng cùng lý do
 * mà hoá đơn PDF đã chặn sub-account từ trước (`OrderController::downloadInvoice`).
 *
 * Quy ước MẶC ĐỊNH LÀ CHO XEM khi không có người dùng: Resource còn được dùng trong job,
 * lệnh console và khâu dựng PDF — những chỗ không có phiên đăng nhập mà vẫn cần số thật.
 * Chỉ giấu khi biết CHẮC người đang gọi là một tài khoản không được phép.
 */
class FinanceVisibility
{
    /**
     * `can_view_finance` là thuộc tính suy ra của `User` (= `isOwnerAccount()`), nên
     * nhân sự nội bộ (admin/shipper — `parent_user_id` null) vẫn xem được bình thường.
     */
    public static function allowed(mixed $user): bool
    {
        if (! $user instanceof User) {
            return true;
        }

        return (bool) $user->can_view_finance;
    }

    /**
     * Bỏ các khoá mang TIỀN khỏi `display_size_breakdown`.
     *
     * Mảng này đi kèm từng dòng hàng và chở `extra_image_price` / `extra_price_total` /
     * `extra_discount_total` / `extra_increase_total` — giấu `line_total` mà quên nó thì
     * nhân viên vẫn cộng ra tiền. Giữ nguyên phần SỐ LƯỢNG và CỠ vì đó là thứ họ cần để
     * đối chiếu ảnh.
     *
     * @param  mixed  $breakdown
     * @return mixed
     */
    public static function stripMoneyFromBreakdown(mixed $breakdown): mixed
    {
        if (! is_array($breakdown)) {
            return $breakdown;
        }

        $moneyKeys = ['extra_image_price', 'extra_price_total', 'extra_discount_total', 'extra_increase_total'];

        return array_map(static function ($size) use ($moneyKeys) {
            if (! is_array($size)) {
                return $size;
            }

            foreach ($moneyKeys as $key) {
                unset($size[$key]);
            }

            return $size;
        }, $breakdown);
    }
}
