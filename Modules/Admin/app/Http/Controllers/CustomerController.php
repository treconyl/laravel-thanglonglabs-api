<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\User\UserCollection;
use App\Http\Resources\User\UserResource;
use App\Http\Resources\UserAddressResource;
use App\Models\Address;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Models\Wallet\Transaction;
use App\Services\Accountant\CustomerPushService;
use App\Services\Order\FamiliarCarrierService;
use App\Services\Order\PriorityCustomerService;
use App\Support\SimpleXlsxWriter;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Admin\Http\Requests\Customer\CreateCustomerRequest;
use Modules\Admin\Http\Requests\Customer\QuickCreateCustomerRequest;
use Modules\Admin\Http\Requests\Customer\UpdateCustomerRequest;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class CustomerController extends Controller
{
    /**
     * Tên miền của email nội bộ sinh cho khách vãng lai. CỐ Ý là subdomain không
     * tồn tại (không có bản ghi MX) để không email nào bay được ra ngoài.
     */

    /**
     * Số khách mỗi lượt gọi kế toán ở đường NÚT BẤM.
     *
     * Nhỏ hơn `--chunk=100` của lệnh cron là có lý do: nút chạy trong một request PHP-FPM
     * có trần 100 giây, nên lô nhỏ = mất mát ít hơn khi phải dừng giữa chừng, và mỗi lô
     * cũng là một mốc để `stopped_early` báo đúng số đã gửi.
     */
    private const SYNC_CHUNK = 50;

    /** Trần chờ MỖI lô. Xem `CustomerPushService::withTimeout()`. */
    private const SYNC_TIMEOUT_SECONDS = 15;

    /**
     * Ngân sách thời gian cho CẢ lượt bấm nút, phải thấp hơn hẳn
     * `request_terminate_timeout = 100` của PHP-FPM (xem /www/server/php/83/etc/php-fpm.conf):
     * hết giờ thì tự dừng và TRẢ LỜI phần đã làm, thay vì để FPM giết request và admin
     * nhìn thấy "lỗi mạng" trong khi kế toán đã ghi xong một nửa danh mục.
     */
    private const SYNC_TIME_BUDGET_SECONDS = 70;

    private function canViewCustomerDebt(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }
        if (method_exists($user, 'isAdminOrSuperAdmin')) {
            return $user->isAdminOrSuperAdmin();
        }

        return in_array($user->role, ['super-admin', 'admin'], true);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $per_page = min((int) ($request->per_page ?? 12), 100);
        $page = $request->page ?? 1;
        $canViewDebt = $this->canViewCustomerDebt($request);

        // KHÔNG eager-load 'addresses': UserCollection không trả field nào lấy từ
        // quan hệ này. Ai cần danh bạ địa chỉ thì gọi `customer/{user}/addresses`.
        // `parentAccount`: cột "Điều chỉnh giá" / "Thanh toán trước" của dòng nhân viên hiện chính
        // sách của CHỦ (`UserCollection::policyFields`) — nạp sẵn kẻo N+1.
        $data = User::with('wallet', 'roles', 'parentAccount')
            ->select('users.*')
            ->withRushUsedThisMonth()
            ->when(
                $canViewDebt,
                fn ($query) => $query->addSelect(['outstanding_debt' => $this->outstandingDebtSubQuery()])
            )
            ->where('is_staff', User::IS_USER)
            ->keywords(urldecode((string) $request->keywords))
            ->status($request->status)
            ->date($request->start_date, $request->end_date)
            // Bộ lọc "Điều chỉnh giá" / "Thanh toán trước" (chính sách khách, 13/09/2026).
            ->customerPolicy($request->input('price_adjustment'), $request->input('payment_before_production'))
            ->priorityCustomer($request->input('is_priority_customer'))
            ->orderBy('id', 'DESC')
            ->paginate($per_page, ['*'], 'page', $page);

        if ($canViewDebt) {
            $this->applyAccountantOutstandingDebt($data->getCollection(), $this->fetchAccountantBalancesMap());
        }

        return UserCollection::collection($data);
    }

    /**
     * Công nợ của 1 cửa hàng: tổng tiền các đơn CHƯA THANH TOÁN (bỏ đơn huỷ /
     * thất bại) của tài khoản chủ CỘNG toàn bộ nhân viên thuộc shop đó.
     *
     * Gộp về chủ vì `orders.user_id` ghi người ĐẶT đơn — nhân viên đặt hộ thì
     * nợ vẫn là của cửa hàng. Không gộp thì công nợ 1 shop bị xẻ ra nhiều dòng
     * và admin đòi tiền sai số (cùng quy tắc resolve owner như sync kế toán/ZNS).
     *
     * Là subquery tương quan để danh sách không bị N+1 — mỗi trang chỉ 12–100 dòng.
     */
    /**
     * Xuat danh sach khach hang ra .xlsx.
     *
     * Dung DUNG bo loc cua man danh sach (`keywords` / `status` / khoang ngay) de file
     * xuat ra khop voi cai admin dang nhin; them `ids` cho lua chon "chi nhung muc dang
     * duoc chon" trong modal.
     *
     * Chong treo web voi danh sach lon:
     * - `chunkById(500)`: bo nho phang, khong nap ca bang vao RAM;
     * - `SimpleXlsxWriter` ghi thang ra file tam theo tung dong;
     * - so địa chỉ nap TRUOC theo lo, khong hoi tung khach mot (N+1 tren 5 nghin dong
     *   la nghin query).
     *
     * KHONG xuat mat khau, remember_token, hay so tai khoan ngan hang/USDT — file nay
     * di ra ngoai bang email/USB, do la du lieu nhay cam khong co viec gi phai co.
     */
    public function export(Request $request): BinaryFileResponse|JsonResponse
    {
        $canViewDebt = $this->canViewCustomerDebt($request);

        // KHÔNG eager-load 'wallet': file xuất không còn cột số dư ví (khách chốt 5 cột).
        $query = User::query()
            ->select('users.*')
            ->when(
                $canViewDebt,
                fn ($q) => $q->addSelect(['outstanding_debt' => $this->outstandingDebtSubQuery()])
            )
            ->where('is_staff', User::IS_USER)
            ->keywords(urldecode((string) $request->keywords))
            ->status($request->status)
            ->date($request->start_date, $request->end_date)
            ->customerPolicy($request->input('price_adjustment'), $request->input('payment_before_production'))
            ->priorityCustomer($request->input('is_priority_customer'));

        // "Chi nhung muc dang duoc chon" o modal: FE gui `ids=1,2,3`.
        $ids = array_values(array_filter(
            array_map('intval', explode(',', (string) $request->query('ids', ''))),
            static fn (int $id): bool => $id > 0
        ));

        if ($ids !== []) {
            $query->whereIn('users.id', $ids);
        }

        try {
            $writer = new SimpleXlsxWriter('Khach hang');
            // 5 cột đúng như khách chốt 2026-09-04 (chỉ hiển thị Công nợ cho Super-Admin / Admin).
            $headers = [
                'Tên khách hàng',
                'Số điện thoại',
                'Địa chỉ',
            ];
            if ($canViewDebt) {
                $headers[] = 'Công nợ';
            }
            $headers[] = 'Mã số thuế / CCCD';
            $writer->writeHeader($headers);

            $accountantBalances = $canViewDebt ? $this->fetchAccountantBalancesMap() : null;

            $query->orderBy('users.id')->chunkById(500, function ($customers) use ($writer, $accountantBalances, $canViewDebt) {
                if ($canViewDebt) {
                    $this->applyAccountantOutstandingDebt($customers, $accountantBalances);
                }
                // Nhan vien (sub-account) KHONG co so dia chi rieng — dung chung cua tai
                // khoan chu, y het `addresses()` va `OrderCreationService::create`. Tra theo
                // id cua chinh no la cot dia chi cua moi dong nhan vien deu trong.
                $addresses = $this->defaultAddressesFor(
                    $customers->map(static fn ($row) => (int) ($row->parent_user_id ?: $row->id))->unique()->values()->all()
                );

                foreach ($customers as $customer) {
                    $address = $addresses[(int) ($customer->parent_user_id ?: $customer->id)] ?? null;

                    // Địa chỉ gộp một ô: sổ địa chỉ tách `address_line` / `province` nhưng
                    // người đọc file cần một dòng địa chỉ liền, không phải hai cột rời.
                    $addressText = implode(', ', array_filter([
                        $address?->address_line,
                        $address?->province,
                    ]));

                    $row = [
                        $customer->name,
                        $customer->phone,
                        $addressText,
                    ];
                    if ($canViewDebt) {
                        $row[] = (int) ($customer->getAttribute('outstanding_debt') ?? 0);
                    }
                    $row[] = $customer->tax_code;

                    $writer->writeRow($row);
                }
            }, 'users.id', 'id');

            $path = $writer->finish();
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xuất file thất bại: '.$exception->getMessage());
        }

        return response()
            ->download($path, 'khach-hang-'.now()->format('Ymd-His').'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * Dia chi MAC DINH cua tung khach, nap theo lo.
     *
     * Uu tien `is_default` roi toi ban ghi moi nhat — dung thu tu ma `addresses()` va
     * form tao don dang dung, de file xuat ra khop voi dia chi man hinh hien.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, Address>
     */
    private function defaultAddressesFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return Address::whereIn('user_id', $userIds)
            ->orderBy('user_id')
            ->orderByDesc('is_default')
            ->orderByDesc('updated_at')
            ->get()
            ->groupBy('user_id')
            ->map(static fn ($group) => $group->first())
            ->all();
    }

    /**
     * Đồng bộ bảng số dư công nợ thực tế (TK 131) từ hệ thống Kế toán (accountant).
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
            $response = Http::withoutVerifying()
                ->withHeaders([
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
                        $map[(string) $code] = (int) $val;
                    }

                    return $map;
                }
            }
        } catch (Throwable $e) {
            Log::warning('[CustomerController] Không lấy được số dư công nợ từ accountant: '.$e->getMessage());
        }

        return null;
    }

    /**
     * Ghi đè `outstanding_debt` trên từng tài khoản chủ bằng số dư thực tế bên sổ Kế toán.
     * Nếu không kết nối được kế toán (`$accountantBalances === null`) thì giữ nguyên subquery dự phòng.
     *
     * @param  iterable<int, User>  $customers
     * @param  array<string, int>|null  $accountantBalances
     */
    private function applyAccountantOutstandingDebt(iterable $customers, ?array $accountantBalances): void
    {
        if ($accountantBalances === null) {
            return;
        }

        foreach ($customers as $customer) {
            if ($customer->parent_user_id !== null) {
                continue;
            }

            $code = trim((string) $customer->customer_code);
            if ($code === '') {
                $code = 'KH-'.$customer->id;
            }

            $customer->setAttribute('outstanding_debt', (int) ($accountantBalances[$code] ?? 0));
        }
    }

    private function outstandingDebtSubQuery(): Builder
    {
        return DB::table('orders')
            ->selectRaw('COALESCE(SUM(orders.total_amount), 0)')
            ->join('users as debt_owners', 'debt_owners.id', '=', 'orders.user_id')
            ->where('orders.payment_confirmed', false)
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->whereRaw('(debt_owners.id = users.id OR debt_owners.parent_user_id = users.id)');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(CreateCustomerRequest $request): JsonResponse
    {
        if ($denied = $this->denySuperAdminEscalation($request)) {
            return $denied;
        }

        DB::beginTransaction();

        try {
            $data = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'shop_name' => $request->shop_name,
                'tax_code' => $request->input('tax_code'),
                'customer_code' => $this->normalizeCustomerCode($request->input('customer_code')),
                'username' => 'u_'.Str::random(8),
                'is_staff' => User::IS_USER,
                'status' => $request->status,
                'image' => $request->image,
                'phone' => $request->phone,
                'password' => Hash::make($request->password),
                'email_verified_at' => $request->email_verified_at,
                'allow_debt' => $request->boolean('allow_debt', false),
                'debt_limit' => $request->boolean('allow_debt', false) ? (float) $request->input('debt_limit', 0) : 0,
                'rush_limit' => (int) $request->input('rush_limit', 5),
            ]);

            if ($request->filled('role')) {
                $role = Role::where('name', $request->role)->first();
                if ($role) {
                    $data->roles()->sync([$role->id]);
                }
            }

            if ($request->filled('transport_address_id')) {
                $address = Address::findOrFail($request->input('transport_address_id'));
                $address->update(['user_id' => $data->id]);
            }

            DB::commit();

            $this->pushToAccountant($data);

            return $this->apiResponse(true, 'Tạo khách hàng thành công.', $data);
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo quản trị viên thất bại: '.$exception->getMessage());
        }
    }

    /**
     * TẠO NHANH khách vãng lai ngay trong form admin đặt đơn hộ.
     *
     * Khách đứng ở quầy không có email, không cần tài khoản đăng nhập, nên modal
     * chỉ hỏi 3 thứ: tên + SĐT + địa chỉ. Email nội bộ / mật khẩu / username /
     * tên cửa hàng do đây tự sinh.
     *
     * Ba điểm KHÔNG được đổi:
     * - `status` luôn `active`: `OrderController::store` chặn thẳng khách chưa kích
     *   hoạt, tạo ra mà `inactive` thì bấm tạo đơn là ăn 403 ngay tại quầy;
     * - trùng SĐT KHÔNG phải lỗi — trả lại bản ghi cũ để FE chọn luôn (`users.phone`
     *   đang UNIQUE, có cố tạo cũng chỉ ăn lỗi SQL giữa lúc đang nhập đơn);
     * - KHÔNG tự tạo ví / notification settings: `UserObserver::created` đã lo,
     *   làm tay nữa là nhân đôi bản ghi.
     *
     * Quyền gác ở tầng route bằng `admin.permission:create-customer`.
     */
    public function quickStore(QuickCreateCustomerRequest $request): JsonResponse
    {
        $name = (string) $request->validated('name');
        $phone = (string) $request->validated('phone');

        // Khách đã có trong hệ thống → dùng lại, kèm địa chỉ mặc định sẵn có của họ.
        $existing = User::query()
            ->where('is_staff', User::IS_USER)
            ->where('phone', $phone)
            ->first();

        if ($existing) {
            // Sổ địa chỉ nằm ở tài khoản CHỦ SHOP — nhân viên (sub-account) không có
            // sổ riêng. Phải resolve giống `addresses()` ở trên, nếu không thì với
            // SĐT trùng rơi vào một nhân viên, `address.id` trả về sẽ không nằm trong
            // danh sách địa chỉ mà form tạo đơn nhận được → ô địa chỉ không ghim được.
            $addressOwner = $existing->parentAccount ?? $existing;
            $addresses = $addressOwner->addresses()->orderByDesc('is_default')->get();
            $address = $addresses->first();

            return $this->apiResponse(true, 'Đã có khách hàng dùng số này, dùng lại bản ghi cũ.', $this->walkInCustomerPayload($existing, $address));
        }

        // SĐT đang thuộc một tài khoản NỘI BỘ (admin/nhân viên): unique index sẽ
        // chặn, báo rõ ra thay vì ném lỗi SQL vào mặt người đứng quầy.
        if (User::where('phone', $phone)->exists()) {
            return $this->apiResponse(false, 'Số điện thoại này đang gắn với một tài khoản nội bộ, không dùng để tạo khách hàng được.');
        }

        try {
            [$customer, $address] = DB::transaction(function () use ($name, $phone, $request) {
                $customer = User::create([
                    'name' => $name,
                    'shop_name' => $name,
                    'username' => 'u_'.Str::random(8),
                    'email' => $this->generateWalkInEmail($phone),
                    'phone' => $phone,
                    'password' => Hash::make(Str::random(32)),
                    'is_staff' => User::IS_USER,
                    'is_walk_in' => true,
                    'status' => User::ACTIVE,
                    // Cùng mặc định với `store()` (`input('rush_limit', 5)`) — khách
                    // vãng lai không có ô nhập nên lấy thẳng con số đó.
                    'rush_limit' => 5,
                ]);

                $address = Address::create([
                    'user_id' => $customer->id,
                    'name' => $name,
                    'phone' => $phone,
                    'address_type' => 'other',
                    'address_line' => $request->validated('address_line'),
                    'province' => $request->validated('province'),
                    'is_default' => true,
                ]);

                return [$customer, $address];
            });
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Tạo nhanh khách hàng thất bại: '.$exception->getMessage());
        }

        $this->pushToAccountant($customer);

        return $this->apiResponse(true, 'Đã tạo khách hàng mới.', $this->walkInCustomerPayload($customer, $address));
    }

    /**
     * Email nội bộ cho khách vãng lai — chỉ để thoả ràng buộc `users.email` UNIQUE.
     *
     * Dùng subdomain KHÔNG tồn tại (`walkin.<brand.email_domain>`) để lỡ có luồng nào
     * gửi mail thì cũng không bay tới hộp thư thật của ai. Đụng trùng (cùng SĐT
     * từng thuộc một tài khoản đã đổi số) thì thêm hậu tố ngẫu nhiên.
     */
    private function generateWalkInEmail(string $phone): string
    {
        $slug = preg_replace('/[^0-9]/', '', $phone);
        $slug = ($slug === null || $slug === '') ? Str::lower(Str::random(10)) : $slug;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = $attempt === 0
                ? 'walkin+'.$slug.'@walkin.'.config('brand.email_domain')
                : 'walkin+'.$slug.'.'.Str::lower(Str::random(6)).'@walkin.'.config('brand.email_domain');

            if (! User::where('email', $candidate)->exists()) {
                return $candidate;
            }
        }

        return 'walkin+'.$slug.'.'.uniqid().'@walkin.'.config('brand.email_domain');
    }

    /**
     * Khuôn khách hàng trả về cho modal tạo nhanh.
     *
     * Có sẵn `rush_limit` / `remaining_rush` vì ô chọn khách ở form tạo đơn đọc
     * thẳng 2 field này (xem `UserCollection`) — chọn xong khỏi gọi thêm request.
     * `address` dùng đúng `UserAddressResource` như `customer/{user}/addresses`
     * để FE nhét thẳng vào danh sách địa chỉ đang có, không phải map lại.
     *
     * @return array<string, mixed>
     */
    private function walkInCustomerPayload(User $user, ?Address $address): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'phone' => $user->phone,
            'shop_name' => $user->shop_name,
            'status' => $user->status,
            'parent_user_id' => $user->parent_user_id,
            'account_type' => $user->account_type,
            'is_walk_in' => (bool) $user->is_walk_in,
            'rush_limit' => (int) $user->rush_limit,
            'remaining_rush' => $user->remaining_rush,
            'address' => $address ? new UserAddressResource($address) : null,
        ];
    }

    /**
     * Show the specified resource.
     */
    public function show(Request $request, $id)
    {
        try {
            $canViewDebt = $this->canViewCustomerDebt($request);
            $data = User::with('wallet', 'roles', 'addresses', 'parentAccount')
                ->where('is_staff', User::IS_USER)
                ->when($canViewDebt, fn ($q) => $q->addSelect(['outstanding_debt' => $this->outstandingDebtSubQuery()]))
                ->findOrFail($id);

            // Same figure and same `null` cases as the list (sub-account, viewer without finance access).
            if ($canViewDebt && $data->parent_user_id === null) {
                $this->applyAccountantOutstandingDebt([$data], $this->fetchAccountantBalancesMap());
            }

            return $this->apiResponse(true, 'Lấy thông tin quản trị viên thành công', [
                ...(new UserResource($data))->resolve($request),
                'outstanding_debt' => UserCollection::outstandingDebtOf($data),
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy quản trị viên');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy thông tin quản trị viên: '.$exception->getMessage());
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateCustomerRequest $request, $id): JsonResponse
    {
        if ($denied = $this->denySuperAdminEscalation($request)) {
            return $denied;
        }

        DB::beginTransaction();

        try {
            $user = User::where('is_staff', User::IS_USER)->findOrFail($id);
            $accountant = app(CustomerPushService::class)->withTimeout(self::SYNC_TIMEOUT_SECONDS);
            $previousCode = $accountant->resolveCode($user);

            $data = [
                'name' => $request->input('name'),
                'shop_name' => $request->input('shop_name'),
                'status' => $request->input('status'),
                'image' => $request->input('image'),
                'phone' => $request->input('phone'),
            ];

            // Chỉ ghi khi client THỰC SỰ gửi khoá này — form không có ô MST (hoặc bản
            // frontend cũ) mà vẫn ghi đè thì mọi lần lưu khách sẽ xoá trắng MST đã nhập.
            if ($request->has('tax_code')) {
                $data['tax_code'] = $request->input('tax_code');
            }

            // Cùng lý do với `tax_code`: chỉ ghi khi client thực sự gửi khoá. Ô để trống trên
            // tài khoản chủ nghĩa là GIỮ mã cũ: chủ nào cũng có mã, xoá là bỏ rơi đối tượng bên kế toán.
            if ($request->has('customer_code')) {
                $code = $this->normalizeCustomerCode($request->input('customer_code'));

                if ($code !== null || $user->parent_user_id !== null) {
                    $data['customer_code'] = $code;
                }
            }

            if ($request->has('allow_debt')) {
                $data['allow_debt'] = $request->boolean('allow_debt');
            }

            if ($request->has('debt_limit')) {
                $data['debt_limit'] = $request->input('debt_limit');
            }

            if ($request->has('rush_limit')) {
                $data['rush_limit'] = (int) $request->input('rush_limit');
            }

            if ($request->has('email_verified_at')) {
                $data['email_verified_at'] = $request->input('email_verified_at');
            }

            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->input('password'));
            }

            if ($request->filled('email')) {
                $data['email'] = trim(strtolower($request->input('email')));
            }

            $user->update($data);

            if ($request->filled('role')) {
                $role = Role::where('name', $request->input('role'))->first();
                if ($role) {
                    $user->roles()->sync([$role->id]);
                }
            }

            if ($request->filled('transport_address_id')) {
                Address::where('user_id', $user->id)->update(['user_id' => null]);
                $address = Address::findOrFail($request->input('transport_address_id'));
                $address->update(['user_id' => $user->id]);
            }

            // A code change must reach the accountant BEFORE the commit: refused or unreachable = nothing saved,
            // otherwise the next order opens a second partner and splits the debt.
            $newCode = $accountant->resolveCode($user);
            $renamed = $user->parent_user_id === null && $newCode !== $previousCode;
            $syncing = (bool) config('services.accountant_sync.enabled');

            if ($renamed && $syncing && ($error = $accountant->renameCode($user, $previousCode)) !== null) {
                DB::rollBack();

                return $this->apiResponse(false, "Chưa lưu: kế toán không đổi được mã khách hàng {$previousCode} → {$newCode}. {$error}");
            }

            DB::commit();

            if (! $renamed) {
                $this->pushToAccountant($user);
            }

            $note = $renamed && ! $syncing ? ' Lưu ý: đồng bộ kế toán đang tắt, mã bên kế toán CHƯA đổi.' : '';

            return $this->apiResponse(true, 'Cập nhật khách hàng thành công.'.$note, $user);
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật quản trị viên thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Gieo khách vừa lưu sang danh mục đối tượng bên kế toán.
     *
     * Gọi SAU `DB::commit()` và KHÔNG bao giờ ném lỗi: hồ sơ khách đã lưu xong, kế toán có
     * sập cũng không được rollback cái đó. Hỏng thì `CustomerPushService` ghi log.
     *
     * 🚨 `overwrite: false` — VÀ ĐỪNG ĐỔI.
     * Nhân viên bán hàng sửa số điện thoại một khách rồi bấm Lưu KHÔNG phải là người đang
     * xin phép ghi đè sổ kế toán. Đường này giữ nguyên nếp cũ "chỉ điền ô trống": kế toán
     * lấp những ô đang trống, không đụng ô đã khai.
     *
     * Ghi đè là việc của hai chỗ người ta CHỦ ĐỘNG bấm/gõ, và cả hai đều gửi
     * `overwrite: true`: nút "Đồng bộ kế toán" (`syncAllToAccountant()` ngay bên dưới) và
     * lệnh `customer:push-accountant --apply`. Gác bằng một biến .env chung
     * (`ACCOUNTANT_SYNC_ENABLED`, trên prod đang TRUE) là ba đường này dùng chung một công
     * tắc — deploy xong thì mỗi cú bấm Lưu là một lượt ghi đè 4 ô, chưa ai sao lưu, chưa ai
     * xem trước. Công tắc phải nằm ở đúng chỗ người ta bấm.
     */
    private function pushToAccountant(User $user): void
    {
        if (! config('services.accountant_sync.enabled')) {
            return;
        }

        app(CustomerPushService::class)->push($user, overwrite: false);
    }

    /**
     * NÚT "Đồng bộ kế toán" trên màn Khách hàng — đẩy CẢ DANH MỤC sang kế toán một lượt.
     *
     * Cùng tập khách và cùng luật với lịch `customer:push-accountant` (cả hai gọi
     * `CustomerPushService::pushableQuery()`), nên bấm nút hay chờ cron đều ra một kết quả.
     *
     * CHẠY ĐỒNG BỘ, không đẩy vào queue — dù repo có worker sống. Lý do: khách yêu cầu nút
     * phải hiện được DANH SÁCH MÃ BỊ GHI ĐÈ ngay lúc bấm; đẩy vào queue thì chỉ trả lời
     * được "đã nhận" và danh sách đó không bao giờ tới màn hình. Đo thật 05/09: một lượt
     * gọi kế toán mất 0,11-0,19s, 224 khách chia lô 50 là ~5 lượt ⇒ vài giây.
     *
     * Hai lưới an toàn cho trần `request_terminate_timeout = 100` của PHP-FPM:
     *   1. `withTimeout(15)` thay vì 30 mặc định — một lô treo không nuốt hết ngân sách.
     *   2. `TIME_BUDGET_SECONDS` — quá giờ thì DỪNG và báo phần đã làm, thay vì để FPM giết
     *      request giữa chừng (admin thấy "lỗi mạng" trong khi kế toán đã ghi được một nửa).
     *
     * 🚨 FORWARD ĐỦ, ĐỪNG VỨT BỚT. `result` trả về đúng những nhóm kế toán tính ra, giữ
     * nguyên hình dạng từng dòng, vì modal chi tiết bên admin đọc thẳng từ đây:
     *
     *   total, sent, stopped_early    cỡ lượt chạy và có dừng giữa chừng không
     *   created[], updated[]          mã, dạng chuỗi
     *   unchanged                     SỐ ĐẾM (kế toán trả mảng mã, ở đây chỉ cần cỡ)
     *   overwritten[]                 ['code', 'changes' => [cột => ['from','to']], 'fields', 'old', 'new']
     *   filled[]                      ['code', 'fields' => [...]] — ô ĐANG TRỐNG được điền thêm
     *   restored[]                    ['code', 'name', 'deleted_at'] — đối tượng đã xoá mềm sống lại
     *   matched_by_normalized_code[]  ['code', 'matched_code'] — khớp nhờ bỏ số 0 ở đầu
     *   phone_kept[]                  ['code', 'current', 'incoming', 'reason'] — SĐT KHÔNG bị đè
     *   errors[]                      ['code', 'message'] — dòng bị TỪ CHỐI, message dài cả đoạn
     *
     * Năm nhóm sau `overwritten` chính là vế "cái gì KHÔNG ghi được và vì sao" — đo thật
     * 06/09 thì một lượt 224 khách có 43 dòng bị từ chối vì danh mục kế toán đang giữ hai
     * mã cho cùng một khách (lệch số 0 ở đầu, bẫy #18 bên kế toán). Không forward chúng thì
     * người bấm nút thấy "đã đồng bộ" và không bao giờ biết 43 khách đó chưa vào sổ.
     */
    public function syncAllToAccountant(Request $request): JsonResponse
    {
        $service = app(CustomerPushService::class)->withTimeout(self::SYNC_TIMEOUT_SECONDS);

        if ($service->resolveEndpoint() === null || (string) config('services.accountant_sync.token') === '') {
            return $this->apiResponse(false, 'Chưa cấu hình đường đồng bộ sang kế toán (endpoint / token).');
        }

        $query = $service->pushableQuery($request->boolean('include_unassigned'));
        $total = (clone $query)->count();

        if ($total === 0) {
            return $this->apiResponse(true, 'Không có khách nào thuộc diện đồng bộ.');
        }

        $created = [];
        $updated = [];
        $overwritten = [];
        // Bốn nhóm dưới đây là NỬA CÒN LẠI của câu trả lời, và là nửa người vận hành hỏi:
        // "đã đè lên ai" thì `overwritten` nói rồi, còn "cái gì KHÔNG đè được, vì sao" thì
        // nằm ở đây. Gộp qua các lô bằng `array_merge` và GIỮ NGUYÊN hình dạng từng dòng —
        // khuôn mỗi nhóm mỗi khác, xem `CustomerPushService::detailRowsFrom()`.
        $filled = [];
        $restored = [];
        $matchedByNormalizedCode = [];
        $phoneKept = [];
        $unchanged = 0;
        $errors = [];
        $sent = 0;
        $stoppedEarly = false;
        $deadline = microtime(true) + self::SYNC_TIME_BUDGET_SECONDS;

        foreach ($query->lazyById(self::SYNC_CHUNK)->chunk(self::SYNC_CHUNK) as $batch) {
            if (microtime(true) > $deadline) {
                $stoppedEarly = true;
                break;
            }

            // `overwrite: true` — CHÍNH LÀ ý nghĩa của nút này. Nút nằm sau quyền
            // `admin.permission:update-customer` và người bấm biết mình đang đồng bộ cả
            // danh mục; khác hẳn đường `pushToAccountant()` ở trên (bấm Lưu một khách).
            $result = $service->pushMany($batch, overwrite: true);

            if (! $result['status']) {
                // 🚨 KHÔNG cộng `$sent` ở nhánh này — cả lô này chưa hề vào sổ kế toán, và
                // chính chỗ `sent` lệch `total` là thứ modal dùng để bật cảnh báo "còn N
                // khách chưa được gửi". Cộng vào cho tròn số là xoá mất cảnh báo đó, người
                // vận hành đọc "224 khách" rồi đóng modal đi trong khi 50 người chưa gửi.
                //
                // Số lượng phải nằm TRONG message: dòng này mang `code = '*'` nên bảng chi
                // tiết không có chỗ nào khác nói được lô đó to bằng nào.
                $errors[] = [
                    'code' => '*',
                    'message' => sprintf(
                        'Cả lô %d khách KHÔNG gửi được sang kế toán: %s',
                        $batch->count(),
                        $result['message'],
                    ),
                ];

                continue;
            }

            $created = array_merge($created, $service->codesFrom($result['data']['created'] ?? []));
            $updated = array_merge($updated, $service->codesFrom($result['data']['updated'] ?? []));
            $overwritten = array_merge($overwritten, $service->overwritesFrom($result['data']));
            $filled = array_merge($filled, $service->detailRowsFrom($result['data'], 'filled'));
            $restored = array_merge($restored, $service->detailRowsFrom($result['data'], 'restored'));
            $matchedByNormalizedCode = array_merge(
                $matchedByNormalizedCode,
                $service->detailRowsFrom($result['data'], 'matched_by_normalized_code'),
            );
            $phoneKept = array_merge($phoneKept, $service->detailRowsFrom($result['data'], 'phone_kept'));
            // `count()` một chuỗi là TypeError ⇒ 500 cho cả lượt bấm, chỉ vì kế toán trả
            // `"unchanged": ""`. Cùng lý do với `detailRowsFrom()` ở các dòng trên.
            $unchangedRows = $result['data']['unchanged'] ?? [];
            $unchanged += is_array($unchangedRows) ? count($unchangedRows) : 0;
            $errors = array_merge($errors, $service->detailRowsFrom($result['data'], 'errors'));
            $sent += $batch->count();
        }

        // "Cập nhật N" là cách nói SAI ở chỗ này: kế toán đếm vào `updated` cả dòng bị GHI
        // ĐÈ lẫn dòng chỉ được ĐIỀN vào ô đang trống, mà hai việc đó khác nhau một trời vực
        // — một cái xoá mất dữ liệu kế toán tự khai, một cái không đụng gì tới nó. Đo thật
        // 06/09: 181 dòng "cập nhật" = 105 ghi đè + 76 điền thêm, và người bấm nút chỉ cần
        // lo cho 105.
        //
        // Hai con số này đếm ĐỐI TƯỢNG, và một đối tượng có thể nằm ở CẢ HAI nhóm (đè tên,
        // đồng thời điền email đang trống) — nên đừng "sửa" thành phép cộng phải bằng số
        // dòng cập nhật, nó không bắt buộc bằng.
        $message = sprintf(
            'Đã đồng bộ %d khách: ghi đè %d, điền thêm %d, tạo mới %d, giữ nguyên %d, TỪ CHỐI %d.',
            $sent, count($overwritten), count($filled), count($created), $unchanged, count($errors),
        );

        if ($restored !== []) {
            // Kế toán xoá một đối tượng rồi lượt đẩy này làm nó sống lại — thứ không ai
            // ngờ tới nên phải nói ngay ở dòng tóm tắt, không giấu trong danh sách.
            $message .= ' Khôi phục '.count($restored).' đối tượng kế toán đã xoá.';
        }

        if ($phoneKept !== []) {
            $message .= ' Giữ nguyên SĐT bên kế toán '.count($phoneKept).' dòng.';
        }

        if ($matchedByNormalizedCode !== []) {
            $message .= ' Khớp nhờ bỏ số 0 ở đầu '.count($matchedByNormalizedCode).' mã.';
        }

        if ($stoppedEarly) {
            // KHÔNG hứa "bấm lại để chạy tiếp": endpoint này không có con trỏ, mỗi lượt
            // bấm đều `pushableQuery()` lại từ đầu theo `orderBy('id')`. Bấm lại chỉ gửi
            // lại đúng phần vừa gửi rồi hết giờ ở cùng một chỗ — hứa suông là người vận
            // hành bấm mãi mà phần đuôi danh mục không bao giờ tới kế toán.
            $message .= sprintf(
                ' DỪNG SỚM ở %d/%d khách do quá %ds — phần còn lại CHƯA gửi. Lượt bấm sau chạy lại TỪ ĐẦU, nên phần tồn hãy chạy bằng lệnh `customer:push-accountant --apply`.',
                $sent, $total, self::SYNC_TIME_BUDGET_SECONDS,
            );
        }

        // Ai bấm, lúc nào, đè lên cái gì. Đây là thao tác ghi đè sổ kế toán bằng MỘT cú
        // bấm và không có nút hoàn tác — không có vết này thì lúc kế toán kêu "tên tự
        // đổi" sẽ không lần ra được là do nút, do cron, hay do ai đó bấm Lưu một hồ sơ.
        //
        // 🚨 Kênh `important` (giữ 60 NGÀY) chứ không phải kênh mặc định (`daily`, 14
        // ngày): đây là dấu vết SỬA SỔ KẾ TOÁN, đúng mục đích kênh đó được lập ra và cùng
        // chỗ `SyncOrderToAccountantJob` ghi. Kế toán thường phát hiện "tên tự đổi" vào kỳ
        // đối chiếu cuối tháng — quá 14 ngày là log đã xoay mất đúng lúc cần nhất, không
        // còn cách nào biết ai đã bấm.
        //
        // Mức `warning` chứ KHÔNG phải `info`: một người vừa ghi đè hàng trăm dòng sổ kế
        // toán bằng một cú bấm, và kênh mặc định trên prod (`daily.level = warning`) cũng
        // chỉ nhận từ mức này trở lên nếu sau này có ai gộp kênh.
        //
        // Log phải nói ĐỦ như modal, không chỉ phần ghi đè. Modal đóng lại là mất, còn
        // đây là bản duy nhất đọc lại được sau ba tháng — mà câu hỏi lúc đó thường là
        // "vì sao dòng này KHÔNG được cập nhật" (bị từ chối? SĐT giữ nguyên? khớp nhầm
        // sang mã lệch số 0?) chứ không phải "dòng nào đã đổi".
        Log::channel('important')->warning('[AccountantSync] Đồng bộ danh mục khách THỦ CÔNG từ màn admin.', [
            'actor_id' => $request->user()?->id,
            'actor_name' => $request->user()?->name,
            'total' => $total,
            'sent' => $sent,
            'created' => $created,
            'updated' => $updated,
            'overwritten' => $overwritten,
            'filled' => $filled,
            'restored' => $restored,
            'matched_by_normalized_code' => $matchedByNormalizedCode,
            'phone_kept' => $phoneKept,
            'unchanged' => $unchanged,
            'errors' => $errors,
            'stopped_early' => $stoppedEarly,
        ]);

        return $this->apiResponse($errors === [], $message, [
            'total' => $total,
            'sent' => $sent,
            'stopped_early' => $stoppedEarly,
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            // Khoá `changes` (`{cột: {from, to}}`) phải đi nguyên vẹn tới đây. Làm phẳng
            // thành `{old, new}` là modal chỉ nói được "đã đổi tên" trong khi lượt đó vừa
            // thay cả SĐT lẫn email — xem `CustomerPushService::overwritesFrom()`.
            'overwritten' => $overwritten,
            'filled' => $filled,
            'restored' => $restored,
            'matched_by_normalized_code' => $matchedByNormalizedCode,
            'phone_kept' => $phoneKept,
            'errors' => $errors,
        ]);
    }

    /**
     * Mã khách hàng dùng chung với kế toán — chuẩn hoá trước khi lưu.
     *
     * Chuỗi rỗng PHẢI về `null`, không được lưu `''`: cột đang UNIQUE nên khách thứ hai
     * để trống ô này sẽ ăn lỗi trùng mã. Tài khoản chủ để `null` thì model tự gán `KH-{id}`.
     */
    private function normalizeCustomerCode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $code = trim($value);

        return $code === '' ? null : $code;
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $user = request()->user();
        if ($user instanceof User) {
            $hasDeletePermission = $user->loadMissing('roles.permissions')
                ->roles
                ->flatMap
                ->permissions
                ->contains('key', 'delete-customer');

            if (! $hasDeletePermission) {
                return response()->json([
                    'status' => false,
                    'message' => 'Bạn không có quyền xoá khách hàng.',
                    'result' => null,
                ], 403);
            }
        }

        $data = User::where('is_staff', User::IS_USER)->findOrFail($id);

        $data->delete();

        return $this->apiResponse(true, 'Xóa quản trị viên thành công');
    }

    public function resetPayout(User $user): JsonResponse
    {
        $user = User::where('is_staff', User::IS_USER)->findOrFail($user->id);

        $user->update([
            'payout_method' => null,
            'payout_bank_code' => null,
            'payout_bank_name' => null,
            'payout_account_name' => null,
            'payout_account_number' => null,
            'payout_usdt_address' => null,
            'payout_usdt_network' => null,
            'payout_configured_at' => null,
        ]);

        return $this->apiResponse(true, 'Đã đặt lại cài đặt chi trả hoa hồng');
    }

    public function transactions(Request $request, User $user)
    {
        $per_page = min((int) ($request->per_page ?? 12), 100);
        $data = Transaction::where('user_id', $user->id)
            ->orderBy('id', 'desc')
            ->paginate($per_page);

        return JsonResource::collection($data);
    }

    /**
     * Danh bạ địa chỉ của cửa hàng — phục vụ ô chọn địa chỉ nhận hàng khi admin
     * tạo đơn hộ khách.
     *
     * Nhân viên (sub-account) KHÔNG có địa chỉ riêng, dùng chung danh bạ với tài
     * khoản chủ, nên luôn resolve về `parentAccount` trước khi lấy — cùng quy tắc
     * với `UserAddressController::resolveOwnerId` và `OrderCreationService::create`.
     * Truyền id của một nhân viên vẫn phải ra đúng địa chỉ của shop.
     *
     * Sắp xếp y hệt endpoint bên phía khách (`/v1/user/addresses`) để địa chỉ
     * mặc định của 2 form luôn trùng nhau.
     */
    public function addresses(User $user): JsonResponse
    {
        if ($user->is_staff !== User::IS_USER) {
            return $this->apiResponse(false, 'Không tìm thấy khách hàng');
        }

        $owner = $user->parentAccount ?? $user;

        $addresses = $owner->addresses()
            ->orderByDesc('is_default')
            ->latest('updated_at')
            ->get();

        return $this->apiResponse(true, 'Lấy dữ liệu thành công', UserAddressResource::collection($addresses));
    }

    /**
     * Them dia chi vao HO SO khach — man Khach hang, tab "Dia chi giao nhan".
     *
     * KHONG dung toi don cu: `OrderCreationService` chep `address_line`/`province`
     * thang vao bang `orders` luc tao don, `orders` khong co cot `address_id` nao
     * tro nguoc ve day. Sua ho so ve sau khong the doi dia chi giao cua don da chot.
     *
     * So dia chi thuoc tai khoan CHU SHOP — nhan vien (sub-account) dung chung so
     * cua chu, y het `addresses()` va `OrderCreationService::create`. Truyen id cua
     * mot nhan vien van phai ghi vao dung so cua shop.
     */
    public function storeAddress(Request $request, User $user): JsonResponse
    {
        if ($user->is_staff !== User::IS_USER) {
            return $this->apiResponse(false, 'Không tìm thấy khách hàng');
        }

        $data = $this->validateAddressPayload($request);
        if (($data['address_type'] ?? null) === 'carrier' && $user->parent_user_id !== null) {
            return $this->apiResponse(false, 'Thông tin Số xe / Nhà xe chỉ được gán trên tài khoản chủ cửa hàng.');
        }
        $owner = $user->parentAccount ?? $user;

        try {
            $address = DB::transaction(function () use ($data, $owner) {
                $address = Address::create([
                    'user_id' => $owner->id,
                    'name' => $data['name'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'address_type' => $data['address_type'] ?? 'other',
                    'address_line' => $data['address_line'],
                    'image' => isset($data['image']) && trim((string) $data['image']) !== '' ? trim((string) $data['image']) : null,
                    'province' => $data['province'] ?? null,
                    'postal_code' => $data['postal_code'] ?? null,
                    'is_default' => (bool) ($data['is_default'] ?? false),
                ]);

                $this->syncDefaultAddress($owner, $address);

                return $address;
            });
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Thêm địa chỉ thất bại: '.$exception->getMessage());
        }

        if (($address->address_type ?? 'other') !== 'carrier' && config('services.accountant_sync.enabled')) {
            app(CustomerPushService::class)->push($owner, overwrite: true);
        }

        return $this->apiResponse(true, 'Đã thêm địa chỉ.', new UserAddressResource($address->refresh()));
    }

    /**
     * Sua mot dia chi trong ho so khach.
     *
     * Chot bao mat quan trong: dia chi PHAI thuoc dung so cua khach dang mo, khong thi
     * bat ky id nao cung sua duoc — route model binding chi bao dam ban ghi ton tai.
     */
    public function updateAddress(Request $request, User $user, Address $address): JsonResponse
    {
        if ($user->is_staff !== User::IS_USER) {
            return $this->apiResponse(false, 'Không tìm thấy khách hàng');
        }

        $owner = $user->parentAccount ?? $user;

        if ((int) $address->user_id !== (int) $owner->id) {
            return $this->apiResponse(false, 'Địa chỉ này không thuộc khách hàng đang mở.');
        }

        $data = $this->validateAddressPayload($request);
        if ((($data['address_type'] ?? $address->address_type) === 'carrier') && $user->parent_user_id !== null) {
            return $this->apiResponse(false, 'Thông tin Số xe / Nhà xe chỉ được chỉnh sửa trên tài khoản chủ cửa hàng.');
        }

        try {
            DB::transaction(function () use ($data, $address, $owner) {
                $imageVal = array_key_exists('image', $data)
                    ? (trim((string) $data['image']) !== '' ? trim((string) $data['image']) : null)
                    : $address->image;

                $address->update([
                    'name' => $data['name'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'address_type' => $data['address_type'] ?? $address->address_type,
                    'address_line' => $data['address_line'],
                    'image' => $imageVal,
                    'province' => $data['province'] ?? null,
                    'postal_code' => $data['postal_code'] ?? null,
                    'is_default' => (bool) ($data['is_default'] ?? false),
                ]);

                $this->syncDefaultAddress($owner, $address);
            });
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật địa chỉ thất bại: '.$exception->getMessage());
        }

        if (($address->address_type ?? 'other') !== 'carrier' && config('services.accountant_sync.enabled')) {
            app(CustomerPushService::class)->push($owner, overwrite: true);
        }

        return $this->apiResponse(true, 'Đã cập nhật địa chỉ.', new UserAddressResource($address->refresh()));
    }

    /**
     * Xoá địa chỉ / thông tin nhà xe trong hồ sơ khách (Nhân viên Quầy & Super Admin).
     */
    public function deleteAddress(Request $request, User $user, Address $address): JsonResponse
    {
        if ($user->is_staff !== User::IS_USER) {
            return $this->apiResponse(false, 'Không tìm thấy khách hàng.');
        }

        $actor = $request->user();
        if ($address->address_type === 'carrier' && $user->parent_user_id !== null) {
            return $this->apiResponse(false, 'Thông tin Số xe / Nhà xe chỉ được xóa trên tài khoản chủ cửa hàng.');
        }
        if ($actor instanceof User && $address->address_type === 'carrier' && ! $actor->canEditDeliveryInfo()) {
            return $this->apiResponse(false, 'Bạn không có quyền xóa thông tin nhà xe.');
        }

        $owner = $user->parentAccount ?? $user;

        if ((int) $address->user_id !== (int) $owner->id) {
            return $this->apiResponse(false, 'Thông tin nhà xe/địa chỉ này không thuộc khách hàng đang mở.');
        }

        try {
            $address->delete();
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xóa thất bại: '.$exception->getMessage());
        }

        return $this->apiResponse(true, 'Đã xóa thông tin nhà xe.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAddressPayload(Request $request): array
    {
        return $request->validate([
            'address_line' => ['required', 'string', 'max:255'],
            'image' => ['nullable', 'string', 'max:500'],
            'province' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'address_type' => ['nullable', 'string', 'max:20'],
            'is_default' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * Dung mot dia chi mac dinh cho moi shop.
     *
     * Form tao don doc dia chi mac dinh bang `orderByDesc('is_default')` roi lay cai
     * dau tien; de hai dong cung `is_default = 1` thi thu tu do MySQL quyet, moi lan
     * mo form co the ra mot dia chi khac nhau.
     */
    private function syncDefaultAddress(User $owner, Address $address): void
    {
        if ($address->is_default) {
            $query = Address::where('user_id', $owner->id)
                ->where('id', '!=', $address->id)
                ->where('is_default', true);

            if ($address->address_type === 'carrier') {
                $query->where('address_type', 'carrier');
            } else {
                $query->where('address_type', '!=', 'carrier');
            }

            $query->update(['is_default' => false]);
        }

        // Khi thêm/sửa nhà xe mặc định (hoặc nhà xe duy nhất của khách), đồng bộ luôn sang các đơn chưa giao
        if ($address->address_type === 'carrier') {
            $carrierLine = trim((string) $address->address_line);
            $isSoleCarrier = Address::where('user_id', $owner->id)
                ->where('address_type', 'carrier')
                ->count() === 1;
            if ($carrierLine !== '' && $carrierLine !== '.' && ($address->is_default || $isSoleCarrier)) {
                $familyIds = User::where('id', $owner->id)
                    ->orWhere('parent_user_id', $owner->id)
                    ->pluck('id');
                Order::whereIn('user_id', $familyIds)
                    ->whereNotIn('status', [Order::STATUS_DELIVERED, Order::STATUS_CANCELLED])
                    ->update(['delivery_address' => $carrierLine]);
            }
        }
    }

    public function staffs(Request $request, User $user)
    {
        $per_page = min((int) ($request->per_page ?? 12), 100);
        $data = $user->teamMembers()
            ->orderBy('id', 'desc')
            ->paginate($per_page);

        return UserCollection::collection($data);
    }

    /**
     * Danh sách toàn bộ khách hàng để Super Admin quản lý gán/bỏ khách hàng ưu tiên (ô màu xanh lá trước 17h & cả sau 17h).
     */
    public function priorityList(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! $actor || ! $actor->isSuperAdmin()) {
            return response()->json([
                'status' => false,
                'message' => 'Chỉ Super Admin mới có quyền quản lý danh sách khách hàng ưu tiên.',
            ], 403);
        }

        $customers = User::query()
            ->with('parentAccount:id,name,shop_name,customer_code,is_priority_customer,is_priority_after_cutoff')
            ->where('is_staff', User::IS_USER)
            ->orderByDesc('is_priority_after_cutoff')
            ->orderByDesc('is_priority_customer')
            ->orderBy('id', 'DESC')
            ->get([
                'id',
                'name',
                'shop_name',
                'customer_code',
                'phone',
                'email',
                'parent_user_id',
                'is_priority_customer',
                'is_priority_after_cutoff',
                'status',
            ]);

        $items = $customers->map(function (User $u) {
            $owner = ($u->parent_user_id && $u->parentAccount) ? $u->parentAccount : $u;

            return [
                'id' => $u->id,
                'name' => $u->name,
                'shop_name' => $u->shop_name,
                'customer_code' => $u->customer_code ?: $owner->customer_code,
                'phone' => $u->phone,
                'parent_user_id' => $u->parent_user_id,
                'parent_shop_name' => $u->parent_user_id ? ($owner->shop_name ?: $owner->name) : null,
                'is_priority_customer' => (bool) $owner->is_priority_customer || (bool) $owner->is_priority_after_cutoff,
                'is_priority_after_cutoff' => (bool) $owner->is_priority_after_cutoff,
                'priority_inherited' => $u->parent_user_id !== null,
                'status' => $u->status,
            ];
        })->values()->all();

        return $this->apiResponse(true, 'OK', [
            'items' => $items,
            'cutoff_hour' => PriorityCustomerService::CUTOFF_HOUR,
        ]);
    }

    /**
     * Bật/tắt trạng thái khách hàng ưu tiên (gán ô màu xanh lá trên ảnh & số 2 trên phiếu in).
     * Hỗ trợ cả 2 chế độ:
     * - Mặc định (`is_priority_customer`): Ưu tiên đơn đặt trước 17h.
     * - Sau 17h (`is_priority_after_cutoff`): Kể cả khách gửi đơn muộn sau 17h vẫn gán số 2 trên phiếu in sản xuất và màu xanh trên ảnh.
     * Chỉ dành riêng cho Super Admin.
     */
    public function togglePriority(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        if (! $actor || ! $actor->isSuperAdmin()) {
            return response()->json([
                'status' => false,
                'message' => 'Chỉ Super Admin mới có quyền gán/bỏ khách hàng ưu tiên.',
            ], 403);
        }

        if ($user->is_staff !== User::IS_USER) {
            return $this->apiResponse(false, 'Không tìm thấy khách hàng.');
        }

        $owner = $user->isSubaccount() ? ($user->parentAccount ?? $user) : $user;
        $label = $owner->shop_name ?: $owner->name;

        if ($request->has('is_priority_after_cutoff') || $request->input('mode') === 'after_cutoff') {
            $nextAfterCutoff = $request->has('is_priority_after_cutoff')
                ? $request->boolean('is_priority_after_cutoff')
                : ! (bool) $owner->is_priority_after_cutoff;

            $updates = ['is_priority_after_cutoff' => $nextAfterCutoff];
            if ($nextAfterCutoff) {
                $updates['is_priority_customer'] = true;
            }

            $owner->forceFill($updates)->save();
            User::where('parent_user_id', $owner->id)->update($updates);

            PriorityCustomerService::clearCacheAndSyncAi();

            Log::info('[PriorityCustomer] Super Admin cập nhật khách hàng ưu tiên sau 17h', [
                'target_user_id' => $user->id,
                'owner_id' => $owner->id,
                'shop_name' => $label,
                'is_priority_after_cutoff' => $nextAfterCutoff,
                'is_priority_customer' => (bool) $owner->is_priority_customer,
                'staff_id' => $actor->id,
            ]);

            $message = $nextAfterCutoff
                ? "Đã gán khách ưu tiên cả sau 17h (số 2 trên phiếu in & ô màu xanh trên ảnh) cho {$label}."
                : "Đã gỡ {$label} khỏi danh sách khách ưu tiên sau 17h.";

            return $this->apiResponse(true, $message, [
                'id' => $user->id,
                'owner_id' => $owner->id,
                'is_priority_customer' => (bool) $owner->is_priority_customer,
                'is_priority_after_cutoff' => (bool) $owner->is_priority_after_cutoff,
            ]);
        }

        $next = $request->has('is_priority_customer')
            ? $request->boolean('is_priority_customer')
            : ! (bool) $owner->is_priority_customer;

        $updates = ['is_priority_customer' => $next];
        if (! $next) {
            $updates['is_priority_after_cutoff'] = false;
        }

        $owner->forceFill($updates)->save();
        User::where('parent_user_id', $owner->id)->update($updates);

        PriorityCustomerService::clearCacheAndSyncAi();

        Log::info('[PriorityCustomer] Super Admin cập nhật khách hàng ưu tiên', [
            'target_user_id' => $user->id,
            'owner_id' => $owner->id,
            'shop_name' => $label,
            'is_priority_customer' => $next,
            'staff_id' => $actor->id,
        ]);

        $message = $next
            ? "Đã gán khách hàng ưu tiên (ô màu xanh lá trước 17h) cho {$label}."
            : "Đã gỡ {$label} khỏi danh sách khách hàng ưu tiên.";

        return $this->apiResponse(true, $message, [
            'id' => $user->id,
            'owner_id' => $owner->id,
            'is_priority_customer' => (bool) $owner->is_priority_customer,
            'is_priority_after_cutoff' => (bool) $owner->is_priority_after_cutoff,
        ]);
    }

    /**
     * Danh sách khách hàng để quản lý mục "Khách hàng xe quen" (thêm / xóa khách trong mục).
     */
    public function familiarCarrierList(Request $request): JsonResponse
    {
        $customers = User::query()
            ->with('parentAccount:id,name,shop_name,customer_code,is_familiar_carrier_customer')
            ->where('is_staff', User::IS_USER)
            ->orderByDesc('is_familiar_carrier_customer')
            ->orderBy('id', 'DESC')
            ->get([
                'id',
                'name',
                'shop_name',
                'customer_code',
                'phone',
                'email',
                'parent_user_id',
                'is_familiar_carrier_customer',
                'status',
            ]);

        $ownerIds = $customers
            ->map(fn (User $u) => (int) ($u->parent_user_id ?: $u->id))
            ->unique()
            ->values()
            ->all();

        $carrierAddressesByOwner = Address::query()
            ->whereIn('user_id', $ownerIds)
            ->where('address_type', 'carrier')
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get()
            ->groupBy('user_id');

        $items = $customers->map(function (User $u) use ($carrierAddressesByOwner) {
            $owner = ($u->parent_user_id && $u->parentAccount) ? $u->parentAccount : $u;
            $ownerId = (int) $owner->id;
            $carriers = $carrierAddressesByOwner->get($ownerId, collect());
            /** @var ?Address $defaultCarrier */
            $defaultCarrier = $carriers->first();

            return [
                'id' => $u->id,
                'name' => $u->name,
                'shop_name' => $u->shop_name,
                'customer_code' => $u->customer_code ?: $owner->customer_code,
                'phone' => $u->phone,
                'parent_user_id' => $u->parent_user_id,
                'parent_shop_name' => $u->parent_user_id ? ($owner->shop_name ?: $owner->name) : null,
                'is_familiar_carrier_customer' => (bool) $owner->is_familiar_carrier_customer,
                'familiar_inherited' => $u->parent_user_id !== null,
                'default_carrier' => $defaultCarrier ? FamiliarCarrierService::savedCarrierDisplay($defaultCarrier) : null,
                'default_carrier_image' => $defaultCarrier?->image ?: null,
                'carriers_count' => $carriers->count(),
                'status' => $u->status,
            ];
        })->values()->all();

        return $this->apiResponse(true, 'OK', [
            'items' => $items,
            'auto_assign_minutes' => 60,
        ]);
    }

    /**
     * Thêm / xóa khách hàng khỏi danh sách "Khách hàng xe quen".
     */
    public function toggleFamiliarCarrier(Request $request, User $user): JsonResponse
    {
        if ($user->is_staff !== User::IS_USER) {
            return $this->apiResponse(false, 'Không tìm thấy khách hàng.');
        }

        $owner = $user->isSubaccount() ? ($user->parentAccount ?? $user) : $user;

        $next = $request->has('is_familiar_carrier_customer')
            ? $request->boolean('is_familiar_carrier_customer')
            : ! (bool) $owner->is_familiar_carrier_customer;

        $owner->forceFill(['is_familiar_carrier_customer' => $next])->save();
        User::where('parent_user_id', $owner->id)->update(['is_familiar_carrier_customer' => $next]);

        $label = $owner->shop_name ?: $owner->name;
        Log::info('[FamiliarCarrierCustomer] Cập nhật danh sách khách hàng xe quen', [
            'target_user_id' => $user->id,
            'owner_id' => $owner->id,
            'shop_name' => $label,
            'is_familiar_carrier_customer' => $next,
            'staff_id' => $request->user()?->id,
        ]);

        // Vừa thêm vào danh sách xe quen: gán luôn cho đơn đang giao đã quá 1 tiếng.
        if ($next) {
            try {
                app(FamiliarCarrierService::class)->autoAssignOverdue(60, $owner);
            } catch (Throwable $e) {
                Log::warning('[FamiliarCarrierCustomer] Lỗi kiểm tra đơn đang giao quá 1h: '.$e->getMessage());
            }
        }

        $message = $next
            ? "Đã thêm {$label} vào danh sách Khách hàng xe quen."
            : "Đã xóa {$label} khỏi danh sách Khách hàng xe quen.";

        return $this->apiResponse(true, $message, [
            'id' => $user->id,
            'owner_id' => $owner->id,
            'is_familiar_carrier_customer' => $next,
        ]);
    }
}
