<?php

namespace App\Support;

use App\Models\Order;

/**
 * Mốc đẩy chứng từ sang phần mềm kế toán — NGUỒN DUY NHẤT của luật này.
 *
 * Quyết định của chủ hệ thống 18/11/2026: đơn vào "Đang in" trở đi thì đẩy CẢ SO lẫn
 * Hoá đơn bán hàng (HD). "Đang in" là `printed` — KHÔNG phải `printing`: nhãn giao diện
 * là `printing` = "Chuẩn bị in", `printed` = "Đang in" (xem `Order::statusMeta()`).
 * 18/11 từng gắn nhầm vào `printing`, đơn 261107AA (ZIN HẢI DƯƠNG) bị đẩy ngay lúc
 * "Chuẩn bị in"; sửa 19/11/2026. Không còn đòi "Đã sản xuất" lẫn "đủ 100% sản
 * phẩm đã xác nhận" — hai điều kiện đó làm HD trễ cả tuần (đơn 2605NM: đặt 03/11, HD 15/11).
 *
 * Đánh đổi đã chấp nhận: kế toán không nhận cập nhật cho SO/HD đã dựng, nên thay đổi
 * đơn sau lúc in (sửa đơn, thêm ảnh, phụ phí gấp, huỷ) phải sửa tay bên kế toán.
 * `cancelled` / `failed` nằm ngoài dây chuyền nên không bao giờ đẩy.
 *
 * 🔒 VÌ SAO TÁCH KHỎI `Order.php`: 19/11/2026 một máy khác upload đè NGUYÊN FILE
 * `Order.php` từ bản cũ ⇒ mất method mốc ⇒ job SO nổ BadMethodCallException ⇒ 17 đơn
 * không lên sổ. Job, listener và lệnh chạy bù nay gọi thẳng class này; file được khoá
 * `chattr +i` — muốn sửa luật thì hỏi chủ hệ thống, gỡ khoá, sửa, khoá lại.
 */
final class AccountantSyncMilestone
{
    /**
     * @var list<string>
     */
    public const STATUSES = [
        Order::STATUS_PRINTED,
        Order::STATUS_IN_PRODUCTION,
        Order::STATUS_PRODUCED,
        Order::STATUS_DELIVERING,
        Order::STATUS_DELIVERED,
        Order::STATUS_CHECKED,
        Order::STATUS_READY_TO_SHIP,
    ];

    /**
     * @return list<string>
     */
    public static function statuses(): array
    {
        return self::STATUSES;
    }

    /**
     * Đơn (hoặc một giá trị trạng thái) đã tới mốc đẩy SO chưa.
     */
    public static function reached(Order|string|null $orderOrStatus): bool
    {
        $status = $orderOrStatus instanceof Order ? $orderOrStatus->status : $orderOrStatus;

        return in_array($status, self::STATUSES, true);
    }

    /**
     * Đơn đủ điều kiện dựng Hoá đơn bán hàng (HD) — cùng mốc với SO.
     */
    public static function readyForInvoice(Order $order): bool
    {
        return self::reached($order);
    }
}
