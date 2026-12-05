<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Order\Exceptions\OrderItemImagesMissingException;
use App\Services\Order\OrderCreationService;
use App\Services\Upload\OrderImageUploadService;
use App\Support\CustomPhotoConfig;
use App\Support\RetailChannelConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Admin\Models\SettingField;
use Throwable;

class RetailOrderController extends Controller
{
    private const ALLOWED_UPLOAD_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'];

    public function __construct(
        private OrderImageUploadService $orderImageUploadService,
        private OrderCreationService $orderCreationService
    ) {}

    /**
     * GET /api/v1/retail/config
     * Trả về trạng thái công tắc Tắt/Bật kênh khách lẻ, % giá lẻ và ảnh Mã QR chuyển khoản.
     */
    public function config(): JsonResponse
    {
        return $this->apiResponse(true, 'OK', RetailChannelConfig::publicPayload());
    }

    /**
     * GET /api/v1/retail/catalog
     * Trả về danh mục & sản phẩm cho trang Đặt In Ảnh khách lẻ (chỉ hoạt động khi công tắc đang BẬT).
     */
    public function catalog(): JsonResponse
    {
        if (! RetailChannelConfig::isEnabled()) {
            return response()->json([
                'status' => false,
                'message' => 'Kênh đặt in khách lẻ hiện đang tạm đóng.',
            ], 403);
        }

        $retailConfig = RetailChannelConfig::publicPayload();
        $adjustmentPercent = (float) $retailConfig['price_adjustment_percent'];

        $categories = ProductCategory::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        $products = Product::query()
            ->where('is_active', true)
            ->with(['category:id,code,name', 'faceType:id,code,name', 'frameGroup:id,code,name', 'frameType:id,code,name,image'])
            ->orderBy('product_category_id')
            ->orderBy('width_cm')
            ->orderBy('height_cm')
            ->orderBy('price')
            ->get()
            ->map(function (Product $product) use ($adjustmentPercent): array {
                $basePrice = (int) $product->price;
                $retailPrice = (int) round($basePrice * (100 + $adjustmentPercent) / 100);

                return [
                    'id' => $product->id,
                    'product_category_id' => $product->product_category_id,
                    'code' => $product->code,
                    'name' => $product->name,
                    'width_cm' => (int) ($product->width_cm ?? 0),
                    'height_cm' => (int) ($product->height_cm ?? 0),
                    'price' => $basePrice,
                    'retail_price' => $retailPrice,
                    'quantity' => (int) ($product->quantity ?: 1),
                    'total_included_quantity' => $product->totalIncludedQuantity() ?: 1,
                    'color_name' => $product->color_name,
                    'orientation' => $product->orientation,
                    'size_summary' => $product->buildSizeSummary(),
                    'image' => $product->image,
                    'category' => $product->category ? [
                        'id' => $product->category->id,
                        'code' => $product->category->code,
                        'name' => $product->category->name,
                    ] : null,
                    'face_type' => $product->faceType ? [
                        'id' => $product->faceType->id,
                        'code' => $product->faceType->code,
                        'name' => $product->faceType->name,
                    ] : null,
                    'frame_group' => $product->frameGroup ? [
                        'id' => $product->frameGroup->id,
                        'code' => $product->frameGroup->code,
                        'name' => $product->frameGroup->name,
                    ] : null,
                    'frame_type' => $product->frameType ? [
                        'id' => $product->frameType->id,
                        'code' => $product->frameType->code,
                        'name' => $product->frameType->name,
                        'image' => $product->frameType->image,
                    ] : null,
                ];
            })
            ->values();

        $frameStandPrice = 20000;
        try {
            $val = SettingField::query()->where('slug', 'frame_stand_price')->value('value');
            if ($val !== null && is_numeric($val)) {
                $frameStandPrice = (int) $val;
            }
        } catch (Throwable) {
            // Default 20000
        }

        return $this->apiResponse(true, 'OK', [
            'retail_config' => $retailConfig,
            'frame_stand_price' => $frameStandPrice,
            'custom_photo_disabled_frames' => CustomPhotoConfig::getDisabledFrames(),
            'categories' => $categories,
            'products' => $products,
        ]);
    }

    /**
     * POST /api/v1/retail/upload
     * Tải ảnh nháp cho khách lẻ (Chặn cứng HTTP 403 khi công tắc TẮT, kiểm tra định dạng & magic-bytes ảnh thật).
     */
    public function upload(Request $request): JsonResponse
    {
        if (! RetailChannelConfig::isEnabled()) {
            return response()->json([
                'status' => false,
                'message' => 'Kênh đặt in khách lẻ hiện đang tắt.',
            ], 403);
        }

        $file = $request->file('file') ?? $request->file('image');
        if (! $file || ! $file->isValid()) {
            return response()->json([
                'status' => false,
                'message' => 'Vui lòng chọn tệp ảnh hợp lệ để tải lên.',
            ], 422);
        }

        // Giới hạn tối đa 15 MB / ảnh khách lẻ
        if ($file->getSize() > 15 * 1024 * 1024) {
            return response()->json([
                'status' => false,
                'message' => 'Dung lượng ảnh vượt quá giới hạn 15MB.',
            ], 422);
        }

        $ext = Str::lower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, self::ALLOWED_UPLOAD_EXTENSIONS, true)) {
            return response()->json([
                'status' => false,
                'message' => 'Chỉ chấp nhận tệp hình ảnh định dạng JPG, PNG, WEBP, HEIC.',
            ], 422);
        }

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $imgInfo = @getimagesize($file->getRealPath());
            if (! is_array($imgInfo) || empty($imgInfo[0]) || empty($imgInfo[1])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Tệp tải lên không phải là hình ảnh hợp lệ.',
                ], 422);
            }
        }

        DB::beginTransaction();
        $path = null;
        $reused = false;

        try {
            $path = $this->orderImageUploadService->store(
                $file,
                null,
                'orders',
                null,
                $reused
            );

            DB::commit();

            return $this->apiResponse(true, 'Tải ảnh lên thành công.', '/storage/'.$path);
        } catch (Throwable $e) {
            DB::rollBack();

            if (! empty($path) && ! $reused) {
                Storage::disk('public')->delete($path);
            }

            return response()->json([
                'status' => false,
                'message' => 'Không thể lưu ảnh: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/v1/retail/orders
     * Tạo đơn hàng khách lẻ:
     * - Bắt buộc công tắc đang BẬT (nếu TẮT trả HTTP 403).
     * - Tự động gắn/tạo tài khoản khách lẻ `is_walk_in = true` theo SĐT.
     * - Áp dụng % tăng/giảm giá lẻ (`RetailChannelConfig::priceAdjustmentPercent()`).
     * - Bắt buộc 100% chuyển khoản xong mới in (`payment_required_before_production = true`), không ship COD.
     */
    public function store(Request $request): JsonResponse
    {
        if (! RetailChannelConfig::isEnabled()) {
            return response()->json([
                'status' => false,
                'message' => 'Kênh đặt in khách lẻ hiện đang tắt.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'customer_name' => ['required', 'string', 'min:2', 'max:120'],
            'customer_phone' => ['required', 'string', 'min:9', 'max:15'],
            'address_line' => ['required', 'string', 'min:5', 'max:255'],
            'province' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'items.*.images' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.images.*' => ['required', 'string', 'max:500', 'not_regex:/(^|\/)\.\.(\/|\z)/'],
            'items.*.orientation' => ['nullable', 'string', 'in:portrait,landscape'],
            'items.*.has_stand' => ['nullable', 'boolean'],
            'items.*.has_hook' => ['nullable', 'boolean'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ], [
            'customer_name.required' => 'Vui lòng nhập họ và tên người nhận.',
            'customer_phone.required' => 'Vui lòng nhập số điện thoại nhận hàng.',
            'address_line.required' => 'Vui lòng nhập địa chỉ nhận hàng chi tiết.',
            'items.required' => 'Vui lòng chọn ít nhất 1 sản phẩm và tải ảnh cần in.',
            'items.*.images.required' => 'Vui lòng tải ảnh cần in cho sản phẩm.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first() ?: 'Dữ liệu đặt hàng chưa hợp lệ.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $cleanPhone = preg_replace('/[^0-9]/', '', (string) $validated['customer_phone']) ?? '';

        if (! preg_match('/^0[0-9]{8,10}$/', $cleanPhone)) {
            return response()->json([
                'status' => false,
                'message' => 'Số điện thoại không đúng định dạng (10-11 chữ số, bắt đầu bằng số 0).',
            ], 422);
        }

        $customerName = trim((string) $validated['customer_name']);
        $addressLine = trim((string) $validated['address_line']);
        $province = trim((string) ($validated['province'] ?? ''));
        $retailMarkup = RetailChannelConfig::priceAdjustmentPercent();

        try {
            $customer = $this->resolveOrCreateRetailWalkInCustomer(
                $customerName,
                $cleanPhone,
                $addressLine,
                $province,
                $retailMarkup
            );

            $orderPayload = [
                'customer_name' => $customerName,
                'customer_phone' => $cleanPhone,
                'delivery_name' => $customerName,
                'delivery_phone' => $cleanPhone,
                'address_line' => $addressLine,
                'province' => $province,
                'notes' => ! empty($validated['notes'])
                    ? '[KHÁCH LẺ WEB] '.trim((string) $validated['notes'])
                    : '[KHÁCH LẺ WEB - Chuyển khoản trước khi in]',
                'rush' => false,
                // Chốt cứng 100%: đơn khách lẻ bắt buộc chuyển khoản xong mới in (không ship COD).
                // Đặt ngay lúc tạo để StartOrderProcessingJob (OrderCreated) không claim được đơn.
                'force_payment_hold' => true,
                'items' => array_map(static function (array $item): array {
                    return [
                        'product_id' => (int) $item['product_id'],
                        'quantity' => (int) $item['quantity'],
                        'images' => array_values($item['images']),
                        'orientation' => $item['orientation'] ?? null,
                        'has_stand' => (bool) ($item['has_stand'] ?? false),
                        'has_hook' => (bool) ($item['has_hook'] ?? false),
                        'notes' => $item['notes'] ?? null,
                    ];
                }, $validated['items']),
            ];

            $order = $this->orderCreationService->create(
                $orderPayload,
                $customer,
                $customer,
                silent: true
            );

            return $this->apiResponse(true, 'Đặt đơn thành công! Vui lòng quét mã QR chuyển khoản để xưởng tiến hành in.', $this->formatRetailOrderResponse($order));
        } catch (OrderItemImagesMissingException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => ['items' => $e->itemErrors()],
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Không thể tạo đơn hàng: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * GET /api/v1/retail/orders/track?code=...&phone=...
     * Tra cứu đơn hàng khách lẻ: Bắt buộc khớp đồng thời cả Mã đơn VÀ Số điện thoại (chống IDOR).
     */
    public function track(Request $request): JsonResponse
    {
        if (! RetailChannelConfig::isEnabled()) {
            return response()->json([
                'status' => false,
                'message' => 'Kênh đặt in khách lẻ hiện đang tắt.',
            ], 403);
        }

        $code = Str::upper(trim((string) $request->query('code', '')));
        $phone = preg_replace('/[^0-9]/', '', (string) $request->query('phone', '')) ?? '';

        if ($code === '' || $phone === '') {
            return response()->json([
                'status' => false,
                'message' => 'Vui lòng nhập đầy đủ Mã đơn hàng và Số điện thoại đặt hàng.',
            ], 422);
        }

        // Walk-in orders only: a B2B order must never be readable from this public page.
        $order = Order::query()
            ->with(['items.product'])
            ->where('code', $code)
            ->whereHas('user', fn ($user) => $user->where('is_walk_in', true))
            ->first();

        if (! $order) {
            return response()->json([
                'status' => false,
                'message' => 'Không tìm thấy đơn hàng khớp với Mã đơn và Số điện thoại này.',
            ], 404);
        }

        $orderPhones = array_filter([
            preg_replace('/[^0-9]/', '', (string) $order->customer_phone),
            preg_replace('/[^0-9]/', '', (string) $order->delivery_phone),
        ]);

        if (! in_array($phone, $orderPhones, true)) {
            return response()->json([
                'status' => false,
                'message' => 'Không tìm thấy đơn hàng khớp với Mã đơn và Số điện thoại này.',
            ], 404);
        }

        return $this->apiResponse(true, 'OK', $this->formatRetailOrderResponse($order));
    }

    private function resolveOrCreateRetailWalkInCustomer(
        string $name,
        string $phone,
        string $addressLine,
        string $province,
        float $retailMarkupPercent
    ): User {
        return DB::transaction(function () use ($name, $phone, $addressLine, $province, $retailMarkupPercent): User {
            $owner = User::query()->where('phone', $phone)->first();

            if ($owner?->is_walk_in && $owner->is_staff === User::IS_USER) {
                $owner->forceFill([
                    'name' => $name,
                    'shop_name' => $name,
                    'payment_before_production' => true,
                    'price_adjustment' => $retailMarkupPercent,
                ])->save();

                return $owner;
            }

            $customer = User::create([
                'name' => $name,
                'shop_name' => $name,
                'username' => 'kl_'.Str::lower(Str::random(8)),
                'email' => $this->generateWalkInEmail($phone),
                // `users.phone` is unique: when a shop or staff account already owns it, the walk-in account
                // goes without (the order keeps the phone) instead of filing a public order under that account.
                'phone' => $owner ? null : $phone,
                'password' => Hash::make(Str::random(32)),
                'is_staff' => User::IS_USER,
                'is_walk_in' => true,
                'status' => User::ACTIVE,
                'rush_limit' => 5,
            ]);

            $customer->forceFill([
                'payment_before_production' => true,
                'price_adjustment' => $retailMarkupPercent,
            ])->save();

            Address::create([
                'user_id' => $customer->id,
                'name' => $name,
                'phone' => $phone,
                'address_type' => 'other',
                'address_line' => $addressLine,
                'province' => $province !== '' ? $province : null,
                'is_default' => true,
            ]);

            return $customer;
        });
    }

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
     * @return array<string, mixed>
     */
    private function formatRetailOrderResponse(Order $order): array
    {
        $cfg = RetailChannelConfig::publicPayload();
        $totalAmount = (int) $order->total_amount;
        $transferNote = config('brand.payment_note_prefix').' '.$order->code;
        $fallbackVietQr = sprintf(
            'https://img.vietqr.io/image/%s-%s-print.png?amount=%d&addInfo=%s&accountName=%s',
            rawurlencode((string) $cfg['bank_code']),
            rawurlencode((string) $cfg['bank_account_number']),
            $totalAmount,
            rawurlencode($transferNote),
            rawurlencode((string) $cfg['bank_account_name'])
        );

        return [
            'id' => $order->id,
            'code' => $order->code,
            'status' => $order->status,
            'payment_confirmed' => (bool) $order->payment_confirmed,
            'payment_required_before_production' => (bool) $order->payment_required_before_production,
            'total_amount' => $totalAmount,
            'price_adjustment_applied' => (float) ($order->price_adjustment_applied ?? 0),
            'customer_name' => $order->delivery_name ?: $order->customer_name,
            'customer_phone' => $order->delivery_phone ?: $order->customer_phone,
            'address_line' => $order->address_line ?: $order->delivery_address,
            'province' => $order->province,
            'notes' => $order->notes,
            'created_at' => $order->created_at?->toIso8601String(),
            'payment_qr' => [
                'custom_qr_image_url' => $cfg['qr_image_url'],
                'vietqr_url' => $fallbackVietQr,
                'qr_display_url' => $cfg['qr_image_url'] ?: $fallbackVietQr,
                'bank_name' => $cfg['bank_name'],
                'bank_code' => $cfg['bank_code'],
                'bank_account_number' => $cfg['bank_account_number'],
                'bank_account_name' => $cfg['bank_account_name'],
                'amount' => $totalAmount,
                'transfer_note' => $transferNote,
            ],
            'items' => $order->items->map(static function ($item): array {
                $unitPrice = (int) ($item->base_price ?? $item->price ?? 0);
                $lineTotal = (int) ($item->line_total ?? ($unitPrice * (int) $item->quantity));

                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product_name ?: ($item->product?->name ?? 'Sản phẩm in'),
                    'quantity' => (int) $item->quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'orientation' => $item->orientation,
                    'has_stand' => (bool) $item->has_stand,
                    'has_hook' => (bool) $item->has_hook,
                    'images' => is_array($item->images) ? $item->images : [],
                    'status' => $item->status,
                ];
            })->values()->all(),
        ];
    }
}
