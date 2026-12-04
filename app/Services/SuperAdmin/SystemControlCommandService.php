<?php

namespace App\Services\SuperAdmin;

use App\Http\Controllers\OrderSpecController;
use App\Http\Controllers\SystemAlertController;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Models\Address;
use App\Models\Material;
use App\Models\MaterialTransaction;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Material\MaterialConsumptionService;
use App\Services\Order\OrderPaymentConfirmationService;
use App\Support\CustomerPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SystemControlCommandService
{
    private const VN_CHAR_MAP = [
        'à' => 'a', 'á' => 'a', 'ả' => 'a', 'ã' => 'a', 'ạ' => 'a',
        'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a', 'ặ' => 'a',
        'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a', 'ậ' => 'a',
        'è' => 'e', 'é' => 'e', 'ẻ' => 'e', 'ẽ' => 'e', 'ẹ' => 'e',
        'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ể' => 'e', 'ễ' => 'e', 'ệ' => 'e',
        'ì' => 'i', 'í' => 'i', 'ỉ' => 'i', 'ĩ' => 'i', 'ị' => 'i',
        'ò' => 'o', 'ó' => 'o', 'ỏ' => 'o', 'õ' => 'o', 'ọ' => 'o',
        'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ổ' => 'o', 'ỗ' => 'o', 'ộ' => 'o',
        'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ở' => 'o', 'ỡ' => 'o', 'ợ' => 'o',
        'ù' => 'u', 'ú' => 'u', 'ủ' => 'u', 'ũ' => 'u', 'ụ' => 'u',
        'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ử' => 'u', 'ữ' => 'u', 'ự' => 'u',
        'ỳ' => 'y', 'ý' => 'y', 'ỷ' => 'y', 'ỹ' => 'y', 'ỵ' => 'y',
        'đ' => 'd',
    ];

    public function handle(Request $request): array
    {
        $mode = strtolower(trim((string) $request->input('mode', 'radar')));

        return match ($mode) {
            'radar' => $this->radar($request),
            'preview' => $this->preview($request),
            'execute' => $this->execute($request),
            'undo' => $this->undo($request),
            'self_heal' => $this->selfHeal($request),
            default => [
                'status' => false,
                'message' => "Chế độ không hợp lệ: {$mode}",
            ],
        };
    }

    /**
     * Tổng hợp Radar Điểm Nghẽn Sản Xuất 30 Giây + Lịch sử 10 lệnh điều khiển gần nhất.
     */
    public function radar(Request $request): array
    {
        // 1. Đơn đang kẹt chờ thanh toán trước khi sản xuất
        $pendingPaymentQuery = Order::query()
            ->with('user:id,name,shop_name,phone')
            ->where('payment_required_before_production', 1)
            ->where(function ($q) {
                $q->where('payment_confirmed', 0)->orWhereNull('payment_confirmed');
            })
            ->whereNotIn('status', [Order::STATUS_CANCELLED, 'delivered', 'completed']);

        $pendingPaymentCount = (clone $pendingPaymentQuery)->count();
        $pendingPaymentOrders = $pendingPaymentQuery
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'code', 'user_id', 'couple_name', 'total_amount', 'status', 'rush', 'created_at'])
            ->map(function (Order $o) {
                $u = $o->user;

                return [
                    'id' => $o->id,
                    'code' => $o->code,
                    'customer_display' => trim((string) ($u?->shop_name ?: $u?->name ?: $o->couple_name ?: 'Khách lẻ')),
                    'total' => (float) ($o->total_amount ?? 0),
                    'status' => $o->status,
                    'rush' => (bool) $o->rush,
                    'created_at' => $o->created_at ? Carbon::parse($o->created_at)->format('H:i d/m') : '',
                ];
            })
            ->values()
            ->all();

        // 2. Đơn Báo Gấp trong ngày & Cảnh báo giục bộ phận đang active
        $rushTodayCount = Order::query()
            ->where('rush', 1)
            ->where('created_at', '>=', Carbon::today())
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->count();

        $deptRemindAlerts = DB::table('system_alerts')
            ->where('status', 'pending')
            ->whereIn('source', ['DEPT_REMIND_GO', 'DEPT_REMIND_KHUNG_T', 'DEPT_REMIND_ALBUM'])
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get(['id', 'source', 'order_code', 'customer_name', 'title', 'message', 'updated_at']);

        // 3. Danh sách vai trò (Roles) cho trình quản lý Admin
        $roles = Role::query()
            ->orderBy('id')
            ->get(['id', 'name', 'description'])
            ->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'label' => $r->description ?: $r->name,
            ])
            ->values()
            ->all();

        return [
            'status' => true,
            'message' => 'OK',
            'result' => [
                'radar' => [
                    'pending_payment_count' => $pendingPaymentCount,
                    'pending_payment_orders' => $pendingPaymentOrders,
                    'rush_today_count' => $rushTodayCount,
                    'dept_remind_count' => $deptRemindAlerts->count(),
                    'dept_remind_alerts' => $deptRemindAlerts,
                ],
                'roles' => $roles,
                'history' => array_slice($this->loadHistory(), 0, 10),
            ],
        ];
    }

    /**
     * BƯỚC 1: Phân tích câu lệnh Giọng nói / Văn bản của Super Admin (Chỉ đọc 100%).
     */
    public function preview(Request $request): array
    {
        $rawCommand = trim((string) $request->input('command', ''));
        $domainHint = strtolower(trim((string) $request->input('domain_hint', '')));

        if ($rawCommand === '') {
            return [
                'status' => false,
                'message' => 'Vui lòng nhập hoặc bấm Mic nói câu lệnh điều khiển (VD: "Đưa khách Shop A sang chờ thanh toán, tăng 20%", "Báo gấp đơn 2603D7", "Kiểm tra đơn Shop B", "Khóa tài khoản admin...").',
            ];
        }

        $ascii = $this->toSafeAsciiLower($rawCommand);
        $domain = $domainHint !== '' ? $domainHint : $this->detectDomain($rawCommand, $ascii);

        return match ($domain) {
            'data_query' => $this->previewDataQuery($rawCommand, $ascii),
            'order_inspect' => $this->previewOrderInspect($rawCommand, $ascii),
            'order_action' => $this->previewOrderAction($rawCommand, $ascii),
            'admin_user' => $this->previewAdminUser($rawCommand, $ascii),
            'customer' => $this->previewCustomer($rawCommand, $ascii),
            'self_heal' => [
                'status' => true,
                'message' => 'Đã nhận diện lệnh Khắc phục sự cố toàn hệ thống.',
                'result' => [
                    'domain' => 'self_heal',
                    'raw_command' => $rawCommand,
                    'summary' => 'TỰ ĐỘNG KHẮC PHỤC TOÀN HỆ THỐNG (Retry Job lỗi + Làm mới Cache/Queue)',
                ],
            ],
            default => [
                'status' => true,
                'message' => 'Chuyển tiếp sang Trợ lý Sản phẩm.',
                'result' => [
                    'domain' => 'product_delegate',
                    'raw_command' => $rawCommand,
                    'summary' => 'ĐIỀU KHIỂN SẢN PHẨM: '.$rawCommand,
                ],
            ],
        };
    }

    private function detectDomain(string $rawCommand, string $ascii): string
    {
        // 1. Tự khắc phục hệ thống
        if (preg_match('/\b(cuu ho toan he thong|tu khac phuc|lam sach he thong|sua loi toan he thong)\b/i', $ascii)) {
            return 'self_heal';
        }

        // 1a. Kiểm tra đơn hàng trực tiếp (theo tên đơn / tên lô / có đơn nào tên là... / mã đơn / tiến độ đơn)
        if (
            preg_match('/\b(co\s*don\s*nao|ten\s*don\s*hang|ten\s*don|ten\s*lo\s*hang|ten\s*lo|lo\s*hang)\b/i', $ascii)
            || preg_match('/^(?:\s*)(kiem\s*tra\s*(?:cac\s*)?don|tim\s*(?:cac\s*)?don|tien\s*do\s*(?:cac\s*)?don|kiem\s*tra\s*tien\s*do|lo\s*hang|lo\s*don|lo\b)\b/i', $ascii)
            || preg_match('/\b(lam\s*den\s*dau|in\s*xong\s*chua|xong\s*chua|tien\s*do\s*don\s*hang|kiem\s*tra\s*tien\s*do\s*don)\b/i', $ascii)
            || preg_match('/^\s*26\d{2}[a-z0-9]{2,6}\s*$/i', $ascii)
        ) {
            return 'order_inspect';
        }

        // 1b. TRA CỨU TẤT CẢ THÔNG TIN: VẬT TƯ (TỒN KHO & XUẤT KHO), KHÁCH HÀNG, CÔNG NỢ, ĐƠN HÀNG
        if (
            // A. Công nợ khách hàng
            preg_match('/\b(cong\s*no|xem\s*no|du\s*no|tien\s*no|no\s*khach|no\s*cua\s*khach|kiem\s*tra\s*no|tra\s*cuu\s*no|tra\s*no|xem\s*cong\s*no|no\s*bao\s*nhieu)\b/i', $ascii)
            // B. Tra cứu thông tin / hồ sơ khách hàng (không phải lệnh thay đổi trạng thái kích hoạt / đổi giá)
            || (
                preg_match('/\b(tra\s*cuu|thong\s*tin|ho\s*so|tim\s*kiem|tim|xem)\b/i', $ascii)
                && preg_match('/\b(khach\s*hang|khach|shop|tiem|studio)\b/i', $ascii)
                && ! preg_match('/\b(kich\s*hoat|khoa|mo\s*khoa|vo\s*hieu|doi\s*ten|chiet\s*khau|tang\s*gia|giam\s*gia|cho\s*thanh\s*toan)\b/i', $ascii)
            )
            // C. Vật tư xuất / tiêu thụ / tồn kho / danh sách vật tư (Bao gồm TẤT CẢ: Khung, Kính, Led, Hộp, Pet 8K, Pet 4K, Standee, Vật tư nói chung)
            || preg_match('/\b(ton\s*kho|xuat\s*kho|nhap\s*kho|tieu\s*hao|vat\s*tu)\b/i', $ascii)
            || (
                preg_match('/\b(pet\s*8k|8k|pet\s*4k|4k|khung\s*al|khung\s*lt|khung\s*q|khung\s*t|khung\s*vien|khung|kinh\s*cuong\s*luc|kinh|den\s*led|led|hop\s*60x90|hop\s*al|hop\s*t|hop|standee|std|al1|al2|al5|lt1|lt2|lt3|lt4|nk1|nk2|nk3|nk4|q1|q2|q3|q4)\b/i', $ascii)
                && preg_match('/\b(xuat|tieu\s*thu|da\s*in|in\s*duoc|chay|san\s*xuat|ton\s*kho|kho|ton|liet\s*ke|dem|so\s*luong|thong\s*ke|tra\s*cuu|kiem\s*tra|con\s*bao\s*nhieu|bao\s*nhieu)\b/i', $ascii)
            )
            // D. Đếm số đơn / số lượng đơn của khách hàng theo ngày / tháng
            || (
                preg_match('/\b(dem\s*so\s*don|dem\s*don|so\s*don|liet\s*ke\s*don|xem\s*don|danh\s*sach\s*don|tra\s*cuu\s*don)\b/i', $ascii)
            )
            || (
                preg_match('/\b(dem|so\s*luong|liet\s*ke)\b/i', $ascii)
                && preg_match('/\b(don|don\s*hang)\b/i', $ascii)
                && preg_match('/\b(khach|cua|shop|tiem|studio)\b/i', $ascii)
            )
            // E. Bắt đầu bằng từ khóa Tra cứu / Liệt kê / Thống kê đi kèm bất kỳ đối tượng nào
            || (
                preg_match('/^(?:\s*)(tra\s*cuu|liet\s*ke|thong\s*ke)\b/i', $ascii)
                && preg_match('/\b(vat\s*tu|pet|khung|kinh|led|hop|standee|khach|khach\s*hang|cong\s*no|don|don\s*hang)\b/i', $ascii)
            )
            // F. Câu lệnh chỉ có từ "tra cứu" hoặc "tra cuu"
            || preg_match('/^(?:\s*)(tra\s*cuu|tra\s*cuu\s*he\s*thong)\s*$/i', $ascii)
        ) {
            return 'data_query';
        }

        // 2. Kiểm tra đơn hàng trực tiếp (không cần bấm nút tìm đơn trên Header)
        if (preg_match('/^(?:\s*)(kiem\s*tra\s*don|tim\s*don|tra\s*don|xem\s*don|tien\s*do\s*don|kiem\s*tra\s*tien\s*do|kiem\s*tra\s*ma\s*don|tra\s*cuu\s*don|xem\s*giup\s*don|cho\s*anh\s*xem\s*don|cho\s*xem\s*don)\b/i', $ascii)
            || preg_match('/\b(lam\s*den\s*dau|in\s*xong\s*chua|xong\s*chua|tien\s*do\s*don\s*hang|kiem\s*tra\s*tien\s*do\s*don)\b/i', $ascii)) {
            return 'order_inspect';
        }

        // 3. Báo gấp đơn hàng / Cứu hộ đơn hàng / Ghi chú ra quầy POS-80
        if (preg_match('/\b(bao\s*gap|uu\s*tien\s*gap|huy\s*gap|bo\s*gap|tat\s*gap|gap\s*don|day\s*len\s*dau|dua\s*len\s*dau|cho\s*len\s*dau|len\s*dau\s*ban\s*in|dau\s*ban\s*in|giuc\s*xuong|nhac\s*xuong|nhac\s*bo\s*phan|duyet\s*thanh\s*toan|da\s*nhan\s*tien|mo\s*khoa\s*thanh\s*toan|gui\s*lai\s*anh|day\s*lai\s*anh|in\s*ghi\s*chu|ghi\s*chu\s*ra\s*quay|ghi\s*chu\s*cho\s*quay|ghi\s*chu\s*quay|dan\s*quay|nhac\s*quay|bao\s*quay)\b/i', $ascii)) {
            return 'order_action';
        }

        // 4. Thay đổi tài khoản trong trang Admin (nhân sự nội bộ)
        if (preg_match('/\b(tai khoan admin|trang admin|nhan vien|quan tri vien|tai khoan quay|tai khoan xuong|shipper|doi quyen|vai tro|cap quyen|ha quyen|mat khau admin|doi mat khau tai khoan)\b/i', $ascii)) {
            return 'admin_user';
        }

        // 5. Điều khiển Sản phẩm (khóa/mở sản phẩm, copy sản phẩm, thêm sản phẩm mới, mã khung, mặt ảnh, kích cỡ, album, bìa, màu da)
        if (
            preg_match('/\b(san\s*pham|ma\s*khung|khung\s*co\s*le|anh\s*ban|anh\s*phong|album|4k|4km|8k|nk\d|al\d|lt\d|q\d)\b/i', $ascii)
            || preg_match('/^(?:\s*)(copy|nhan\s*ban|sao\s*chep|them|tao\s*moi|tao)\b/i', $ascii)
            || preg_match('/\b(copy|nhan\s*ban|sao\s*chep|them|tao\s*moi|tao)\s+(?:san\s*pham|sp|ma|khung|anh|album|ab\d|b\d)\b/i', $ascii)
            || preg_match('/\b(khoa\s*san\s*pham|mo\s*san\s*pham|an\s*san\s*pham|hien\s*san\s*pham|khoa\s*sp|mo\s*sp|an\s*sp|hien\s*sp)\b/i', $ascii)
            || preg_match('/(?:ab|bktc|ap|in)?\s*\d{1,3}\s*[xX]\s*\d{1,3}\b/i', $ascii)
            || preg_match('/\b(?:ab|bktc|ap|in)?\s*(10|13|15|20|25|30|35|40|50|60|70|80|90)(15|18|20|21|25|30|35|38|40|45|50|60|70|75|85|90|100|110|120)\b/i', $ascii)
            || preg_match('/\b(ab\d+|ab\s*\d+|\d+t\b|bia|mau\s*da|da\s*\d+|da\d+|d0[1-9]|d[1-9]\d?|bmk|btk|blg|bdt|bdic)\b/i', $ascii)
        ) {
            return 'product_delegate';
        }

        // 6. Điều khiển Khách hàng (hoạt động / chưa kích hoạt / vô hiệu hóa / chờ thanh toán / % giá / ưu tiên)
        if (preg_match('/\b(khach hang|khach|shop|tiem|studio|chua kich hoat|cho kich hoat|vo hieu hoa|cho thanh toan|thanh toan truoc|chiet khau|tang gia|giam gia|uu tien truoc 17h|uu tien sau 17h|o xanh)\b/i', $ascii)
            || preg_match('/[+-]?\d+(?:[\.,]\d+)?\s*%/i', $ascii)) {
            return 'customer';
        }

        // Nếu câu lệnh chỉ chứa mã đơn kiểu 2603D7 hoặc 2604XX -> mặc định Kiểm tra đơn
        if (preg_match('/^\s*26\d{2}[a-z0-9]{2,5}\s*$/i', $ascii)) {
            return 'order_inspect';
        }

        return 'customer';
    }

    /**
     * Đồng bộ số dư công nợ thực tế (TK 131) từ hệ thống Kế toán (accountant).
     *
     * @return array<string, int>|null
     */
    private function fetchAccountantBalancesMap(): ?array
    {
        try {
            $token = trim((string) config('services.accountant_sync.token', env('ACCOUNTANT_SYNC_TOKEN')));
            if ($token === '') {
                return null;
            }

            $url = config('brand.accountant_url').'/api/partner-statement?partner_code=*&date_from=2026-01-01&date_to='.date('Y-m-d');
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'X-WORKSHOP-TOKEN' => $token,
            ])
                ->timeout(5)
                ->get($url);

            if ($response->successful()) {
                $balances = $response->json('result.balances');
                if (is_array($balances)) {
                    $map = [];
                    foreach ($balances as $code => $val) {
                        if (is_numeric($val)) {
                            $map[(string) $code] = (int) round((float) $val);
                        }
                    }

                    return $map;
                }
            }
        } catch (Throwable $e) {
            Log::warning('[SystemControlCommandService] Không lấy được số dư công nợ từ accountant: '.$e->getMessage());
        }

        return null;
    }

    /**
     * Xác định khoảng ngày/tháng từ câu lệnh.
     *
     * @return array{0: Carbon, 1: Carbon, 2: string, 3: string} [startDate, endDate, periodType, periodLabel]
     */
    private function parseQueryDateRange(string $ascii): array
    {
        $now = Carbon::now();
        $year = (int) $now->year;

        // 1. Kiểm tra có chữ "tháng" không (VD: tháng 11, tháng này, trong tháng...)
        if (preg_match('/\bthang\s*(\d{1,2})(?:\s*(?:nam|\/)\s*(\d{4}))?\b/i', $ascii, $mThang)) {
            $month = (int) $mThang[1];
            if (isset($mThang[2]) && (int) $mThang[2] > 2000) {
                $year = (int) $mThang[2];
            }
            if ($month >= 1 && $month <= 12) {
                $start = Carbon::create($year, $month, 1, 0, 0, 0)->startOfMonth();
                $end = (clone $start)->endOfMonth();

                return [$start, $end, 'month', "Tháng {$month}/{$year}"];
            }
        } elseif (preg_match('/\b(trong\s*thang|thang\s*nay|ca\s*thang|theo\s*thang)\b/i', $ascii)) {
            $start = (clone $now)->startOfMonth();
            $end = (clone $now)->endOfMonth();

            return [$start, $end, 'month', 'Tháng '.$now->format('m/Y')];
        }

        // 2. Kiểm tra có ngày cụ thể không (VD: ngày 22, ngày 22/11...)
        if (preg_match('/\bngay\s*(\d{1,2})(?:[\/\-](\d{1,2}))?(?:[\/\-](\d{4}))?\b/i', $ascii, $mNgay)) {
            $day = (int) $mNgay[1];
            $month = isset($mNgay[2]) && (int) $mNgay[2] > 0 ? (int) $mNgay[2] : (int) $now->month;
            if (isset($mNgay[3]) && (int) $mNgay[3] > 2000) {
                $year = (int) $mNgay[3];
            }
            try {
                $start = Carbon::create($year, $month, $day, 0, 0, 0)->startOfDay();
                $end = (clone $start)->endOfDay();

                return [$start, $end, 'day', 'Ngày '.$start->format('d/m/Y')];
            } catch (Throwable) {
                // fallback to today
            }
        }

        // 3. Mặc định là ngày hôm nay
        $start = Carbon::today()->startOfDay();
        $end = Carbon::today()->endOfDay();

        return [$start, $end, 'day', 'Hôm nay ('.$now->format('d/m/Y').')'];
    }

    /**
     * NHÓM TRA CỨU: Tra cứu tất cả thông tin từ Vật tư (Tồn kho & Xuất kho), Khách hàng, Công nợ, Đơn hàng.
     */
    private function previewDataQuery(string $rawCommand, string $ascii): array
    {
        // 1. Kiểm tra nếu câu lệnh chứa mã đơn hàng trực tiếp (VD: 261107I4, 2603D7)
        if (preg_match('/\b(26\d{2}[a-z0-9]{2,5})\b/i', $ascii)) {
            return $this->previewOrderInspect($rawCommand, $ascii);
        }

        $isDebt = (bool) preg_match('/\b(cong\s*no|xem\s*no|du\s*no|tien\s*no|no\s*khach|no\s*cua\s*khach|kiem\s*tra\s*no|tra\s*cuu\s*no|tra\s*no|xem\s*cong\s*no|no\s*bao\s*nhieu)\b/i', $ascii);

        $isCustomerOrders = (bool) (
            preg_match('/\b(dem\s*so\s*don|dem\s*don|so\s*don|liet\s*ke\s*don|xem\s*don|danh\s*sach\s*don|tra\s*cuu\s*don)\b/i', $ascii)
            || (
                preg_match('/\b(dem|so\s*luong|liet\s*ke)\b/i', $ascii)
                && preg_match('/\b(don|don\s*hang)\b/i', $ascii)
                && preg_match('/\b(khach|cua|shop|tiem|studio)\b/i', $ascii)
            )
        );

        $isCustomerProfile = (bool) (
            preg_match('/\b(tra\s*cuu\s*khach\s*hang|thong\s*tin\s*khach\s*hang|ho\s*so\s*khach\s*hang|tim\s*khach\s*hang|tra\s*cuu\s*khach|thong\s*tin\s*khach|tim\s*khach|khach\s*hang|khach)\b/i', $ascii)
            && ! $isDebt
            && ! $isCustomerOrders
        );

        $isMaterial = (bool) (
            preg_match('/\b(vat\s*tu|ton\s*kho|xuat\s*kho|nhap\s*kho|tieu\s*hao|pet\s*8k|8k|pet\s*4k|4k|khung\s*al|khung\s*lt|khung\s*q|khung\s*t|khung\s*vien|khung|kinh\s*cuong\s*luc|kinh|den\s*led|led|hop\s*60x90|hop\s*al|hop\s*t|hop|standee|std|al1|al2|al5|lt1|lt2|lt3|lt4|nk1|nk2|nk3|nk4|q1|q2|q3|q4)\b/i', $ascii)
        );

        // A. Tra cứu CÔNG NỢ khách hàng (Sổ kế toán TK 131)
        if ($isDebt && ! $isMaterial) {
            return $this->queryCustomerDebt($rawCommand, $ascii);
        }

        // B. Tra cứu ĐƠN HÀNG của khách hàng (Đếm số đơn / Thống kê đơn ngày, tháng)
        if ($isCustomerOrders) {
            return $this->queryCustomerOrders($rawCommand, $ascii);
        }

        // C. Tra cứu THÔNG TIN / HỒ SƠ KHÁCH HÀNG (Địa chỉ, SĐT, Đặc quyền, Lịch sử)
        if ($isCustomerProfile && ! $isMaterial) {
            return $this->queryCustomerProfile($rawCommand, $ascii);
        }

        // D. Tra cứu VẬT TƯ (Tồn kho & Xuất kho: Pet 8K, Pet 4K, Khung AL/LT/Q/T, Kính, LED, Hộp, Standee, v.v.)
        if ($isMaterial) {
            return $this->queryMaterialStats($rawCommand, $ascii);
        }

        // Mặc định: Trả về Hướng dẫn Tra cứu toàn diện
        return [
            'status' => true,
            'message' => 'Trung tâm Tra Cứu Toàn Hệ Thống: Hỗ trợ tra cứu tất cả thông tin Vật tư, Khách hàng, Công nợ và Đơn hàng.',
            'result' => [
                'domain' => 'data_query',
                'query_type' => 'guide',
                'raw_command' => $rawCommand,
                'summary' => 'TRUNG TÂM TRA CỨU HỆ THỐNG (VẬT TƯ • KHÁCH HÀNG • CÔNG NỢ • ĐƠN HÀNG)',
                'guide_examples' => [
                    '📦 Vật tư: "Tồn kho vật tư", "Tồn kho khung al", "Tồn kho kính", "Vật tư đèn led", "Liệt kê pet 8k xuất trong ngày"',
                    '👤 Khách hàng: "Tra cứu khách hàng Shop B", "Thông tin khách Shop A", "Tìm khách hàng 0900000000"',
                    '💰 Công nợ: "Xem công nợ khách Shop A", "Công nợ khách Shop B", "Dư nợ khách Shop C"',
                    '📋 Đơn hàng: "Đếm số đơn của khách Shop B trong tháng", "Đếm đơn khách Shop A trong ngày", "Kiểm tra đơn 261107I4"',
                ],
            ],
        ];
    }

    /**
     * Trích xuất tên khách hàng từ câu lệnh một cách thông minh (giữ nguyên tiếng Việt có dấu).
     */
    private function extractCustomerName(string $rawCommand, string $ascii): string
    {
        // 1. Chuẩn hóa $ascii và bóc tách các tiền tố hành động / mục tiêu / xưng hô
        $actionPrefix = '/^(?:\s*)(?:tra\s*cuu|thong\s*tin|ho\s*so|tim\s*kiem|tim|xem|kiem\s*tra|dem\s*so\s*don|dem\s*don|so\s*don|liet\s*ke\s*don|danh\s*sach\s*don|liet\s*ke|dem|so\s*luong|thong\s*ke)\b\s*/iu';
        $targetPrefix = '/^(?:\s*)(?:cong\s*no|du\s*no|tien\s*no|no|don\s*hang|don)\b\s*/iu';
        $custPrefix = '/^(?:\s*)(?:cua\s*khach\s*hang|cua\s*khach|khach\s*hang|khach|cua\s*tiem|cua\s*shop|cua|tiem|shop|studio)\b\s*/iu';

        $cleanAscii = $ascii;
        $cleanAscii = preg_replace($actionPrefix, '', $cleanAscii);
        $cleanAscii = preg_replace($targetPrefix, '', $cleanAscii);
        $cleanAscii = preg_replace($custPrefix, '', $cleanAscii);

        // 2. Xóa các hậu tố thời gian, câu hỏi, ngữ khí ở cuối
        $suffix = '/\b(?:trong\s*ngay\s*hom\s*nay|trong\s*ngay|trong\s*thang\s*nay|trong\s*thang|ngay\s*hom\s*nay|hom\s*nay|thang\s*nay|thang\s*\d{1,2}|ngay\s*\d{1,2}|nhu\s*the\s*nao|bao\s*nhieu\s*don|bao\s*nhieu|xem\s*giup\s*anh|cho\s*anh\s*xem|di\s*anh|di|nhe|a)\s*$/iu';
        $cleanAscii = trim((string) preg_replace($suffix, '', $cleanAscii));

        // Nếu còn sót từ nối sau khi xóa hậu tố
        $cleanAscii = trim((string) preg_replace($custPrefix, '', $cleanAscii));

        if ($cleanAscii === '') {
            return '';
        }

        // 3. Map ngược lại vị trí trong $rawCommand để giữ nguyên dấu tiếng Việt
        $stripped = $this->stripAccentsKeepCase($rawCommand);
        $pos = mb_stripos($stripped, $cleanAscii, 0, 'UTF-8');
        if ($pos !== false) {
            return trim(mb_substr($rawCommand, $pos, mb_strlen($cleanAscii, 'UTF-8'), 'UTF-8'));
        }

        return $cleanAscii;
    }

    private function queryCustomerDebt(string $rawCommand, string $ascii): array
    {
        $cleanQuery = $this->extractCustomerName($rawCommand, $ascii);

        if ($cleanQuery === '') {
            return [
                'status' => false,
                'message' => 'Anh vui lòng nói hoặc nhập kèm tên khách hàng cần xem công nợ (VD: "Xem công nợ khách Shop B", "Công nợ khách Shop A").',
            ];
        }

        $asciiQuery = $this->toSafeAsciiLower($cleanQuery);
        $customer = User::query()
            ->where(function ($q) use ($cleanQuery, $asciiQuery) {
                $q->where('name', 'LIKE', "%{$cleanQuery}%")
                    ->orWhere('shop_name', 'LIKE', "%{$cleanQuery}%")
                    ->orWhere('customer_code', 'LIKE', "%{$cleanQuery}%")
                    ->orWhere('phone', 'LIKE', "%{$cleanQuery}%");
                if ($asciiQuery !== '') {
                    $q->orWhere('name', 'LIKE', "%{$asciiQuery}%")
                        ->orWhere('shop_name', 'LIKE', "%{$asciiQuery}%");
                }
            })
            ->first();

        if (! $customer) {
            return [
                'status' => false,
                'message' => "Không tìm thấy khách hàng nào khớp với tên \"{$cleanQuery}\".",
            ];
        }

        $accountantBalances = $this->fetchAccountantBalancesMap();
        $code = trim((string) $customer->customer_code);
        if ($code === '') {
            $code = 'KH-'.$customer->id;
        }

        $debtBalance = ($accountantBalances !== null && array_key_exists($code, $accountantBalances))
            ? (int) $accountantBalances[$code]
            : null;

        $unpaidOrders = Order::query()
            ->where('user_id', $customer->id)
            ->where(function ($q) {
                $q->where('payment_confirmed', 0)->orWhereNull('payment_confirmed');
            })
            ->whereNotIn('status', [Order::STATUS_CANCELLED])
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'code', 'couple_name', 'total_amount', 'status', 'created_at']);

        $recentOrders = Order::query()
            ->where('user_id', $customer->id)
            ->whereNotIn('status', [Order::STATUS_CANCELLED])
            ->orderByDesc('id')
            ->limit(5)
            ->get(['id', 'code', 'couple_name', 'total_amount', 'status', 'created_at']);

        $customerDisplay = trim((string) ($customer->shop_name ?: $customer->name));

        return [
            'status' => true,
            'message' => "Đã tra cứu công nợ khách hàng {$customerDisplay}.",
            'result' => [
                'domain' => 'data_query',
                'query_type' => 'customer_debt',
                'raw_command' => $rawCommand,
                'summary' => 'TRA CỨU CÔNG NỢ: '.mb_strtoupper($customerDisplay, 'UTF-8')." (MÃ: {$code})",
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'shop_name' => $customer->shop_name,
                    'phone' => $customer->phone,
                    'customer_code' => $code,
                    'payment_required_before_production' => (bool) $customer->payment_required_before_production,
                    'price_percent' => $customer->price_percent ?? 0,
                ],
                'accountant_debt' => $debtBalance,
                'accountant_debt_formatted' => $debtBalance !== null ? number_format($debtBalance, 0, ',', '.').' đ' : 'Chưa đồng bộ Kế toán',
                'unpaid_orders_count' => $unpaidOrders->count(),
                'unpaid_orders_total' => (float) $unpaidOrders->sum('total_amount'),
                'unpaid_orders_total_formatted' => number_format((float) $unpaidOrders->sum('total_amount'), 0, ',', '.').' đ',
                'unpaid_orders' => $unpaidOrders->map(fn ($o) => [
                    'id' => $o->id,
                    'code' => $o->code,
                    'couple_name' => $o->couple_name,
                    'total_amount' => (float) $o->total_amount,
                    'total_amount_formatted' => number_format((float) $o->total_amount, 0, ',', '.').' đ',
                    'status' => $o->status,
                    'created_at' => Carbon::parse($o->created_at)->format('H:i d/m/Y'),
                ])->values()->all(),
                'recent_orders' => $recentOrders->map(fn ($o) => [
                    'id' => $o->id,
                    'code' => $o->code,
                    'couple_name' => $o->couple_name,
                    'total_amount' => (float) $o->total_amount,
                    'total_amount_formatted' => number_format((float) $o->total_amount, 0, ',', '.').' đ',
                    'status' => $o->status,
                    'created_at' => Carbon::parse($o->created_at)->format('H:i d/m/Y'),
                ])->values()->all(),
            ],
        ];
    }

    /**
     * Tra cứu thông tin & hồ sơ khách hàng toàn diện (Thông tin, SĐT, Địa chỉ, Đặc quyền, Công nợ, Doanh số, Đơn gần nhất).
     */
    private function queryCustomerProfile(string $rawCommand, string $ascii): array
    {
        $cleanQuery = $this->extractCustomerName($rawCommand, $ascii);

        if ($cleanQuery === '') {
            return [
                'status' => false,
                'message' => 'Anh vui lòng nói hoặc nhập tên, số điện thoại hoặc mã khách hàng cần tra cứu (VD: "Tra cứu khách hàng Shop B", "Thông tin khách Shop A", "Khách hàng 0900000000").',
            ];
        }

        $asciiQuery = $this->toSafeAsciiLower($cleanQuery);
        $customer = User::query()
            ->where(function ($q) use ($cleanQuery, $asciiQuery) {
                $q->where('name', 'LIKE', "%{$cleanQuery}%")
                    ->orWhere('shop_name', 'LIKE', "%{$cleanQuery}%")
                    ->orWhere('customer_code', 'LIKE', "%{$cleanQuery}%")
                    ->orWhere('phone', 'LIKE', "%{$cleanQuery}%");
                if ($asciiQuery !== '') {
                    $q->orWhere('name', 'LIKE', "%{$asciiQuery}%")
                        ->orWhere('shop_name', 'LIKE', "%{$asciiQuery}%");
                }
            })
            ->first();

        if (! $customer) {
            return [
                'status' => false,
                'message' => "Không tìm thấy khách hàng nào khớp với tên hoặc thông tin \"{$cleanQuery}\".",
            ];
        }

        $address = Address::where('user_id', $customer->id)->orderByDesc('is_default')->first();
        $fullAddress = '';
        if ($address) {
            $parts = array_filter([$address->address, $address->ward, $address->district, $address->province]);
            $fullAddress = implode(', ', $parts);
        }

        // 1. Đồng bộ số dư nợ TK 131 từ hệ thống Kế toán
        $accountantBalances = $this->fetchAccountantBalancesMap();
        $code = trim((string) $customer->customer_code);
        if ($code === '') {
            $code = 'KH-'.$customer->id;
        }

        $debtBalance = ($accountantBalances !== null && array_key_exists($code, $accountantBalances))
            ? (int) $accountantBalances[$code]
            : null;

        // 2. Thống kê toàn thời gian
        $totalOrdersCount = Order::where('user_id', $customer->id)
            ->whereNotIn('status', [Order::STATUS_CANCELLED])
            ->count();
        $totalSpentAmount = (float) Order::where('user_id', $customer->id)
            ->whereNotIn('status', [Order::STATUS_CANCELLED])
            ->sum('total_amount');

        // 3. Đơn chưa thanh toán trên website
        $unpaidQuery = Order::where('user_id', $customer->id)
            ->where(function ($q) {
                $q->where('payment_confirmed', 0)->orWhereNull('payment_confirmed');
            })
            ->whereNotIn('status', [Order::STATUS_CANCELLED]);
        $unpaidCount = $unpaidQuery->count();
        $unpaidTotal = (float) $unpaidQuery->sum('total_amount');

        // 4. 5 đơn hàng gần nhất
        $statusLabels = [
            'created' => 'Chờ xử lý',
            'pending' => 'Chờ in',
            'printing' => 'Đang in',
            'printed' => 'Đã in',
            'in_production' => 'Đang sản xuất',
            'produced' => 'Đã sản xuất',
            'delivering' => 'Đang giao',
            'delivered' => 'Đã giao',
            'completed' => 'Hoàn thành',
        ];

        $recentOrders = Order::query()
            ->with('items:id,order_id,product_name,quantity')
            ->where('user_id', $customer->id)
            ->whereNotIn('status', [Order::STATUS_CANCELLED])
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(function ($o) use ($statusLabels) {
                $summary = $o->items->map(fn ($it) => $it->product_name.' × '.$it->quantity)->take(3)->implode(', ');

                return [
                    'id' => $o->id,
                    'code' => $o->code,
                    'couple_name' => $o->couple_name,
                    'total_amount' => (float) $o->total_amount,
                    'total_amount_formatted' => number_format((float) $o->total_amount, 0, ',', '.').' đ',
                    'status' => $o->status,
                    'status_label' => $statusLabels[$o->status] ?? $o->status,
                    'created_at' => Carbon::parse($o->created_at)->format('H:i d/m/Y'),
                    'items_summary' => $summary,
                ];
            })->values()->all();

        $customerDisplay = trim((string) ($customer->shop_name ?: $customer->name));

        return [
            'status' => true,
            'message' => "Tìm thấy thông tin khách hàng: {$customerDisplay} (Mã: {$code}).",
            'result' => [
                'domain' => 'data_query',
                'query_type' => 'customer_profile',
                'raw_command' => $rawCommand,
                'summary' => 'TRA CỨU THÔNG TIN KHÁCH HÀNG: '.mb_strtoupper($customerDisplay, 'UTF-8')." (MÃ: {$code})",
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'shop_name' => $customer->shop_name,
                    'display_name' => $customerDisplay,
                    'customer_code' => $code,
                    'phone' => $customer->phone ?: '—',
                    'email' => $customer->email ?: '—',
                    'address' => $fullAddress ?: 'Chưa cập nhật địa chỉ',
                    'is_priority' => (bool) $customer->is_priority,
                    'is_familiar_carrier' => (bool) $customer->is_familiar_carrier,
                    'payment_required_before_production' => (bool) $customer->payment_required_before_production,
                    'price_percent' => (float) ($customer->price_percent ?? 0),
                    'created_at' => Carbon::parse($customer->created_at)->format('d/m/Y'),
                ],
                'accountant_debt' => $debtBalance ?? 0,
                'accountant_debt_formatted' => $debtBalance !== null
                    ? number_format($debtBalance, 0, ',', '.').' đ'
                    : 'Chưa có dữ liệu',
                'has_accountant_debt' => $debtBalance !== null,
                'total_orders' => $totalOrdersCount,
                'total_spent' => $totalSpentAmount,
                'total_spent_formatted' => number_format($totalSpentAmount, 0, ',', '.').' đ',
                'unpaid_orders_count' => $unpaidCount,
                'unpaid_orders_total' => $unpaidTotal,
                'unpaid_orders_total_formatted' => number_format($unpaidTotal, 0, ',', '.').' đ',
                'recent_orders' => $recentOrders,
            ],
        ];
    }

    private function queryMaterialStats(string $rawCommand, string $ascii): array
    {
        [$startDate, $endDate, $periodType, $periodLabel] = $this->parseQueryDateRange($ascii);

        $is8k = (bool) preg_match('/\b(pet\s*8k|8k)\b/i', $ascii);
        $is4k = (bool) preg_match('/\b(pet\s*4k|4k|4km|san|3d\s*san)\b/i', $ascii) && ! $is8k;

        if ($is8k) {
            return $this->queryPet8kStats($rawCommand, $startDate, $endDate, $periodLabel);
        }

        if ($is4k) {
            return $this->queryPet4kStats($rawCommand, $startDate, $endDate, $periodLabel);
        }

        return $this->queryGeneralMaterialStats($rawCommand, $ascii);
    }

    private function queryGeneralMaterialStats(string $rawCommand, string $ascii): array
    {
        [$startDate, $endDate, $periodType, $periodLabel] = $this->parseQueryDateRange($ascii);

        $categoryFilter = null;
        $categoryLabel = 'Tất cả vật tư';
        $keyword = null;

        if (preg_match('/\b(khung\s*al|al)\b/i', $ascii)) {
            $categoryFilter = 'khung_al';
            $categoryLabel = 'Khung AL';
        } elseif (preg_match('/\b(khung\s*lt|lt)\b/i', $ascii)) {
            $categoryFilter = 'khung_lt';
            $categoryLabel = 'Khung LT';
        } elseif (preg_match('/\b(khung\s*q|q)\b/i', $ascii)) {
            $categoryFilter = 'khung_q';
            $categoryLabel = 'Khung Q';
        } elseif (preg_match('/\b(khung\s*t|t\s*nho|t\s*vua)\b/i', $ascii)) {
            $categoryFilter = 'khung_t';
            $categoryLabel = 'Khung T';
        } elseif (preg_match('/\b(khung\s*vien|vien\s*bac|vien\s*trang)\b/i', $ascii)) {
            $categoryFilter = 'khung_vien';
            $categoryLabel = 'Khung Viền';
        } elseif (preg_match('/\b(kinh\s*cuong\s*luc|kinh)\b/i', $ascii)) {
            $categoryFilter = 'kinh';
            $categoryLabel = 'Kính Cường Lực';
        } elseif (preg_match('/\b(den\s*led|led)\b/i', $ascii)) {
            $categoryFilter = 'led';
            $categoryLabel = 'Đèn LED';
        } elseif (preg_match('/\b(hop\s*60x90|hop\s*al|hop\s*lt|hop\s*q|hop\s*t|hop)\b/i', $ascii)) {
            $categoryFilter = 'hop_60x90';
            $categoryLabel = 'Hộp Bao Bì';
        } elseif (preg_match('/\b(standee|std)\b/i', $ascii)) {
            $categoryFilter = 'std';
            $categoryLabel = 'Standee';
        } elseif (preg_match('/\b(pet\s*8k|8k)\b/i', $ascii)) {
            $categoryFilter = 'pet_8k';
            $categoryLabel = 'Phôi Pet 8K';
        } elseif (preg_match('/\b(pet\s*4k|4k)\b/i', $ascii)) {
            $categoryFilter = 'pet_4k';
            $categoryLabel = 'Cuộn Pet 4K';
        }

        if (preg_match('/\b(al\d[a-z]?|lt\d[a-z]?|q\d[a-z]?|nk\d[a-z]?|std\s*\d+|kinh\s*\d+x\d+|led\s*\d+x\d+)\b/i', $ascii, $mCode)) {
            $keyword = strtoupper(trim($mCode[1]));
        }

        $query = Material::query();
        if ($keyword) {
            $query->where(function ($q) use ($keyword) {
                $q->where('code', 'LIKE', "%{$keyword}%")
                    ->orWhere('name', 'LIKE', "%{$keyword}%");
            });
        } elseif ($categoryFilter) {
            $query->where('category', $categoryFilter);
        }

        $materials = $query->orderBy('category')->orderBy('name')->get();

        $hasExportIntent = (bool) preg_match('/\b(xuat|tieu\s*thu|da\s*dung|da\s*in|chay)\b/i', $ascii);

        $matIds = $materials->pluck('id')->all();
        $exportMap = [];
        if (! empty($matIds)) {
            $txQuery = MaterialTransaction::query()
                ->whereIn('material_id', $matIds)
                ->whereIn('type', ['consumption', 'export'])
                ->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('created_at', [$startDate, $endDate])
                        ->orWhereBetween('transaction_date', [$startDate->format('Y-m-d 00:00:00'), $endDate->format('Y-m-d 23:59:59')]);
                });

            $txRows = $txQuery->select('material_id', DB::raw('SUM(ABS(quantity)) as total_exported'))
                ->groupBy('material_id')
                ->get();

            foreach ($txRows as $tx) {
                $exportMap[$tx->material_id] = round((float) $tx->total_exported, 2);
            }
        }

        $categoryNames = [
            'khung_al' => 'Khung AL',
            'khung_lt' => 'Khung LT',
            'khung_q' => 'Khung Q',
            'khung_t' => 'Khung T',
            'khung_vien' => 'Khung Viền',
            'kinh' => 'Kính Cường Lực',
            'led' => 'Đèn LED',
            'hop_60x90' => 'Hộp Bao Bì',
            'std' => 'Standee',
            'pet_8k' => 'Phôi Pet 8K',
            'pet_4k' => 'Cuộn Pet 4K',
        ];

        $stockNegativeCount = 0;
        $stockLowCount = 0;
        $stockOkCount = 0;
        $totalExportedItems = 0;

        $matList = $materials->map(function ($m) use (&$stockNegativeCount, &$stockLowCount, &$stockOkCount, &$totalExportedItems, $exportMap, $categoryNames) {
            $stock = (float) $m->current_stock;
            $min = (float) ($m->min_stock ?: 10);
            $exported = $exportMap[$m->id] ?? 0;
            $totalExportedItems += $exported;

            if ($stock <= 0) {
                $statusLevel = 'danger';
                $statusLabel = 'Hết hàng / Âm kho';
                $stockNegativeCount++;
            } elseif ($stock <= $min) {
                $statusLevel = 'warning';
                $statusLabel = 'Sắp hết';
                $stockLowCount++;
            } else {
                $statusLevel = 'success';
                $statusLabel = 'Đầy đủ';
                $stockOkCount++;
            }

            return [
                'id' => $m->id,
                'code' => $m->code,
                'name' => $m->name,
                'category' => $m->category,
                'category_label' => $categoryNames[$m->category] ?? $m->category,
                'unit' => $m->unit ?: 'Đơn vị',
                'current_stock' => $stock,
                'current_stock_formatted' => number_format($stock, $stock == (int) $stock ? 0 : 2, ',', '.').' '.($m->unit ?: ''),
                'min_stock' => $min,
                'exported_in_period' => $exported,
                'exported_formatted' => $exported > 0 ? (number_format($exported, $exported == (int) $exported ? 0 : 2, ',', '.').' '.($m->unit ?: '')) : '—',
                'status_level' => $statusLevel,
                'status_label' => $statusLabel,
            ];
        })->values()->all();

        $summaryTitle = $keyword
            ? "TRA CỨU VẬT TƯ: MÃ {$keyword}"
            : 'TRA CỨU VẬT TƯ: '.mb_strtoupper($categoryLabel, 'UTF-8').' ('.count($matList).' MÃ)';

        return [
            'status' => true,
            'message' => 'Tìm thấy '.count($matList)." mã vật tư thuộc nhóm {$categoryLabel}.",
            'result' => [
                'domain' => 'data_query',
                'query_type' => 'material_general',
                'raw_command' => $rawCommand,
                'summary' => $summaryTitle,
                'category_label' => $categoryLabel,
                'period_label' => $periodLabel,
                'total_materials' => count($matList),
                'stock_negative_count' => $stockNegativeCount,
                'stock_low_count' => $stockLowCount,
                'stock_ok_count' => $stockOkCount,
                'total_exported' => $totalExportedItems,
                'has_export_data' => $hasExportIntent || $totalExportedItems > 0,
                'materials' => $matList,
            ],
        ];
    }

    private function queryPet8kStats(string $rawCommand, Carbon $startDate, Carbon $endDate, string $periodLabel): array
    {
        // 1. Quét đơn hàng trong kỳ có sản phẩm 8K
        $orders = Order::query()
            ->with(['user:id,name,shop_name,phone', 'items'])
            ->whereBetween('created_at', [$startDate, $endDate])
            ->whereNotIn('status', [Order::STATUS_CANCELLED])
            ->orderByDesc('id')
            ->get();

        $breakdownBySize = [];
        $totalOrderSheets = 0;
        $matchedOrders = [];

        foreach ($orders as $o) {
            $orderSheets = 0;
            $orderItemsDetail = [];

            foreach ($o->items as $item) {
                $pName = strtoupper((string) $item->product_name);
                $fName = strtoupper((string) $item->face_type_name);

                if (str_contains($pName, '8K') || str_contains($fName, '8K')) {
                    if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                        foreach ($item->display_size_breakdown as $sub) {
                            $w = (int) ($sub['width_cm'] ?? 0);
                            $h = (int) ($sub['height_cm'] ?? 0);
                            $subQty = MaterialConsumptionService::calculateSubItemActualPhotoCount($sub, $item);
                            $sizeKey = ($w > 0 && $h > 0) ? ($w <= $h ? "{$w}x{$h}" : "{$h}x{$w}") : 'Khác';
                            $breakdownBySize[$sizeKey] = ($breakdownBySize[$sizeKey] ?? 0) + $subQty;
                            $orderSheets += $subQty;
                            $totalOrderSheets += $subQty;
                        }
                    } else {
                        $w = (int) ($item->width_cm ?? 0);
                        $h = (int) ($item->height_cm ?? 0);
                        $qty = MaterialConsumptionService::calculateActualPhotoCount($item);
                        $sizeKey = ($w > 0 && $h > 0) ? ($w <= $h ? "{$w}x{$h}" : "{$h}x{$w}") : 'Khác';
                        $breakdownBySize[$sizeKey] = ($breakdownBySize[$sizeKey] ?? 0) + $qty;
                        $orderSheets += $qty;
                        $totalOrderSheets += $qty;
                    }
                    $orderItemsDetail[] = $item->product_name.' × '.$item->quantity;
                }
            }

            if ($orderSheets > 0) {
                $u = $o->user;
                $matchedOrders[] = [
                    'id' => $o->id,
                    'code' => $o->code,
                    'customer_display' => trim((string) ($u?->shop_name ?: $u?->name ?: $o->couple_name ?: 'Khách lẻ')),
                    'sheets' => $orderSheets,
                    'status' => $o->status,
                    'total_amount' => (float) $o->total_amount,
                    'created_at' => Carbon::parse($o->created_at)->format('H:i d/m'),
                    'items_summary' => implode(', ', array_slice($orderItemsDetail, 0, 3)),
                ];
            }
        }

        // 2. Tra cứu danh mục và tồn kho Pet 8K trong bảng materials
        $pet8kMaterials = Material::query()
            ->where(function ($q) {
                $q->where('category', 'pet_8k')
                    ->orWhere('code', 'LIKE', '%8K%')
                    ->orWhere('name', 'LIKE', '%8K%');
            })
            ->get();
        $pet8kMatIds = $pet8kMaterials->pluck('id')->all();

        // 3. Giao dịch xuất kho từ MaterialTransaction
        $txList = MaterialTransaction::query()
            ->with('material:id,code,name,unit')
            ->whereIn('material_id', $pet8kMatIds)
            ->whereIn('type', [MaterialTransaction::TYPE_CONSUMPTION, MaterialTransaction::TYPE_MANUAL_EXPORT])
            ->whereBetween('transaction_date', [$startDate, $endDate])
            ->orderByDesc('id')
            ->get();
        $txExportTotal = (float) $txList->sum('quantity');

        // Sắp xếp phân rã theo kích thước giảm dần
        arsort($breakdownBySize);
        $breakdownList = [];
        foreach ($breakdownBySize as $size => $sheets) {
            $breakdownList[] = [
                'size' => $size,
                'sheets' => $sheets,
                'unit' => 'Tấm',
            ];
        }

        $inventoryList = $pet8kMaterials->map(fn ($m) => [
            'id' => $m->id,
            'code' => $m->code,
            'name' => $m->name,
            'current_stock' => (float) $m->current_stock,
            'unit' => $m->unit ?: 'Tấm',
            'status' => $m->stock_status_label,
        ])->values()->all();

        return [
            'status' => true,
            'message' => "Tổng hợp Pet 8K xuất trong {$periodLabel}: {$totalOrderSheets} tấm.",
            'result' => [
                'domain' => 'data_query',
                'query_type' => 'material_pet_8k',
                'raw_command' => $rawCommand,
                'summary' => 'TRA CỨU VẬT TƯ: TỔNG HỢP PET 8K XUẤT TRONG '.mb_strtoupper($periodLabel, 'UTF-8'),
                'period_label' => $periodLabel,
                'total_sheets' => $totalOrderSheets,
                'total_orders' => count($matchedOrders),
                'tx_export_total' => $txExportTotal,
                'breakdown_by_size' => $breakdownList,
                'matched_orders' => $matchedOrders,
                'inventory' => $inventoryList,
            ],
        ];
    }

    private function queryPet4kStats(string $rawCommand, Carbon $startDate, Carbon $endDate, string $periodLabel): array
    {
        $orders = Order::query()
            ->with(['user:id,name,shop_name,phone', 'items'])
            ->whereBetween('created_at', [$startDate, $endDate])
            ->whereNotIn('status', [Order::STATUS_CANCELLED])
            ->orderByDesc('id')
            ->get();

        $totalAreaM2 = 0.0;
        $breakdownByType = ['4K Bóng' => 0.0, '4K Mờ' => 0.0, '3D Sần' => 0.0];
        $matchedOrders = [];

        foreach ($orders as $o) {
            $orderArea = 0.0;
            foreach ($o->items as $item) {
                $prodUpper = strtoupper((string) $item->product_name);
                $faceUpper = strtoupper((string) $item->face_type_name);
                $allText = "{$prodUpper} {$faceUpper}";

                if (str_contains($prodUpper, '8K') || str_contains($faceUpper, '8K')) {
                    continue;
                }

                $isSan = str_contains($allText, 'SẦN') || str_contains($allText, 'SAN');
                $isMo = str_contains($allText, 'MỜ') || str_contains($allText, 'MO') || str_contains($allText, '4KM');
                $is4k = str_contains($prodUpper, '4K') || str_contains($faceUpper, '4K');

                if ($isSan || $isMo || $is4k) {
                    $w = (int) ($item->width_cm ?? 0);
                    $h = (int) ($item->height_cm ?? 0);
                    $qty = MaterialConsumptionService::calculateActualPhotoCount($item);
                    $area = round(($w * $h * $qty) / 10000.0, 3);
                    $orderArea += $area;
                    $totalAreaM2 += $area;

                    if ($isSan) {
                        $breakdownByType['3D Sần'] = round($breakdownByType['3D Sần'] + $area, 2);
                    } elseif ($isMo) {
                        $breakdownByType['4K Mờ'] = round($breakdownByType['4K Mờ'] + $area, 2);
                    } else {
                        $breakdownByType['4K Bóng'] = round($breakdownByType['4K Bóng'] + $area, 2);
                    }
                }
            }

            if ($orderArea > 0) {
                $u = $o->user;
                $matchedOrders[] = [
                    'id' => $o->id,
                    'code' => $o->code,
                    'customer_display' => trim((string) ($u?->shop_name ?: $u?->name ?: $o->couple_name ?: 'Khách lẻ')),
                    'area_m2' => round($orderArea, 2),
                    'status' => $o->status,
                    'created_at' => Carbon::parse($o->created_at)->format('H:i d/m'),
                ];
            }
        }

        return [
            'status' => true,
            'message' => "Tổng hợp Pet 4K xuất trong {$periodLabel}: ".round($totalAreaM2, 2).' m².',
            'result' => [
                'domain' => 'data_query',
                'query_type' => 'material_pet_4k',
                'raw_command' => $rawCommand,
                'summary' => 'TRA CỨU VẬT TƯ: TỔNG HỢP PET 4K XUẤT TRONG '.mb_strtoupper($periodLabel, 'UTF-8'),
                'period_label' => $periodLabel,
                'total_area_m2' => round($totalAreaM2, 2),
                'breakdown_by_type' => $breakdownByType,
                'matched_orders' => $matchedOrders,
            ],
        ];
    }

    private function queryCustomerOrders(string $rawCommand, string $ascii): array
    {
        [$startDate, $endDate, $periodType, $periodLabel] = $this->parseQueryDateRange($ascii);

        $cleanCust = $this->extractCustomerName($rawCommand, $ascii);

        if ($cleanCust === '') {
            return [
                'status' => false,
                'message' => 'Anh vui lòng nói hoặc nhập tên khách hàng cần đếm đơn (VD: "Đếm số đơn của khách Shop B trong ngày", "Đếm đơn khách Shop A trong tháng").',
            ];
        }

        $asciiCust = $this->toSafeAsciiLower($cleanCust);
        $customer = User::query()
            ->where(function ($q) use ($cleanCust, $asciiCust) {
                $q->where('name', 'LIKE', "%{$cleanCust}%")
                    ->orWhere('shop_name', 'LIKE', "%{$cleanCust}%")
                    ->orWhere('customer_code', 'LIKE', "%{$cleanCust}%")
                    ->orWhere('phone', 'LIKE', "%{$cleanCust}%");
                if ($asciiCust !== '') {
                    $q->orWhere('name', 'LIKE', "%{$asciiCust}%")
                        ->orWhere('shop_name', 'LIKE', "%{$asciiCust}%");
                }
            })
            ->first();

        if ($customer) {
            $orders = Order::query()
                ->with('items:id,order_id,product_name,quantity')
                ->where('user_id', $customer->id)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->whereNotIn('status', [Order::STATUS_CANCELLED])
                ->orderByDesc('id')
                ->get();
            $custDisplay = trim((string) ($customer->shop_name ?: $customer->name));
            $custPhone = $customer->phone;
            $custCode = $customer->customer_code ?: ('KH-'.$customer->id);
        } else {
            $orders = Order::query()
                ->with('items:id,order_id,product_name,quantity')
                ->where(function ($q) use ($cleanCust, $asciiCust) {
                    $q->where('couple_name', 'LIKE', "%{$cleanCust}%");
                    if ($asciiCust !== '') {
                        $q->orWhere('couple_name', 'LIKE', "%{$asciiCust}%");
                    }
                })
                ->whereBetween('created_at', [$startDate, $endDate])
                ->whereNotIn('status', [Order::STATUS_CANCELLED])
                ->orderByDesc('id')
                ->get();
            $custDisplay = $cleanCust;
            $custPhone = '';
            $custCode = '';
        }

        $totalOrders = $orders->count();
        $totalAmount = (float) $orders->sum('total_amount');

        $statusLabels = [
            'created' => 'Chờ xử lý',
            'pending' => 'Chờ in',
            'printing' => 'Đang in',
            'printed' => 'Đã in',
            'in_production' => 'Đang sản xuất',
            'produced' => 'Đã sản xuất',
            'delivering' => 'Đang giao',
            'delivered' => 'Đã giao',
            'completed' => 'Hoàn thành',
        ];

        $statusCounts = [];
        foreach ($orders as $o) {
            $label = $statusLabels[$o->status] ?? $o->status;
            $statusCounts[$label] = ($statusCounts[$label] ?? 0) + 1;
        }

        $orderRows = $orders->map(function ($o) use ($statusLabels) {
            $itemsSummary = $o->items->map(fn ($it) => $it->product_name.' × '.$it->quantity)->take(3)->implode(', ');

            return [
                'id' => $o->id,
                'code' => $o->code,
                'couple_name' => $o->couple_name,
                'total_amount' => (float) $o->total_amount,
                'total_amount_formatted' => number_format((float) $o->total_amount, 0, ',', '.').' đ',
                'status' => $o->status,
                'status_label' => $statusLabels[$o->status] ?? $o->status,
                'created_at' => Carbon::parse($o->created_at)->format('H:i d/m/Y'),
                'items_count' => $o->items->sum('quantity'),
                'items_summary' => $itemsSummary,
            ];
        })->values()->all();

        return [
            'status' => true,
            'message' => "Khách hàng {$custDisplay} có {$totalOrders} đơn hàng trong {$periodLabel}.",
            'result' => [
                'domain' => 'data_query',
                'query_type' => 'customer_orders',
                'raw_command' => $rawCommand,
                'summary' => 'TRA CỨU ĐƠN HÀNG: '.mb_strtoupper($custDisplay, 'UTF-8').' TRONG '.mb_strtoupper($periodLabel, 'UTF-8'),
                'period_label' => $periodLabel,
                'customer_display' => $custDisplay,
                'customer_phone' => $custPhone,
                'customer_code' => $custCode,
                'total_orders' => $totalOrders,
                'total_amount' => $totalAmount,
                'total_amount_formatted' => number_format($totalAmount, 0, ',', '.').' đ',
                'status_counts' => $statusCounts,
                'orders' => $orderRows,
            ],
        ];
    }

    /**
     * NHÓM 5: Kiểm tra đơn hàng trực tiếp ngay tại mục Điều Khiển (Hỗ trợ câu tự nhiên, khoảng ngày/tháng, và tên đơn hàng unaccented).
     */
    private function previewOrderInspect(string $rawCommand, string $ascii): array
    {
        $searchArg = trim($rawCommand);
        if ($searchArg === '') {
            return [
                'status' => false,
                'message' => 'Anh vui lòng nói hoặc nhập kèm mã đơn hàng (VD: 2603D7), tên đơn hàng hoặc tên khách hàng cần kiểm tra.',
            ];
        }

        $subReq = Request::create('/api/admin/orders/quick-status-search', 'GET', [
            'q' => $searchArg,
        ]);
        $subReq->setUserResolver(fn () => Auth::user());

        /** @var SystemAlertController $alertCtrl */
        $alertCtrl = app(SystemAlertController::class);
        $res = $alertCtrl->quickOrderStatusSearch($subReq);
        $payload = $res->getData(true);

        if (empty($payload['success'])) {
            return [
                'status' => false,
                'message' => $payload['message'] ?? "Không tìm thấy đơn hàng nào khớp với \"{$searchArg}\".",
            ];
        }

        $orders = $payload['orders'] ?? [];
        $parsed = $payload['parsed'] ?? [];
        $dateLabel = $parsed['date_label'] ?? null;
        $orderNameQuery = $parsed['order_name_query'] ?? '';
        $customerKeywords = $parsed['customer_keywords'] ?? '';
        $codeToken = $parsed['code_token'] ?? '';

        $summaryParts = [];
        if ($orderNameQuery !== '') {
            $summaryParts[] = 'TÊN ĐƠN: '.mb_strtoupper($orderNameQuery, 'UTF-8');
        }
        if ($customerKeywords !== '' && $customerKeywords !== $orderNameQuery) {
            $summaryParts[] = 'KHÁCH: '.mb_strtoupper($customerKeywords, 'UTF-8');
        }
        if ($codeToken !== '') {
            $summaryParts[] = 'MÃ: #'.$codeToken;
        }
        if ($dateLabel) {
            $summaryParts[] = mb_strtoupper($dateLabel, 'UTF-8');
        }

        $summaryText = ! empty($summaryParts)
            ? 'KIỂM TRA ĐƠN HÀNG: '.implode(' • ', $summaryParts)
            : 'KIỂM TRA ĐƠN HÀNG: '.mb_strtoupper($searchArg, 'UTF-8');

        return [
            'status' => true,
            'message' => count($orders) > 0
                ? 'Tìm thấy '.count($orders).' đơn hàng khớp với yêu cầu.'
                : 'Không tìm thấy đơn hàng nào khớp với yêu cầu.',
            'result' => [
                'domain' => 'order_inspect',
                'raw_command' => $rawCommand,
                'search_query' => $searchArg,
                'summary' => $summaryText,
                'orders' => $orders,
            ],
        ];
    }

    /**
     * NHÓM 4: Báo gấp đơn hàng bất kỳ & Cứu hộ đơn hàng (Mở khóa thanh toán, Xác nhận hộ, Gửi lại ảnh, Đẩy lên đầu, Ghi chú ra quầy).
     */
    private function previewOrderAction(string $rawCommand, string $ascii): array
    {
        // Kiểm tra xem có phải lệnh In ghi chú ra máy POS-80 tại Quầy không
        $stripped = $this->stripAccentsKeepCase($rawCommand);
        if (preg_match('/^(?:\s*)(?:in\s*ghi\s*chu\s*(?:ra|cho)?\s*quay|ghi\s*chu\s*(?:ra|cho)?\s*quay|dan\s*quay|nhac\s*quay|bao\s*quay)\b[\s:,-]*(.*)$/iu', $stripped, $cnMatch, PREG_OFFSET_CAPTURE)) {
            $offset = (int) ($cnMatch[1][1] ?? mb_strlen($stripped, 'UTF-8'));
            $noteContent = trim(mb_substr($rawCommand, $offset, null, 'UTF-8'));

            return [
                'status' => true,
                'message' => 'Xem trước nội dung phiếu in nhiệt POS-80 gửi xuống Quầy.',
                'result' => [
                    'domain' => 'order_action',
                    'sub_action' => 'counter_note',
                    'raw_command' => $rawCommand,
                    'summary' => 'IN GHI CHÚ RA MÁY POS-80 TẠI QUẦY',
                    'counter_note' => $noteContent,
                    'matched_orders' => [],
                ],
            ];
        }

        $subAction = 'rush_on';
        $actionLabel = 'BÁO GẤP ĐƠN HÀNG';
        $targetDept = null;

        if (preg_match('/\b(bo\s*gap|tat\s*gap|huy\s*gap|bo\s*uu\s*tien\s*gap)\b/i', $ascii)) {
            $subAction = 'rush_off';
            $actionLabel = 'BỎ BÁO GẤP ĐƠN HÀNG';
        } elseif (preg_match('/\b(day\s*len\s*dau|dua\s*len\s*dau|len\s*dau\s*ban\s*in)\b/i', $ascii)) {
            $subAction = 'move_top';
            $actionLabel = 'ĐẨY ĐƠN LÊN ĐẦU BÀN IN & BÁO GẤP';
        } elseif (preg_match('/\b(duyet\s*thanh\s*toan|da\s*nhan\s*tien|mo\s*khoa\s*thanh\s*toan)\b/i', $ascii)) {
            $subAction = 'confirm_payment';
            $actionLabel = 'XÁC NHẬN ĐÃ NHẬN TIỀN (MỞ KHÓA SẢN XUẤT)';
        } elseif (preg_match('/\b(gui\s*lai\s*anh|day\s*lai\s*anh|chay\s*lai\s*anh)\b/i', $ascii)) {
            $subAction = 'resend_compose';
            $actionLabel = 'GỬI LẠI ẢNH ĐƠN HÀNG XUỐNG XƯỞNG';
        } elseif (preg_match('/\b(giuc\s*xuong|nhac\s*xuong|nhac\s*bo\s*phan|giuc\s*bo\s*phan)\b/i', $ascii)) {
            $subAction = 'remind_department';
            if (preg_match('/\b(khung\s*t|bo\s*t)\b/i', $ascii)) {
                $targetDept = 'khung_t';
                $actionLabel = 'NHẮC GIỤC BỘ PHẬN KHUNG T';
            } elseif (preg_match('/\b(album)\b/i', $ascii)) {
                $targetDept = 'album';
                $actionLabel = 'NHẮC GIỤC BỘ PHẬN ALBUM';
            } else {
                $targetDept = 'go';
                $actionLabel = 'NHẮC GIỤC BỘ PHẬN XƯỞNG GỖ';
            }
        }

        // Bóc tách mã đơn hoặc tên khách hàng
        $orders = $this->findOrdersFromCommand($rawCommand, $ascii, $subAction);

        if (empty($orders)) {
            return [
                'status' => false,
                'message' => 'Không tìm thấy đơn hàng nào khớp với câu lệnh. Anh vui lòng nói/gõ kèm mã đơn (VD: 2603D7) hoặc tên khách hàng.',
            ];
        }

        return [
            'status' => true,
            'message' => 'Đã tìm thấy '.count($orders).' đơn hàng để thực hiện: '.$actionLabel,
            'result' => [
                'domain' => 'order_action',
                'sub_action' => $subAction,
                'target_department' => $targetDept,
                'raw_command' => $rawCommand,
                'summary' => $actionLabel.' ('.count($orders).' đơn)',
                'matched_orders' => $orders,
            ],
        ];
    }

    private function findOrdersFromCommand(string $rawCommand, string $ascii, string $subAction): array
    {
        $codes = [];
        if (preg_match_all('/\b(26\d{2}[a-z0-9]{2,5})\b/i', $ascii, $m)) {
            foreach ($m[1] as $c) {
                $codes[] = strtoupper($c);
            }
        }

        $query = Order::query()
            ->with('user:id,name,shop_name,phone')
            ->whereNotNull('code');

        if (! empty($codes)) {
            $query->where(function ($q) use ($codes) {
                foreach ($codes as $c) {
                    $q->orWhere('code', $c)->orWhere('code', 'LIKE', "%{$c}%");
                    $iy = strtr($c, ['I' => 'Y', 'Y' => 'I']);
                    if ($iy !== $c) {
                        $q->orWhere('code', 'LIKE', "%{$iy}%");
                    }
                }
            });
        } else {
            // Tìm theo mã ngắn 4 ký tự hoặc tên khách hàng
            $cleaned = preg_replace(
                '/\b(bao\s*gap|uu\s*tien\s*gap|huy\s*gap|bo\s*gap|tat\s*gap|gap\s*don|day\s*len\s*dau|dua\s*len\s*dau|cho\s*len\s*dau|len\s*dau\s*ban\s*in|dau\s*ban\s*in|giuc\s*xuong\s*go|giuc\s*xuong|nhac\s*xuong|nhac\s*bo\s*phan|duyet\s*thanh\s*toan|da\s*nhan\s*tien|mo\s*khoa\s*thanh\s*toan|gui\s*lai\s*anh|day\s*lai\s*anh|xuong\s*go|khung\s*t|album|tat\s*ca\s*don|toan\s*bo\s*don|don\s*hang|hom\s*nay|cua\s*khach\s*hang|cua\s*khach|khach\s*hang|khach|cho\s*don|ma\s*don|don)\b/i',
                ' ',
                $ascii
            );
            $cleaned = trim((string) preg_replace('/\s+/', ' ', (string) $cleaned));

            if ($cleaned === '') {
                if ($subAction === 'confirm_payment') {
                    $query->where('payment_required_before_production', 1)
                        ->where(function ($q) {
                            $q->where('payment_confirmed', 0)->orWhereNull('payment_confirmed');
                        })
                        ->where('status', '!=', Order::STATUS_CANCELLED);
                } else {
                    return [];
                }
            } elseif (preg_match('/^[a-z0-9]{3,6}$/i', $cleaned) && preg_match('/\d/', $cleaned)) {
                $token = strtoupper($cleaned);
                $query->where('code', 'LIKE', "%{$token}%");
            } else {
                if (preg_match('/\bhom\s*nay\b/i', $ascii)) {
                    $query->whereDate('created_at', Carbon::today());
                } else {
                    $query->where('created_at', '>=', Carbon::now()->subDays(30));
                }
                $kw = $cleaned;
                $matchedUserIds = User::query()
                    ->where('is_staff', User::IS_USER)
                    ->get(['id', 'name', 'shop_name', 'phone', 'customer_code'])
                    ->filter(function (User $u) use ($kw) {
                        $hay = $this->toSafeAsciiLower($u->shop_name.' '.$u->name.' '.$u->phone.' '.$u->customer_code);

                        return str_contains($hay, $kw);
                    })
                    ->pluck('id')
                    ->all();

                $query->where(function ($q) use ($matchedUserIds, $kw) {
                    if (! empty($matchedUserIds)) {
                        $q->orWhereIn('user_id', $matchedUserIds);
                    }
                    $q->orWhere('couple_name', 'LIKE', "%{$kw}%")
                        ->orWhere('code', 'LIKE', "%{$kw}%");
                });
            }
        }

        return $query->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(function (Order $o) use ($subAction) {
                $u = $o->user;

                return [
                    'id' => $o->id,
                    'code' => $o->code,
                    'customer_display' => trim((string) ($u?->shop_name ?: $u?->name ?: $o->couple_name ?: 'Khách lẻ')),
                    'status' => $o->status,
                    'rush' => (bool) $o->rush,
                    'target_rush' => $subAction === 'rush_off' ? false : ($subAction === 'rush_on' || $subAction === 'move_top' ? true : (bool) $o->rush),
                    'awaiting_payment' => $o->isAwaitingPayment(),
                    'total' => (float) ($o->total_amount ?? 0),
                    'created_at' => $o->created_at ? Carbon::parse($o->created_at)->format('H:i d/m/Y') : '',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * NHÓM 1: Điều khiển Khách hàng (Chuyển chế độ Hoạt động / Chưa kích hoạt / Vô hiệu hóa, Chờ thanh toán, % Giá, Ưu tiên).
     */
    private function previewCustomer(string $rawCommand, string $ascii): array
    {
        // 1. Nhận diện thay đổi Trạng thái (active | pending | inactive)
        $targetStatus = null;
        if (preg_match('/\b(chua\s*kich\s*hoat|cho\s*kich\s*hoat|cho\s*xac\s*thuc|pending)\b/i', $ascii)) {
            $targetStatus = User::PENDING; // 'pending' -> Chưa kích hoạt / Chờ kích hoạt
        } elseif (preg_match('/\b(vo\s*hieu\s*hoa|khoa\s*khach|khoa\s*tai\s*khoan|ngung\s*hoat\s*dong|cam\s*khach|inactive|banned)\b/i', $ascii)) {
            $targetStatus = User::INACTIVE; // 'inactive' -> Vô hiệu hóa
        } elseif (preg_match('/\b(sang\s*hoat\s*dong|mo\s*hoat\s*dong|kich\s*hoat\s*lai|mo\s*khoa|mo\s*lai|kich\s*hoat|active)\b/i', $ascii)) {
            $targetStatus = User::ACTIVE; // 'active' -> Hoạt động
        }

        // 2. Nhận diện chế độ Chờ thanh toán trước khi sản xuất (payment_before_production)
        $targetPaymentBefore = null;
        if (preg_match('/\b(tat\s*cho\s*thanh\s*toan|bo\s*cho\s*thanh\s*toan|khong\s*cho\s*thanh\s*toan|tat\s*thanh\s*toan\s*truoc|tra\s*sau)\b/i', $ascii)) {
            $targetPaymentBefore = false;
        } elseif (preg_match('/\b(cho\s*thanh\s*toan|thanh\s*toan\s*truoc|thu\s*tien\s*truoc| phai\s*thanh\s*toan)\b/i', $ascii)) {
            $targetPaymentBefore = true;
        }

        // 3. Nhận diện % điều chỉnh giá (price_adjustment: +20%, -15%, về 0%)
        $targetPriceAdjust = null;
        if (preg_match('/\b(ve\s*0\s*%|gia\s*goc|gia\s*mac\s*dinh|bo\s*chiet\s*khau|0\s*%)\b/i', $ascii)) {
            $targetPriceAdjust = 0.0;
        } elseif (preg_match('/(?:(giam|chiet\s*khau|tru|tang|cong)\s*(?:gia\s*)?)?([+-]?\d+(?:[\.,]\d+)?)\s*%/i', $ascii, $pm)) {
            $dirWord = strtolower(trim((string) ($pm[1] ?? '')));
            $numVal = (float) str_replace(',', '.', $pm[2]);
            if (in_array($dirWord, ['giam', 'chiet khau', 'tru'], true) && $numVal > 0) {
                $numVal = -$numVal;
            }
            $targetPriceAdjust = CustomerPolicy::normalizePercent($numVal);
        }

        // 4. Nhận diện Khách hàng Ưu tiên (trước 17h / sau 17h)
        $targetPriority = null;
        if (preg_match('/\b(tat\s*uu\s*tien|bo\s*uu\s*tien|xoa\s*uu\s*tien)\b/i', $ascii)) {
            $targetPriority = 'off';
        } elseif (preg_match('/\b(uu\s*tien\s*sau\s*17h|uu\s*tien\s*ca\s*sau\s*17h|sau\s*17h)\b/i', $ascii)) {
            $targetPriority = 'after_17h';
        } elseif (preg_match('/\b(uu\s*tien\s*truoc\s*17h|khach\s*uu\s*tien|bat\s*uu\s*tien|o\s*xanh)\b/i', $ascii)) {
            $targetPriority = 'before_17h';
        }

        // 5. Trích xuất tên / mã / SĐT khách hàng cần tìm
        $searchKw = $this->extractCustomerKeyword($ascii);

        $allCustomers = User::query()
            ->where('is_staff', User::IS_USER)
            ->whereNull('parent_user_id')
            ->orderByDesc('id')
            ->get([
                'id', 'name', 'shop_name', 'phone', 'email', 'customer_code',
                'status', 'price_adjustment', 'payment_before_production',
                'is_priority_customer', 'is_priority_after_cutoff',
            ]);

        $matched = [];
        foreach ($allCustomers as $c) {
            if ($searchKw === '') {
                continue;
            }
            $shopAscii = $this->toSafeAsciiLower((string) $c->shop_name);
            $nameAscii = $this->toSafeAsciiLower((string) $c->name);
            $codeAscii = $this->toSafeAsciiLower((string) $c->customer_code);
            $phoneStr = preg_replace('/\D+/', '', (string) $c->phone);

            $score = 0;
            if ($shopAscii === $searchKw || $nameAscii === $searchKw || ($codeAscii !== '' && $codeAscii === $searchKw)) {
                $score = 100;
            } elseif ($phoneStr !== '' && strlen($searchKw) >= 4 && str_contains($phoneStr, $searchKw)) {
                $score = 95;
            } elseif ($shopAscii !== '' && str_contains($shopAscii, $searchKw)) {
                $score = 85;
            } elseif ($nameAscii !== '' && str_contains($nameAscii, $searchKw)) {
                $score = 80;
            } else {
                $tokens = array_filter(explode(' ', $searchKw), fn ($t) => strlen($t) >= 2);
                if (! empty($tokens)) {
                    $allHit = true;
                    foreach ($tokens as $tk) {
                        if (! str_contains($shopAscii.' '.$nameAscii.' '.$codeAscii, $tk)) {
                            $allHit = false;
                            break;
                        }
                    }
                    if ($allHit) {
                        $score = 70;
                    }
                }
            }

            if ($score > 0) {
                $curStatus = (string) ($c->status ?: User::ACTIVE);
                $curPay = (bool) $c->payment_before_production;
                $curPrice = CustomerPolicy::normalizePercent($c->price_adjustment);
                $curPri = (bool) $c->is_priority_customer;
                $curPriAfter = (bool) $c->is_priority_after_cutoff;

                $newStatus = $targetStatus !== null ? $targetStatus : $curStatus;
                $newPay = $targetPaymentBefore !== null ? $targetPaymentBefore : $curPay;
                $newPrice = $targetPriceAdjust !== null ? $targetPriceAdjust : $curPrice;
                $newPri = $targetPriority === 'off' ? false : ($targetPriority !== null ? true : $curPri);
                $newPriAfter = $targetPriority === 'after_17h' ? true : ($targetPriority === 'before_17h' || $targetPriority === 'off' ? false : $curPriAfter);

                $matched[] = [
                    'score' => $score,
                    'id' => $c->id,
                    'customer_code' => $c->customer_code,
                    'shop_name' => $c->shop_name,
                    'name' => $c->name,
                    'display_name' => trim((string) ($c->shop_name ?: $c->name)),
                    'phone' => $c->phone,
                    'current_status' => $curStatus,
                    'target_status' => $newStatus,
                    'current_payment_before_production' => $curPay,
                    'target_payment_before_production' => $newPay,
                    'current_price_adjustment' => $curPrice,
                    'target_price_adjustment' => $newPrice,
                    'current_priority' => $curPri,
                    'current_priority_after_cutoff' => $curPriAfter,
                    'target_priority' => $newPri,
                    'target_priority_after_cutoff' => $newPriAfter,
                ];
            }
        }

        usort($matched, fn ($a, $b) => $b['score'] <=> $a['score']);
        $matched = array_slice($matched, 0, 15);

        if (empty($matched)) {
            return [
                'status' => false,
                'message' => $searchKw !== ''
                    ? "Không tìm thấy khách hàng nào khớp với tên/mã \"{$searchKw}\". Anh vui lòng kiểm tra lại tên shop hoặc SĐT."
                    : 'Chưa nhận diện được tên khách hàng trong câu lệnh. Ví dụ: "Đưa khách Shop A sang chờ thanh toán, tăng 20%".',
            ];
        }

        $summaryParts = ['ĐIỀU KHIỂN KHÁCH HÀNG'];
        if ($targetStatus !== null) {
            $summaryParts[] = 'Trạng thái → '.$this->statusLabel($targetStatus);
        }
        if ($targetPaymentBefore !== null) {
            $summaryParts[] = 'Chờ thanh toán → '.($targetPaymentBefore ? 'BẬT (Thu tiền trước)' : 'TẮT');
        }
        if ($targetPriceAdjust !== null) {
            $summaryParts[] = 'Điều chỉnh giá → '.($targetPriceAdjust > 0 ? "+{$targetPriceAdjust}%" : "{$targetPriceAdjust}%");
        }
        if ($targetPriority !== null) {
            $summaryParts[] = 'Ưu tiên → '.$targetPriority;
        }

        return [
            'status' => true,
            'message' => 'Đã tìm thấy '.count($matched).' khách hàng khớp yêu cầu (Chế độ Xem trước — Anh có thể chỉnh trực tiếp trên bảng trước khi bấm Xác nhận).',
            'result' => [
                'domain' => 'customer',
                'raw_command' => $rawCommand,
                'search_keyword' => $searchKw,
                'summary' => implode(' • ', $summaryParts),
                'matched_customers' => $matched,
            ],
        ];
    }

    private function extractCustomerKeyword(string $ascii): string
    {
        $s = $ascii;
        // Xóa cụm phần trăm
        $s = preg_replace('/(?:giam|chiet\s*khau|tru|tang|cong)?\s*(?:gia\s*)?[+-]?\d+(?:[\.,]\d+)?\s*%/i', ' ', (string) $s);
        // Xóa các cụm từ điều khiển trạng thái & chính sách
        $removePhrases = [
            'chuyen che do tu hoat dong sang chua kich hoat',
            'chuyen che do tu chua kich hoat sang hoat dong',
            'chuyen che do',
            'tu hoat dong sang',
            'sang che do',
            'dua khach hang',
            'dua khach',
            'chuyen khach hang',
            'chuyen khach',
            'chinh khach hang',
            'chinh khach',
            'cho khach hang',
            'cho khach',
            'cua khach hang',
            'cua khach',
            'khach hang',
            'khach',
            'chua kich hoat',
            'cho kich hoat',
            'cho xac thuc',
            'vo hieu hoa',
            'ngung hoat dong',
            'khoa tai khoan',
            'mo hoat dong',
            'kich hoat lai',
            'sang hoat dong',
            'hoat dong',
            'cho thanh toan truoc khi san xuat',
            'tat cho thanh toan',
            'bo cho thanh toan',
            'cho thanh toan',
            'thanh toan truoc',
            'thu tien truoc',
            'uu tien truoc 17h',
            'uu tien sau 17h',
            'tat uu tien',
            'bo uu tien',
            'bat uu tien',
            'o xanh',
            've gia goc',
            'gia goc',
            'tang gia',
            'giam gia',
            'chiet khau',
            'khoa',
            'mo lai',
            'sang',
            'thanh',
            'va',
        ];

        foreach ($removePhrases as $phrase) {
            $s = preg_replace('/\b'.preg_quote($phrase, '/').'\b/i', ' ', (string) $s);
        }

        $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', (string) $s);
        $s = trim((string) preg_replace('/\s+/', ' ', (string) $s));

        return $s;
    }

    /**
     * NHÓM 3: Thay đổi các tài khoản trong trang Admin (/admin/user - is_staff = 'staff').
     */
    private function previewAdminUser(string $rawCommand, string $ascii): array
    {
        $roles = Role::query()->orderBy('id')->get(['id', 'name', 'description']);
        $roleList = $roles->map(fn ($r) => [
            'id' => $r->id,
            'name' => $r->name,
            'label' => $r->description ?: $r->name,
        ])->values()->all();

        $targetStatus = null;
        if (preg_match('/\b(vo\s*hieu\s*hoa|khoa|tat|ngung\s*hoat\s*dong|inactive)\b/i', $ascii)) {
            $targetStatus = User::INACTIVE;
        } elseif (preg_match('/\b(cho\s*duyet|chua\s*kich\s*hoat|pending)\b/i', $ascii)) {
            $targetStatus = User::PENDING;
        } elseif (preg_match('/\b(mo\s*khoa|mo\s*lai|kich\s*hoat|hoat\s*dong|active)\b/i', $ascii)) {
            $targetStatus = User::ACTIVE;
        }

        $targetRole = null;
        foreach ($roles as $roleObj) {
            $rName = strtolower((string) $roleObj->name);
            $rDescAscii = $this->toSafeAsciiLower((string) $roleObj->description);
            if (preg_match('/\b(?:sang\s*quyen|sang\s*vai\s*tro|quyen|vai\s*tro|thanh|lam)\s+'.preg_quote($rName, '/').'\b/i', $ascii)
                || ($rDescAscii !== '' && str_contains($ascii, 'sang '.$rDescAscii))) {
                $targetRole = $roleObj->name;
                break;
            }
        }

        $targetPassword = null;
        if (preg_match('/\b(?:mat\s*khau|pass|password)\s*(?:moi\s*)?(?:la|thanh|:)?\s*([a-zA-Z0-9@#$%^&*_.-]{6,32})\b/i', $this->stripAccentsKeepCase($rawCommand), $pwMatch)) {
            $candidatePw = trim($pwMatch[1]);
            if (! in_array(strtolower($candidatePw), ['admin', 'tai', 'khoan', 'nhan', 'vien'], true)) {
                $targetPassword = $candidatePw;
            }
        }

        // Lọc từ khóa tên nhân viên
        $staffKw = $ascii;
        if ($targetPassword !== null) {
            $staffKw = str_ireplace(strtolower($targetPassword), ' ', $staffKw);
        }
        $staffRemove = [
            'thay doi cac tai khoan trong trang admin',
            'thay doi tai khoan trong trang admin',
            'tai khoan trong trang admin',
            'tai khoan admin',
            'trang admin',
            'tai khoan nhan vien',
            'nhan vien',
            'quan tri vien',
            'tai khoan',
            'doi mat khau',
            'mat khau',
            'password',
            'pass',
            'vo hieu hoa',
            'chua kich hoat',
            'hoat dong',
            'kich hoat',
            'mo khoa',
            'khoa',
            'doi quyen',
            'cap quyen',
            'vai tro',
            'quyen',
            'sang',
            'thanh',
            'cua',
            'cho',
        ];
        foreach ($staffRemove as $rem) {
            $staffKw = preg_replace('/\b'.preg_quote($rem, '/').'\b/i', ' ', (string) $staffKw);
        }
        foreach ($roles as $rObj) {
            $staffKw = preg_replace('/\b'.preg_quote(strtolower($rObj->name), '/').'\b/i', ' ', (string) $staffKw);
        }
        $staffKw = trim((string) preg_replace('/\s+/', ' ', (string) $staffKw));

        $staffUsers = User::with('roles')
            ->where('is_staff', User::IS_STAFF)
            ->orderBy('id')
            ->get();

        $matchedStaff = [];
        foreach ($staffUsers as $su) {
            $curRole = (string) ($su->roles->first()?->name ?? 'admin');
            $curRoleLabel = (string) ($su->roles->first()?->description ?: $curRole);
            $hay = $this->toSafeAsciiLower($su->name.' '.$su->username.' '.$su->email.' '.$su->phone.' '.$curRole.' '.$curRoleLabel);

            if ($staffKw !== '' && ! str_contains($hay, $staffKw)) {
                continue;
            }

            $matchedStaff[] = [
                'id' => $su->id,
                'username' => $su->username,
                'name' => $su->name,
                'email' => $su->email,
                'phone' => $su->phone,
                'current_status' => (string) ($su->status ?: User::ACTIVE),
                'target_status' => $targetStatus !== null ? $targetStatus : (string) ($su->status ?: User::ACTIVE),
                'current_role' => $curRole,
                'current_role_label' => $curRoleLabel,
                'target_role' => $targetRole !== null ? $targetRole : $curRole,
                'new_password' => $targetPassword ?? '',
            ];
        }

        if (empty($matchedStaff)) {
            // Nếu không khớp từ khóa cụ thể thì trả về toàn bộ danh sách tài khoản Admin để Super-Admin chọn nhanh trên bảng
            foreach ($staffUsers as $su) {
                $curRole = (string) ($su->roles->first()?->name ?? 'admin');
                $curRoleLabel = (string) ($su->roles->first()?->description ?: $curRole);
                $matchedStaff[] = [
                    'id' => $su->id,
                    'username' => $su->username,
                    'name' => $su->name,
                    'email' => $su->email,
                    'phone' => $su->phone,
                    'current_status' => (string) ($su->status ?: User::ACTIVE),
                    'target_status' => (string) ($su->status ?: User::ACTIVE),
                    'current_role' => $curRole,
                    'current_role_label' => $curRoleLabel,
                    'target_role' => $curRole,
                    'new_password' => '',
                ];
            }
        }

        return [
            'status' => true,
            'message' => 'Đã tải bảng điều khiển Tài khoản Admin ('.count($matchedStaff).' tài khoản). Anh có thể sửa Trạng thái, Vai trò, Mật khẩu mới rồi bấm Xác nhận.',
            'result' => [
                'domain' => 'admin_user',
                'raw_command' => $rawCommand,
                'summary' => 'THAY ĐỔI TÀI KHOẢN TRONG TRANG ADMIN',
                'roles' => $roleList,
                'matched_staff' => $matchedStaff,
            ],
        ];
    }

    /**
     * BƯỚC 2: Thực thi thay đổi sau khi Super Admin bấm [Xác nhận thực hiện].
     */
    public function execute(Request $request): array
    {
        $domain = strtolower(trim((string) $request->input('domain', '')));
        $rawCommand = trim((string) $request->input('command', 'Thao tác tại Trung tâm Điều Khiển'));

        return match ($domain) {
            'data_query' => [
                'status' => true,
                'message' => 'Lệnh tra cứu thông tin xem trước thành công.',
                'result' => [],
            ],
            'customer' => $this->executeCustomer($request, $rawCommand),
            'admin_user' => $this->executeAdminUser($request, $rawCommand),
            'order_action' => $this->executeOrderAction($request, $rawCommand),
            'self_heal' => $this->selfHeal($request),
            default => [
                'status' => false,
                'message' => "Không hỗ trợ thực thi domain: {$domain}",
            ],
        };
    }

    private function executeCustomer(Request $request, string $rawCommand): array
    {
        $items = (array) $request->input('customers', []);
        if (empty($items)) {
            return [
                'status' => false,
                'message' => 'Không có khách hàng nào được chọn để cập nhật.',
            ];
        }

        DB::beginTransaction();
        try {
            $snapshots = [];
            $summaryChanges = [];

            foreach ($items as $item) {
                $id = (int) ($item['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                /** @var User|null $customer */
                $customer = User::query()->where('is_staff', User::IS_USER)->find($id);
                if (! $customer) {
                    continue;
                }

                $before = [
                    'status' => (string) ($customer->status ?: User::ACTIVE),
                    'payment_before_production' => (bool) $customer->payment_before_production,
                    'price_adjustment' => CustomerPolicy::normalizePercent($customer->price_adjustment),
                    'is_priority_customer' => (bool) $customer->is_priority_customer,
                    'is_priority_after_cutoff' => (bool) $customer->is_priority_after_cutoff,
                ];

                $after = [
                    'status' => (string) ($item['target_status'] ?? $before['status']),
                    'payment_before_production' => filter_var($item['target_payment_before_production'] ?? $before['payment_before_production'], FILTER_VALIDATE_BOOLEAN),
                    'price_adjustment' => CustomerPolicy::normalizePercent($item['target_price_adjustment'] ?? $before['price_adjustment']),
                    'is_priority_customer' => filter_var($item['target_priority'] ?? $before['is_priority_customer'], FILTER_VALIDATE_BOOLEAN),
                    'is_priority_after_cutoff' => filter_var($item['target_priority_after_cutoff'] ?? $before['is_priority_after_cutoff'], FILTER_VALIDATE_BOOLEAN),
                ];

                $customer->forceFill($after)->save();

                $displayName = trim((string) ($customer->shop_name ?: $customer->name));
                $diffParts = [];
                if ($before['status'] !== $after['status']) {
                    $diffParts[] = 'Trạng thái: '.$this->statusLabel($before['status']).' → '.$this->statusLabel($after['status']);
                }
                if ($before['payment_before_production'] !== $after['payment_before_production']) {
                    $diffParts[] = 'Chờ TT: '.($before['payment_before_production'] ? 'Bật' : 'Tắt').' → '.($after['payment_before_production'] ? 'Bật' : 'Tắt');
                }
                if ($before['price_adjustment'] !== $after['price_adjustment']) {
                    $diffParts[] = 'Giá: '.$before['price_adjustment'].'% → '.$after['price_adjustment'].'%';
                }
                if ($before['is_priority_customer'] !== $after['is_priority_customer'] || $before['is_priority_after_cutoff'] !== $after['is_priority_after_cutoff']) {
                    $diffParts[] = 'Ưu tiên: Đã cập nhật';
                }

                $snapshots[] = [
                    'id' => $customer->id,
                    'display_name' => $displayName,
                    'before' => $before,
                    'after' => $after,
                ];

                $summaryChanges[] = $displayName.(! empty($diffParts) ? ' ('.implode(', ', $diffParts).')' : '');
            }

            DB::commit();

            $historyEntry = $this->saveHistory([
                'domain' => 'customer',
                'command' => $rawCommand,
                'summary' => 'Cập nhật khách hàng: '.implode('; ', $summaryChanges),
                'snapshots' => $snapshots,
            ]);

            return [
                'status' => true,
                'message' => 'Đã cập nhật thành công '.count($snapshots).' khách hàng: '.implode('; ', $summaryChanges),
                'result' => [
                    'last_action' => $historyEntry,
                    'history' => array_slice($this->loadHistory(), 0, 10),
                ],
            ];
        } catch (Throwable $e) {
            DB::rollBack();

            return [
                'status' => false,
                'message' => 'Lỗi cập nhật khách hàng: '.$e->getMessage(),
            ];
        }
    }

    private function executeAdminUser(Request $request, string $rawCommand): array
    {
        $items = (array) $request->input('staff', []);
        if (empty($items)) {
            return [
                'status' => false,
                'message' => 'Không có tài khoản Admin nào được chọn để cập nhật.',
            ];
        }

        $authId = (int) Auth::id();
        DB::beginTransaction();
        try {
            $snapshots = [];
            $summaryChanges = [];

            foreach ($items as $item) {
                $id = (int) ($item['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                /** @var User|null $staff */
                $staff = User::with('roles')->where('is_staff', User::IS_STAFF)->find($id);
                if (! $staff) {
                    continue;
                }

                $curStatus = (string) ($staff->status ?: User::ACTIVE);
                $curRole = (string) ($staff->roles->first()?->name ?? 'admin');

                $newStatus = (string) ($item['target_status'] ?? $curStatus);
                $newRole = (string) ($item['target_role'] ?? $curRole);
                $newPassword = trim((string) ($item['new_password'] ?? ''));
                $newName = trim((string) ($item['name'] ?? $staff->name));
                $newPhone = trim((string) ($item['phone'] ?? $staff->phone));

                // Bảo vệ: Không cho phép tự khóa hoặc tự hạ quyền super-admin của chính tài khoản đang đăng nhập
                if ($staff->id === $authId) {
                    if ($newStatus !== User::ACTIVE) {
                        return [
                            'status' => false,
                            'message' => 'An toàn hệ thống: Không thể tự khóa chính tài khoản Super Admin đang đăng nhập!',
                        ];
                    }
                    if ($curRole === 'super-admin' && $newRole !== 'super-admin') {
                        return [
                            'status' => false,
                            'message' => 'An toàn hệ thống: Không thể tự gỡ quyền super-admin của chính mình!',
                        ];
                    }
                }

                $hasChange = ($curStatus !== $newStatus)
                    || ($curRole !== $newRole)
                    || ($newPassword !== '')
                    || ($newName !== (string) $staff->name)
                    || ($newPhone !== (string) $staff->phone);

                if (! $hasChange) {
                    continue;
                }

                $before = [
                    'status' => $curStatus,
                    'role' => $curRole,
                    'name' => (string) $staff->name,
                    'phone' => (string) $staff->phone,
                ];

                $updateData = [
                    'status' => $newStatus,
                    'name' => $newName,
                    'phone' => $newPhone,
                ];
                if ($newPassword !== '') {
                    $updateData['password'] = Hash::make($newPassword);
                }
                $staff->update($updateData);

                if ($curRole !== $newRole) {
                    $roleModel = Role::query()->where('name', $newRole)->first();
                    if ($roleModel) {
                        $staff->roles()->sync([$roleModel->id]);
                    }
                }

                $diffParts = [];
                if ($curStatus !== $newStatus) {
                    $diffParts[] = 'Trạng thái: '.$this->statusLabel($curStatus).' → '.$this->statusLabel($newStatus);
                }
                if ($curRole !== $newRole) {
                    $diffParts[] = "Quyền: {$curRole} → {$newRole}";
                }
                if ($newPassword !== '') {
                    $diffParts[] = 'Đã đổi mật khẩu';
                }

                $snapshots[] = [
                    'id' => $staff->id,
                    'name' => $staff->name,
                    'before' => $before,
                    'after' => [
                        'status' => $newStatus,
                        'role' => $newRole,
                        'name' => $newName,
                        'phone' => $newPhone,
                    ],
                ];
                $summaryChanges[] = $staff->name.' ('.implode(', ', $diffParts).')';
            }

            DB::commit();

            if (empty($snapshots)) {
                return [
                    'status' => true,
                    'message' => 'Không có thông số nào thay đổi trên các tài khoản Admin.',
                ];
            }

            $historyEntry = $this->saveHistory([
                'domain' => 'admin_user',
                'command' => $rawCommand,
                'summary' => 'Cập nhật tài khoản Admin: '.implode('; ', $summaryChanges),
                'snapshots' => $snapshots,
            ]);

            return [
                'status' => true,
                'message' => 'Đã cập nhật '.count($snapshots).' tài khoản Admin: '.implode('; ', $summaryChanges),
                'result' => [
                    'last_action' => $historyEntry,
                    'history' => array_slice($this->loadHistory(), 0, 10),
                ],
            ];
        } catch (Throwable $e) {
            DB::rollBack();

            return [
                'status' => false,
                'message' => 'Lỗi cập nhật tài khoản Admin: '.$e->getMessage(),
            ];
        }
    }

    private function executeOrderAction(Request $request, string $rawCommand): array
    {
        $subAction = strtolower(trim((string) $request->input('sub_action', 'rush_on')));

        // 1. In ghi chú ra máy POS-80 tại Quầy
        if ($subAction === 'counter_note') {
            $noteContent = trim((string) $request->input('counter_note', ''));
            if ($noteContent === '') {
                return ['status' => false, 'message' => 'Nội dung ghi chú gửi ra Quầy không được để trống.'];
            }
            $subReq = Request::create('/api/admin/orders/counter-note', 'POST', [
                'content' => $noteContent,
                'note' => $noteContent,
                'author' => Auth::user()?->name ?: 'Admin',
            ]);
            $subReq->setUserResolver(fn () => Auth::user());
            /** @var OrderSpecController $specCtrl */
            $specCtrl = app(OrderSpecController::class);
            $res = $specCtrl->storeCounterNote($subReq);
            $data = $res->getData(true);

            return [
                'status' => ! empty($data['success']),
                'message' => $data['message'] ?? 'Đã gửi lệnh in ghi chú ra máy POS-80 tại Quầy!',
            ];
        }

        $orderIds = collect((array) $request->input('order_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if (empty($orderIds)) {
            return ['status' => false, 'message' => 'Vui lòng chọn ít nhất 1 đơn hàng để thực hiện.'];
        }

        $orders = Order::query()->whereIn('id', $orderIds)->get();
        if ($orders->isEmpty()) {
            return ['status' => false, 'message' => 'Không tìm thấy đơn hàng trong cơ sở dữ liệu.'];
        }

        $snapshots = [];
        $processedCodes = [];

        foreach ($orders as $order) {
            if (in_array($subAction, ['rush_on', 'rush_off', 'move_top'], true)) {
                $oldRush = (bool) $order->rush;
                $oldSort = $order->sort_order;
                $newRush = $subAction !== 'rush_off';

                $order->rush = $newRush;
                $order->is_staff_rush = $newRush;
                if ($subAction === 'move_top') {
                    $minSort = (int) Order::query()->min('sort_order');
                    $order->sort_order = $minSort - 1;
                }
                $order->save();

                $snapshots[] = [
                    'id' => $order->id,
                    'code' => $order->code,
                    'before' => ['rush' => $oldRush, 'sort_order' => $oldSort],
                    'after' => ['rush' => $newRush, 'sort_order' => $order->sort_order],
                ];
                $processedCodes[] = $order->code;
            } elseif ($subAction === 'confirm_payment') {
                /** @var OrderPaymentConfirmationService $paymentSvc */
                $paymentSvc = app(OrderPaymentConfirmationService::class);
                $paymentSvc->confirm($order, Auth::user(), ['note' => 'Xác nhận nhanh từ Trung tâm Điều Khiển Super Admin']);
                $processedCodes[] = $order->code;
            } elseif ($subAction === 'resend_compose') {
                if (! $order->requiresPaymentConfirmation()) {
                    ComposeOrderImagesJob::dispatch($order);
                    $processedCodes[] = $order->code;
                }
            } elseif ($subAction === 'remind_department') {
                $dept = (string) $request->input('target_department', 'go');
                $subReq = Request::create('/api/admin/orders/remind-department', 'POST', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'department' => $dept,
                ]);
                $subReq->setUserResolver(fn () => Auth::user());
                app(SystemAlertController::class)->remindDepartment($subReq);
                $processedCodes[] = $order->code;
            }
        }

        $historyEntry = null;
        if (! empty($snapshots)) {
            $historyEntry = $this->saveHistory([
                'domain' => 'order_action',
                'command' => $rawCommand,
                'summary' => ($subAction === 'rush_off' ? 'Bỏ báo gấp đơn: ' : 'Báo gấp đơn: ').implode(', ', $processedCodes),
                'snapshots' => $snapshots,
            ]);
        }

        return [
            'status' => true,
            'message' => 'Đã thực hiện thành công cho đơn: '.implode(', ', $processedCodes),
            'result' => [
                'last_action' => $historyEntry,
                'history' => array_slice($this->loadHistory(), 0, 10),
            ],
        ];
    }

    /**
     * Hoàn tác (Undo) một thao tác trong lịch sử (hỗ trợ hoàn tác bất kỳ lệnh nào trong 10 lệnh gần nhất).
     */
    public function undo(Request $request): array
    {
        $actionId = trim((string) $request->input('action_id', ''));
        $history = $this->loadHistory();

        $targetEntry = null;
        foreach ($history as $entry) {
            if (! empty($entry['undone_at'])) {
                continue;
            }
            if ($actionId === '' || ($entry['id'] ?? '') === $actionId) {
                $targetEntry = $entry;
                break;
            }
        }

        if (! $targetEntry) {
            return [
                'status' => false,
                'message' => 'Không tìm thấy thao tác nào có thể hoàn tác.',
            ];
        }

        $domain = (string) ($targetEntry['domain'] ?? '');
        $snapshots = (array) ($targetEntry['snapshots'] ?? []);

        DB::beginTransaction();
        try {
            if ($domain === 'customer') {
                foreach ($snapshots as $s) {
                    $c = User::query()->where('is_staff', User::IS_USER)->find((int) ($s['id'] ?? 0));
                    if ($c && ! empty($s['before'])) {
                        $c->forceFill($s['before'])->save();
                    }
                }
            } elseif ($domain === 'admin_user') {
                foreach ($snapshots as $s) {
                    $u = User::with('roles')->where('is_staff', User::IS_STAFF)->find((int) ($s['id'] ?? 0));
                    if ($u && ! empty($s['before'])) {
                        $b = $s['before'];
                        $u->update([
                            'status' => $b['status'] ?? $u->status,
                            'name' => $b['name'] ?? $u->name,
                            'phone' => $b['phone'] ?? $u->phone,
                        ]);
                        if (! empty($b['role'])) {
                            $rModel = Role::query()->where('name', $b['role'])->first();
                            if ($rModel) {
                                $u->roles()->sync([$rModel->id]);
                            }
                        }
                    }
                }
            } elseif ($domain === 'order_action') {
                foreach ($snapshots as $s) {
                    $o = Order::query()->find((int) ($s['id'] ?? 0));
                    if ($o && ! empty($s['before'])) {
                        $b = $s['before'];
                        $o->rush = (bool) ($b['rush'] ?? false);
                        $o->is_staff_rush = (bool) ($b['rush'] ?? false);
                        if (array_key_exists('sort_order', $b)) {
                            $o->sort_order = $b['sort_order'];
                        }
                        $o->save();
                    }
                }
            }

            DB::commit();
            $this->markHistoryUndone((string) $targetEntry['id']);

            return [
                'status' => true,
                'message' => 'Đã hoàn tác thành công: '.($targetEntry['summary'] ?? ''),
                'result' => [
                    'history' => array_slice($this->loadHistory(), 0, 10),
                ],
            ];
        } catch (Throwable $e) {
            DB::rollBack();

            return [
                'status' => false,
                'message' => 'Lỗi khi hoàn tác: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Nút Khắc Phục Sự Cố Tổng Lực 1-Chạm (Self-Healing).
     */
    public function selfHeal(Request $request): array
    {
        $steps = [];

        // 1. Retry failed jobs 24h
        try {
            $uuids = DB::table('failed_jobs')
                ->where('failed_at', '>=', Carbon::now()->subHours(24))
                ->where('payload', 'not like', '%GenerateOrderRecognitionArtifactsJob%')
                ->pluck('uuid')
                ->filter()
                ->values()
                ->all();
            if (! empty($uuids)) {
                Artisan::call('queue:retry', ['id' => $uuids]);
                $steps[] = 'Đã chạy lại '.count($uuids).' job đơn hàng lỗi';
            } else {
                $steps[] = 'Queue Job: Không có job lỗi';
            }
        } catch (Throwable $e) {
            $steps[] = 'Queue Job: '.$e->getMessage();
        }

        // 2. Clear cache & restart queue signal
        try {
            Artisan::call('cache:clear');
            Artisan::call('route:clear');
            Artisan::call('queue:restart');
            $steps[] = 'Đã làm mới Cache & Queue Worker';
        } catch (Throwable $e) {
            // Ignore
        }

        return [
            'status' => true,
            'message' => '⚡ Hoàn tất Tự Khắc Phục Hệ Thống: '.implode(' • ', $steps),
            'result' => [
                'steps' => $steps,
            ],
        ];
    }

    private function statusLabel(string $status): string
    {
        return match (strtolower($status)) {
            'active' => 'Hoạt động',
            'pending' => 'Chưa kích hoạt',
            'inactive', 'banned' => 'Vô hiệu hóa',
            default => $status,
        };
    }

    private function stripAccentsKeepCase(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');

        return strtr($lower, self::VN_CHAR_MAP);
    }

    private function toSafeAsciiLower(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $ascii = strtr($lower, self::VN_CHAR_MAP);
        $ascii = preg_replace('/[^a-z0-9\s\+\-\%\.\,\/\:]/', ' ', $ascii);

        return trim((string) preg_replace('/\s+/', ' ', (string) $ascii));
    }

    private function historyFilePath(): string
    {
        return storage_path('app/super_admin_control_history.json');
    }

    private function loadHistory(): array
    {
        $path = $this->historyFilePath();
        if (! is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function saveHistory(array $data): array
    {
        $history = $this->loadHistory();
        $entry = [
            'id' => 'ctrl_'.Carbon::now()->format('YmdHis').'_'.Str::lower(Str::random(4)),
            'domain' => $data['domain'] ?? 'general',
            'command' => $data['command'] ?? '',
            'summary' => $data['summary'] ?? '',
            'snapshots' => $data['snapshots'] ?? [],
            'created_at' => Carbon::now()->format('H:i:s d/m/Y'),
            'undone_at' => null,
        ];
        array_unshift($history, $entry);
        $history = array_slice($history, 0, 20);
        @file_put_contents($this->historyFilePath(), json_encode($history, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $entry;
    }

    private function markHistoryUndone(string $id): void
    {
        $history = $this->loadHistory();
        foreach ($history as &$item) {
            if (($item['id'] ?? '') === $id) {
                $item['undone_at'] = Carbon::now()->format('H:i:s d/m/Y');
                break;
            }
        }
        unset($item);
        @file_put_contents($this->historyFilePath(), json_encode($history, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}
