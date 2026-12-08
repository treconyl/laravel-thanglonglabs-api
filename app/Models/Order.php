<?php

namespace App\Models;

use App\Support\AccountantSyncMilestone;
use App\Support\CustomerPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class Order extends Model
{
    use HasFactory;

    protected $table = 'orders';

    public const STATUS_CREATED = 'created';

    public const STATUS_PRINTING = 'printing';

    public const STATUS_PRINTED = 'printed';

    public const STATUS_IN_PRODUCTION = 'in_production';

    public const STATUS_PRODUCED = 'produced';

    public const STATUS_DELIVERING = 'delivering';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Hai trạng thái ĐÃ BỎ khỏi pipeline (2026-08-21): khâu "Đã kiểm tra" và
     * "Sẵn sàng giao/Đóng gói" được gộp vào "Đã sản xuất" (produced).
     *
     * Đơn hiện hành được migration `2026_12_03_000200_retire_failed_and_legacy_order_statuses`
     * dời sang `produced`. Hằng số chỉ còn cho `legacyStatusMeta()` (dịch log cũ trong
     * `order_status_logs`) và `AccountantSyncMilestone` (file khoá). KHÔNG đặt cho đơn mới.
     *
     * @deprecated Dùng self::STATUS_PRODUCED.
     */
    public const STATUS_CHECKED = 'checked';

    /** @deprecated Dùng self::STATUS_PRODUCED. Xem STATUS_CHECKED. */
    public const STATUS_READY_TO_SHIP = 'ready_to_ship';

    public const RUSH_SURCHARGE_RATE = 0.10;

    /**
     * Cờ đánh dấu đơn đang TẠM DỪNG (SỬA ĐƠN) khi khách bấm nút "Sửa Đơn" trên Sidebar.
     * Lưu trong `orders.cancel_reason` khi `status !== 'cancelled'` để không phải chạy migration trên production.
     */
    public const PAUSED_EDIT_MARKER = '[TẠM DỪNG SỬA ĐƠN]';

    public const PAUSED_SYNCING_MARKER = '[TẠM DỪNG SỬA ĐƠN - ĐANG ĐỒNG BỘ FILE]';

    /**
     * CHÍNH SÁCH "THANH TOÁN TRƯỚC KHI SẢN XUẤT" (khách chốt 13/09/2026) — dòng timeline khi
     * ảnh đã xử lý xong (callback Workshop "success") mà đơn còn chờ tiền: đơn đứng lại ở
     * "Nhận in" thay vì sang "Đang in". Bấm "Đã nhận tiền" thì
     * `OrderPaymentConfirmationService` tìm ĐÚNG câu này để làm nốt bước bị giữ (callback đó
     * không về lần hai) ⇒ đổi câu là phải đổi luôn chỗ tìm, và dòng cũ trong DB sẽ không còn
     * khớp.
     */
    public const PAYMENT_HOLD_READY_NOTE = 'Ảnh đã xử lý xong — đơn chờ cửa hàng xác nhận đã nhận tiền để vào in.';

    /** What a customer sees instead of the raw `fail_reason` (staff see the real text). */
    public const FAIL_REASON_CUSTOMER_TEXT = 'Đơn đang có sự cố, nhân viên sẽ liên hệ với bạn.';

    /** Câu trả về khi một thao tác bị chặn vì đơn còn chờ thanh toán trước khi sản xuất. */
    public const PAYMENT_HOLD_MESSAGE = 'Đơn đang chờ thanh toán (khách thuộc diện thanh toán trước khi sản xuất). Bấm "Đã nhận tiền" để cho phép sản xuất.';

    /**
     * Hình thức thanh toán nhân viên chọn (tuỳ chọn) khi bấm "Đã nhận tiền". Khoá lưu ở
     * `orders.payment_method`, nhãn hiện ở admin.
     */
    public const PAYMENT_METHODS = [
        'cash' => 'Tiền mặt',
        'bank_transfer' => 'Chuyển khoản',
        'other' => 'Khác',
    ];

    /**
     * Đơn con sinh ra do tách một đơn ĐÃ lên sổ kế toán: chứng từ (SO/HD) vẫn nằm
     * ở đơn gốc và bao trọn cả phần đã tách, nên đơn con KHÔNG được sinh chứng từ
     * riêng — nếu sinh thì doanh thu bị ghi hai lần.
     *
     * Cột có thể CHƯA tồn tại trên production (chưa chạy migration), nên mọi chỗ
     * chạm vào phải đi qua accountantCoveredColumnExists().
     */
    public const COVERED_BY_COLUMN = 'accountant_covered_by_order_id';

    /** Cache trong tiến trình (xem accountantCoveredColumnExists). */
    private static bool $coveredColumnExists = false;

    /** Thời điểm lần tra cột gần nhất trả `false` — dùng để giới hạn tần suất tra lại. */
    private static ?int $coveredColumnCheckedAt = null;

    public static function statusList(): array
    {
        return [
            self::STATUS_CREATED,
            self::STATUS_PRINTING,
            self::STATUS_PRINTED,
            self::STATUS_IN_PRODUCTION,
            self::STATUS_PRODUCED,
            self::STATUS_DELIVERING,
            self::STATUS_DELIVERED,
            self::STATUS_CANCELLED,
        ];
    }

    /**
     * Luồng chạy thẳng của đơn — 7 bước, KHÔNG kèm `cancelled` (trạng thái
     * ngoại lệ, đặt bằng thao tác riêng chứ không "tiến bước").
     *
     * Nút "Chuyển bước tiếp theo" và mọi chỗ cần thứ tự tiến trình PHẢI đọc từ
     * đây thay vì tự chép lại mảng.
     *
     * @return array<int, string>
     */
    public static function statusSequence(): array
    {
        return [
            self::STATUS_CREATED,
            self::STATUS_PRINTING,
            self::STATUS_PRINTED,
            self::STATUS_IN_PRODUCTION,
            self::STATUS_PRODUCED,
            self::STATUS_DELIVERING,
            self::STATUS_DELIVERED,
        ];
    }

    /**
     * NGUỒN CHUẨN DUY NHẤT cho trạng thái đơn: tiêu đề (label) + mô tả (note)
     * + nhóm pipeline (group) + cờ shipper thao tác được (shipper_actionable)
     * + cờ hệ thống tự đặt (system; hiện không trạng thái nào bật).
     *
     * Mọi nơi khác — accessor status_label, getStatusNote(), endpoint
     * /order-statuses, và cả 3 app frontend (admin, user, RN) — PHẢI lấy từ đây.
     * Sửa 1 chỗ này là đồng bộ toàn hệ thống ("đổi 1 phát ăn luôn").
     *
     * @return array<string, array{label: string, note: string, group: string, shipper_actionable: bool, system: bool}>
     */
    public static function statusMeta(): array
    {
        return [
            self::STATUS_CREATED => [
                'label' => 'Nhận và xử lý ảnh',
                'note' => 'Đơn hàng mới nhận, đang trong hàng chờ và chuẩn bị xử lý.',
                'group' => 'intake',
                'shipper_actionable' => false,
                'system' => false,
            ],
            self::STATUS_PRINTING => [
                'label' => 'Chuẩn bị in',
                'note' => 'Chuẩn bị in',
                'group' => 'production',
                'shipper_actionable' => false,
                'system' => false,
            ],
            self::STATUS_PRINTED => [
                'label' => 'Đang in',
                'note' => 'Đang in',
                'group' => 'production',
                'shipper_actionable' => false,
                'system' => false,
            ],
            self::STATUS_IN_PRODUCTION => [
                'label' => 'Đã in / Chuẩn bị SX',
                'note' => 'Đã in / Chuẩn bị SX',
                'group' => 'production',
                'shipper_actionable' => false,
                'system' => false,
            ],
            self::STATUS_PRODUCED => [
                'label' => 'Đã sản xuất',
                'note' => 'Đã sản xuất',
                'group' => 'production',
                'shipper_actionable' => true,
                'system' => false,
            ],
            self::STATUS_DELIVERING => [
                'label' => 'Đang giao',
                'note' => 'Đơn hàng đã được bàn giao cho nhân viên giao hàng và đang vận chuyển.',
                'group' => 'shipping',
                'shipper_actionable' => true,
                'system' => false,
            ],
            self::STATUS_DELIVERED => [
                'label' => 'Đã giao',
                'note' => 'Đã giao sản phẩm thành công tới tay khách hàng.',
                'group' => 'completed',
                'shipper_actionable' => true,
                'system' => false,
            ],
            self::STATUS_CANCELLED => [
                'label' => 'Hủy/Hoàn trả',
                'note' => 'Đơn hàng đã bị hủy bỏ trên hệ thống.',
                'group' => 'cancelled',
                'shipper_actionable' => false,
                'system' => false,
            ],
        ];
    }

    /**
     * Danh sách trạng thái theo đúng thứ tự pipeline kèm metadata — payload cho
     * endpoint /order-statuses để các frontend tải về 1 lần rồi cache.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function statusMetaList(): array
    {
        $list = [];
        $sort = 0;

        foreach (self::statusMeta() as $key => $meta) {
            $list[] = [
                'key' => $key,
                'label' => $meta['label'],
                'note' => $meta['note'],
                'group' => $meta['group'],
                'shipper_actionable' => $meta['shipper_actionable'],
                'system' => $meta['system'],
                'sort' => $sort++,
            ];
        }

        return $list;
    }

    /**
     * Nhãn cho các trạng thái ĐÃ BỎ khỏi pipeline — chỉ dùng để dịch sổ lịch sử
     * `order_status_logs` của đơn cũ. KHÔNG expose ra /order-statuses, không cho
     * chọn ở bất kỳ màn hình nào.
     *
     * @return array<string, array{label: string, note: string}>
     */
    public static function legacyStatusMeta(): array
    {
        return [
            self::STATUS_CHECKED => [
                'label' => 'Đã kiểm tra (cũ)',
                'note' => 'Khâu kiểm tra chất lượng — đã gộp vào "Đã sản xuất" từ 21/08/2026.',
            ],
            self::STATUS_READY_TO_SHIP => [
                'label' => 'Sẵn sàng giao (cũ)',
                'note' => 'Khâu đóng gói chờ shipper — đã gộp vào "Đã sản xuất" từ 21/08/2026.',
            ],
            'failed' => [
                'label' => 'Đơn lỗi (cũ)',
                'note' => 'Trạng thái "Đơn lỗi" đã bỏ từ 03/12/2026; đơn cũ được chuyển sang "Hủy/Hoàn trả".',
            ],
        ];
    }

    public static function statusLabel(string $status): string
    {
        return self::statusMeta()[$status]['label']
            ?? self::legacyStatusMeta()[$status]['label']
            ?? $status;
    }

    public static function getStatusNote(string $status): string
    {
        return self::statusMeta()[$status]['note']
            ?? self::legacyStatusMeta()[$status]['note']
            ?? 'Chuyển trạng thái đơn hàng sang: '.$status;
    }

    public static function undeliveredStatusList(): array
    {
        return array_values(array_filter(
            self::statusList(),
            fn (string $status) => $status !== self::STATUS_DELIVERED,
        ));
    }

    /**
     * Các trạng thái mà tài khoản giao hàng (shipper) được phép nhìn thấy trên app:
     * đơn đã sản xuất xong đang chờ lấy, đang giao và đã giao.
     *
     * @return array<int, string>
     */
    public static function shipperVisibleStatusList(): array
    {
        return [
            self::STATUS_PRODUCED,
            self::STATUS_DELIVERING,
            self::STATUS_DELIVERED,
        ];
    }

    /**
     * "Đã sản xuất" trở đi: gate for the customer invoice, the manual accountant-invoice button,
     * the daily report and the `ProductionStatusSync` safety net (`hasReachedProduced()` /
     * `hasReachedDelivering()`). NOT the accountant milestone — SO and HD both fire from
     * `printed` ({@see AccountantSyncMilestone}).
     *
     * @return array<int, string>
     */
    public static function finalizedStatusList(): array
    {
        return [
            self::STATUS_PRODUCED,
            self::STATUS_DELIVERING,
            self::STATUS_DELIVERED,
        ];
    }

    /**
     * Mốc đẩy chứng từ sang kế toán: đơn vào "Đang in" (`printed`, KHÔNG phải `printing` = "Chuẩn bị in") trở đi thì
     * đẩy CẢ SO lẫn Hoá đơn bán hàng (HD) — quyết định của user 18/11/2026.
     *
     * Đánh đổi đã chấp nhận: kế toán không nhận cập nhật cho SO/HD đã dựng, nên
     * thay đổi đơn sau lúc in (sửa đơn, thêm ảnh, phụ phí gấp, huỷ) phải sửa tay
     * bên kế toán. `cancelled` nằm ngoài dây chuyền nên không đẩy.
     *
     * Luật thật nằm ở `App\Support\AccountantSyncMilestone` (file khoá chattr +i);
     * ba method ở đây chỉ là lối gọi tắt. Job/listener/lệnh chạy bù KHÔNG gọi qua
     * Order nữa — 19/11/2026 file này bị upload đè từ bản cũ làm 17 đơn không lên sổ.
     *
     * @return array<int, string>
     */
    public static function accountantSyncStatusList(): array
    {
        return AccountantSyncMilestone::statuses();
    }

    public function hasReachedAccountantSync(): bool
    {
        return AccountantSyncMilestone::reached($this);
    }

    public function hasReachedProduced(): bool
    {
        return in_array($this->status, self::finalizedStatusList(), true);
    }

    public function hasReachedDelivering(): bool
    {
        return $this->hasReachedProduced();
    }

    /**
     * Kiểm tra đơn hàng đã kết thúc đủ 100% sản phẩm theo đúng đơn đặt hàng ở các khâu sản xuất
     * (Ảnh ép lụa mịn, Ảnh ép lụa bóng, Ảnh ép plastic, Album, Ảnh in giấy / in lẻ, Gỗ, Khung T).
     *
     * Nếu đơn không có dòng sản phẩm nào trong DB (ví dụ bản ghi test chỉ tạo header Order),
     * trả về true để không chặn unit test. Với đơn hàng thật (luôn có >= 1 item), bắt buộc
     * 100% sản phẩm phải có `cnc_confirmed_by` hoặc `status === 'produced'`.
     */
    public function hasCompletedAllProductionItems(): bool
    {
        $this->loadMissing('items');

        if ($this->items->isEmpty()) {
            return true;
        }

        return $this->items->every(
            static fn (OrderItem $item): bool => (bool) $item->cnc_confirmed_by || $item->status === OrderItem::STATUS_PRODUCED
        );
    }

    /**
     * Đơn đủ điều kiện phát hành Hoá đơn bán hàng (HD) sang kế toán: cùng mốc với
     * SO — vào "Đang in" trở đi. Từ 18/11/2026 KHÔNG còn đòi "Đã sản xuất" lẫn
     * "đủ 100% sản phẩm đã xác nhận" (hai điều kiện đó làm HD trễ cả tuần).
     */
    public function isReadyForAccountantInvoice(): bool
    {
        return AccountantSyncMilestone::readyForInvoice($this);
    }

    protected $fillable = [
        'code',
        'user_id',
        'parent_order_id',
        'assigned_to',
        'delivery_user_id',
        'status',
        'sort_order',
        'payment_status',
        'total_amount',
        'customer_name',
        'customer_phone',
        'shop_name',
        'delivery_name',
        'bride_name',
        'groom_name',
        'couple_name',
        'rush_surcharge',
        'delivery_phone',
        'delivery_address',
        'delivery_carrier',
        'carrier_assigned_at',
        'address_line',
        'province',
        'postal_code',
        'delivery_notes',
        'package_count',
        'expected_delivery_at',
        'received_at',
        'delivered_at',
        'rush',
        'is_staff_rush',
        'color_test',
        'split_delivery',
        'notes',
        'cancel_reason',
        'fail_reason',
        'accountant_synced_at',
        'ai_dispatched_at',
        // Cột này có thể CHƯA tồn tại trên production (chưa chạy migration).
        // Mọi chỗ ghi phải qua CreateAccountantInvoiceJob (đã guard Schema::hasColumn).
        'accountant_invoiced_at',
        // Cột này cũng có thể CHƯA tồn tại trên production (chưa chạy migration).
        // Mọi chỗ đọc/ghi phải hỏi accountantCoveredColumnExists() trước.
        self::COVERED_BY_COLUMN,
        // Chính sách khách chép lên đơn LÚC ĐẶT (quy tắc 4, 13/09/2026) — chỉ
        // `OrderCreationService::create()` và `split()` ghi. ⚠️ KHÔNG khai trong FormRequest
        // nào: khách tự đặt được `payment_required_before_production = false` là tự gỡ khoá
        // sản xuất. Nhóm `payment_confirmed*` CỐ Ý không nằm ở đây: chỉ
        // `OrderPaymentConfirmationService` được ghi (forceFill).
        'price_adjustment_applied',
        'payment_required_before_production',
    ];

    protected $casts = [
        'expected_delivery_at' => 'datetime',
        'received_at' => 'datetime',
        'delivered_at' => 'datetime',
        'carrier_assigned_at' => 'datetime',
        'total_amount' => 'integer',
        'rush_surcharge' => 'integer',
        'sort_order' => 'integer',
        'rush' => 'boolean',
        'is_staff_rush' => 'boolean',
        'color_test' => 'boolean',
        'split_delivery' => 'boolean',
        'accountant_synced_at' => 'datetime',
        'ai_dispatched_at' => 'datetime',
        'accountant_invoiced_at' => 'datetime',
        self::COVERED_BY_COLUMN => 'integer',
        'price_adjustment_applied' => 'decimal:2',
        'payment_required_before_production' => 'boolean',
        'payment_confirmed' => 'boolean',
        'payment_confirmed_by' => 'integer',
        'payment_confirmed_at' => 'datetime',
        'payment_amount' => 'integer',
    ];

    /**
     * Cột `accountant_covered_by_order_id` đã có trên database chưa.
     *
     * Kết quả `true` nhớ vĩnh viễn trong tiến trình. Kết quả `false` chỉ nhớ
     * NEGATIVE_TTL giây rồi hỏi lại, vì hai lý do ngược nhau:
     *   - Không nhớ gì cả thì OrderResource (gọi 1 lần / đơn) sẽ bắn một truy vấn
     *     schema cho MỖI dòng của danh sách đơn khi production chưa migrate.
     *   - Nhớ vĩnh viễn thì queue worker dài hơi sẽ không bao giờ nhận ra cột mới
     *     sau khi migration chạy, và im lặng bỏ qua chốt chống ghi doanh thu 2 lần.
     */
    private const COVERED_COLUMN_NEGATIVE_TTL = 60;

    public static function accountantCoveredColumnExists(): bool
    {
        if (self::$coveredColumnExists) {
            return true;
        }

        $now = time();
        if (self::$coveredColumnCheckedAt !== null
            && ($now - self::$coveredColumnCheckedAt) < self::COVERED_COLUMN_NEGATIVE_TTL) {
            return false;
        }

        try {
            $exists = Schema::hasColumn('orders', self::COVERED_BY_COLUMN);
        } catch (\Throwable $exception) {
            return false;
        }

        if ($exists) {
            self::$coveredColumnExists = true;
            self::$coveredColumnCheckedAt = null;

            return true;
        }

        self::$coveredColumnCheckedAt = $now;

        return false;
    }

    /**
     * Xoá cache tra cột — chỉ dùng cho test (mô phỏng database chưa migrate).
     */
    public static function forgetAccountantCoveredColumnCache(): void
    {
        self::$coveredColumnExists = false;
        self::$coveredColumnCheckedAt = null;
    }

    /**
     * Id của đơn đang GIỮ chứng từ kế toán thay cho đơn này (null = đơn tự giữ).
     *
     * Trả `null` khi production chưa migrate, để mọi nhánh gọi tự rơi về hành vi
     * cũ thay vì nổ SQL "unknown column".
     */
    public function accountantCoveredByOrderId(): ?int
    {
        if (! self::accountantCoveredColumnExists()) {
            return null;
        }

        $value = $this->getAttribute(self::COVERED_BY_COLUMN);

        return $value === null ? null : (int) $value;
    }

    /**
     * Chứng từ kế toán của đơn này nằm ở đơn khác → tuyệt đối không sinh SO/HD riêng.
     */
    public function isAccountantCovered(): bool
    {
        return $this->accountantCoveredByOrderId() !== null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function deliveryUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivery_user_id');
    }

    public function parentOrder(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_order_id');
    }

    public function childOrders(): HasMany
    {
        return $this->hasMany(self::class, 'parent_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(OrderStatusLog::class, 'order_id');
    }

    /**
     * Dong log `created` dau tien cua don = NGUOI BAM NUT TAO.
     *
     * `orders.user_id` la tai khoan DUNG TEN don (admin/nhan vien dat ho thi do la
     * KHACH), nen no KHONG tra loi duoc cau "don nay do tai khoan nao gui". Dau vet
     * duy nhat cua nguoi bam nut nam o `order_status_logs.user_id` cua moc `created`,
     * do `OrderCreationService::create()` ghi bang `$actor`. Do tren DB that
     * 2026-09-04: 1288/1288 don deu co dong nay, ke ca don cu.
     *
     * `orderBy('id')` la bat buoc: mot don co the co nhieu dong `created` (tao lai /
     * tach don), va `HasOne` lay dong DAU TIEN theo thu tu query — phai la dong som
     * nhat thi moi dung "nguoi tao".
     */
    public function creationLog(): HasOne
    {
        return $this->hasOne(OrderStatusLog::class, 'order_id')
            ->where('status', self::STATUS_CREATED)
            ->orderBy('id');
    }

    public function deliveryProofs(): HasMany
    {
        return $this->hasMany(OrderDeliveryProof::class, 'order_id');
    }

    /**
     * Ô tìm kiếm của danh sách đơn (admin + khách).
     *
     * Quét cả tên cửa hàng / tên & SĐT khách: đó là những gì người trực đơn nhớ
     * và gõ vào, trong khi trước đây chỉ có mã đơn + tên/SĐT người NHẬN hàng —
     * gõ tên shop ra 0 kết quả mà không có dấu hiệu gì là do bộ lọc.
     *
     * Dùng cột snapshot trên `orders` (chốt lúc tạo đơn) thay vì join sang
     * `users`: chỉ 3/623 đơn trống `shop_name`, không đáng đánh đổi một subquery
     * cho mỗi lần gõ phím.
     */
    public function scopeKeywords($query, ?string $keywords): mixed
    {
        if (! empty($keywords)) {
            return $query->where(function ($sub) use ($keywords) {
                $sub->where('code', 'LIKE', "%{$keywords}%")
                    ->orWhere('shop_name', 'LIKE', "%{$keywords}%")
                    ->orWhere('customer_name', 'LIKE', "%{$keywords}%")
                    ->orWhere('customer_phone', 'LIKE', "%{$keywords}%")
                    ->orWhere('delivery_name', 'LIKE', "%{$keywords}%")
                    ->orWhere('delivery_phone', 'LIKE', "%{$keywords}%");
            });
        }

        return $query;
    }

    /**
     * `status=x` or `status[]=x&status[]=y` (one tab can cover a group of statuses).
     *
     * @param  string|array<int, string>|null  $status
     */
    public function scopeStatus($query, string|array|null $status): mixed
    {
        $statuses = array_values(array_filter((array) $status));

        return $statuses === [] ? $query : $query->whereIn('status', $statuses);
    }

    public function scopeDate($query, $start_date, $end_date): mixed
    {
        if ($start_date && $end_date) {
            return $query->whereBetween('created_at', [
                Carbon::parse($start_date)->startOfDay(),
                Carbon::parse($end_date)->endOfDay(),
            ]);
        }

        if ($start_date) {
            return $query->where('created_at', '>=', Carbon::parse($start_date)->startOfDay());
        }

        if ($end_date) {
            return $query->where('created_at', '<=', Carbon::parse($end_date)->endOfDay());
        }

        return $query;
    }

    /**
     * Đơn đang gắn cờ Tạm dừng (Sửa đơn) — hiển thị cùng cột Hủy/Hoàn trả và đưa lên trên cùng danh sách.
     */
    public function isPausedOrder(): bool
    {
        if (in_array($this->status, [
            self::STATUS_CANCELLED,
            self::STATUS_PRINTED,
            self::STATUS_IN_PRODUCTION,
            self::STATUS_PRODUCED,
            self::STATUS_DELIVERING,
            self::STATUS_DELIVERED,
        ], true)) {
            return false;
        }
        $reason = (string) ($this->cancel_reason ?? '');

        return str_contains($reason, self::PAUSED_EDIT_MARKER)
            || str_contains($reason, '[TẠM DỪNG SỬA ĐƠN');
    }

    /**
     * Đơn đang ở chế độ mở khóa cho khách sửa file / thêm ảnh / bỏ ảnh cũ thay ảnh mới.
     */
    public function isPausedForCustomerEdit(): bool
    {
        if (in_array($this->status, [
            self::STATUS_CANCELLED,
            self::STATUS_PRINTED,
            self::STATUS_IN_PRODUCTION,
            self::STATUS_PRODUCED,
            self::STATUS_DELIVERING,
            self::STATUS_DELIVERED,
        ], true)) {
            return false;
        }
        $reason = (string) ($this->cancel_reason ?? '');

        return str_contains($reason, self::PAUSED_EDIT_MARKER)
            && ! str_contains($reason, self::PAUSED_SYNCING_MARKER);
    }

    /** The shop owner's profile address: what `addressSource()` falls back to. */
    public function ownerHomeAddress(): ?Address
    {
        $owner = $this->user?->parentAccount ?? $this->user;

        return $owner instanceof User ? $owner->defaultHomeAddress() : null;
    }

    /**
     * Where the delivery address comes from: the order's own wins as one unit; the profile's
     * address is used only when the order has neither line nor province. Never mix the two.
     */
    public function addressSource(?Address $default): self|Address|null
    {
        return filled($this->address_line) || filled($this->province) ? $this : $default;
    }

    /** "line, province" of `addressSource()`, '' when there is none. */
    public function addressText(?Address $default): string
    {
        $source = $this->addressSource($default);

        return implode(', ', array_filter([rtrim(trim((string) $source?->address_line), ', '), trim((string) $source?->province)]));
    }

    /**
     * Khách được sửa thẳng nội dung đơn: `created` và CHƯA đẩy AI, HOẶC đang ở chế độ
     * Sửa Đơn (tạm dừng). Không còn cửa sổ thời gian (chủ hệ thống bỏ ngày 2026-12-03).
     */
    public function isEditable(): bool
    {
        return $this->isPausedForCustomerEdit()
            || ($this->status === self::STATUS_CREATED && $this->ai_dispatched_at === null);
    }

    /**
     * Customer may cancel before `printed` (owner rule 2026-12-04, API-11): `created` or `printing`
     * and no item in ghép khung yet. One rule for policy `cancel`, sidebar `confirm-cancel` and
     * `can_cancel`. Paused-for-edit orders are always in one of these two statuses.
     */
    public function isCustomerCancellable(): bool
    {
        return in_array($this->status, [self::STATUS_CREATED, self::STATUS_PRINTING], true)
            && ! $this->hasItemInGhepKhung();
    }

    /**
     * `can_cancel` as shown to `$viewer`: a customer can only cancel an order placed by that same account
     * (`OrderPolicy::cancel`), so an owner looking at a team member's order gets false. Staff keep the status rule.
     */
    public function canBeCancelledBy(?User $viewer): bool
    {
        return $viewer !== null
            && ($viewer->is_staff === User::IS_STAFF || (int) $viewer->id === (int) $this->user_id)
            && $this->isCustomerCancellable();
    }

    /**
     * Some item already print-confirmed or past printing (DB only, no machine call). Uses
     * `withExists(... as has_item_in_ghep_khung)` or loaded `items` when present (no N+1 in lists).
     */
    public function hasItemInGhepKhung(): bool
    {
        if (array_key_exists('has_item_in_ghep_khung', $this->attributes)) {
            return (bool) $this->attributes['has_item_in_ghep_khung'];
        }

        if ($this->relationLoaded('items')) {
            return $this->items->contains(fn ($item) => $item->print_confirmed_by !== null
                || in_array($item->status, self::GHEP_KHUNG_ITEM_STATUSES, true));
        }

        return $this->items()->where(fn ($query) => self::whereItemInGhepKhung($query))->exists();
    }

    /** Item statuses that mean the photo is printed / laid out. */
    public const GHEP_KHUNG_ITEM_STATUSES = [
        OrderItem::STATUS_PRINTED,
        OrderItem::STATUS_IN_PRODUCTION,
        OrderItem::STATUS_PRODUCED,
    ];

    /**
     * SQL twin of the item check in `hasItemInGhepKhung()`, for `withExists`.
     *
     * @param  Builder<covariant Model>|\Illuminate\Database\Query\Builder  $query
     */
    public static function whereItemInGhepKhung($query): void
    {
        $query->whereNotNull('print_confirmed_by')->orWhereIn('status', self::GHEP_KHUNG_ITEM_STATUSES);
    }

    /**
     * Các trạng thái mà ADMIN (không phải khách) được phép sửa đơn.
     *
     * Khách dùng `isEditable()` ngay trên. Hai luật CỐ Ý tách rời — nới luật của admin
     * không được đụng tới luật sửa đơn của khách, và ngược lại.
     *
     * Để riêng thành hằng (thay vì so chuỗi tại chỗ) để mọi nơi cần trả lời "đơn
     * này admin sửa được không" đều đọc đúng một nguồn.
     */
    public const ADMIN_EDITABLE_STATUSES = [
        self::STATUS_PRINTING,
    ];

    /**
     * Admin có được sửa đơn này không.
     *
     * Hai điều kiện, đều do khách hàng chốt ngày 2026-09-05:
     *  1. Đơn đang ở trạng thái "Chuẩn bị in" (`printing`).
     *  2. Đơn CHƯA phát hành hoá đơn sang phần mềm kế toán. Sửa đơn là tính lại
     *     `line_total`/`total_amount`; nếu hoá đơn kế toán đã xuất thì số bên đó
     *     đứng yên trong khi số bên này đổi ⇒ lệch sổ, mà không phép đối chiếu
     *     tổng nào bắt được vì mỗi bên đều tự khớp với chính mình.
     *
     * ⚠️ Hàm này CHỈ trả lời về trạng thái ĐƠN, KHÔNG kiểm quyền người dùng.
     * Quyền do middleware `admin.permission:update-order` gác ở tầng route —
     * đừng thêm kiểm quyền vào đây rồi tưởng đã có hàng rào.
     */
    public function isAdminEditable(): bool
    {
        return in_array($this->status, self::ADMIN_EDITABLE_STATUSES, true)
            && $this->accountant_invoiced_at === null;
    }

    /** Nhân viên đã bấm "Đã nhận tiền" — xem `OrderPaymentConfirmationService`. */
    public function paymentConfirmedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_confirmed_by');
    }

    /**
     * Đơn còn bị GIỮ vì chưa thanh toán: khách thuộc diện "thanh toán trước khi sản xuất"
     * LÚC ĐẶT (bản chép trên đơn — quy tắc 4) và nhân viên chưa bấm "Đã nhận tiền".
     *
     * CHỐT CHẶN DUY NHẤT của chính sách này: mọi đường đẩy đơn vào sản xuất (job xử lý AI,
     * gửi ảnh xuống xưởng, callback Workshop, kéo/chuyển trạng thái ở admin, app xưởng) đều
     * hỏi hàm này. Thêm đường mới mà quên hỏi là đơn chưa trả tiền lọt vào in (quy tắc 2+3).
     */
    public function requiresPaymentConfirmation(): bool
    {
        return (bool) $this->payment_required_before_production && ! $this->payment_confirmed;
    }

    /** `fail_reason` as the viewer may see it: the real text for staff, a fixed sentence for customers, null stays null. */
    public function failReasonFor(bool $viewerIsStaff): ?string
    {
        if ($this->fail_reason === null || $this->fail_reason === '') {
            return null;
        }

        return $viewerIsStaff ? $this->fail_reason : self::FAIL_REASON_CUSTOMER_TEXT;
    }

    /** Nhãn "🔴 CHỜ THANH TOÁN" ở admin: đang bị giữ và chưa huỷ. */
    public function isAwaitingPayment(): bool
    {
        return $this->requiresPaymentConfirmation() && $this->status !== self::STATUS_CANCELLED;
    }

    /**
     * Biểu thức chính quy nhận diện từ khóa đơn hàng mẫu (có dấu & không dấu phổ biến),
     * kiểm tra theo ranh giới từ Unicode để không bắt nhầm từ tiếng Việt khác (như "màu", "mậu", "mâu").
     */
    public const SAMPLE_KEYWORD_REGEX = '/(?<![a-zA-Z\p{L}])(in\s*mẫu|ảnh\s*mẫu|hàng\s*mẫu|đơn\s*mẫu|bộ\s*mẫu|album\s*mẫu|ab\s*mẫu|làm\s*mẫu|mẫu|in\s*mau|anh\s*mau|hang\s*mau|don\s*mau|bo\s*mau|album\s*mau|ab\s*mau|lam\s*mau)(?![a-zA-Z\p{L}])/iu';

    public static function containsSampleKeyword(?string $text): bool
    {
        if ($text === null || trim($text) === '') {
            return false;
        }

        return (bool) preg_match(self::SAMPLE_KEYWORD_REGEX, $text);
    }

    /**
     * Kiểm tra dữ liệu tạo/cập nhật đơn hàng có chứa từ khóa đơn mẫu tại 4 vị trí:
     * 1. orders.notes (Ghi chú đơn hàng)
     * 2. orders.delivery_notes (Ghi chú giao hàng)
     * 3. orders.couple_name (Tên thư mục gốc / Tên cô dâu chú rể)
     * 4. order_items.notes (Tên thư mục con sản phẩm / Ghi chú mục sản phẩm)
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, mixed>  $items
     */
    public static function isSampleOrderPayload(array $payload, array $items = []): bool
    {
        foreach (['notes', 'delivery_notes', 'couple_name'] as $field) {
            if (self::containsSampleKeyword(isset($payload[$field]) ? (string) $payload[$field] : null)) {
                return true;
            }
        }

        $itemsToCheck = $items !== [] ? $items : ($payload['items'] ?? []);
        if (is_array($itemsToCheck)) {
            foreach ($itemsToCheck as $item) {
                $itemNote = is_array($item) ? ($item['notes'] ?? null) : ($item->notes ?? null);
                if (self::containsSampleKeyword(is_string($itemNote) ? $itemNote : null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Trích xuất các đoạn ghi chú / tên thư mục khớp từ khóa đơn mẫu (4 vị trí: notes, delivery_notes, couple_name, items.notes).
     *
     * @return array<int, string>
     */
    public function extractSampleMatchedNotes(): array
    {
        $matched = [];

        if (self::containsSampleKeyword($this->couple_name)) {
            $matched[] = 'Tên thư mục/Lô: '.$this->couple_name;
        }
        if (self::containsSampleKeyword($this->notes)) {
            $matched[] = 'Ghi chú đơn: '.$this->notes;
        }
        if (self::containsSampleKeyword($this->delivery_notes)) {
            $matched[] = 'Ghi chú giao: '.$this->delivery_notes;
        }

        if ($this->relationLoaded('items') || $this->items) {
            foreach ($this->items as $item) {
                if (self::containsSampleKeyword($item->notes)) {
                    $matched[] = 'Ghi chú SP: '.$item->notes;
                }
            }
        }

        return array_values(array_unique($matched));
    }

    /**
     * % điều chỉnh giá chép lên đơn lúc đặt. Mọi lần TÍNH LẠI tiền của đơn này (admin sửa
     * đơn, khách thêm ảnh) phải dùng số này chứ không đọc lại hồ sơ khách — quy tắc 4.
     */
    public function priceAdjustmentPercent(): float
    {
        return CustomerPolicy::normalizePercent($this->price_adjustment_applied);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::statusLabel($this->status);
    }

    /**
     * Tra cứu thông tin Số ĐT xe / Nhà xe gần nhất của khách hàng — Yêu cầu gán/điền số xe tự động.
     *
     * Thứ tự ưu tiên:
     * 1. Theo $userId (tài khoản chủ shop hoặc tài khoản hiện tại):
     *    - Bảng Address với address_type = 'carrier'
     *    - Đơn gần nhất của khách có delivery_address hợp lệ
     * 2. Theo $customerPhone (nếu có):
     *    - Khách hàng trùng SĐT
     *    - Đơn gần nhất trùng customer_phone có delivery_address hợp lệ
     * 3. Theo $customerName (nếu có):
     *    - Đơn gần nhất trùng customer_name có delivery_address hợp lệ
     */
    public static function resolveLatestCarrierInfo(?int $userId, ?string $customerPhone = null, ?string $customerName = null): ?string
    {
        if ($userId) {
            $user = User::find($userId);
            $ownerId = $user?->parent_user_id ?: $userId;

            $addr = Address::where('user_id', $ownerId)
                ->where('address_type', 'carrier')
                ->whereNotNull('address_line')
                ->where('address_line', '<>', '')
                ->where('address_line', '<>', '.')
                ->orderByDesc('is_default')
                ->latest('updated_at')
                ->first();

            if ($addr && trim((string) $addr->address_line) !== '') {
                return trim($addr->address_line);
            }

            $homeLines = Address::where('user_id', $ownerId)
                ->where(function ($q) {
                    $q->whereNull('address_type')->orWhere('address_type', '!=', 'carrier');
                })
                ->get()
                ->flatMap(function (Address $h) {
                    $line = mb_strtolower(trim((string) $h->address_line));
                    $prov = mb_strtolower(trim((string) $h->province));
                    $full = $prov !== '' ? "{$line}, {$prov}" : $line;

                    return array_filter([$line, $full]);
                })
                ->unique()
                ->values()
                ->all();

            $lastOrder = self::where(function ($q) use ($ownerId, $userId) {
                $q->where('user_id', $ownerId)->orWhere('user_id', $userId);
            })
                ->whereNotNull('delivery_address')
                ->where('delivery_address', '<>', '')
                ->where('delivery_address', '<>', '.')
                ->latest('id')
                ->first();

            if ($lastOrder && trim((string) $lastOrder->delivery_address) !== '') {
                $candidate = trim((string) $lastOrder->delivery_address);
                if (! in_array(mb_strtolower($candidate), $homeLines, true)) {
                    return $candidate;
                }
            }
        }

        $phone = trim((string) $customerPhone);
        if ($phone !== '') {
            $matchedUser = User::where('phone', $phone)->first();
            if ($matchedUser && (! $userId || (int) $matchedUser->id !== (int) $userId)) {
                $found = self::resolveLatestCarrierInfo($matchedUser->id);
                if ($found) {
                    return $found;
                }
            }

            $phoneOrder = self::where('customer_phone', $phone)
                ->whereNotNull('delivery_address')
                ->where('delivery_address', '<>', '')
                ->latest('id')
                ->first();

            if ($phoneOrder && trim((string) $phoneOrder->delivery_address) !== '') {
                return trim($phoneOrder->delivery_address);
            }
        }

        $name = trim((string) $customerName);
        if ($name !== '') {
            $nameOrder = self::where('customer_name', $name)
                ->whereNotNull('delivery_address')
                ->where('delivery_address', '<>', '')
                ->latest('id')
                ->first();

            if ($nameOrder && trim((string) $nameOrder->delivery_address) !== '') {
                return trim($nameOrder->delivery_address);
            }
        }

        return null;
    }

    public function isStaffRush(): bool
    {
        return (bool) $this->is_staff_rush;
    }

    /** Mark on the workshop image and the web: staff rush (yellow) wins over customer rush (red). */
    public function priorityMark(): ?string
    {
        return match (true) {
            $this->isStaffRush() => 'yellow',
            (bool) $this->rush => 'red',
            default => null,
        };
    }
}
