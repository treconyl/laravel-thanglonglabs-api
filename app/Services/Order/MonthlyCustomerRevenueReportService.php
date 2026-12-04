<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Notifications\UserDatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class MonthlyCustomerRevenueReportService
{
    /**
     * Staff account named by `brand.revenue_report_admin_email` (exact email match, never by name).
     * Null when the key is empty or matches no staff account.
     */
    public static function defaultRecipientUser(): ?User
    {
        $email = mb_strtolower(trim((string) config('brand.revenue_report_admin_email')));

        return $email === '' ? null : User::query()
            ->where('is_staff', User::IS_STAFF)
            ->where('email', $email)
            ->first();
    }

    public static function configPath(): string
    {
        return storage_path('app/monthly_selected_revenue_report.json');
    }

    /**
     * Đọc cấu hình báo cáo doanh thu cuối tháng cho Sếp.
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        $path = self::configPath();
        $defaultRecipients = $this->resolveDefaultRecipients();

        $default = [
            'selected_customer_ids' => [],
            'schedule' => [
                'enabled' => true,
                'day_mode' => 'last_day', // 'last_day' | 'specific_day'
                'day_of_month' => 30,     // 1..31 khi day_mode = 'specific_day'
                'send_time' => '21:00',   // HH:mm (24h)
                'last_sent_period' => null,
                'last_sent_at' => null,
            ],
            'recipients' => $defaultRecipients,
            'updated_at' => Carbon::now('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'),
            'updated_by' => 'System Default',
        ];

        if (! is_file($path)) {
            $this->saveConfig($default);

            return $default;
        }

        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return $default;
        }

        $selectedIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($decoded['selected_customer_ids'] ?? [])),
            fn (int $id) => $id > 0
        )));

        $schedule = array_merge($default['schedule'], is_array($decoded['schedule'] ?? null) ? $decoded['schedule'] : []);
        $recipients = is_array($decoded['recipients'] ?? null) ? array_values($decoded['recipients']) : $defaultRecipients;

        $needsSaveMigration = false;
        if ($recipients === [] && $defaultRecipients !== []) {
            $recipients = $defaultRecipients;
            $needsSaveMigration = true;
        }

        $result = [
            'selected_customer_ids' => $selectedIds,
            'schedule' => [
                'enabled' => (bool) ($schedule['enabled'] ?? true),
                'day_mode' => in_array($schedule['day_mode'] ?? 'last_day', ['last_day', 'specific_day'], true)
                    ? $schedule['day_mode']
                    : 'last_day',
                'day_of_month' => max(1, min(31, (int) ($schedule['day_of_month'] ?? 30))),
                'send_time' => preg_match('/^\d{2}:\d{2}$/', (string) ($schedule['send_time'] ?? ''))
                    ? (string) $schedule['send_time']
                    : '21:00',
                'last_sent_period' => $schedule['last_sent_period'] ?? null,
                'last_sent_at' => $schedule['last_sent_at'] ?? null,
            ],
            'recipients' => $recipients,
            'updated_at' => $decoded['updated_at'] ?? $default['updated_at'],
            'updated_by' => $decoded['updated_by'] ?? $default['updated_by'],
        ];

        if ($needsSaveMigration) {
            $this->saveConfig($result);
        }

        return $result;
    }

    /**
     * Lưu cấu hình báo cáo doanh thu cuối tháng.
     *
     * @param  array<string, mixed>  $config
     */
    public function saveConfig(array $config, ?string $updatedBy = null): array
    {
        if ($updatedBy !== null) {
            $config['updated_by'] = $updatedBy;
        }
        $config['updated_at'] = Carbon::now('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s');

        $path = self::configPath();
        @file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        @chmod($path, 0664);

        return $config;
    }

    /**
     * Default recipient: the staff account from {@see defaultRecipientUser()}; none when unconfigured.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveDefaultRecipients(): array
    {
        $admin = self::defaultRecipientUser();
        if (! $admin) {
            return [];
        }

        return [
            [
                'id' => 'rec_default_'.$admin->id,
                'admin_user_id' => (int) $admin->id,
                'name' => "{$admin->name} ({$admin->email})",
                'email' => $admin->email,
                'phone' => $admin->phone ?: null,
                'is_active' => true,
            ],
        ];
    }

    /**
     * Tạo Signed Token cho tháng báo cáo (dạng YYYYMM.<hmac28>).
     */
    public function generateReportToken(int $year, int $month): string
    {
        $ym = sprintf('%04d%02d', $year, $month);
        // No literal fallback secret: without APP_KEY a token would be forgeable.
        $secret = (string) config('app.key');
        if ($secret === '') {
            throw new \RuntimeException('APP_KEY is not set; refusing to sign the monthly report link.');
        }
        $sig = substr(hash_hmac('sha256', "monthly_selected_revenue_report:{$ym}", $secret), 0, 28);

        return "{$ym}.{$sig}";
    }

    /**
     * Kiểm tra tính hợp lệ của Signed Token và trả về [year, month] hoặc null nếu sai chữ ký.
     *
     * @return array{year: int, month: int}|null
     */
    public function verifyReportToken(string $token): ?array
    {
        $parts = explode('.', trim($token), 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$ym, $sig] = $parts;
        if (! preg_match('/^(\d{4})(\d{2})$/', $ym, $m)) {
            return null;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        if ($year < 2024 || $year > 2100 || $month < 1 || $month > 12 || (string) config('app.key') === '') {
            return null;
        }

        $expected = $this->generateReportToken($year, $month);
        if (! hash_equals($expected, trim($token))) {
            return null;
        }

        return [
            'year' => $year,
            'month' => $month,
        ];
    }

    /**
     * Phân loại sản phẩm trong đơn hàng thành các nhóm rõ ràng:
     * - 4k: Ảnh 4K, 3D Sần, Ảnh bàn 4K...
     * - 8k: Ảnh 8K, Siêu phẳng, Tráng gương, Kính, LED, 8K bo trắng/đen...
     * - album: Album Photobook, Tạp chí, Mở phẳng (10 tờ, 15 tờ, 20 tờ...)
     * - khung: Bộ khung tự chọn, Khung lẻ, Khung T...
     * - other: Sản phẩm khác
     *
     * @return array{category_key: string, category_label: string, spec_name: string, size_label: string, unit_label: string}
     */
    public function classifyOrderItem(OrderItem $item): array
    {
        $code = mb_strtolower(trim((string) $item->product_code), 'UTF-8');
        $name = mb_strtolower(trim((string) $item->product_name), 'UTF-8');
        $face = mb_strtolower(trim((string) $item->face_type_name), 'UTF-8');
        $frame = mb_strtolower(trim((string) $item->frame_type_name), 'UTF-8');
        $combo = mb_strtolower(trim((string) $item->frame_combo_name), 'UTF-8');
        $combined = "{$code} {$name} {$face} {$frame} {$combo}";

        // Kích thước hiển thị chuẩn
        $sizeLabel = trim((string) $item->pricing_size_label);
        if ($sizeLabel === '') {
            $w = (float) $item->width_cm;
            $h = (float) $item->height_cm;
            if ($w > 0 && $h > 0) {
                $wStr = rtrim(rtrim(number_format($w, 1, '.', ''), '0'), '.');
                $hStr = rtrim(rtrim(number_format($h, 1, '.', ''), '0'), '.');
                $sizeLabel = "{$wStr}x{$hStr}";
            }
        }
        // Kiểm tra thông tin số tờ trong mã hoặc tên album (VD: 10T, 15TỜ, 20T)
        if (preg_match('/(\d{1,2})\s*(tờ|to|t)\b/iu', (string) $item->product_name, $tm)) {
            $sheets = (int) $tm[1];
            if ($sheets >= 5 && $sheets <= 50 && ! str_contains(mb_strtolower($sizeLabel, 'UTF-8'), 'tờ')) {
                $sizeLabel = $sizeLabel !== '' ? "{$sizeLabel} ({$sheets} tờ)" : "{$sheets} tờ";
            }
        }
        if ($sizeLabel === '') {
            $sizeLabel = 'Tiêu chuẩn';
        }

        // 1. Nhận diện ALBUM
        $isAlbum = (
            str_contains($combined, 'album') ||
            str_contains($combined, 'photobook') ||
            str_contains($combined, 'tạp chí') ||
            str_contains($combined, 'tap chi') ||
            str_contains($face, 'giấy pp') ||
            str_contains($face, 'giay pp') ||
            $face === 'pp' ||
            preg_match('/^ab\d{4}-\d+t/i', $code)
        );

        if ($isAlbum) {
            $parts = [];
            if (trim((string) $item->face_type_name) !== '') {
                $parts[] = trim((string) $item->face_type_name);
            }
            if (trim((string) $item->frame_type_name) !== '') {
                $parts[] = 'Bìa '.trim((string) $item->frame_type_name);
            }
            $spec = $parts !== [] ? ('Album '.implode(' • ', $parts)) : (trim((string) $item->product_name) ?: 'Album');

            return [
                'category_key' => 'album',
                'category_label' => 'Album',
                'spec_name' => $spec,
                'size_label' => $sizeLabel,
                'unit_label' => 'quyển',
            ];
        }

        // 2. Nhận diện BỘ KHUNG / KHUNG ẢNH THUẦN
        $isPureFrame = (
            ((int) $item->frame_combo_id > 0) ||
            ($combo !== '') ||
            str_contains($combined, 'bộ khung') ||
            str_contains($combined, 'bo khung') ||
            str_contains($combined, 'khung lẻ') ||
            str_contains($combined, 'khung le') ||
            (str_contains($combined, 'khung') && $face === '')
        );

        if ($isPureFrame) {
            $spec = trim((string) ($item->frame_combo_name ?: $item->product_name ?: $item->frame_type_name ?: 'Khung ảnh'));

            return [
                'category_key' => 'khung',
                'category_label' => 'Khung ảnh',
                'spec_name' => $spec,
                'size_label' => $sizeLabel,
                'unit_label' => ((int) $item->frame_combo_id > 0 || $combo !== '') ? 'bộ' : 'chiếc',
            ];
        }

        // 3. Nhận diện 8K (8K siêu phẳng, tráng gương, kính, LED, 8K bo trắng/đen...)
        $is8K = (
            str_contains($combined, '8k') ||
            str_contains($combined, 'siêu phẳng') ||
            str_contains($combined, 'sieu phang') ||
            str_contains($combined, 'tráng gương') ||
            str_contains($combined, 'trang guong') ||
            str_contains($combined, 'pha lê') ||
            str_contains($combined, 'pha le') ||
            str_contains($combined, 'kính') ||
            str_contains($combined, 'kinh') ||
            str_contains($combined, 'đèn led') ||
            str_contains($combined, 'den led') ||
            preg_match('/\bled\b/i', $combined)
        );

        if ($is8K) {
            $parts = [];
            if (trim((string) $item->face_type_name) !== '') {
                $parts[] = trim((string) $item->face_type_name);
            } else {
                $parts[] = 'Ảnh 8K';
            }
            if (trim((string) $item->frame_type_name) !== '') {
                $parts[] = 'Khung '.trim((string) $item->frame_type_name);
            }
            if ($item->has_stand) {
                $parts[] = 'Có chân';
            }

            return [
                'category_key' => '8k',
                'category_label' => 'Ảnh 8K',
                'spec_name' => implode(' • ', $parts),
                'size_label' => $sizeLabel,
                'unit_label' => 'tấm',
            ];
        }

        // 4. Nhận diện 4K (4K meka, 3D Sần, Lụa, Ảnh bàn...)
        $is4K = (
            str_contains($combined, '4k') ||
            str_contains($combined, '3d') ||
            str_contains($combined, 'sần') ||
            str_contains($combined, 'san') ||
            str_contains($combined, 'meka') ||
            str_contains($combined, 'mica') ||
            str_contains($combined, 'lụa') ||
            str_contains($combined, 'lua') ||
            preg_match('/^ab\d{4}/i', $code)
        );

        if ($is4K) {
            $parts = [];
            if (trim((string) $item->face_type_name) !== '') {
                $parts[] = trim((string) $item->face_type_name);
            } else {
                $parts[] = 'Ảnh 4K';
            }
            if (trim((string) $item->frame_type_name) !== '') {
                $parts[] = 'Khung '.trim((string) $item->frame_type_name);
            }
            if ($item->has_stand || preg_match('/^ab\d{4}/i', $code)) {
                $parts[] = 'Ảnh bàn';
            }

            return [
                'category_key' => '4k',
                'category_label' => 'Ảnh 4K',
                'spec_name' => implode(' • ', $parts),
                'size_label' => $sizeLabel,
                'unit_label' => 'tấm',
            ];
        }

        // 5. Nếu có thông tin khung trên sản phẩm còn lại -> xếp vào Khung ảnh
        if (trim((string) $item->frame_type_name) !== '') {
            return [
                'category_key' => 'khung',
                'category_label' => 'Khung ảnh',
                'spec_name' => trim((string) ($item->product_name ?: ('Khung '.$item->frame_type_name))),
                'size_label' => $sizeLabel,
                'unit_label' => 'chiếc',
            ];
        }

        return [
            'category_key' => 'other',
            'category_label' => 'Sản phẩm khác',
            'spec_name' => trim((string) ($item->product_name ?: $item->face_type_name ?: 'Sản phẩm in')),
            'size_label' => $sizeLabel,
            'unit_label' => 'sản phẩm',
        ];
    }

    /**
     * Tổng hợp dữ liệu báo cáo doanh thu tháng cho danh sách khách hàng được chọn.
     *
     * @param  array<int>|null  $overrideCustomerIds
     * @return array<string, mixed>
     */
    public function buildMonthlyReport(int $year, int $month, ?array $overrideCustomerIds = null): array
    {
        $config = $this->getConfig();
        $selectedOwnerIds = $overrideCustomerIds !== null
            ? array_values(array_unique(array_filter(array_map('intval', $overrideCustomerIds), fn (int $id) => $id > 0)))
            : $config['selected_customer_ids'];

        $startOfMonth = Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Ho_Chi_Minh')->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        if ($selectedOwnerIds === []) {
            return [
                'period' => [
                    'year' => $year,
                    'month' => $month,
                    'label' => sprintf('Tháng %02d/%04d', $month, $year),
                    'start_date' => $startOfMonth->format('d/m/Y'),
                    'end_date' => $endOfMonth->format('d/m/Y'),
                ],
                'summary' => [
                    'selected_customers_count' => 0,
                    'active_customers_count' => 0,
                    'total_orders' => 0,
                    'total_revenue' => 0,
                    'paid_amount' => 0,
                    'unpaid_amount' => 0,
                    'category_totals' => [
                        '4k' => ['label' => 'Ảnh 4K', 'quantity' => 0, 'amount' => 0],
                        '8k' => ['label' => 'Ảnh 8K', 'quantity' => 0, 'amount' => 0],
                        'khung' => ['label' => 'Khung ảnh', 'quantity' => 0, 'amount' => 0],
                        'album' => ['label' => 'Album', 'quantity' => 0, 'amount' => 0],
                        'other' => ['label' => 'Khác', 'quantity' => 0, 'amount' => 0],
                    ],
                ],
                'customers' => [],
            ];
        }

        // Quy toàn bộ ID được chọn về tài khoản chủ cửa hàng (parent_user_id = null)
        $selectedOwnerIds = User::query()
            ->whereIn('id', $selectedOwnerIds)
            ->get(['id', 'parent_user_id'])
            ->map(fn (User $u) => (int) ($u->parent_user_id ?: $u->id))
            ->unique()
            ->values()
            ->all();

        // Lấy danh sách chủ shop và toàn bộ tài khoản nhân viên (sub-account) trực thuộc
        $owners = User::query()
            ->whereIn('id', $selectedOwnerIds)
            ->get(['id', 'name', 'shop_name', 'customer_code', 'phone', 'email'])
            ->keyBy('id');

        $allUsersInShops = User::query()
            ->whereIn('id', $selectedOwnerIds)
            ->orWhereIn('parent_user_id', $selectedOwnerIds)
            ->get(['id', 'parent_user_id']);

        $userToOwnerMap = [];
        foreach ($allUsersInShops as $u) {
            $ownerId = (int) ($u->parent_user_id ?: $u->id);
            $userToOwnerMap[(int) $u->id] = $ownerId;
        }

        $allUserIds = array_keys($userToOwnerMap);

        $orders = $allUserIds !== []
            ? Order::query()
                ->with(['items'])
                ->whereIn('user_id', $allUserIds)
                ->where('status', '!=', Order::STATUS_CANCELLED)
                ->whereBetween('created_at', [$startOfMonth, $endOfMonth])
                ->orderByDesc('created_at')
                ->get()
            : collect();

        $ordersByOwner = [];
        foreach ($orders as $order) {
            $ownerId = $userToOwnerMap[(int) $order->user_id] ?? (int) $order->user_id;
            $ordersByOwner[$ownerId][] = $order;
        }

        $categoryOrderPriority = [
            '4k' => 1,
            '8k' => 2,
            'khung' => 3,
            'album' => 4,
            'other' => 5,
        ];

        $globalCategoryTotals = [
            '4k' => ['label' => 'Ảnh 4K', 'quantity' => 0, 'amount' => 0],
            '8k' => ['label' => 'Ảnh 8K', 'quantity' => 0, 'amount' => 0],
            'khung' => ['label' => 'Khung ảnh', 'quantity' => 0, 'amount' => 0],
            'album' => ['label' => 'Album', 'quantity' => 0, 'amount' => 0],
            'other' => ['label' => 'Khác', 'quantity' => 0, 'amount' => 0],
        ];

        $customerRows = [];
        $grandTotalOrders = 0;
        $grandTotalRevenue = 0;
        $grandPaidAmount = 0;
        $grandUnpaidAmount = 0;
        $activeCustomersCount = 0;

        foreach ($selectedOwnerIds as $ownerId) {
            /** @var ?User $owner */
            $owner = $owners->get($ownerId);
            if (! $owner) {
                continue;
            }

            $custOrders = $ordersByOwner[$ownerId] ?? [];
            $totalOrdersCount = count($custOrders);
            $custRevenue = 0;
            $custPaid = 0;
            $custUnpaid = 0;
            $orderValuesList = [];
            $productGroups = [];
            $custCategorySummary = [
                '4k' => 0,
                '8k' => 0,
                'khung' => 0,
                'album' => 0,
                'other' => 0,
            ];

            foreach ($custOrders as $ord) {
                $amt = (int) round((float) $ord->total_amount);
                $custRevenue += $amt;
                if ($ord->payment_confirmed) {
                    $custPaid += $amt;
                } else {
                    $custUnpaid += $amt;
                }

                $orderValuesList[] = [
                    'id' => (int) $ord->id,
                    'code' => (string) $ord->code,
                    'created_at' => $ord->created_at
                        ? Carbon::parse($ord->created_at)->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i')
                        : '',
                    'total_amount' => $amt,
                    'payment_confirmed' => (bool) $ord->payment_confirmed,
                    'status' => (string) $ord->status,
                ];

                foreach ($ord->items as $item) {
                    $classified = $this->classifyOrderItem($item);
                    $catKey = $classified['category_key'];
                    $qty = max(1, (int) $item->quantity);
                    $lineTotal = (int) round((float) $item->line_total);

                    $custCategorySummary[$catKey] = ($custCategorySummary[$catKey] ?? 0) + $qty;
                    $globalCategoryTotals[$catKey]['quantity'] += $qty;
                    $globalCategoryTotals[$catKey]['amount'] += $lineTotal;

                    $groupKey = $catKey.'|'.mb_strtolower($classified['spec_name'], 'UTF-8').'|'.mb_strtolower($classified['size_label'], 'UTF-8');
                    if (! isset($productGroups[$groupKey])) {
                        $productGroups[$groupKey] = [
                            'category_key' => $catKey,
                            'category_label' => $classified['category_label'],
                            'spec_name' => $classified['spec_name'],
                            'size_label' => $classified['size_label'],
                            'unit_label' => $classified['unit_label'],
                            'total_quantity' => 0,
                            'total_amount' => 0,
                            'orders_count' => 0,
                        ];
                    }
                    $productGroups[$groupKey]['total_quantity'] += $qty;
                    $productGroups[$groupKey]['total_amount'] += $lineTotal;
                    $productGroups[$groupKey]['orders_count'] += 1;
                }
            }

            // Sắp xếp Khối A (Bảng chi tiết sản phẩm): Theo thứ tự nhóm (4K -> 8K -> Khung -> Album -> Khác) rồi theo số lượng giảm dần
            $productBreakdown = array_values($productGroups);
            usort($productBreakdown, function (array $a, array $b) use ($categoryOrderPriority) {
                $pa = $categoryOrderPriority[$a['category_key']] ?? 99;
                $pb = $categoryOrderPriority[$b['category_key']] ?? 99;
                if ($pa !== $pb) {
                    return $pa <=> $pb;
                }
                if ($b['total_quantity'] !== $a['total_quantity']) {
                    return $b['total_quantity'] <=> $a['total_quantity'];
                }

                return strcmp($a['size_label'], $b['size_label']);
            });

            if ($totalOrdersCount > 0) {
                $activeCustomersCount++;
            }

            $grandTotalOrders += $totalOrdersCount;
            $grandTotalRevenue += $custRevenue;
            $grandPaidAmount += $custPaid;
            $grandUnpaidAmount += $custUnpaid;

            $customerRows[] = [
                'customer_id' => (int) $owner->id,
                'customer_code' => $owner->customer_code,
                'customer_name' => $owner->shop_name ?: $owner->name,
                'contact_name' => $owner->name,
                'phone' => $owner->phone,
                'total_orders' => $totalOrdersCount,
                'total_revenue' => $custRevenue,
                'paid_amount' => $custPaid,
                'unpaid_amount' => $custUnpaid,
                'category_quantities' => $custCategorySummary,
                'order_values' => $orderValuesList,
                'product_breakdown' => $productBreakdown,
            ];
        }

        // Sắp xếp khách hàng theo doanh thu từ cao xuống thấp
        usort($customerRows, function (array $a, array $b) {
            if ($b['total_revenue'] !== $a['total_revenue']) {
                return $b['total_revenue'] <=> $a['total_revenue'];
            }

            return $b['total_orders'] <=> $a['total_orders'];
        });

        return [
            'period' => [
                'year' => $year,
                'month' => $month,
                'label' => sprintf('Tháng %02d/%04d', $month, $year),
                'start_date' => $startOfMonth->format('d/m/Y'),
                'end_date' => $endOfMonth->format('d/m/Y'),
            ],
            'summary' => [
                'selected_customers_count' => count($selectedOwnerIds),
                'active_customers_count' => $activeCustomersCount,
                'total_orders' => $grandTotalOrders,
                'total_revenue' => $grandTotalRevenue,
                'paid_amount' => $grandPaidAmount,
                'unpaid_amount' => $grandUnpaidAmount,
                'category_totals' => $globalCategoryTotals,
            ],
            'customers' => $customerRows,
        ];
    }

    /**
     * Gửi báo cáo doanh thu tháng: đẩy thẳng về Quả chuông thông báo của các tài khoản nhận đang bật.
     *
     * @return array<string, mixed>
     */
    public function sendReport(int $year, int $month, bool $isScheduledAuto = false): array
    {
        $config = $this->getConfig();
        $recipients = array_values(array_filter(
            $config['recipients'] ?? [],
            fn (array $r) => ! empty($r['is_active'])
        ));

        if ($recipients === []) {
            return [
                'status' => false,
                'message' => 'Chưa có tài khoản nhận báo cáo nào đang bật.',
                'sent_count' => 0,
            ];
        }

        if (empty($config['selected_customer_ids'])) {
            return [
                'status' => false,
                'message' => 'Chưa tích chọn khách hàng nào để tổng hợp báo cáo.',
                'sent_count' => 0,
            ];
        }

        $reportData = $this->buildMonthlyReport($year, $month);
        $token = $this->generateReportToken($year, $month);
        $reportUrl = config('brand.admin_url')."/bao-cao-thang/{$token}";

        $periodLabel = (string) ($reportData['period']['label'] ?? sprintf('Tháng %02d/%04d', $month, $year));
        $selectedCount = (int) ($reportData['summary']['selected_customers_count'] ?? 0);
        $totalOrders = (int) ($reportData['summary']['total_orders'] ?? 0);
        $totalRevenue = (int) ($reportData['summary']['total_revenue'] ?? 0);
        $revFormatted = number_format($totalRevenue, 0, ',', '.');

        $sentAdminTo = [];

        foreach ($recipients as $rec) {
            $label = trim((string) ($rec['name'] ?? $rec['email'] ?? $rec['phone'] ?? 'Sếp'));
            $adminUserId = (int) ($rec['admin_user_id'] ?? 0);

            // Đẩy thông báo vào đúng tài khoản nhận đã gắn admin_user_id
            if ($adminUserId > 0) {
                $adminUser = User::query()->find($adminUserId);
                if ($adminUser) {
                    try {
                        $notifTitle = "📊 Báo cáo Doanh thu Khách chọn lọc — {$periodLabel}";
                        $notifBody = "{$selectedCount} khách hàng • {$totalOrders} đơn hàng • Tổng doanh thu: {$revFormatted} đ. Bấm để xem bảng chi tiết 4K, 8K, Khung, Album.";

                        $adminUser->notify(new UserDatabaseNotification(
                            $notifTitle,
                            $notifBody,
                            'monthly_revenue_report',
                            [
                                'report_url' => $reportUrl,
                                'period_label' => $periodLabel,
                                'selected_customers_count' => $selectedCount,
                                'total_orders' => $totalOrders,
                                'total_revenue' => $totalRevenue,
                                'performed_by' => 'Hệ thống Báo cáo Cuối tháng',
                            ]
                        ));
                        $sentAdminTo[] = "{$adminUser->name} (#{$adminUser->id} - {$adminUser->email})";
                    } catch (Throwable $e) {
                        Log::error('[MonthlyRevenueReport] Lỗi gửi thông báo Admin', [
                            'admin_user_id' => $adminUserId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        $anySuccess = $sentAdminTo !== [];
        if ($anySuccess) {
            $ym = sprintf('%04d-%02d', $year, $month);
            if ($isScheduledAuto) {
                $config['schedule']['last_sent_period'] = $ym;
            }
            $config['schedule']['last_sent_at'] = Carbon::now('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s');
            $this->saveConfig($config);
        }

        $msgParts = [];
        if ($sentAdminTo !== []) {
            $msgParts[] = 'Đã đẩy báo cáo về tài khoản Admin: '.implode(', ', $sentAdminTo);
        } else {
            $msgParts[] = 'Không gửi được: chưa có người nhận nào gắn với tài khoản nhân viên.';
        }

        return [
            'status' => $anySuccess,
            'message' => implode('. ', $msgParts),
            'sent_count' => count($sentAdminTo),
            'sent_admin_to' => $sentAdminTo,
            'sent_to' => $sentAdminTo,
            'failed_to' => [],
            'report_url' => $reportUrl,
            'token' => $token,
        ];
    }

    /**
     * Kiểm tra và chạy tự động theo lịch đã cấu hình (gọi mỗi phút từ Scheduler).
     */
    public function checkAndRunScheduledReport(): bool
    {
        $config = $this->getConfig();
        $schedule = $config['schedule'] ?? [];
        if (empty($schedule['enabled']) || empty($config['selected_customer_ids'])) {
            return false;
        }

        $now = Carbon::now('Asia/Ho_Chi_Minh');
        $currentYm = $now->format('Y-m');
        if (($schedule['last_sent_period'] ?? null) === $currentYm) {
            return false;
        }

        $dayMode = $schedule['day_mode'] ?? 'last_day';
        $targetDay = $dayMode === 'last_day'
            ? (int) $now->copy()->endOfMonth()->day
            : min((int) ($schedule['day_of_month'] ?? 30), (int) $now->copy()->endOfMonth()->day);

        if ((int) $now->day !== $targetDay) {
            return false;
        }

        $sendTime = (string) ($schedule['send_time'] ?? '21:00');
        $currentHm = $now->format('H:i');

        // Cho phép khớp trong khung 10 phút từ giờ hẹn để không bị lỡ nếu cron trễ 1-2 phút
        $targetCarbon = Carbon::createFromFormat('Y-m-d H:i', $now->format('Y-m-d').' '.$sendTime, 'Asia/Ho_Chi_Minh');
        $diffMinutes = $targetCarbon->diffInMinutes($now, false);

        if ($diffMinutes < 0 || $diffMinutes > 10) {
            return false;
        }

        $res = $this->sendReport((int) $now->year, (int) $now->month, true);
        Log::info('[MonthlyRevenueReport] Chạy tự động báo cáo cuối tháng', [
            'period' => $currentYm,
            'current_time' => $currentHm,
            'result' => $res,
        ]);

        return (bool) ($res['status'] ?? false);
    }
}
