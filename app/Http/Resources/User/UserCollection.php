<?php

namespace App\Http\Resources\User;

use App\Models\User;
use App\Support\CustomerPolicy;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class UserCollection extends JsonResource
{
    /**
     * Transform the resource collection into an array.
     *
     * @return array<int|string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'shop_name' => $this->shop_name,
            // Mã khớp danh mục đối tượng bên kế toán; rỗng = chứng từ sẽ đi vào
            // partner tự sinh `KH-{id}`. Hiện ở danh sách để admin soi khách nào còn thiếu.
            'customer_code' => $this->customer_code,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at ? Carbon::parse($this->email_verified_at)->format('Y-m-d H:i:s') : null,
            'phone' => $this->phone,
            'role' => $this->whenLoaded('roles', fn () => optional($this->roles->first())->name),
            // Tên hiển thị của vai trò ("Người kiểm duyệt"), FE ưu tiên dùng cái này thay cho slug.
            'role_label' => $this->whenLoaded('roles', fn () => optional($this->roles->first())->description),
            'affiliate_code' => $this->affiliate_code,
            'referred_by_id' => $this->referred_by_id,
            'parent_user_id' => $this->parent_user_id,
            'account_type' => $this->account_type,
            'can_view_finance' => (bool) $this->can_view_finance,
            'status' => $this->status,
            // Khách vãng lai do admin tạo nhanh ở quầy (email nội bộ tự sinh, không
            // đăng nhập bao giờ) — FE hiện nhãn phân biệt với studio ký hợp đồng.
            'is_walk_in' => (bool) $this->is_walk_in,
            'image' => $this->image,
            'description' => $this->description,
            'gender' => $this->gender,
            'wallet_balance' => (float) data_get($this->whenLoaded('wallet'), 'balance', 0),
            'allow_debt' => (bool) $this->allow_debt,
            'debt_limit' => (float) $this->debt_limit,
            'outstanding_debt' => self::outstandingDebtOf($this->resource),
            'payout_method' => $this->payout_method,
            'payout_configured_at' => $this->payout_configured_at ? Carbon::parse($this->payout_configured_at)->format('d-m-Y H:i:s') : null,

            // Quota đơn gấp tính theo tài khoản ĐỨNG TÊN đơn (kể cả nhân viên),
            // không gộp về tài khoản chủ — cùng quy tắc với OrderCreationService.
            // FE ô chọn khách đọc thẳng ở đây, khỏi gọi thêm 1 request.
            'rush_limit' => (int) $this->rush_limit,
            'remaining_rush' => $this->remaining_rush,

            // CHÍNH SÁCH KHÁCH HÀNG (13/09/2026) — cột "Điều chỉnh giá" / "Thanh toán trước" ở
            // danh sách khách admin. Dòng nhân viên hiện chính sách của CHỦ (`policy_inherited`).
            // CHỈ trả cho nhân sự nội bộ: `TeamMemberController` dùng chung resource này để trả
            // danh sách nhân viên cho CHỦ CỬA HÀNG — khách không cần biết mình bị cộng %.
            $this->mergeWhen(
                $this->is_staff === User::IS_USER && self::viewerIsStaff($request),
                fn () => $this->policyFields()
            ),

            'created_at' => Carbon::parse($this->created_at)->format('d-m-Y H:i:s'),
            'updated_at' => Carbon::parse($this->updated_at)->format('d-m-Y H:i:s'),
        ];
    }

    /**
     * Công nợ của cửa hàng = tổng `total_amount` các đơn chưa thanh toán
     * (bỏ đơn huỷ/thất bại), CỘNG GỘP đơn của tài khoản chủ và mọi nhân viên
     * thuộc shop đó — xem `CustomerController::index`.
     *
     * Trả `null` cho dòng nhân viên (sub-account): nợ đã gộp hết vào dòng tài
     * khoản chủ rồi, hiện thêm ở đây là đếm 2 lần.
     *
     * `null` cũng là giá trị khi query không kèm subquery `outstanding_debt`
     * (các endpoint khác dùng chung resource này) — FE hiểu là "không có số liệu".
     */
    public static function outstandingDebtOf(User $customer): ?int
    {
        if ($customer->parent_user_id !== null) {
            return null;
        }

        $debt = $customer->getAttribute('outstanding_debt');

        return $debt === null ? null : (int) $debt;
    }

    private static function viewerIsStaff($request): bool
    {
        $viewer = $request->user();

        return $viewer instanceof User && $viewer->is_staff === User::IS_STAFF;
    }

    /**
     * @return array{price_adjustment: float, payment_before_production: bool, policy_inherited: bool}
     */
    private function policyFields(): array
    {
        $policy = CustomerPolicy::for($this->resource);
        $owner = $policy->owner();

        return [
            'price_adjustment' => $policy->priceAdjustmentPercent(),
            'payment_before_production' => $policy->paymentBeforeProduction(),
            'policy_inherited' => $this->parent_user_id !== null,
            'is_priority_customer' => (bool) $owner->is_priority_customer || (bool) $owner->is_priority_after_cutoff,
            'is_priority_after_cutoff' => (bool) $owner->is_priority_after_cutoff,
            'priority_inherited' => $this->parent_user_id !== null,
        ];
    }
}
