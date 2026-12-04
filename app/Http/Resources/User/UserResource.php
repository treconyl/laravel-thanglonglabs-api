<?php

namespace App\Http\Resources\User;

use App\Http\Resources\Address\AddressResource;
use App\Http\Resources\UserAddressResource;
use App\Models\Permission;
use App\Models\User;
use App\Support\CustomerPolicy;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'shop_name' => $this->shop_name,
            'tax_code' => $this->tax_code,
            // Mã dùng chung với danh mục đối tượng bên kế toán — xem CustomerController::update.
            'customer_code' => $this->customer_code,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at ? Carbon::parse($this->email_verified_at)->format('Y-m-d H:i:s') : null,
            'role' => $this->whenLoaded('roles', fn () => optional($this->roles->first())->name),
            'permissions' => $this->resolvePermissionKeys(),
            'permission_modules' => $this->resolvePermissionModules(),
            'phone' => $this->phone,
            'affiliate_code' => $this->affiliate_code,
            'referred_by_id' => $this->referred_by_id,
            'parent_user_id' => $this->parent_user_id,
            'account_type' => $this->account_type,
            'can_view_finance' => (bool) $this->can_view_finance,
            'status' => $this->status,
            // Khách vãng lai do admin tạo nhanh ở quầy — xem CustomerController::quickStore.
            'is_walk_in' => (bool) $this->is_walk_in,
            'image' => $this->image,
            'description' => $this->description,
            'gender' => $this->gender,
            'wallet_balance' => (float) data_get($this->whenLoaded('wallet'), 'balance', 0),
            'wallet_id' => $this->wallet_id,
            'allow_debt' => (bool) $this->allow_debt,
            'debt_limit' => (float) $this->debt_limit,
            'payout_method' => $this->payout_method,
            'payout_bank_code' => $this->payout_bank_code,
            'payout_bank_name' => $this->payout_bank_name,
            'payout_account_name' => $this->payout_account_name,
            'payout_account_number' => $this->payout_account_number,
            'payout_usdt_address' => $this->payout_usdt_address,
            'payout_usdt_network' => $this->payout_usdt_network,
            'payout_configured_at' => $this->payout_configured_at ? Carbon::parse($this->payout_configured_at)->format('d-m-Y H:i:s') : null,
            'rush_limit' => (int) $this->rush_limit,
            'remaining_rush' => $this->remaining_rush,

            // CHÍNH SÁCH KHÁCH HÀNG (13/09/2026): % điều chỉnh giá đang áp cho tài khoản này.
            // Trang tạo đơn bên web khách CỘNG SẴN % này vào tạm tính — thiếu nó là khách nhìn
            // giá bảng giá rồi bị `OrderCreationService::resolveOrderItemsForPricing()` thu
            // giá đã cộng, đúng loại lệch mà cả đám tạm tính bên FE tồn tại để tránh.
            'price_adjustment' => $this->resolvePriceAdjustmentPercent(),
            'is_priority_customer' => (bool) $this->effectivePriorityCustomer(),
            'is_priority_after_cutoff' => (bool) $this->effectivePriorityAfterCutoffCustomer(),
            'convention' => $this->resolveConventionPayload(),

            'address' => $this->whenLoaded('addresses', function () {
                $address = $this->addresses?->first();

                return $address ? new AddressResource($address) : null;
            }),

            'store' => $this->resolveStorePayload(),

            'created_at' => Carbon::parse($this->created_at)->format('d-m-Y H:i:s'),
            'updated_at' => Carbon::parse($this->updated_at)->format('d-m-Y H:i:s'),
        ];
    }

    /**
     * Danh sách key quyền (vd: "viewAny-user", "delete-post") gộp từ mọi role của user.
     *
     * Chỉ trả về khi quan hệ `roles.permissions` đã được eager-load (xem
     * AdminController::Me). Các endpoint chỉ load mỗi `roles` sẽ bị BỎ HẲN key này
     * khỏi JSON thay vì trả mảng rỗng gây hiểu nhầm — đồng thời tránh lazy-load N+1.
     *
     * Trả về mảng key quyền, hoặc MissingValue (JsonResource tự loại khỏi JSON)
     * khi quan hệ chưa được load.
     */
    protected function resolvePermissionKeys()
    {
        $hasLoadedPermissions = $this->relationLoaded('roles')
            && $this->roles->contains(fn ($role) => $role->relationLoaded('permissions'));

        return $this->when($hasLoadedPermissions, fn () => $this->roles
            ->flatMap(fn ($role) => $role->relationLoaded('permissions') ? $role->permissions : collect())
            ->pluck('key')
            ->filter()
            ->unique()
            ->values()
            ->all()
        );
    }

    /**
     * DANH MỤC module quyền của TOÀN HỆ THỐNG (vd: ["user","post","setting",...]),
     * suy ra từ phần sau dấu `-` của mọi `permissions.key`. KHÔNG phụ thuộc user nào.
     *
     * Dùng để FE phân biệt 2 trường hợp mà danh sách quyền của riêng user không tả được:
     *  - module KHÔNG nằm trong danh mục (orders, customer...) → chưa phân quyền → cho qua;
     *  - module CÓ trong danh mục nhưng user không được cấp quyền nào → cấm thật, phải ẩn.
     * Thiếu nó, người dùng không có quyền `setting` nào lại được coi là "module chưa phân
     * quyền" và vẫn thấy menu Cài đặt.
     *
     * Cache 1 giờ: bảng `permissions` gần như tĩnh, không việc gì query mỗi lần gọi /me.
     * Chỉ kèm khi `permissions` cũng được trả (cùng điều kiện eager-load) để 2 field luôn đi cặp.
     */
    protected function resolvePermissionModules()
    {
        $hasLoadedPermissions = $this->relationLoaded('roles')
            && $this->roles->contains(fn ($role) => $role->relationLoaded('permissions'));

        return $this->when($hasLoadedPermissions, fn () => Cache::remember(
            'permission_modules',
            3600,
            fn () => Permission::query()
                ->pluck('key')
                ->map(fn ($key) => Str::after((string) $key, '-'))
                ->filter()
                ->unique()
                ->values()
                ->all()
        ));
    }

    /**
     * % điều chỉnh giá hiệu lực của tài khoản này (xem `App\Support\CustomerPolicy`).
     *
     * Nhân viên KHÔNG được xem tiền thì trả 0 — cùng luật với `ProductDiscountController`:
     * màn tạo đơn của họ vốn đã ẩn tạm tính, còn trả thật thì mở tab Network là đọc được
     * mức giá của chủ shop.
     *
     * Tài khoản phụ chỉ tra chủ shop khi quan hệ ĐÃ eager-load (`UserController::Me` có
     * load): resource này còn được lồng trong danh sách bài viết / lịch sử / hội thoại,
     * lazy-load ở đó là N+1 ngay.
     */
    protected function resolvePriceAdjustmentPercent(): float
    {
        /** @var User $self */
        $self = $this->resource;

        if (! $self->can_view_finance) {
            return 0.0;
        }

        if ($self->parent_user_id && ! $self->relationLoaded('parentAccount')) {
            return 0.0;
        }

        return CustomerPolicy::for($self)->priceAdjustmentPercent();
    }

    /**
     * Thông tin cửa hàng hiệu lực của tài khoản đang đăng nhập.
     *
     * Nhân viên (sub-account) không có shop_name/địa chỉ riêng nên resolve về tài
     * khoản chủ (parentAccount); tài khoản chủ thì dùng chính mình. Nhờ vậy màn tạo
     * đơn luôn hiển thị đúng tên + địa chỉ cửa hàng dù đang đăng nhập bằng nhân viên.
     *
     * Chỉ đọc địa chỉ khi quan hệ đã được eager-load (xem UserController::Me) để
     * tránh lazy-load N+1 ở các endpoint trả về danh sách user.
     *
     * @return array<string, mixed>
     */
    protected function resolveConventionPayload(): ?array
    {
        /** @var User $self */
        $self = $this->resource;

        $conv = $self->effectiveConvention();
        if (! $conv) {
            return null;
        }

        return [
            'user_id' => (int) $conv->user_id,
            'recognition_mode' => $conv->recognition_mode,
            'frame_stand_mode' => $conv->frame_stand_mode,
            'auto_border_8k' => (bool) ($conv->auto_border_8k ?? false),
            'print_lab_machine' => (bool) ($conv->print_lab_machine ?? false),
            'large_photo_box_4k' => (bool) ($conv->large_photo_box_4k ?? false),
            'large_photo_box_4km' => (bool) ($conv->large_photo_box_4km ?? false),
            'product_aliases' => $conv->product_aliases ?? [],
            'suffix_mappings' => $conv->suffix_mappings ?? [],
            'folder_naming_profile' => $conv->folder_naming_profile,
        ];
    }

    protected function resolveStorePayload(): array
    {
        /** @var User $self */
        $self = $this->resource;

        $owner = ($self->parent_user_id && $self->relationLoaded('parentAccount') && $self->parentAccount)
            ? $self->parentAccount
            : $self;

        $address = null;
        if ($owner->relationLoaded('addresses')) {
            $address = $owner->addresses->firstWhere('is_default', true) ?? $owner->addresses->first();
        }

        return [
            'id' => $owner->id,
            // Store display name (the user app shows it as the shop label); falls back to the owner's name.
            'name' => $owner->shop_name ?: $owner->name,
            'shop_name' => $owner->shop_name,
            'phone' => $owner->phone,
            'address' => $address ? new UserAddressResource($address) : null,
        ];
    }
}
