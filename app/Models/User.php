<?php

namespace App\Models;

use App\Models\Wallet\Wallet;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    const IS_STAFF = 'staff';

    const IS_USER = 'user';

    const ROLE_SUPER_ADMIN = 'super-admin';

    const ROLE_ADMIN = 'admin';

    const ROLE_MODERATOR = 'moderator';

    const ROLE_PRODUCTION = 'production';

    const ROLE_SHIPPER = 'shipper';

    const ROLE_KHUNG_T = 'khung_t';

    const ROLE_ALBUM = 'album';

    /** Reopen a paused or cancelled order to "Chuẩn bị in" (admin `resume-to-printing`). */
    const PERMISSION_RESUME_ORDER = 'resume-order';

    const ACTIVE = 'active';

    const INACTIVE = 'inactive';

    const PENDING = 'pending';

    const BANNED = 'banned';

    /**
     * Định dạng mã số thuế / mã định danh khách hàng — NGUỒN CHUẨN DUY NHẤT.
     *
     * Ba dạng có thật, không có dạng thứ tư:
     * - 10 số            `0101234567`      MST doanh nghiệp / tổ chức
     * - 12 số            `001099012345`    CCCD — từ 01/07/2025 cá nhân & hộ kinh doanh
     *                                      dùng số định danh cá nhân thay MST
     *                                      (Thông tư 86/2024/TT-BTC)
     * - 10 số + `-` + 3  `0101234567-001`  MST đơn vị trực thuộc
     *
     * Cột `users.tax_code` là `string(20)` nên dài nhất (14 ký tự) vẫn thừa chỗ.
     *
     * Ba FormRequest cùng đọc hằng này (`RegisterRequest`, `CreateCustomerRequest`,
     * `UpdateCustomerRequest`) — luật từng bị chép ba bản, nới một chỗ quên hai chỗ
     * là khách đăng ký được ở web mà admin mở ra bấm Lưu lại bị chặn.
     *
     * Bên kế toán CỐ Ý lỏng hơn (max 20, `-` tự do): đó là cửa máy-gọi-máy, siết ở
     * đó sẽ rớt cả đơn hàng chứ không chỉ rớt mã số thuế.
     */
    const TAX_CODE_REGEX = '/^(\d{10}(-\d{3})?|\d{12})$/';

    const TAX_CODE_MESSAGE = 'Mã số thuế phải là 10 số (doanh nghiệp), 12 số (CCCD / hộ kinh doanh), hoặc dạng 0123456789-001 (đơn vị trực thuộc).';

    protected $fillable = [
        'parent_user_id',
        'name',
        'shop_name',
        'tax_code',
        'customer_code',
        'username',
        'email',
        'description',
        'phone',
        'affiliate_code',
        'referred_by_id',
        'image',
        'password',
        'password_set_at',
        'status',
        'gender',
        'is_staff',
        'is_walk_in',
        'wallet_id',
        'allow_debt',
        'debt_limit',
        'rush_limit',
        'payout_method',
        'payout_bank_code',
        'payout_bank_name',
        'payout_account_name',
        'payout_account_number',
        'payout_usdt_address',
        'payout_usdt_network',
        'payout_configured_at',
        'heard_from',
        'email_verified_at',
        'email_verification_code',
        'email_verification_expires_at',
        'email_verification_attempts',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'email_verification_code',
        'email_verification_expires_at',
        'email_verification_attempts',
    ];

    protected $appends = [
        'account_type',
        'can_view_finance',
        'role',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_set_at' => 'datetime',
            'payout_configured_at' => 'datetime',
            'allow_debt' => 'boolean',
            'is_walk_in' => 'boolean',
            'debt_limit' => 'decimal:2',
            'rush_limit' => 'integer',
            // Chính sách khách (13/09/2026). CỐ Ý không nằm trong `$fillable`: chỉ
            // `CustomerPolicyController` ghi (forceFill) — form hồ sơ khách và luồng đăng ký
            // không được đụng tới giá của khách.
            'price_adjustment' => 'decimal:2',
            'payment_before_production' => 'boolean',
            'is_priority_customer' => 'boolean',
            'is_priority_after_cutoff' => 'boolean',
            'is_familiar_carrier_customer' => 'boolean',
        ];
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function parentAccount(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_user_id');
    }

    public function teamMembers(): HasMany
    {
        return $this->hasMany(self::class, 'parent_user_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    public function notificationSettings(): HasOne
    {
        return $this->hasOne(NotificationSetting::class);
    }

    public function convention(): HasOne
    {
        return $this->hasOne(CustomerConvention::class);
    }

    public function effectiveConvention(): ?CustomerConvention
    {
        $owner = $this->isSubaccount() ? ($this->parentAccount ?? $this) : $this;

        return $owner?->convention;
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(User::class, 'referred_by_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /** Profile address used when an order has none of its own; carrier entries never count. */
    public function defaultHomeAddress(): ?Address
    {
        $address = $this->addresses->where('address_type', '!=', 'carrier')->sortByDesc('is_default')->first();

        return $address instanceof Address ? $address : null;
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    public function discounts(): HasMany
    {
        return $this->hasMany(CustomerProductDiscount::class);
    }

    protected static function booted(): void
    {
        // Đặt/đổi mật khẩu ở bất kỳ đâu (đăng ký, đổi, quên, nhân viên đặt) đều đánh dấu là mật khẩu thật.
        // Đăng ký Google truyền `password_set_at => null` rõ ràng để giữ mật khẩu ngẫu nhiên là "chưa đặt".
        static::saving(function (User $user) {
            if ($user->isDirty('password') && ! $user->isDirty('password_set_at')) {
                $user->password_set_at = now();
            }
        });

        // Every owner customer has a code (`partners.code` in the accountant), whichever path saved it.
        static::saved(function (User $user) {
            if (blank($user->customer_code) && $user->is_staff !== self::IS_STAFF && $user->parent_user_id === null) {
                $user->assignCustomerCode();
            }
        });
    }

    /** Same rule as the accountant's `OrderSyncService` fallback. */
    public function defaultCustomerCode(): string
    {
        return 'KH-'.$this->getKey();
    }

    /** Sub-accounts are left alone: they resolve to their owner. */
    public function scopeOwnerWithoutCustomerCode(Builder $query): void
    {
        $query->where('is_staff', self::IS_USER)
            ->whereNull('parent_user_id')
            ->where(fn (Builder $q) => $q->whereNull('customer_code')->orWhere('customer_code', ''));
    }

    public function assignCustomerCode(): void
    {
        $code = $base = $this->defaultCustomerCode();

        // Another account may already hold it (typed by hand, pushed by the accountant): sharing would merge two ledgers.
        for ($n = 2; static::where('customer_code', $code)->whereKeyNot($this->getKey())->exists(); $n++) {
            $code = $base.'-'.$n;
        }

        // Conditional on the row, not the model: a partially selected model must not overwrite a real code.
        if (static::query()->whereKey($this->getKey())->ownerWithoutCustomerCode()->update(['customer_code' => $code])) {
            $this->attributes['customer_code'] = $code;
            $this->syncOriginalAttribute('customer_code');
        }
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * Emails are stored lower-cased and trimmed; login lower-cases the input the same way.
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => $value === null ? null : mb_strtolower(trim($value)));
    }

    public function isSubaccount(): bool
    {
        return $this->parent_user_id !== null;
    }

    public function isOwnerAccount(): bool
    {
        return ! $this->isSubaccount();
    }

    /**
     * The system owner set by `brand.owner_user_email`. Nobody when the key is empty.
     */
    public function isSystemOwner(): bool
    {
        $ownerEmail = mb_strtolower(trim((string) config('brand.owner_user_email')));

        return $ownerEmail !== '' && mb_strtolower((string) $this->email) === $ownerEmail;
    }

    public static function systemOwner(): ?self
    {
        $ownerEmail = mb_strtolower(trim((string) config('brand.owner_user_email')));

        return $ownerEmail === '' ? null : self::query()->where('email', $ownerEmail)->first();
    }

    /**
     * Id of the in-house partner account (`brand.inhouse_user_email`). Null when unconfigured or missing.
     */
    public static function inhouseUserId(): ?int
    {
        $email = mb_strtolower(trim((string) config('brand.inhouse_user_email')));
        $id = $email === '' ? null : self::query()->where('email', $email)->value('id');

        return $id === null ? null : (int) $id;
    }

    public function canManageTeam(): bool
    {
        return $this->isOwnerAccount();
    }

    /**
     * Tên thư mục lưu ảnh / artifact của shop trên storage.
     *
     * Resolve về tài khoản chủ (parentAccount) để mọi đơn của nhân viên cùng shop
     * cùng nằm trong 1 folder. Ưu tiên `shop_name` (operator xưởng nhìn folder
     * thấy đúng tên cửa hàng — vd `SHOP.A`), fallback dần `name → username → email`.
     *
     * Chỉ replace các ký tự thật sự không an toàn cho filesystem (`/ \ : * ? " < > |`
     * + control chars + leading/trailing space/dot) bằng `_`. Giữ nguyên dấu chấm,
     * dấu cách, hoa-thường, tiếng Việt có dấu, v.v. Uniqueness ở tầng path đảm
     * bảo bởi `order_code` ở segment con (mỗi order có code globally unique).
     */
    public function storageFolderSlug(string $fallback = 'guest'): string
    {
        $owner = $this->parentAccount ?: $this;

        $candidate = $owner->shop_name
            ?: $owner->name
            ?: $owner->username
            ?: $owner->email
            ?: $fallback;

        $candidate = (string) $candidate;
        $candidate = preg_replace('#[/\\\\:*?"<>|\x00-\x1F]+#u', '_', $candidate) ?? $fallback;
        $candidate = trim($candidate, " \t\n.");

        return $candidate !== '' ? $candidate : $fallback;
    }

    /**
     * Draft upload root `u{id}` of the shop owner (sub-accounts share it). Keyed by id, never by `shop_name`:
     * the customer edits that name, and a shop called "admin" or "December2026" would own the catalog or
     * every shop's order folders of that month.
     */
    public function draftFolder(): string
    {
        return 'u'.($this->parentAccount ?: $this)->id;
    }

    public function visibleOrderUserIds(): ?array
    {
        if ($this->is_staff === self::IS_STAFF) {
            return null;
        }

        if ($this->isSubaccount()) {
            return [$this->id];
        }

        $teamMemberIds = $this->teamMembers()->pluck('id')->all();

        return array_values(array_unique([$this->id, ...$teamMemberIds]));
    }

    public function getAccountTypeAttribute(): string
    {
        return $this->isSubaccount() ? 'staff' : 'owner';
    }

    public function getCanViewFinanceAttribute(): bool
    {
        return $this->isOwnerAccount();
    }

    public function getRoleAttribute(): ?string
    {
        if ($this->relationLoaded('roles')) {
            return $this->roles->first()?->name;
        }

        return $this->roles()->value('name');
    }

    /**
     * Tài khoản giao hàng (shipper): chỉ thao tác khâu giao đơn, không có quyền sửa
     * đơn hay truy cập khu vực admin. Kiểm tra theo tên role nên đúng kể cả khi user
     * có nhiều role.
     */
    public function isShipper(): bool
    {
        $target = ['Shipper', 'shipper', 'ship', 'Ship'];
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, $target, true));
        }

        return $this->roles()->whereIn('name', $target)->exists();
    }

    public function isDeliveryStaff(): bool
    {
        if ($this->isShipper()) {
            return true;
        }

        $target = ['Quầy', 'quầy', 'quay', 'Quay', 'Shipper', 'shipper', 'ship', 'Ship'];
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, $target, true));
        }

        return $this->roles()->whereIn('name', $target)->exists();
    }

    public function isIn(): bool
    {
        $target = ['In', 'in'];
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, $target, true));
        }

        return $this->roles()->whereIn('name', $target)->exists();
    }

    public function isKhungT(): bool
    {
        $target = ['Khung_T', 'khung_t', 'Khung T'];
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, $target, true));
        }

        return $this->roles()->whereIn('name', $target)->exists();
    }

    public function isAccountant(): bool
    {
        $target = ['Kế Toán', 'Kế toán', 'ke_toan', 'accountant', 'Accountant'];
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, $target, true));
        }

        return $this->roles()->whereIn('name', $target)->exists();
    }

    public function canAccessAccountantDashboard(): bool
    {
        return $this->isAdminOrSuperAdmin() || $this->isAccountant();
    }

    public function isAlbum(): bool
    {
        $target = ['Album', 'album'];
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, $target, true));
        }

        return $this->roles()->whereIn('name', $target)->exists();
    }

    public function isProduction(): bool
    {
        $target = ['Gỗ', 'Go', 'production', 'sanxuat'];
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, $target, true));
        }

        return $this->roles()->whereIn('name', $target)->exists();
    }

    public function isProductionDepartment(): bool
    {
        return $this->isProduction() || $this->isKhungT() || $this->isAlbum() || ! empty($this->getProductionDepartments());
    }

    /**
     * Danh sách tất cả các khâu sản xuất user được phép thao tác:
     * - 'go': Khâu 1: Gỗ / 4K
     * - 'khung_t': Khâu 3: Khung T
     * - 'album': Khâu 2: Album
     */
    public function getProductionDepartments(): array
    {
        if ($this->isAdminOrSuperAdmin()) {
            return ['go', 'khung_t', 'album'];
        }

        $depts = [];
        if ($this->isProduction()) {
            $depts[] = 'go';
        }
        if ($this->isKhungT()) {
            $depts[] = 'khung_t';
        }
        if ($this->isAlbum()) {
            $depts[] = 'album';
        }

        // Configured production accounts that work both the wood and T-frame departments.
        if ($this->username !== null && in_array($this->username, (array) config('brand.go_and_khung_t_usernames'), true)) {
            if (! in_array('go', $depts, true)) {
                $depts[] = 'go';
            }
            if (! in_array('khung_t', $depts, true)) {
                $depts[] = 'khung_t';
            }
        }

        return array_values(array_unique($depts));
    }

    public function canConfirmDepartment(string $itemDept): bool
    {
        if ($this->isAdminOrSuperAdmin()) {
            return true;
        }

        $depts = $this->getProductionDepartments();
        if (empty($depts)) {
            return true;
        }

        return in_array($itemDept, $depts, true);
    }

    public function getProductionDepartment(): ?string
    {
        $depts = $this->getProductionDepartments();
        if (empty($depts)) {
            return null;
        }
        if (count($depts) === 1) {
            return $depts[0];
        }
        if (in_array('go', $depts, true) && in_array('khung_t', $depts, true)) {
            return 'go';
        }

        return $depts[0];
    }

    public function isSuperAdmin(): bool
    {
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => $r->name === self::ROLE_SUPER_ADMIN);
        }

        return $this->roles()->where('name', self::ROLE_SUPER_ADMIN)->exists();
    }

    public function effectivePriorityCustomer(): bool
    {
        if ($this->isSubaccount()) {
            $owner = $this->relationLoaded('parentAccount') ? $this->parentAccount : $this->parentAccount()->first();
            if ($owner) {
                return (bool) $owner->is_priority_customer || (bool) $owner->is_priority_after_cutoff;
            }
        }

        return (bool) $this->is_priority_customer || (bool) $this->is_priority_after_cutoff;
    }

    public function effectivePriorityAfterCutoffCustomer(): bool
    {
        if ($this->isSubaccount()) {
            $owner = $this->relationLoaded('parentAccount') ? $this->parentAccount : $this->parentAccount()->first();
            if ($owner) {
                return (bool) $owner->is_priority_after_cutoff;
            }
        }

        return (bool) $this->is_priority_after_cutoff;
    }

    public function isAdminOrSuperAdmin(): bool
    {
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, [self::ROLE_SUPER_ADMIN, self::ROLE_ADMIN]));
        }

        return $this->roles()->whereIn('name', [self::ROLE_SUPER_ADMIN, self::ROLE_ADMIN])->exists();
    }

    /**
     * Counter account listed in `brand.counter_staff_usernames` (no matching role needed). Empty list = nobody.
     */
    public function isConfiguredCounterStaff(): bool
    {
        return in_array(mb_strtolower(trim((string) $this->username)), (array) config('brand.counter_staff_usernames'), true);
    }

    /** Permission read from the DB through the user's roles (same source as `admin.permission`). */
    public function hasPermission(string $key): bool
    {
        return $this->roles()->whereHas('permissions', fn ($q) => $q->where('key', $key))->exists();
    }

    public function canEditDeliveryInfo(): bool
    {
        $allowed = [self::ROLE_SUPER_ADMIN, self::ROLE_ADMIN, self::ROLE_MODERATOR, 'Quầy', 'quay', 'Quay', 'quầy'];
        $u = mb_strtolower(trim((string) $this->username));
        if ($this->isConfiguredCounterStaff() || str_contains($u, 'quay')) {
            return true;
        }
        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn ($r) => in_array($r->name, $allowed, true));
        }

        return $this->roles()->whereIn('name', $allowed)->exists();
    }

    /**
     * Số đơn gấp (rush) đã dùng trong tháng hiện tại — loại trừ đơn đã hủy/lỗi.
     * Truyền $excludeOrderId để bỏ qua 1 đơn (vd khi tính lại phụ phí cho chính đơn đó).
     *
     * KHÔNG đếm đơn con do NỘI BỘ tách ra (`parent_order_id` khác null): khách chỉ
     * đặt một đơn và đã bị trừ suất gấp ở đơn gốc; việc xưởng chia lô sản xuất/giao
     * hàng không được phép đốt thêm suất gấp miễn phí của khách. Đơn con vẫn giữ cờ
     * `rush` để xưởng ưu tiên và để UI hiển thị đúng.
     */
    public function rushUsedThisMonth(?int $excludeOrderId = null): int
    {
        return $this->orders()
            ->where('rush', 1)
            ->where(function ($q) {
                $q->whereNull('is_staff_rush')->orWhere('is_staff_rush', 0);
            })
            ->whereNull('parent_order_id')
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->when($excludeOrderId !== null, fn ($query) => $query->where('id', '!=', $excludeOrderId))
            ->count();
    }

    /**
     * List queries add `rush_used_this_month` (`scopeWithRushUsedThisMonth`) so this accessor costs no query per row.
     */
    public function getRemainingRushAttribute(): int
    {
        $used = $this->attributes['rush_used_this_month'] ?? null;

        return max(0, $this->rush_limit - ($used !== null ? (int) $used : $this->rushUsedThisMonth()));
    }

    /**
     * Same rule as `rushUsedThisMonth()` as a correlated subquery column.
     */
    public function scopeWithRushUsedThisMonth(Builder $query): void
    {
        $query->addSelect(['rush_used_this_month' => Order::query()
            ->selectRaw('count(*)')
            ->whereColumn('orders.user_id', 'users.id')
            ->where('rush', 1)
            ->where(fn ($q) => $q->whereNull('is_staff_rush')->orWhere('is_staff_rush', 0))
            ->whereNull('parent_order_id')
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year),
        ]);
    }

    /**
     * Tìm tài khoản theo từ khoá — tên, email, SĐT hoặc tên cửa hàng.
     *
     * Có `phone`/`shop_name` vì admin thường gõ SĐT hoặc tên shop (vd `SHOP.A`) để
     * tìm khách, không phải email.
     *
     * BẮT BUỘC bọc trong closure: `->where()->orWhere()` phẳng sẽ nối vào các
     * điều kiện có sẵn của caller thành `(is_staff = 'user' AND name LIKE ?) OR
     * (email LIKE ?)`, làm tài khoản admin lọt vào danh sách khách hàng.
     */
    public function scopeKeywords($query, ?string $keywords): mixed
    {
        if (! empty($keywords)) {
            return $query->where(function ($sub) use ($keywords) {
                $sub->where('name', 'LIKE', "%{$keywords}%")
                    ->orWhere('email', 'LIKE', "%{$keywords}%")
                    ->orWhere('phone', 'LIKE', "%{$keywords}%")
                    ->orWhere('customer_code', 'LIKE', "%{$keywords}%")
                    ->orWhere('shop_name', 'LIKE', "%{$keywords}%");
            });
        }

        return $query;
    }

    public function scopeStatus($query, $status): mixed
    {
        if (! empty($status)) {
            return $query->where('status', $status);
        }

        return $query;
    }

    public function scopeDate($query, $start_date, $end_date)
    {
        if ($start_date && $end_date) {
            return $query->whereBetween('created_at', [$start_date, $end_date]);
        }

        return $query;
    }

    /**
     * Bộ lọc "Điều chỉnh giá" + "Thanh toán trước" ở danh sách khách admin (13/09/2026).
     *
     *  - `$priceAdjustment`: `adjusted` = đang cộng % (> 0), `default` = đúng giá web (0).
     *  - `$paymentBeforeProduction`: `1` = có yêu cầu, `0` = không.
     *  - Giá trị khác (rỗng, "all", rác) ⇒ bỏ qua bộ lọc đó.
     *
     * So theo chính sách ĐANG ÁP: tài khoản phụ (nhân viên của shop) mang chính sách của chủ
     * (`CustomerPolicy::for()`), nên lọc "Có" thì nhân viên của shop đó cũng hiện — khớp đúng
     * giá trị cột họ đang hiển thị.
     *
     * Bọc closure cùng lý do với `scopeKeywords()`: `orWhere` phẳng nuốt điều kiện của caller.
     */
    public function scopeCustomerPolicy($query, mixed $priceAdjustment, mixed $paymentBeforeProduction): mixed
    {
        $conditions = [];

        if ($priceAdjustment === 'adjusted') {
            $conditions[] = static fn ($q) => $q->where('price_adjustment', '>', 0);
        } elseif ($priceAdjustment === 'default') {
            $conditions[] = static fn ($q) => $q->where('price_adjustment', '<=', 0);
        }

        $payment = is_scalar($paymentBeforeProduction) ? (string) $paymentBeforeProduction : '';
        if ($payment === '1' || $payment === '0') {
            $conditions[] = static fn ($q) => $q->where('payment_before_production', $payment === '1');
        }

        if ($conditions === []) {
            return $query;
        }

        $apply = static function ($q) use ($conditions): void {
            foreach ($conditions as $condition) {
                $condition($q);
            }
        };

        return $query->where(function ($sub) use ($apply) {
            $sub->where(function ($own) use ($apply) {
                $own->whereNull('users.parent_user_id');
                $apply($own);
            })->orWhereIn('users.parent_user_id', function ($owners) use ($apply) {
                $owners->select('policy_owner.id')->from('users as policy_owner');
                $apply($owners);
            });
        });
    }

    /**
     * Bộ lọc khách hàng ưu tiên (gán ô màu xanh lá trước 17h).
     * Tài khoản phụ (nhân viên của shop) khớp theo trạng thái ưu tiên của tài khoản chủ.
     */
    public function scopePriorityCustomer($query, mixed $isPriorityCustomer): mixed
    {
        $val = is_scalar($isPriorityCustomer) ? (string) $isPriorityCustomer : '';
        if ($val === 'after_cutoff' || $val === '2') {
            return $query->where(function ($sub) {
                $sub->where(function ($own) {
                    $own->whereNull('users.parent_user_id')
                        ->where('users.is_priority_after_cutoff', true);
                })->orWhereIn('users.parent_user_id', function ($owners) {
                    $owners->select('priority_owner.id')
                        ->from('users as priority_owner')
                        ->where('priority_owner.is_priority_after_cutoff', true);
                });
            });
        }
        if ($val !== '1' && $val !== '0') {
            return $query;
        }

        $boolVal = $val === '1';

        return $query->where(function ($sub) use ($boolVal) {
            $sub->where(function ($own) use ($boolVal) {
                $own->whereNull('users.parent_user_id')
                    ->where('users.is_priority_customer', $boolVal);
            })->orWhereIn('users.parent_user_id', function ($owners) use ($boolVal) {
                $owners->select('priority_owner.id')
                    ->from('users as priority_owner')
                    ->where('priority_owner.is_priority_customer', $boolVal);
            });
        });
    }
}
