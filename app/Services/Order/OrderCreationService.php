<?php

namespace App\Services\Order;

use App\Events\Order\OrderCreated;
use App\Events\Order\OrderStatusChanged;
use App\Models\Address;
use App\Models\CustomerConvention;
use App\Models\CustomerProductDiscount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\OrderStatusLog;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Observers\OrderObserver;
use App\Services\DriveIntake\FolderCatalogDictionary;
use App\Services\DriveIntake\FolderNameParser;
use App\Services\Order\Exceptions\OrderItemImagesMissingException;
use App\Services\OrderCodeGenerator;
use App\Services\OrderRecognitionService;
use App\Services\Upload\OrderImageUploadService;
use App\Support\CustomerPolicy;
use App\Support\CustomPhotoConfig;
use App\Support\ResolvesOriginalImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Admin\Models\SettingField;
use RuntimeException;
use Throwable;

/**
 * Nơi DUY NHẤT tạo đơn hàng: khách tự đặt (Modules/User) và admin tạo hộ khách
 * (Modules/Admin) đều đi qua đây.
 *
 * Lý do gom về một chỗ: tiền của đơn (giá bộ + phụ kiện + chiết khấu khách +
 * phụ thu ảnh vượt cỡ + phụ phí đơn gấp) được tính bằng hàng trăm dòng logic.
 * Hai đường tạo đơn = hai bản sao logic = sớm muộn cũng lệch tiền, mà lệch tiền
 * thì không ai báo lỗi — chỉ có sổ kế toán sai.
 */
class OrderCreationService
{
    use ResolvesOriginalImage;

    /**
     * Hậu tố thay số thứ tự cho ảnh bìa album trong tên file.
     * Giữ ASCII: tên file này đi tiếp sang máy AI/upscale ở xưởng (Windows,
     * script Python, URL) nên dấu tiếng Việt dễ vỡ encoding.
     */
    private const COVER_IMAGE_LABEL = 'ANH-BIA';

    private const COVER_FRONT_IMAGE_LABEL = 'BIA-MAT-TRUOC_ANH-BIA';

    private const COVER_BACK_IMAGE_LABEL = 'BIA-MAT-SAU_ANH-BIA';

    private const BOX_IMAGE_LABEL = 'ANH-HOP';

    public function isCoverImageUrl(string $imageUrl): bool
    {
        $u = trim($imageUrl);
        if ($u === '') {
            return false;
        }
        $query = (string) (parse_url($u, PHP_URL_QUERY) ?? '');
        if ($query !== '') {
            parse_str($query, $params);
            if (($params['role'] ?? null) === 'inner') {
                return false;
            }
            if (($params['role'] ?? null) === 'cover') {
                return true;
            }
        }
        $path = (string) (parse_url($u, PHP_URL_PATH) ?? $u);

        return str_contains($path, '/covers/')
            || preg_match('/_'.self::COVER_IMAGE_LABEL.'(_x\d+)?(_preview)?\.[^.]+$/', $path) === 1;
    }

    private function isBoxImageUrl(string $imageUrl): bool
    {
        $u = trim($imageUrl);
        if ($u === '') {
            return false;
        }
        $query = (string) (parse_url($u, PHP_URL_QUERY) ?? '');
        if ($query !== '') {
            parse_str($query, $params);
            if (($params['role'] ?? null) === 'box') {
                return true;
            }
            if (in_array($params['role'] ?? null, ['inner', 'cover'], true)) {
                return false;
            }
        }
        $path = (string) (parse_url($u, PHP_URL_PATH) ?? $u);

        return str_contains($path, '/boxes/')
            || preg_match('/_'.self::BOX_IMAGE_LABEL.'(_x\d+)?(_preview)?\.[^.]+$/', $path) === 1;
    }

    public function __construct(
        protected OrderCodeGenerator $codeGenerator,
        protected OrderRecognitionService $recognition,
        protected FrameComboMatcher $comboMatcher = new FrameComboMatcher,
    ) {}

    /**
     * Tạo đơn hàng mới từ payload ĐÃ QUA FormRequest.
     *
     * @param  array<string, mixed>  $payload  Dữ liệu đơn (shape như OrderStoreRequest)
     * @param  User  $owner  Tài khoản ĐỨNG TÊN đơn → `orders.user_id`
     * @param  User  $actor  Người bấm nút tạo → `order_status_logs.user_id` (truy vết admin tạo hộ)
     * @param  bool  $silent  true = KHÔNG gửi thông báo "đơn mới" cho khách (admin tạo hộ)
     *
     * @throws OrderItemImagesMissingException Khi có sản phẩm chưa đủ ảnh tối thiểu
     */
    public function create(array $payload, User $owner, User $actor, bool $silent = false): Order
    {
        DB::beginTransaction();

        try {
            // Nhân viên (sub-account) đặt đơn hộ cửa hàng: thông tin khách hàng (tên,
            // SĐT, tên cửa hàng, địa chỉ) phải lấy theo tài khoản chủ (parentAccount),
            // không phải theo nhân viên. Vẫn giữ user_id = tài khoản đứng tên để truy
            // vết người đặt và để nhân viên nhìn thấy đơn của mình (visibleOrderUserIds).
            $customer = $owner->parentAccount ?? $owner;

            // CHÍNH SÁCH KHÁCH HÀNG (13/09/2026) đọc ĐÚNG MỘT LẦN ở đây rồi chép lên đơn
            // (`price_adjustment_applied`, `payment_required_before_production`) — đổi chính
            // sách về sau không đụng tới đơn này (quy tắc 4).
            $policy = CustomerPolicy::for($customer);
            $priceAdjustment = $policy->priceAdjustmentPercent();
            $isSuperAdmin = $actor->isSuperAdmin();

            $resolvedItems = $this->resolveOrderItemsForPricing(
                $payload['items'] ?? [],
                $customer,
                $priceAdjustment,
                allowInactiveProducts: $isSuperAdmin
            );
            $itemErrors = $this->buildMinimumImagesErrors($resolvedItems);

            if ($itemErrors !== []) {
                throw new OrderItemImagesMissingException($itemErrors);
            }

            $missingFileErrors = $this->buildMissingImageFilesErrors($resolvedItems, $owner);

            if ($missingFileErrors !== []) {
                throw new OrderItemImagesMissingException(
                    $missingFileErrors,
                    OrderItemImagesMissingException::FILES_GONE_MESSAGE
                );
            }

            $totalAmount = 0;

            foreach ($resolvedItems as $item) {
                $totalAmount += (int) ($item['resolved_line_total'] ?? 0);
            }

            // Đơn gấp:
            // - Chỉ khi khách tự tích gấp thì tính số lần như bình thường (quota tháng, phụ phí nếu quá lượt).
            // - Nhân viên đặt hộ / tích hộ thì KHÔNG tính số lần của khách và KHÔNG thu phụ phí.
            // - Nếu caller đã xác định rõ cờ `is_staff_rush` trong payload (caller nội bộ dựng payload): ưu tiên dùng giá trị đó.
            $surcharge = 0;
            $isStaffRush = false;
            if ($this->payloadBoolean($payload, 'rush')) {
                if (array_key_exists('is_staff_rush', $payload)) {
                    $isStaffRush = $this->payloadBoolean($payload, 'is_staff_rush');
                    if (! $isStaffRush) {
                        $used = $owner->rushUsedThisMonth();
                        if ($used >= $owner->rush_limit) {
                            $surcharge = (int) round($totalAmount * Order::RUSH_SURCHARGE_RATE);
                        }
                    }
                } elseif ($silent || ($actor->id !== $owner->id && $actor->isAdminOrSuperAdmin())) {
                    $isStaffRush = true;
                    $surcharge = 0;
                } else {
                    $used = $owner->rushUsedThisMonth();
                    if ($used >= $owner->rush_limit) {
                        $surcharge = (int) round($totalAmount * Order::RUSH_SURCHARGE_RATE);
                    }
                }
            }
            $totalAmount += $surcharge;

            // Giữ nguyên cách gọi: generator tự mở transaction lồng + lockForUpdate
            // trên `order_year_counters`. Tự sinh mã ở ngoài là trùng mã đơn.
            $code = $this->codeGenerator->generate();

            // L?y ??a ch? th?c t? c?a kh?ch (kh?ng l?y ??a ch? carrier)
            $address = $customer->addresses()->where('address_type', '!=', 'carrier')->orderByDesc('is_default')->first()
                ?? $customer->addresses()->orderByDesc('is_default')->first();

            $addressLine = trim((string) ($payload['address_line'] ?? ''));
            $province = trim((string) ($payload['province'] ?? ''));

            // Khi khách tự tạo đơn trên Web (User), frontend gửi địa chỉ nhà trong delivery_address và không gửi address_line.
            // Không lấy địa chỉ nhà đó gán vào delivery_address (Số xe / Nhà xe) hay ghi đè bảng addresses (carrier).
            $payloadDeliveryAddress = trim((string) ($payload['delivery_address'] ?? ''));
            $isCustomerActor = $actor && $actor->is_staff === User::IS_USER;
            if ($isCustomerActor && $addressLine === '' && $payloadDeliveryAddress !== '') {
                $addressLine = $payloadDeliveryAddress;
                $payloadDeliveryAddress = '';
            }

            if ($addressLine === '' && $address && $address->address_type !== 'carrier') {
                $addressLine = $address->address_line ?? '';
                $province = $address->province ?? '';
            }

            // Tự động điền Số ĐT xe / Nhà xe nếu chưa được truyền trong payload
            $deliveryAddress = $payloadDeliveryAddress;
            if ($deliveryAddress === '') {
                $deliveryAddress = Order::resolveLatestCarrierInfo(
                    $owner->id,
                    $customer->phone ?? ($payload['customer_phone'] ?? null),
                    $customer->name ?? ($payload['customer_name'] ?? null),
                ) ?? '';
            }

            // Chỉ khởi tạo bản ghi nhà xe nếu khách CHƯA có bất kỳ bản ghi address_type = 'carrier' nào
            // và tuyệt đối KHÔNG ghi đè nhà xe đã lưu của khách.
            if ($deliveryAddress !== '' && ! $isCustomerActor) {
                $hasCarrier = Address::where('user_id', $owner->id)
                    ->where('address_type', 'carrier')
                    ->exists();
                if (! $hasCarrier) {
                    $homeLine = trim((string) ($address->address_line ?? ''));
                    $homeFull = trim($homeLine.(! empty($address?->province) ? ', '.$address->province : ''));
                    if (mb_strtolower($deliveryAddress) !== mb_strtolower($homeLine) && mb_strtolower($deliveryAddress) !== mb_strtolower($homeFull)) {
                        Address::create([
                            'user_id' => $owner->id,
                            'address_type' => 'carrier',
                            'name' => null,
                            'phone' => null,
                            'address_line' => $deliveryAddress,
                            'is_default' => true,
                        ]);
                    }
                }
            }

            $isMaterialOrder = ! empty($resolvedItems) && collect($resolvedItems)->every(
                static fn (array $item): bool => ! empty($item['is_material'])
            );
            $initialStatus = $isMaterialOrder ? Order::STATUS_DELIVERED : Order::STATUS_CREATED;
            $isSampleOrder = ! $isMaterialOrder && Order::isSampleOrderPayload($payload, $resolvedItems);
            $isOverDebtLimit = ! $isMaterialOrder && $policy->exceedsDebtLimit($totalAmount);
            // `force_payment_hold`: caller nội bộ (đơn khách lẻ) — set TRƯỚC OrderCreated để job xử lý không kịp claim.
            $requiresPaymentBeforeProduction = $policy->paymentBeforeProduction() || $isSampleOrder || $isOverDebtLimit
                || $this->payloadBoolean($payload, 'force_payment_hold');

            $attributes = [
                'code' => $code,
                'user_id' => $owner->id,
                'status' => $initialStatus,
                'delivered_at' => $isMaterialOrder ? now() : null,
                'sort_order' => 1,
                'payment_status' => 'unpaid',
                'total_amount' => $totalAmount,
                'customer_name' => $customer->name,
                'customer_phone' => $customer->phone,
                'shop_name' => $customer->shop_name,
                'delivery_name' => $payload['delivery_name'] ?? null,
                'couple_name' => $payload['couple_name'] ?? null,
                'bride_name' => $payload['bride_name'] ?? null,
                'groom_name' => $payload['groom_name'] ?? null,
                'delivery_phone' => $payload['delivery_phone'] ?? null,
                'delivery_address' => $deliveryAddress !== '' ? $deliveryAddress : null,
                'address_line' => $addressLine !== '' ? $addressLine : null,
                'province' => $province !== '' ? $province : null,
                'postal_code' => $address?->postal_code,
                'delivery_notes' => $payload['delivery_notes'] ?? null,
                'expected_delivery_at' => $payload['expected_delivery_at'] ?? null,
                'rush' => $this->payloadBoolean($payload, 'rush'),
                'is_staff_rush' => $isStaffRush,
                'rush_surcharge' => $surcharge,
                'color_test' => $this->payloadBoolean($payload, 'color_test'),
                'split_delivery' => $this->payloadBoolean($payload, 'split_delivery'),
                'notes' => $payload['notes'] ?? null,
                'price_adjustment_applied' => $priceAdjustment,
                'payment_required_before_production' => $requiresPaymentBeforeProduction,
            ];

            // Admin tạo hộ: khách KHÔNG được nhận thông báo "đơn mới" cho đơn mà
            // chính họ không bấm tạo. Chỉ tắt ĐÚNG phần thông báo trong observer —
            // mọi side-effect khác (cache thống kê, event, sync kế toán) vẫn chạy.
            // Đường khách tự đặt ($silent = false) không đụng tới cờ này.
            $order = $silent
                ? OrderObserver::withoutCustomerNotifications(static fn (): Order => Order::create($attributes))
                : Order::create($attributes);

            $itemIndex = 0;
            $consumedSources = [];
            foreach ($resolvedItems as $item) {
                $itemIndex++;
                $this->persistOrderItem($order, $owner, $item, $itemIndex, null, $consumedSources);
            }

            // Người bấm tạo được ghi vào log (không phải người đứng tên đơn) để sau
            // này còn biết đơn nào do admin tạo hộ.
            $note = $isMaterialOrder ? 'Đơn hàng vật tư mới được tạo.' : 'Đơn hàng mới được tạo.';
            if ((int) $actor->id !== (int) $owner->id) {
                $note .= $isMaterialOrder
                    ? ' Đơn hàng được '.$actor->name.' tạo hộ và chuyển sang Đã giao.'
                    : ' Đơn hàng được '.$actor->name.' tạo hộ.';
            } elseif ($isMaterialOrder) {
                $note .= ' Đơn hàng chuyển sang Đã giao.';
            }
            if (! $isMaterialOrder && $requiresPaymentBeforeProduction && ! $isOverDebtLimit) {
                $note .= ($isSampleOrder && ! $policy->paymentBeforeProduction())
                    ? ' Đơn hàng mẫu chờ thanh toán — cửa hàng sẽ đưa vào sản xuất sau khi xác nhận đã nhận tiền.'
                    : ' Đơn chờ thanh toán — cửa hàng sẽ đưa vào sản xuất sau khi xác nhận đã nhận tiền.';
            }

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => $initialStatus,
                'user_id' => $actor->id,
                'note' => $note,
            ]);

            DB::commit();

            // Ảnh nháp chỉ được dọn khi đơn đã ghi CHẮC vào DB. Trước đây việc xoá nằm
            // ngay trong vòng lặp, tức trong transaction: rollback là đơn không có mà
            // ảnh nháp của khách cũng bay, khách phải tải lại từ đầu.
            $this->purgeConsumedDraftSources($consumedSources);

            // OrderCreated → DispatchOrderCreationJobs queues StartOrderProcessingJob right away (no edit window).
            // Accountant sync is not here: it runs at the milestone (AccountantSyncMilestone, SyncCheckedOrder).
            if (! $this->payloadBoolean($payload, 'skip_auto_ai_dispatch')) {
                OrderCreated::dispatch($order);
            }

            // Chỉ đơn vật tư tạo xong mới chuyển ngay sang trạng thái đã giao (kích hoạt đồng bộ hoá đơn và trừ kho)
            if ($initialStatus === Order::STATUS_DELIVERED) {
                OrderStatusChanged::dispatch($order, Order::STATUS_CREATED, Order::STATUS_DELIVERED);
            }

            // Xóa file vật lý lưu trên Laravel Storage để giảm tải dung lượng ổ cứng
            // TODO: Không thể xóa ngay ở đây vì Workshop và AI Recognition Job chạy nền cần download ảnh.
            // Nên chuyển logic xóa ảnh sang thư mục con cronjob hoặc xử lý sau khi Workshop callback trả về.

            $order->load(['items.product']);

            return $order;
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }
    }

    /**
     * @param  array<int, string>  $images
     */
    public function createPhotoCodes(Order $order, OrderItem $orderItem, int $itemIndex, array $images): void
    {
        if ($images === []) {
            return;
        }

        $sequence = 1;
        foreach ($images as $image) {
            if (! is_string($image)) {
                continue;
            }

            $image = trim($image);
            if ($image === '') {
                continue;
            }

            $code = $this->buildPhotoCode($order->code, $itemIndex, $sequence);
            $filename = $this->buildPhotoFilename($orderItem, $sequence, $image);

            OrderItemPhoto::create([
                'order_item_id' => $orderItem->id,
                'code' => $code,
                'group_qr_payload' => $this->recognition->buildGroupQrPayload($order->code, $orderItem),
                'sequence' => $sequence,
                'filename' => $filename,
            ]);

            $sequence++;
        }
    }

    /**
     * The `order_items` money columns of one line resolved by `resolveOrderItemsForPricing()`.
     * Every writer of a priced line (create, edit, "stop at printed → meka") goes through here
     * so a new money column cannot be saved by one path and forgotten by another.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public function pricingAttributes(array $item): array
    {
        return [
            'base_price' => $item['resolved_base_price'] ?? 0,
            'included_quantity' => $item['included_quantity'] ?? 0,
            'uploaded_quantity' => $item['uploaded_quantity'] ?? 0,
            'extra_quantity' => $item['extra_quantity'] ?? 0,
            'extra_image_price' => $item['resolved_extra_image_price'] ?? 0,
            'discount_type' => $item['resolved_discount_type'] ?? null,
            'discount_value' => $item['resolved_discount_value'] ?? 0,
            'discount_amount' => $item['resolved_discount_amount'] ?? 0,
            'line_total' => $item['resolved_line_total'] ?? 0,
            'stand_price' => $item['resolved_stand_price'] ?? 0,
            'box_price' => $item['resolved_box_price'] ?? 0,
            'box_quantity' => $item['resolved_box_quantity'] ?? (int) ($item['quantity'] ?? 1),
            'lining_price' => $item['resolved_lining_price'] ?? 0,
            'display_size_breakdown' => $item['resolved_display_size_breakdown'] ?? null,
            'frame_combo_id' => $item['resolved_frame_combo_id'] ?? null,
            'frame_combo_code' => $item['resolved_frame_combo_code'] ?? null,
            'frame_combo_name' => $item['resolved_frame_combo_name'] ?? null,
            'frame_combo_price' => $item['resolved_frame_combo_price'] ?? null,
        ];
    }

    /**
     * Tính lại toàn bộ tiền của từng dòng sản phẩm (giá bộ, phụ kiện, chiết khấu
     * khách, phụ thu ảnh vượt cỡ) từ dữ liệu gốc trong DB.
     *
     * ⚠️ $customer phải là TÀI KHOẢN CHỦ SHOP (`parentAccount ?? owner`) chứ không
     * phải người bấm nút: chiết khấu là thoả thuận với KHÁCH. Truyền nhầm admin vào
     * đây thì đơn mất chiết khấu mà không ai báo lỗi — sai tiền im lặng.
     *
     * @param  array<int, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    /**
     * Ghi MỘT dòng sản phẩm của đơn: chốt thuộc tính, dọn ảnh vào thư mục đơn, sinh mã ảnh.
     *
     * Trích NGUYÊN VĂN từ thân vòng lặp của `create()` để đường TẠO ĐƠN và đường
     * ADMIN SỬA ĐƠN dùng chung đúng một bản. Nếu chép ra thành hai, chỉ cần lệch một
     * chi tiết (tên sản phẩm ghép của BKTC, nhãn cỡ trong tên file, lát cắt
     * `display_size_breakdown`) là hàng ra xưởng khác nhau tuỳ đơn được tạo hay được sửa.
     *
     * @param  array<string, mixed>  $item  một phần tử đã qua `resolveOrderItemsForPricing()`
     * @param  OrderItem|null  $existing  null = tạo dòng mới; có = ghi đè dòng đang có
     */
    public function persistOrderItem(
        Order $order,
        User $owner,
        array $item,
        int $itemIndex,
        ?OrderItem $existing = null,
        array &$consumedSources = []
    ): OrderItem {
        $quantity = (int) ($item['quantity'] ?? 1);
        /** @var Product $product */
        $product = $item['resolved_product'];
        $sizeText = $product->buildSizeSummary();

        $isCustomSize = ! empty($item['is_custom_size']) || ! empty($item['custom_width_cm']);
        $isCategoryCustomSize = $isCustomSize && CustomPhotoConfig::isCategoryCustomSizeSupported($product);
        $isAclCustomSize = $isCustomSize && ! $isCategoryCustomSize;
        $isBKTC = ProductCategory::isCustomFrameSetName($product->category?->code, $product->category?->name);

        $customFrameCode = trim((string) ($item['custom_frame_code'] ?? ''));
        $hasCustomFrame = $customFrameCode !== ''
            && ! in_array(strtoupper($customFrameCode), ['KV', 'KHONG', 'KHONG_KHUNG', 'NONE'], true);
        $hasCustomEdge = ! empty($item['custom_has_edge']);
        $edgeText = '';
        if ($hasCustomEdge) {
            $rawEdgeColor = strtoupper(trim((string) ($item['custom_edge_color'] ?? 'MT')));
            $edgeText = ($rawEdgeColor === 'MB' || str_contains($rawEdgeColor, 'BẠC') || str_contains($rawEdgeColor, 'SILVER'))
                ? 'Viền Bạc'
                : 'Viền Trắng';
        }

        if ($isCategoryCustomSize) {
            $customWidth = (float) ($item['custom_width_cm'] ?? $item['width_cm'] ?? $product->width_cm);
            $customHeight = (float) ($item['custom_height_cm'] ?? $item['height_cm'] ?? $product->height_cm);
            $customWidthClean = (floor($customWidth) == $customWidth) ? (int) $customWidth : $customWidth;
            $customHeightClean = (floor($customHeight) == $customHeight) ? (int) $customHeight : $customHeight;
            $pricingSizeLabel = $item['pricing_size_label'] ?? CustomPhotoConfig::formatProductSizeLabel($product);
            $productName = trim($product->name.' - Kích thước khác: '.$customWidthClean.'x'.$customHeightClean.' cm'.($pricingSizeLabel ? ' (Áp giá '.$pricingSizeLabel.')' : ''), ' -');
            $facePrice = null;
            $framePrice = null;
        } elseif ($isAclCustomSize) {
            $customWidth = (float) ($item['custom_width_cm'] ?? $item['width_cm'] ?? $product->width_cm);
            $customHeight = (float) ($item['custom_height_cm'] ?? $item['height_cm'] ?? $product->height_cm);
            $customWidthClean = (floor($customWidth) == $customWidth) ? (int) $customWidth : $customWidth;
            $customHeightClean = (floor($customHeight) == $customHeight) ? (int) $customHeight : $customHeight;
            $pricingSizeLabel = $item['pricing_size_label'] ?? null;
            $facePrice = $item['resolved_face_price'] ?? ($item['face_price'] ?? null);
            $framePrice = $item['resolved_frame_price'] ?? ($item['frame_price'] ?? null);
            $sizeStr = "{$customWidthClean}x{$customHeightClean}";
            $faceRaw = mb_strtoupper(trim((string) ($item['custom_material'] ?? $product->faceType?->name ?? '4K')), 'UTF-8');
            $faceCode = str_contains($faceRaw, '8K') ? '8K' : ((str_contains($faceRaw, 'SẦN') || str_contains($faceRaw, 'SAN')) ? 'SAN' : '4K');
            $prodName = trim((string) $product->name);
            if ($hasCustomFrame && $prodName !== '' && preg_match('/\d+(?:\.\d+)?\s*[xX*×]\s*\d+(?:\.\d+)?/u', $prodName)) {
                $productName = (string) preg_replace('/\d+(?:\.\d+)?\s*[xX*×]\s*\d+(?:\.\d+)?/u', $sizeStr, $prodName, 1);
                if ($edgeText !== '') {
                    $productName .= " {$edgeText}";
                }
            } elseif ($hasCustomFrame) {
                $frameLabel = trim((string) ($item['custom_frame_color'] ?? $customFrameCode));
                $productName = trim("{$sizeStr} {$faceCode} {$frameLabel}".($edgeText !== '' ? " {$edgeText}" : ''));
            } else {
                $productName = trim("{$sizeStr} {$faceCode}".($edgeText !== '' ? " {$edgeText}" : ''));
            }
        } elseif ($isBKTC) {
            $names = [];
            $breakdown = $item['resolved_display_size_breakdown'] ?? [];
            foreach ($breakdown as $bd) {
                $bdName = trim($bd['name'] ?? '');
                $w = $bd['width_cm'] ?? '';
                $h = $bd['height_cm'] ?? '';
                $sizePattern = $w.'[xX*×]'.$h;
                if ($bdName !== '' && ! preg_match('/'.$sizePattern.'/i', $bdName)) {
                    $bdName .= ' ('.$w.'x'.$h.')';
                }
                if ($bdName !== '') {
                    $names[] = $bdName;
                }
            }
            $productName = 'Bộ khung tự chọn: '.implode(', ', $names);
            $customWidth = $product->width_cm;
            $customHeight = $product->height_cm;
            $pricingSizeLabel = null;
            $facePrice = null;
            $framePrice = null;
        } else {
            $productName = trim($product->name.($sizeText ? ' - '.$sizeText : ''), ' -');
            $customWidth = $product->width_cm;
            $customHeight = $product->height_cm;
            $pricingSizeLabel = null;
            $facePrice = null;
            $framePrice = null;
        }

        $attributes = [
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_code' => $isAclCustomSize ? 'ACL' : $product->code,
            'product_name' => $productName,
            'width_cm' => $customWidth,
            'height_cm' => $customHeight,
            'is_custom_size' => $isCustomSize,
            'pricing_size_label' => $pricingSizeLabel,
            'face_price' => $facePrice,
            'frame_price' => $framePrice,
            'face_type_name' => $product->faceType?->name ?? ($item['custom_material'] ?? '4K'),
            'frame_group_name' => $hasCustomFrame
                ? ($product->frameGroup?->name ?? ($item['custom_frame_code'] ?? null))
                : ($hasCustomEdge ? 'VIỀN' : ($product->frameGroup?->name ?? null)),
            'frame_type_name' => $hasCustomFrame
                ? ($product->frameType?->name ?? ($item['custom_frame_color'] ?? ($item['custom_frame_code'] ?? null)))
                : ($hasCustomEdge ? $edgeText : ($product->frameType?->name ?? null)),
            'color_name' => $hasCustomFrame
                ? ($product->color_name ?? ($item['custom_frame_color'] ?? null))
                : ($hasCustomEdge ? $edgeText : ($product->color_name ?? null)),
            'quantity' => $quantity,
            'orientation' => $item['orientation'] ?? null,
            'crop_ratio' => $item['crop_ratio'] ?? null,
            'bleed_mm' => $item['bleed_mm'] ?? null,
            'cnc_note' => $item['cnc_note'] ?? null,
            'print_note' => $item['print_note'] ?? null,
            'notes' => $item['notes'] ?? null,
            'images' => $item['images'] ?? [],
            'has_stand' => $item['resolved_has_stand'] ?? false,
            'has_hook' => $item['resolved_has_hook'] ?? false,
            'album_box' => $item['resolved_album_box'] ?? false,
            'album_box_type' => $item['resolved_album_box_type'] ?? null,
            'album_lining' => $item['resolved_album_lining'] ?? false,
        ] + $this->pricingAttributes($item);

        // Files this line already points at may be reused when editing even outside the owner's drafts and
        // this order's folder (a split child keeps its photos in the parent's folder, old lines in legacy drafts).
        $ownedPaths = $existing === null ? [] : array_map(
            $this->publicDiskPath(...),
            array_filter(array_merge((array) $existing->images, (array) $existing->original_images), 'is_string')
        );

        if ($existing) {
            // Đường SỬA ĐƠN: ghi đè dòng đang có, giữ nguyên `id` để mã QR đơn con
            // (`<mã đơn>-ITEM<id>`) đã in trên ảnh vẫn quét ra đúng dòng này.
            $existing->fill($attributes)->save();
            $orderItem = $existing;

            // Ảnh sắp được dựng lại bên dưới nên bộ mã ảnh cũ không còn đúng.
            OrderItemPhoto::query()->where('order_item_id', $orderItem->id)->delete();
        } else {
            $orderItem = OrderItem::create($attributes);
        }

        // Generate item code: OD260206XXXX-01
        $itemCode = $this->itemCode($order->code, $itemIndex);

        // Move images to order folder structure. $movedOriginals holds the
        // full-res original path for each preview (index-aligned, null when absent).
        $movedOriginals = [];
        $movedClientFilenames = [];
        $movedImages = $this->moveOrderItemImages(
            $owner,
            $order->code,
            $itemCode,
            $item['images'] ?? [],
            $this->formatDimensionLabel($orderItem),
            $orderItem->frame_type_name ?: ($product->frameType?->name),
            $item['resolved_display_size_breakdown'] ?? null,
            $movedOriginals,
            $quantity,
            $itemIndex - 1,
            (int) ($item['product_id'] ?? 0),
            $consumedSources,
            $item['client_filenames'] ?? ($existing?->client_filenames ?? null),
            $movedClientFilenames,
            $ownedPaths
        );

        // Update OrderItem with new image paths and slice breakdown
        if (! empty($movedImages)) {
            $orderItem->images = $movedImages;

            // Persist originals only when we actually moved at least one — keeps
            // the column null for legacy/empty cases.
            $orderItem->original_images = array_filter($movedOriginals) === []
                ? null
                : $movedOriginals;

            $orderItem->client_filenames = array_filter($movedClientFilenames) === []
                ? null
                : $movedClientFilenames;

            $breakdown = $orderItem->display_size_breakdown;
            if (is_array($breakdown) && ! empty($breakdown)) {
                $offset = 0;
                foreach ($breakdown as $idx => $sizeInfo) {
                    $sizeCount = isset($sizeInfo['uploaded_images']) ? count($sizeInfo['uploaded_images']) : 0;
                    $sizeMoved = array_slice($movedImages, $offset, $sizeCount);
                    $breakdown[$idx]['uploaded_images'] = $sizeMoved;
                    $offset += $sizeCount;
                }
                $orderItem->display_size_breakdown = $breakdown;
            }

            $orderItem->save();
        }

        $this->createPhotoCodes($order, $orderItem, $itemIndex, $movedImages);

        return $orderItem;
    }

    /**
     * Chốt giá các dòng hàng — nơi DUY NHẤT tính tiền cho cả tạo đơn (khách + admin)
     * lẫn sửa đơn.
     *
     * @param  float|null  $priceAdjustmentPercent  % điều chỉnh giá theo CHÍNH SÁCH KHÁCH HÀNG
     *                                              (13/09/2026). `null` = đọc chính sách HIỆN
     *                                              TẠI của khách — CHỈ đúng cho đơn MỚI. Tính
     *                                              lại đơn đã có thì PHẢI truyền
     *                                              `$order->priceAdjustmentPercent()` (quy tắc 4).
     */
    public function resolveOrderItemsForPricing(
        array $items,
        User $customer,
        ?float $priceAdjustmentPercent = null,
        bool $allowInactiveProducts = false
    ): array {
        $customerConvention = $customer->effectiveConvention();
        $frameStandMode = $customerConvention?->frame_stand_mode ?? CustomerConvention::STAND_AUTO;
        // Tiền xử lý cho Ảnh Cỡ Lẻ & Kích thước khác (Ảnh in giấy / Ảnh ép lụa và plastic)
        $items = collect($items)->map(function ($item) {
            if (! is_array($item)) {
                return $item;
            }
            $isCustomFlag = ! empty($item['is_custom_size']);
            $existingProductId = (int) ($item['product_id'] ?? 0);
            $existingProduct = $existingProductId > 0
                ? Product::with(['category', 'faceType', 'frameGroup', 'frameType'])->find($existingProductId)
                : null;

            if ($existingProduct && CustomPhotoConfig::isCategoryCustomSizeSupported($existingProduct)) {
                $w = (float) ($item['custom_width_cm'] ?? 0);
                $h = (float) ($item['custom_height_cm'] ?? 0);
                $pW = (float) ($existingProduct->width_cm ?? 0);
                $pH = (float) ($existingProduct->height_cm ?? 0);
                $dimsDiffer = ($w > 0 && $h > 0) && ! (
                    (abs($w - $pW) < 1e-4 && abs($h - $pH) < 1e-4) ||
                    (abs($w - $pH) < 1e-4 && abs($h - $pW) < 1e-4)
                );

                if ($isCustomFlag || $dimsDiffer) {
                    if ($w <= 0 || $h <= 0) {
                        throw new RuntimeException('Kích thước khác không hợp lệ.');
                    }
                    $nearestProduct = CustomPhotoConfig::resolveCategoryCustomSizeProduct($existingProduct, $w, $h);
                    if (! $nearestProduct) {
                        throw new RuntimeException("Kích thước {$w}x{$h} cm vượt quá khổ tối đa hỗ trợ của chất liệu đang chọn.");
                    }
                    $item['product_id'] = $nearestProduct->id;
                    $item['is_custom_size'] = true;
                    $item['pricing_size_label'] = CustomPhotoConfig::formatProductSizeLabel($nearestProduct);
                } else {
                    $item['is_custom_size'] = false;
                    unset($item['custom_width_cm'], $item['custom_height_cm'], $item['pricing_size_label']);
                }

                return $item;
            }

            $isCustom = $isCustomFlag || (! empty($item['custom_width_cm']) && (
                ! $existingProduct || (int) $existingProduct->product_category_id === 12
            ));
            if ($isCustom) {
                $w = (float) ($item['custom_width_cm'] ?? 0);
                $h = (float) ($item['custom_height_cm'] ?? 0);
                if ($w > 0 && $h > 0) {
                    $pricingSize = CustomPhotoConfig::determinePricingSize($w, $h);
                    $defaultMat = CustomPhotoConfig::getDefaultFaceCode($w, $h);
                    $mat = strtoupper(trim((string) ($item['custom_material'] ?? $defaultMat))) ?: $defaultMat;
                    $frameCode = $item['custom_frame_code'] ?? null;
                    $frameColor = $item['custom_frame_color'] ?? null;
                    $stdProduct = CustomPhotoConfig::resolveStandardProduct($pricingSize, $mat, $frameCode, null, $frameColor);
                    if ($stdProduct) {
                        $item['product_id'] = $stdProduct->id;
                        $item['is_custom_size'] = true;
                        $item['pricing_size_label'] = $item['pricing_size_label'] ?? $pricingSize['label'];
                    }
                }
            } else {
                $item['is_custom_size'] = false;
                unset($item['custom_width_cm'], $item['custom_height_cm'], $item['pricing_size_label']);
            }

            return $item;
        })->all();

        $productIds = collect($items)
            ->flatMap(function ($item) {
                if (! is_array($item)) {
                    return [];
                }

                return array_filter([
                    (int) ($item['product_id'] ?? 0),
                    (int) ($item['extra_product_id'] ?? 0),
                    (int) ($item['extra_product_id_3'] ?? 0),
                ]);
            })
            ->unique()
            ->values();

        $productsQuery = Product::query()
            ->with(['category', 'faceType', 'frameGroup', 'frameType'])
            ->whereIn('id', $productIds);

        if (! $allowInactiveProducts) {
            $productsQuery->where('is_active', true);
        }

        $products = $productsQuery->get()->keyBy('id');

        $discountMap = CustomerProductDiscount::where('user_id', $customer->id)
            ->whereIn('product_id', $productIds)
            ->get()
            ->keyBy('product_id');

        // Điều chỉnh giá theo CHÍNH SÁCH KHÁCH HÀNG áp lên TỪNG ĐƠN GIÁ lấy từ bảng giá (giá bộ,
        // giá ảnh vượt, chân đế, hộp, lót) TRƯỚC mọi phép tính khác ⇒ chiết khấu/tăng giá theo
        // sản phẩm tính trên giá đã điều chỉnh, và `sum(line_total) == total_amount` giữ nguyên.
        // Bảng giá gốc KHÔNG đổi (quy tắc 1). Giá COMBO riêng của khách không điều chỉnh: đó là
        // giá thoả thuận riêng cho chính khách này, không phải giá web.
        //
        // ⚠️ Admin tạo đơn hộ tính giá xem trước bằng bản chép JS
        // (`admin orderForm.ts::adjustPriceByPolicy`) — đổi chỗ áp ở đây là phải đổi cả bên đó.
        $priceAdjustment = $priceAdjustmentPercent ?? CustomerPolicy::for($customer)->priceAdjustmentPercent();
        $adjust = static fn (int $price): int => CustomerPolicy::adjustPrice($price, $priceAdjustment);

        return collect($items)->map(function ($item) use ($products, $discountMap, $customer, $adjust, $frameStandMode, $customerConvention, $allowInactiveProducts) {
            if (! is_array($item)) {
                return [];
            }

            $product = $products->get((int) ($item['product_id'] ?? 0));
            if (! $product) {
                throw new RuntimeException('Sản phẩm không hợp lệ hoặc đã ngừng hoạt động.');
            }

            // Xử lý kiểm tra và tính toán riêng cho Ảnh Cỡ Lẻ & Kích thước khác (Ảnh in giấy / Ảnh ép lụa và plastic)
            $isCustomSize = ! empty($item['is_custom_size']) || ! empty($item['custom_width_cm']);
            $isCategoryCustomSize = $isCustomSize && CustomPhotoConfig::isCategoryCustomSizeSupported($product);
            $isAclCustomSize = $isCustomSize && ! $isCategoryCustomSize;
            $customWidth = null;
            $customHeight = null;
            $pricingSizeLabel = null;
            $customFacePrice = null;
            $customFramePrice = null;

            if ($isCategoryCustomSize) {
                $customWidth = (float) ($item['custom_width_cm'] ?? $item['width_cm'] ?? 0);
                $customHeight = (float) ($item['custom_height_cm'] ?? $item['height_cm'] ?? 0);

                if ($customWidth <= 0 || $customHeight <= 0) {
                    throw new RuntimeException('Kích thước khác không hợp lệ.');
                }

                $pricingSizeLabel = $item['pricing_size_label'] ?? CustomPhotoConfig::formatProductSizeLabel($product);
            } elseif ($isAclCustomSize) {
                $customWidth = (float) ($item['custom_width_cm'] ?? $item['width_cm'] ?? 0);
                $customHeight = (float) ($item['custom_height_cm'] ?? $item['height_cm'] ?? 0);

                if ($customWidth <= 0 || $customHeight <= 0) {
                    throw new RuntimeException('Kích thước ảnh cỡ lẻ không hợp lệ.');
                }

                $pricingSize = CustomPhotoConfig::determinePricingSize($customWidth, $customHeight);
                $pricingSizeLabel = $item['pricing_size_label'] ?? $pricingSize['label'];

                // Kiểm tra điều kiện khung nếu có chọn
                $customFrameCode = $item['custom_frame_code'] ?? null;
                $hasCustomFrame = ! empty($customFrameCode)
                    && strtoupper($customFrameCode) !== 'KV'
                    && strtoupper($customFrameCode) !== 'KHONG'
                    && strtoupper($customFrameCode) !== 'KHONG_KHUNG';

                if ($hasCustomFrame) {
                    if (! CustomPhotoConfig::isFrameEligible($customWidth, $customHeight, $customFrameCode)) {
                        throw new RuntimeException("Khung {$customFrameCode} không hỗ trợ kích thước {$customWidth}x{$customHeight} cm.");
                    }
                }

                // Kiểm tra điều kiện mặt ảnh: nếu tính tiền từ cỡ 90x130 trở lên (2 cạnh từ 90 và 130) thì bắt buộc 8K
                $defaultMat = CustomPhotoConfig::getDefaultFaceCode($customWidth, $customHeight);
                $customMaterial = strtoupper(trim((string) ($item['custom_material'] ?? $defaultMat))) ?: $defaultMat;
                if (CustomPhotoConfig::is8KMandatory($customWidth, $customHeight) && $customMaterial !== '8K') {
                    throw new RuntimeException('Ảnh cỡ lẻ tính tiền từ khổ 90x130 trở lên bắt buộc dùng mặt ảnh 8K.');
                }

                $breakdowns = CustomPhotoConfig::calculateBreakdownPrices($product, $hasCustomFrame);
                $customFacePrice = $adjust((int) $breakdowns['face_price']);
                $customFramePrice = $adjust((int) $breakdowns['frame_price']);
            }

            // Sắp lại theo TÊN FILE GỐC của khách. Mỗi nhóm cỡ sắp RIÊNG — xem
            // `sortImagesByOriginalName()` để biết vì sao không được sắp mảng gộp.
            // Đồng thời sắp xếp luôn mảng `client_filenames` đi kèm theo đúng cặp 1-1
            // với từng ảnh trước khi lọc/sort để không bị lệch vị trí khi tên file có dấu `=`, `_`, `0` ở đầu.
            $clientFilenames = (array) ($item['client_filenames'] ?? []);
            $extraClientFilenames = (array) ($item['extra_client_filenames'] ?? []);
            $extraClientFilenames3 = (array) ($item['extra_client_filenames_3'] ?? []);

            $images = $this->sortImagesByOriginalName(
                is_array($item['images'] ?? null) ? $item['images'] : [],
                $clientFilenames
            );

            $extraImages = $this->sortImagesByOriginalName(
                is_array($item['extra_images'] ?? null) ? $item['extra_images'] : [],
                $extraClientFilenames
            );

            $extraImages3 = $this->sortImagesByOriginalName(
                is_array($item['extra_images_3'] ?? null) ? $item['extra_images_3'] : [],
                $extraClientFilenames3
            );

            $packageQuantity = max((int) ($item['quantity'] ?? 1), 1);
            $isAlbum = ProductCategory::isAlbumName($product->category?->name);
            $isCopyBased = $this->isCopyBasedCategory($product->category?->name, $product->category?->code);
            $isMaterial = ProductCategory::isMaterialCategory($product->category?->code, $product->category?->name)
                || (int) $product->product_category_id === 19;
            $coverName = Str::lower(trim((string) ($product->frameGroup?->name ?? '')));

            // Ảnh Phóng: CHỈ sản phẩm 60x90 khung viền mới có hộp (xưởng chỉ
            // sản xuất hộp đúng cỡ đó), khách tự chọn có/không. So khớp tên nhóm
            // khung BẰNG với từng tên trong danh sách, KHÔNG dùng contains —
            // "Không Bọc Viền" cũng chứa chữ "bọc viền" nhưng KHÔNG có hộp.
            //
            // ⚠️ Danh sách này phải khớp `BOXED_FRAME_GROUPS` bên web
            // (user/src/app/[locale]/user/create-order/_utils/photoBox.ts).
            // Sự cố 2026-08-22 10:54: nhóm khung id 4 bị đổi tên trong admin
            // "Viền" → "Bọc Viền" (và "Không Viền" → "Không Bọc Viền") ⇒ ô tích
            // hộp biến mất IM LẶNG — không lỗi, không log, khách không đặt được
            // hộp suốt 1 tuần. Đổi tên nhóm khung lần nữa thì PHẢI thêm tên mới
            // vào CẢ HAI chỗ: sửa mỗi web thì ô hiện lên nhưng backend vẫn xoá
            // album_box_type ⇒ đơn KHÔNG thu tiền hộp, xưởng không biết mà làm.
            $isPhotoEnlargement = Str::lower(trim((string) ($product->category?->name ?? ''))) === 'ảnh phóng'
                || Str::upper(trim((string) ($product->category?->code ?? ''))) === 'AP';
            $isBoxedPhotoSize = ((int) $product->width_cm === 60 && (int) $product->height_cm === 90)
                || ((int) $product->width_cm === 90 && (int) $product->height_cm === 60);
            $boxedFrameGroups = ['viền', 'bọc viền'];
            $photoBoxEligible = $isPhotoEnlargement
                && in_array($coverName, $boxedFrameGroups, true)
                && $isBoxedPhotoSize;

            $faceCode = strtoupper(trim((string) ($product->faceType?->code ?? '')));
            $prodCombined = strtoupper((string) ($product->name ?? '').' '.(string) ($product->code ?? ''));
            $is4km = in_array($faceCode, ['4K MO', '4KM'], true)
                || str_contains($prodCombined, '4KM')
                || str_contains($prodCombined, '4K MỜ')
                || str_contains($prodCombined, '4K MO');
            $is4k = ! $is4km && ($faceCode === '4K' || str_contains($prodCombined, '4K'));

            $frameTypeCode = strtoupper(trim((string) ($product->frameType?->code ?? '')));
            $frameTypeName = Str::lower(trim((string) ($product->frameType?->name ?? '')));
            $isBacTrang = in_array($frameTypeCode, ['MB', 'VB', 'MT', 'VT'], true)
                || str_contains($frameTypeName, 'bạc') || str_contains($frameTypeName, 'trắng')
                || str_contains($frameTypeName, 'bac') || str_contains($frameTypeName, 'trang');

            // Ảnh Bàn: chỉ khi khách chọn loại khung là "Viền" mới được chọn "Móc treo ảnh"
            $isDeskPhoto = Str::lower(trim((string) ($product->category?->name ?? ''))) === 'ảnh bàn'
                || Str::upper(trim((string) ($product->category?->code ?? ''))) === 'AB';
            $isFrameVien = in_array($coverName, ['viền', 'bọc viền'], true);
            $hookEligible = $isDeskPhoto && $isFrameVien;

            $noCoverImageRequired = str_contains($coverName, 'dán logo') ||
                str_contains($coverName, 'dập logo') ||
                str_contains($coverName, 'da trơn') ||
                str_contains($coverName, 'dan logo') ||
                str_contains($coverName, 'dap logo') ||
                str_contains($coverName, 'da tron');
            $allowance = ($isAlbum && ! $noCoverImageRequired) ? 1 : 0;

            $isBKTC = ProductCategory::isCustomFrameSetName($product->category?->code, $product->category?->name);

            if ($isBKTC) {
                $displaySizes = [];
                $product1 = $product;
                // BKTC cỡ 2/3 chỉ được xem là đã chọn khi có ảnh ở đúng ô đó.
                // Các client cũ có thể gửi lại ID combo ẩn dù slot ảnh đang trống;
                // đừng để ID cũ/hết hàng biến một đơn một cỡ thành đơn ba cỡ.
                $extraPid2 = ! empty($extraImages) ? (int) ($item['extra_product_id'] ?? 0) : 0;
                $extraPid3 = ! empty($extraImages3) ? (int) ($item['extra_product_id_3'] ?? 0) : 0;
                if ($extraPid2 === 0) {
                    $item['extra_product_id'] = null;
                }
                if ($extraPid3 === 0) {
                    $item['extra_product_id_3'] = null;
                }
                $product2 = $extraPid2 > 0 ? $products->get($extraPid2) : null;
                $product3 = $extraPid3 > 0 ? $products->get($extraPid3) : null;

                $hasMissingExtraProduct = ($extraPid2 > 0 && ! $product2)
                    || ($extraPid3 > 0 && ! $product3)
                    || (! empty($extraImages) && ! $product2)
                    || (! empty($extraImages3) && ! $product3);

                $chosenBktcProducts = array_values(array_filter([$product1, $product2, $product3]));
                $seenBktcSizeKeys = [];
                $hasDuplicateBktcSize = false;
                foreach ($chosenBktcProducts as $bp) {
                    $bw = (int) ($bp->width_cm ?? 0);
                    $bh = (int) ($bp->height_cm ?? 0);
                    $bKey = min($bw, $bh).'x'.max($bw, $bh);
                    if (isset($seenBktcSizeKeys[$bKey]) || isset($seenBktcSizeKeys['id_'.$bp->id])) {
                        $hasDuplicateBktcSize = true;
                        break;
                    }
                    $seenBktcSizeKeys[$bKey] = true;
                    $seenBktcSizeKeys['id_'.$bp->id] = true;
                }

                if ($hasMissingExtraProduct || $hasDuplicateBktcSize) {
                    $frameCode = strtoupper(trim((string) ($product1->frameType?->code ?: $product1->frame_type_name ?: '')));
                    $activeCat8Query = Product::query()
                        ->where('product_category_id', 8)
                        ->when($product1->frame_type_id, fn ($q) => $q->where('frame_type_id', $product1->frame_type_id))
                        ->when($product1->face_type_id, fn ($q) => $q->where('face_type_id', $product1->face_type_id));
                    if (! $allowInactiveProducts) {
                        $activeCat8Query->where('is_active', true);
                    }
                    $activeCat8 = $activeCat8Query->get();
                    if ($activeCat8->isEmpty() && $product1->frame_type_id) {
                        $activeCat8Query2 = Product::query()
                            ->where('product_category_id', 8)
                            ->where('frame_type_id', $product1->frame_type_id);
                        if (! $allowInactiveProducts) {
                            $activeCat8Query2->where('is_active', true);
                        }
                        $activeCat8 = $activeCat8Query2->get();
                    }
                    $availMap = [];
                    foreach ($activeCat8 as $ap) {
                        $aw = (int) ($ap->width_cm ?? 0);
                        $ah = (int) ($ap->height_cm ?? 0);
                        if ($aw > 0 && $ah > 0) {
                            $ak = min($aw, $ah).'x'.max($aw, $ah);
                            $availMap[$ak] = $aw * $ah;
                        }
                    }
                    asort($availMap);
                    $availSizes = array_keys($availMap);
                    $requiredSlotCount = 1
                        + (($extraPid2 > 0 || ! empty($extraImages)) ? 1 : 0)
                        + (($extraPid3 > 0 || ! empty($extraImages3)) ? 1 : 0);

                    if ($hasMissingExtraProduct || count($availSizes) < $requiredSlotCount) {
                        if ($availSizes !== []) {
                            throw new RuntimeException(
                                'Hiện mã khung '.$frameCode.' chỉ còn làm cho cỡ '.implode(', ', $availSizes).", các cỡ khác đang hết hàng.\nMong quý khách đổi mã giúp Lab"
                            );
                        }
                        throw new RuntimeException(
                            'Hiện mã khung '.$frameCode." đang hết hàng.\nMong quý khách đổi mã giúp Lab"
                        );
                    }

                    throw new RuntimeException('Các kích thước trong Bộ khung tự chọn không được trùng nhau. Vui lòng chọn các kích thước khác nhau.');
                }

                if ($product1) {
                    $displaySizes[] = [
                        'width_cm' => $product1->width_cm,
                        'height_cm' => $product1->height_cm,
                        'quantity' => $product1->quantity,
                        'extra_image_price' => $product1->extra_image_price,
                        'product_id' => $product1->id,
                        'name' => $product1->name,
                        'price' => $product1->price,
                    ];
                }
                if ($product2) {
                    $displaySizes[] = [
                        'width_cm' => $product2->width_cm,
                        'height_cm' => $product2->height_cm,
                        'quantity' => $product2->quantity,
                        'extra_image_price' => $product2->extra_image_price,
                        'product_id' => $product2->id,
                        'name' => $product2->name,
                        'price' => $product2->price,
                    ];
                }
                if ($product3) {
                    $displaySizes[] = [
                        'width_cm' => $product3->width_cm,
                        'height_cm' => $product3->height_cm,
                        'quantity' => $product3->quantity,
                        'extra_image_price' => $product3->extra_image_price,
                        'product_id' => $product3->id,
                        'name' => $product3->name,
                        'price' => $product3->price,
                    ];
                }
            } elseif ($isCategoryCustomSize) {
                $customWidthClean = (floor($customWidth) == $customWidth) ? (int) $customWidth : $customWidth;
                $customHeightClean = (floor($customHeight) == $customHeight) ? (int) $customHeight : $customHeight;
                $displaySizes = [
                    [
                        'width_cm' => $customWidthClean,
                        'height_cm' => $customHeightClean,
                        'quantity' => $product->quantity ?? 1,
                        'extra_image_price' => $product->extra_image_price,
                        'product_id' => $product->id,
                        'name' => $product->name.' - Kích thước khác '.$customWidthClean.'x'.$customHeightClean.($pricingSizeLabel ? ' (Áp giá '.$pricingSizeLabel.')' : ''),
                        'price' => $product->price,
                    ],
                ];
            } elseif ($isAclCustomSize) {
                $customWidthClean = (floor($customWidth) == $customWidth) ? (int) $customWidth : $customWidth;
                $customHeightClean = (floor($customHeight) == $customHeight) ? (int) $customHeight : $customHeight;
                $displaySizes = [
                    [
                        'width_cm' => $customWidthClean,
                        'height_cm' => $customHeightClean,
                        'quantity' => $product->quantity ?? 1,
                        'extra_image_price' => $product->extra_image_price,
                        'product_id' => $product->id,
                        'name' => 'Ảnh Cỡ Lẻ '.$customWidthClean.'x'.$customHeightClean,
                        'price' => $customFacePrice + $customFramePrice,
                    ],
                ];
            } else {
                $displaySizes = $product->resolveDisplaySizes();
            }

            $hasMultipleSizes = count($displaySizes) > 1;

            $resolvedBreakdown = [];
            $totalExtraQuantity = 0;
            $totalExtraPriceAmount = 0;
            $totalExtraDiscount = 0;
            $totalExtraIncrease = 0;
            $totalUploadedQuantity = 0;
            $totalIncludedQuantity = 0;
            $totalIncludedTotal = 0;

            // Tra chiết khấu TRƯỚC vòng lặp cỡ ảnh: từ 2026-08-17 chiết khấu ăn cả phụ thu
            // ảnh vượt, mà phụ thu được tính riêng cho từng cỡ nên phần chiết khấu của nó
            // cũng phải chốt ngay trong vòng lặp đó.
            /** @var CustomerProductDiscount|null $discount */
            $discount = $discountMap->get($product->id);
            $discountType = $discount?->discount_type;
            $discountValue = $discount ? (int) $discount->discount_value : 0;
            $isIncreaseAdjustment = $discount?->isIncrease() ?? false;

            // ĐƠN VỊ ÁP ĐIỀU CHỈNH = "MÃ CHUẨN" hay = "từng ảnh/tờ"? (khách chốt 2026-09-05)
            //
            // Album và "Bộ khung T" bán theo BỘ: `Album 10 tờ`, `Album 15 tờ`, một bộ khung
            // T — mỗi thứ là MỘT mã sản phẩm chuẩn. Khoản tăng/giảm VND cấu hình cho mã đó
            // áp ĐÚNG MỘT LẦN cho mỗi bộ, KHÔNG nhân với số tờ/số ảnh trong bộ, và phần
            // VƯỢT định mức thì chỉ tính giá phát sinh chứ không dính điều chỉnh nào.
            //
            // Mọi chuyên mục còn lại (kể cả BKTC "bộ khung tự chọn" — chuyên mục KHÁC hẳn
            // "Bộ khung T", khách không nêu nên cố ý KHÔNG đưa vào ngoại lệ) giữ nguyên luật
            // cũ: điều chỉnh tính trên SỐ LƯỢNG THỰC TẾ, gồm cả phần vượt định mức
            // (3 ảnh × 2 bản = 6 ảnh ⇒ áp trên 6).
            $isSetPricedProduct = $isAlbum || $this->isFixedFrameSetCategory($product->category?->name);

            foreach ($displaySizes as $i => $sizeData) {
                if ($isBKTC) {
                    $sizeImages = ($i === 0) ? $images : (($i === 1) ? $extraImages : (($i === 2) ? $extraImages3 : []));
                } else {
                    $sizeImages = ($i === 0) ? $images : (($i === 1 && $hasMultipleSizes) ? $extraImages : []);
                }
                $boxImageCount = $isAlbum ? count(array_filter(
                    $sizeImages,
                    fn (string $img): bool => $this->isBoxImageUrl($img)
                )) : 0;
                $sizeUploadedQty = max(0, count($sizeImages) - $boxImageCount);
                $totalUploadedQuantity += $sizeUploadedQty;

                $sizeIncludedQty = (int) ($sizeData['quantity'] ?? 0);
                if ($i === 0 && $isAlbum) {
                    $sizeCoverCount = count(array_filter(
                        $sizeImages,
                        fn (string $img): bool => $this->isCoverImageUrl($img)
                    ));
                    $sizeIncludedQty += $allowance > 0 ? max($allowance, $sizeCoverCount) : 0;
                }
                $totalIncludedQuantity += $sizeIncludedQty;

                $sizeIncludedTotal = $isCopyBased ? $sizeIncludedQty : $packageQuantity * $sizeIncludedQty;
                $totalIncludedTotal += $sizeIncludedTotal;

                // Ảnh vượt định mức cũng phải in ĐỦ số bản khách yêu cầu. Với chuyên mục
                // copy-based ("in N bản từ cùng 1 ảnh") `$sizeIncludedTotal` cố ý KHÔNG nhân
                // `$packageQuantity` vì nó là yêu cầu UPLOAD — nhưng TIỀN thì phải nhân, nếu
                // không mỗi ảnh vượt chỉ được tính đúng MỘT bản.
                //
                // Sự cố 2026-09-03 (#26013S, #26013Q): khách gửi 3 ảnh, mỗi ảnh ×2 bản. Công
                // thức cũ thu tiền như `packageQuantity + uploaded - 1` = 4 bản thay vì
                // `uploaded × packageQuantity` = 6 bản. Luật khách chốt:
                //     tổng bản   = uploaded × packageQuantity
                //     bản đã kèm = includedTotal × packageQuantity   (`$goodsSubtotal` lo)
                //     bản vượt   = (uploaded - includedTotal) × packageQuantity  ← dòng dưới
                //
                // ⇒ Từ đây `extra_quantity` là số BẢN vượt, KHÔNG phải số ẢNH vượt. Đó đúng
                // là đơn vị hai chỗ hạ nguồn cần: dòng `PHU_THU_ANH` gửi kế toán
                // (`quantity × unit_price` phải bằng `extra_price_total`) và chiết khấu tiền
                // mặt "áp trên MỖI ẢNH IN RA" (chốt 2026-08-17).
                //
                // Chuyên mục thường KHÔNG nhân: ở đó `$sizeIncludedTotal` đã nhân số bộ rồi,
                // và mỗi ảnh vượt là một ảnh KHÁC nhau, in đúng một bản.
                $sizeExtraPhotos = max($sizeUploadedQty - $sizeIncludedTotal, 0);
                $sizeExtraQty = $isCopyBased ? $sizeExtraPhotos * $packageQuantity : $sizeExtraPhotos;
                $totalExtraQuantity += $sizeExtraQty;

                $sizeExtraImagePrice = $adjust(isset($sizeData['extra_image_price']) && $sizeData['extra_image_price'] !== null
                    ? (int) $sizeData['extra_image_price']
                    : (int) $product->extra_image_price);

                $sizeExtraPriceTotal = $sizeExtraQty * $sizeExtraImagePrice;
                $totalExtraPriceAmount += $sizeExtraPriceTotal;

                // Chiết khấu trên ảnh vượt kẹp theo ĐƠN GIÁ CỦA CHÍNH CỠ NÀY
                // (`calculateDiscountAmount` trả về `min(giá trị, đơn giá)` cho `fixed` và
                // `floor(đơn giá × %)` cho `percent`). Kẹp ở mức từng cỡ chứ không kẹp ở
                // tổng, vì mỗi cỡ đi thành MỘT dòng `PHU_THU_ANH` riêng khi đồng bộ kế
                // toán — kẹp ở tổng vẫn để lọt dòng âm khi các cỡ lệch đơn giá nhau.
                //
                // Album / "Bộ khung T": phần VƯỢT chỉ tính giá phát sinh đã cấu hình, KHÔNG
                // dính điều chỉnh nào (khách chốt 2026-09-05) ⇒ cả hai số dưới đây bằng 0.
                $sizeExtraDiscount = ($discount && ! $isSetPricedProduct)
                    ? $discount->calculateDiscountAmount($sizeExtraImagePrice) * $sizeExtraQty
                    : 0;
                $totalExtraDiscount += $sizeExtraDiscount;

                // Khoản TĂNG trên ảnh vượt — đối xứng với chiết khấu ở trên, và cũng nhân
                // đúng `$sizeExtraQty` (số BẢN vượt, đã gồm hệ số số bản in của nhóm
                // copy-based) để "3 ảnh × 2 bản = 6 ảnh" vẫn đúng ở chiều tăng.
                $sizeExtraIncrease = ($discount && ! $isSetPricedProduct)
                    ? $discount->calculateIncreaseAmount($sizeExtraImagePrice) * $sizeExtraQty
                    : 0;
                $totalExtraIncrease += $sizeExtraIncrease;

                $wVal = (float) ($sizeData['width_cm'] ?? 0);
                $hVal = (float) ($sizeData['height_cm'] ?? 0);
                $wClean = (floor($wVal) == $wVal) ? (int) $wVal : $wVal;
                $hClean = (floor($hVal) == $hVal) ? (int) $hVal : $hVal;

                $resolvedBreakdown[] = [
                    'width_cm' => $wClean,
                    'height_cm' => $hClean,
                    'quantity' => (int) $sizeData['quantity'],
                    'product_id' => $sizeData['product_id'] ?? null,
                    'name' => $sizeData['name'] ?? null,
                    'included_quantity' => $sizeIncludedQty,
                    'included_total' => $sizeIncludedTotal,
                    'uploaded_quantity' => $sizeUploadedQty,
                    'extra_quantity' => $sizeExtraQty,
                    'extra_image_price' => $sizeExtraImagePrice,
                    'extra_price_total' => $sizeExtraPriceTotal,
                    // Phần chiết khấu đã ăn vào phụ thu của cỡ này. `SyncOrderToAccountantJob`
                    // đọc lại khoá này để dựng dòng `PHU_THU_ANH` bằng số RÒNG; đơn cũ không
                    // có khoá này thì mặc định 0, tức giữ nguyên hành vi cũ.
                    'extra_discount_total' => $sizeExtraDiscount,
                    // Đối xứng với khoá trên cho chiều TĂNG. `SyncOrderToAccountantJob` phải
                    // CỘNG lại khoá này khi dựng dòng `PHU_THU_ANH`, nếu không phần tăng nằm
                    // trong `line_total` mà không nằm trong dòng phụ thu nào ⇒ tỉ lệ chia
                    // "tiền hàng / phụ thu" sai (tổng vẫn đúng nên không phép kiểm nào bắt).
                    'extra_increase_total' => $sizeExtraIncrease,
                    'uploaded_images' => $sizeImages,
                ];
            }

            $combinedImages = array_merge($images, $extraImages, $extraImages3);
            $combinedClientFilenames = array_merge($clientFilenames, $extraClientFilenames, $extraClientFilenames3);

            $basePrice = (int) $product->price;
            if ($isBKTC) {
                $basePrice = 0;
                foreach ($displaySizes as $sizeData) {
                    $basePrice += (int) ($sizeData['price'] ?? 0);
                }
            } elseif ($isAclCustomSize) {
                $basePrice = $customFacePrice + $customFramePrice;
            }
            // Chính sách khách: điều chỉnh MỘT LẦN trên giá bộ (BKTC cộng giá từng cỡ TRƯỚC rồi
            // mới điều chỉnh) — combo bên dưới vẫn THAY THẾ hẳn con số này.
            $basePrice = $adjust($basePrice);

            // ── COMBO BKTC RIÊNG CỦA KHÁCH (khách chốt 2026-09-09) ────────────────────
            //
            // Chỉ chạy trong chuyên mục BKTC. Mọi chuyên mục khác — In ảnh, Ảnh phóng,
            // Album, Bộ khung T — không bao giờ vào nhánh này, nên bảng giá của chúng
            // không thể bị combo chạm tới.
            //
            // Khớp theo ĐÚNG MÃ KHUNG + SỐ ẢNH của từng mã, khớp khít hoặc thôi. Chữ ký
            // dựng từ `$resolvedBreakdown` (đã có `product_id` + `uploaded_quantity` của
            // từng cỡ) chứ không dựng từ payload thô: đây là số ảnh mà engine THẬT SỰ tính
            // tiền, nên không có cửa lệch giữa cái được khớp và cái được thu tiền.
            $combo = null;
            $comboMatch = null;
            if ($isBKTC) {
                $photoCountsByProduct = [];
                foreach ($resolvedBreakdown as $sizeInfo) {
                    $sizeProductId = (int) ($sizeInfo['product_id'] ?? 0);
                    if ($sizeProductId > 0) {
                        $photoCountsByProduct[$sizeProductId] = ($photoCountsByProduct[$sizeProductId] ?? 0)
                            + (int) ($sizeInfo['uploaded_quantity'] ?? 0);
                    }
                }

                $normalRetailTotal = ($basePrice * $packageQuantity) + $totalExtraPriceAmount;
                $comboMatch = $this->comboMatcher->findMatch($customer, $photoCountsByProduct, $normalRetailTotal, $packageQuantity);
                $combo = $comboMatch?->combo;
            }

            if ($combo && $comboMatch) {
                // Giá combo là giá TRỌN GÓI của một bộ: nó THAY THẾ tiền khung,
                // chiết khấu khách–sản phẩm và cả chân đế.
                $basePrice = (int) $combo->price;

                // Chiết khấu khách–sản phẩm KHÔNG cộng dồn lên combo
                $discount = null;
                $discountType = null;
                $discountValue = 0;
                $isIncreaseAdjustment = false;

                if ($comboMatch->isSurplus()) {
                    // Nhánh THỪA số lượng:
                    // Phần định mức combo: giá combo
                    // Phần thừa: tính tiền phát sinh theo giá website
                    $totalExtraQuantity = 0;
                    $totalExtraPriceAmount = 0;
                    $totalExtraDiscount = 0;
                    $totalExtraIncrease = 0;
                    $totalIncludedQuantity = 0;
                    $totalIncludedTotal = 0;

                    foreach ($resolvedBreakdown as $index => $sizeInfo) {
                        $sizeProductId = (int) ($sizeInfo['product_id'] ?? 0);
                        $sizePhotos = (int) ($sizeInfo['uploaded_quantity'] ?? 0);
                        $requiredPerSet = (int) ($combo->items->firstWhere('product_id', $sizeProductId)?->quantity ?? 0);
                        $requiredTotal = $requiredPerSet * $packageQuantity;

                        $surplusQty = max(0, $sizePhotos - $requiredTotal);
                        $includedQty = min($sizePhotos, $requiredTotal);
                        $includedPerSet = (int) ceil($includedQty / max(1, $packageQuantity));

                        $sizeExtraImagePrice = (int) ($sizeInfo['extra_image_price'] ?? 0);
                        $sizeExtraPriceTotal = $surplusQty * $sizeExtraImagePrice;

                        $totalIncludedQuantity += $includedPerSet;
                        $totalIncludedTotal += $includedQty;
                        $totalExtraQuantity += $surplusQty;
                        $totalExtraPriceAmount += $sizeExtraPriceTotal;

                        $resolvedBreakdown[$index]['included_quantity'] = $includedPerSet;
                        $resolvedBreakdown[$index]['included_total'] = $includedQty;
                        $resolvedBreakdown[$index]['extra_quantity'] = $surplusQty;
                        $resolvedBreakdown[$index]['extra_image_price'] = $sizeExtraImagePrice;
                        $resolvedBreakdown[$index]['extra_price_total'] = $sizeExtraPriceTotal;
                        $resolvedBreakdown[$index]['extra_discount_total'] = 0;
                        $resolvedBreakdown[$index]['extra_increase_total'] = 0;
                    }
                } else {
                    // Nhánh KHỚP CHÍNH XÁC hoặc THIẾU SỐ LƯỢNG (được bảo lưu giá combo):
                    // Không có ảnh vượt, toàn bộ ảnh upload được đưa vào included
                    $totalExtraQuantity = 0;
                    $totalExtraPriceAmount = 0;
                    $totalExtraDiscount = 0;
                    $totalExtraIncrease = 0;
                    $totalIncludedQuantity = 0;
                    $totalIncludedTotal = 0;

                    foreach ($resolvedBreakdown as $index => $sizeInfo) {
                        $sizePhotos = (int) ($sizeInfo['uploaded_quantity'] ?? 0);
                        $sizeIncludedTotal = $sizePhotos;
                        $sizeIncludedPerSet = (int) ceil($sizePhotos / max(1, $packageQuantity));

                        $totalIncludedQuantity += $sizeIncludedPerSet;
                        $totalIncludedTotal += $sizeIncludedTotal;

                        $resolvedBreakdown[$index]['included_quantity'] = $sizeIncludedPerSet;
                        $resolvedBreakdown[$index]['included_total'] = $sizeIncludedTotal;
                        $resolvedBreakdown[$index]['extra_quantity'] = 0;
                        $resolvedBreakdown[$index]['extra_price_total'] = 0;
                        $resolvedBreakdown[$index]['extra_discount_total'] = 0;
                        $resolvedBreakdown[$index]['extra_increase_total'] = 0;
                    }
                }

                $comboNote = sprintf(
                    'Combo %s: %s (%sđ/bộ)',
                    $combo->code,
                    $combo->name,
                    number_format($combo->price)
                );
                $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$comboNote, ' -');
            }
            // Chiết khấu chia làm HAI phần tách bạch, và phải giữ tách bạch tới lúc đồng bộ
            // kế toán: phần ăn vào tiền hàng và phần ăn vào phụ thu ảnh vượt. Lý do không
            // gộp làm một số duy nhất là `SyncOrderToAccountantJob` TÁCH `line_total` thành
            // dòng sản phẩm + các dòng `PHU_THU_ANH`; chỉ cần nó không biết chiết khấu đã ăn
            // bao nhiêu vào phụ thu là phép trừ ra dòng sản phẩm bằng 0 (hoặc âm) trong khi
            // doanh thu thật vẫn nằm ở đó.
            $discountOnGoods = 0;
            $increaseOnGoods = 0;

            if ($discount && $isIncreaseAdjustment) {
                // ── CHIỀU TĂNG (khách chốt 2026-09-05) ────────────────────────────────
                // Đối xứng hoàn toàn với chiều giảm bên dưới, chỉ khác ở chỗ CỘNG vào
                // `line_total` và KHÔNG kẹp trần (cộng tiền thì không thể làm dòng âm).
                //
                // ⚠️ Nhánh này đặt TRƯỚC và loại trừ nhánh giảm: mỗi cặp khách↔sản phẩm chỉ
                // có MỘT bản ghi nên không bao giờ vừa tăng vừa giảm. Nhờ vậy toàn bộ công
                // thức chiết khấu cũ ở dưới KHÔNG bị đụng một dòng nào.
                if ($discountType === CustomerProductDiscount::TYPE_ADD_PERCENT) {
                    // % áp trên TIỀN của một bộ rồi nhân số bộ — đúng một lần
                    // `$packageQuantity`, không nhân chồng (luật 4 của khách).
                    $increaseOnGoods = $discount->calculateIncreaseAmount($basePrice) * $packageQuantity;
                } elseif ($isSetPricedProduct) {
                    // Album / Bộ khung T: MỘT LẦN cho mỗi bộ theo mã chuẩn — số tờ/số ảnh
                    // trong bộ KHÔNG được nhân vào (luật 3).
                    $increaseOnGoods = $discountValue * $packageQuantity;
                } else {
                    // Sản phẩm thường: theo số ảnh in ra, y hệt chiều giảm.
                    $increaseOnGoods = $discountValue * $totalIncludedQuantity * $packageQuantity;
                }
            } elseif ($discount) {
                if ($discountType === CustomerProductDiscount::TYPE_PERCENT) {
                    // Phần trăm áp trên TIỀN nên giữ nguyên cách cũ: % của giá một bộ, nhân
                    // số bộ. Phần trăm của phụ thu đã tính riêng trong vòng lặp cỡ ảnh.
                    $discountOnGoods = $discount->calculateDiscountAmount($basePrice) * $packageQuantity;
                } elseif ($isSetPricedProduct) {
                    // Album / Bộ khung T — NGOẠI LỆ (khách chốt 2026-09-05).
                    //
                    // Giảm VND cấu hình cho mã chuẩn (`Album 10 tờ`, một bộ khung T) áp ĐÚNG
                    // MỘT LẦN cho mỗi bộ, KHÔNG nhân số tờ. Trước bản này nó nhân
                    // `$totalIncludedQuantity` (10 tờ + 1 bìa = 11) nên giảm 5.000đ trên
                    // "Album 10 tờ" thành 55.000đ — gấp 11 lần ý định.
                    //
                    // Vẫn kẹp về tiền sản phẩm để dòng hàng không thể âm, y như nhánh dưới.
                    $discountOnGoods = min(
                        $discountValue * $packageQuantity,
                        $basePrice * $packageQuantity
                    );
                } else {
                    // Giảm tiền mặt áp trên MỖI ẢNH IN RA (chốt 2026-08-17), không phải mỗi
                    // bộ như trước.
                    //
                    // Số ảnh in ra = (ảnh kèm mỗi bộ) × (số bộ), KHÔNG phải `$totalIncludedTotal`.
                    // Hai số này chỉ bằng nhau ở chuyên mục thường; với chuyên mục copy-based
                    // (Ảnh Phóng / Ảnh Bàn / ảnh giấy bóng — "in N bản từ cùng 1 ảnh")
                    // `$totalIncludedTotal` cố ý KHÔNG nhân số bộ vì nó là yêu cầu UPLOAD,
                    // trong khi khách vẫn trả tiền và vẫn nhận đủ N bản in.
                    //
                    // Cũng không dùng số ảnh đã upload: khách đặt 1 bộ 5 ảnh mà mới up 3 ảnh
                    // thì vẫn trả tiền đủ 5.
                    //
                    // Kẹp về đúng tiền sản phẩm (KHÔNG gồm phụ kiện): chiết khấu chưa bao giờ
                    // được ăn vào chân đế / hộp / lót, và `DiscountExceedsLineTotalTest` khoá
                    // bảo đảm "chiết khấu không vượt giá bộ" đúng ở mức này.
                    $discountOnGoods = min(
                        $discountValue * $totalIncludedQuantity * $packageQuantity,
                        $basePrice * $packageQuantity
                    );
                }
            }

            // Ghi chú in cho thợ. Tách khỏi khối tính ở trên để phục vụ CẢ hai chiều;
            // câu chữ của chiều GIẢM giữ nguyên từng ký tự so với bản cũ.
            if ($discount) {
                $discountForNote = $discountOnGoods + $totalExtraDiscount;
                $increaseForNote = $increaseOnGoods + $totalExtraIncrease;

                if ($increaseForNote > 0) {
                    $increaseNote = $discountType === CustomerProductDiscount::TYPE_ADD_PERCENT
                        ? sprintf('Tăng giá trị KH: %d%% (+%sđ)', $discountValue, number_format($increaseForNote))
                        : sprintf('Tăng giá trị KH: +%sđ (tổng +%sđ)', number_format($discountValue), number_format($increaseForNote));
                    $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$increaseNote, ' -');
                } elseif ($discountForNote > 0) {
                    $discountNote = $discountType === CustomerProductDiscount::TYPE_PERCENT
                        ? sprintf('Chiết khấu KH: %d%% (-%sđ)', $discountValue, number_format($discountForNote))
                        : sprintf('Chiết khấu KH: -%sđ/ảnh (tổng -%sđ)', number_format($discountValue), number_format($discountForNote));
                    $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$discountNote, ' -');
                }
            }

            // Số ẢNH THẬT SỰ IN RA của dòng này. Khác `uploaded_quantity` (yêu cầu upload)
            // và khác `quantity` (số bộ đặt).
            //
            // Chuyên mục copy-based ("in N bản từ cùng 1 ảnh" — Ảnh Phóng / Ảnh Bàn / ảnh
            // giấy bóng) cố ý KHÔNG nhân `$packageQuantity` vào `$sizeIncludedTotal` vì đó
            // là yêu cầu UPLOAD; tiền thì phải nhân. Phần vượt (`$totalExtraQuantity`) đã là
            // số BẢN, đã gồm hệ số số bản in rồi (xem vòng lặp cỡ ảnh ở trên) nên KHÔNG
            // nhân thêm lần nữa.
            $printedPhotos = $isCopyBased
                ? $totalIncludedTotal * $packageQuantity + $totalExtraQuantity
                : $totalIncludedTotal + $totalExtraQuantity;

            $standPrice = 0;
            $boxPrice = 0;
            $hasStand = isset($item['has_stand']) && filter_var($item['has_stand'], FILTER_VALIDATE_BOOLEAN);

            // Kiểm tra ảnh 4K TO / Ảnh Phóng (bỏ qua hết chân đế cho ảnh 4k to)
            $w = (float) ($product->width_cm ?? 0);
            $h = (float) ($product->height_cm ?? 0);
            if ($isCustomSize) {
                $w = (float) ($customWidth ?? $w);
                $h = (float) ($customHeight ?? $h);
            }
            $minDim = min($w, $h);
            $maxDim = max($w, $h);
            $productCode = strtoupper(trim((string) ($product->code ?? '')));
            $catName = mb_strtolower(trim((string) ($product->category?->name ?? '')));
            $catCode = strtoupper(trim((string) ($product->category?->code ?? '')));

            $is4kTo = $isPhotoEnlargement
                || ($catCode === 'AP')
                || (str_contains($catName, 'ảnh phóng') || str_contains($catName, 'anh phong'))
                || Str::startsWith($productCode, 'AP')
                || ($minDim >= 38 && $maxDim >= 58)
                || ($minDim >= 58)
                || ($maxDim >= 60 && ! $isBKTC && ! $this->isFixedFrameSetCategory($product->category?->name));

            $isStandExcluded = FolderCatalogDictionary::isStandExcludedCategory(
                $product->product_category_id,
                $catCode,
                $catName
            );

            if ($is4kTo || $isAlbum || $isStandExcluded) {
                // B? qua ch?n ?? cho ?nh 4k to, album, v? 10 chuy?n m?c lo?i tr?:
                // ?nh b?n, Led, ?nh in gi?y b?ng, k?nh v? c?c, ch? ?p meka, l?ng trong, meka nguy?n t?m, standee, s?a t? album v? v?t t?.
                $hasStand = false;
            } else {
                // Quy ??c ch?n ?? ri?ng c?a kh?ch h?ng (frame_stand_mode)
                if ($frameStandMode === CustomerConvention::STAND_ALWAYS || $frameStandMode === CustomerConvention::STAND_ALWAYS_FREE) {
                    $canHaveStand = ($isBKTC || ! empty($product->frame_group_id) || ! empty($product->frame_type_id) || ! empty($product->frameGroup?->name) || ! empty($product->frameType?->name) || ! empty($item['custom_frame_code'])) && ! $isAlbum && ! $isStandExcluded;
                    if ($canHaveStand) {
                        $hasStand = true;
                    }
                } elseif ($frameStandMode === CustomerConvention::STAND_NEVER) {
                    $hasStand = false;
                }
            }

            // Ch?n ?? ? B? KHUNG T? CH?N (kh?ch ch?t 2026-09-13): ? t?ch hi?n cho M?I b?,
            // ch? kh?c nhau ? ti?n ?
            //  - BKTC TH??NG (kh?ng combo & kh?ng always_stand): gi? khung trong b?ng gi? ?? G?M ti?n ch?n ?? ? 0?.
            //  - QUY ??C ALWAYS_STAND (Lu?n c? ch?n - t?nh ph?): t?nh ti?n b?nh th??ng theo gi? web (20.000?),
            //    c?ng v?o h?a ??n, phi?u s?n xu?t hi?n th? "C? ch?n".
            //  - B? ?N COMBO: gi? combo do nh?n vi?n khai tay, ch? g?m ti?n khung ? ch?a g?m
            //    ch?n ?? ? t?ch th? thu ?? gi? ch?n ?? c?ng th?m (20.000?).
            $standIncludedInPrice = ($isBKTC && ! $combo && $frameStandMode !== CustomerConvention::STAND_ALWAYS)
                || ($frameStandMode === CustomerConvention::STAND_ALWAYS_FREE);

            if ($hasStand) {
                if ($frameStandMode === CustomerConvention::STAND_ALWAYS_FREE) {
                    // Mục 3: Luôn có chân (miễn phí) -> chỉ hiển thị có chân trên phiếu SX, không hiển thị trên hóa đơn bất kỳ thông tin nào về chân
                    $standPrice = 0;
                } elseif ($standIncludedInPrice) {
                    $standPrice = 0;
                    $standNote = 'Phụ kiện: Lắp chân đế (đã gồm trong giá)';
                    $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$standNote, ' -');
                } else {
                    $standPrice = $adjust((int) (SettingField::where('slug', 'frame_stand_price')->value('value') ?? 20000));
                    $standNote = 'Phụ kiện: Lắp chân đế (+'.number_format($standPrice).'đ)';
                    $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$standNote, ' -');
                }
            }

            // Móc treo ảnh: chuyên mục 'Ảnh bàn' khi chọn khung 'Viền' (miễn phí 0đ)
            $hasHook = $hookEligible && isset($item['has_hook']) && filter_var($item['has_hook'], FILTER_VALIDATE_BOOLEAN);
            if ($hasHook) {
                $hookNote = 'Phụ kiện: Móc treo ảnh';
                $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$hookNote, ' -');
            }

            $albumBoxType = trim((string) ($item['album_box_type'] ?? ''));
            if ($albumBoxType === '') {
                // Backward compat: old boolean album_box
                $albumBox = isset($item['album_box']) && filter_var($item['album_box'], FILTER_VALIDATE_BOOLEAN);
                if ($albumBox) {
                    $albumBoxType = 'standard';
                }
            }

            // Hộp đựng Ảnh Phóng. Backend là nơi chốt, client gửi gì cũng bị ghi đè:
            // - Ảnh Phóng: chỉ 60x90 khung "Viền" mới được có hộp (loại 'photo'),
            //   và chỉ khi khách chọn. Cỡ/khung khác luôn về không hộp, đồng thời
            //   chặn loại hộp album (standard/premium) lọt vào ảnh phóng.
            // - Chuyên mục khác: loại 'photo' không hợp lệ.
            // Mặc định tính tiền hộp ảnh to 60x90 bọc viền theo quy ước khách hàng (large_photo_box_4k / large_photo_box_4km)
            $isDefaultPhotoBox4k = (bool) ($customerConvention?->large_photo_box_4k ?? false)
                && $photoBoxEligible && $is4k && $isBacTrang;
            $isDefaultPhotoBox4km = (bool) ($customerConvention?->large_photo_box_4km ?? false)
                && $photoBoxEligible && $is4km && $isBacTrang;

            if ($isPhotoEnlargement) {
                // `$albumBoxType !== ''` nhận cả cờ cũ album_box=true (đã quy về
                // 'standard' ở trên) lẫn 'photo' từ client mới.
                if ($isDefaultPhotoBox4k || $isDefaultPhotoBox4km) {
                    $albumBoxType = 'photo';
                } else {
                    $albumBoxType = ($photoBoxEligible && $albumBoxType !== '') ? 'photo' : '';
                }
            } elseif ($albumBoxType === 'photo') {
                $albumBoxType = '';
            }

            $albumBox = $albumBoxType !== '';
            if ($albumBoxType === 'standard') {
                $boxPrice = $adjust((int) (SettingField::where('slug', 'album_box_standard_price')->value('value') ?? 130000));
                $boxNote = 'Phụ kiện: Hộp đựng Album nhỏ 20x30 (+'.number_format($boxPrice).'đ)';
                $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$boxNote, ' -');
            } elseif ($albumBoxType === 'premium') {
                $boxPrice = $adjust((int) (SettingField::where('slug', 'album_box_premium_price')->value('value') ?? 150000));
                $boxNote = 'Phụ kiện: Hộp đựng Album to 25x35 (+'.number_format($boxPrice).'đ)';
                $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$boxNote, ' -');
            } elseif ($albumBoxType === 'photo') {
                $boxPrice = $adjust((int) (SettingField::where('slug', 'photo_box_price')->value('value') ?? 30000));
                if ($boxPrice <= 0) {
                    $boxPrice = $adjust(30000);
                }
                // Ghi RÕ số hộp: xưởng đọc `print_note` để đóng gói, mà từ 09/09/2026 một
                // dòng đơn có thể cần nhiều hộp (mỗi ảnh in ra một hộp). Ghi mỗi đơn giá
                // như trước là thợ đóng thiếu hộp mà phiếu vẫn trông hợp lệ.
                $boxNote = $printedPhotos > 1
                    ? 'Phụ kiện: Hộp đựng ảnh phóng ×'.$printedPhotos.' (+'.number_format($printedPhotos * $boxPrice).'đ)'
                    : 'Phụ kiện: Hộp đựng ảnh phóng (+'.number_format($boxPrice).'đ)';
                $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$boxNote, ' -');
            }

            // Lót album — CHỈ áp dụng cho Album, chia 2 nhánh theo số tờ:
            // - Từ ngưỡng trở lên (mặc định 15 tờ): lót là phụ kiện TUỲ CHỌN,
            //   khách tick mới có và mới thu tiền.
            // - Dưới ngưỡng: album mỏng nên LUÔN có lót và MIỄN PHÍ, khách
            //   không phải chọn (đây là lý do vẫn set album_lining=true dù
            //   lining_price=0 — xưởng cần biết là có lót).
            // Backend là nơi quyết định cuối: client gửi gì cũng bị ghi đè.
            $liningPrice = 0;
            $albumLining = false;
            if ($isAlbum) {
                $wantsLining = isset($item['album_lining']) && filter_var($item['album_lining'], FILTER_VALIDATE_BOOLEAN);
                $liningThreshold = (int) (SettingField::where('slug', 'album_lining_min_sheets')->value('value') ?? 15);
                $productSheets = $product->totalIncludedQuantity();
                $uploadedCoverCount = count(array_filter(
                    $images,
                    fn (string $img): bool => $this->isCoverImageUrl($img)
                ));
                $effectiveCovers = max($allowance, $uploadedCoverCount);
                $actualSheets = max(0, $totalUploadedQuantity - $effectiveCovers);
                $liningIsOptional = $productSheets >= $liningThreshold
                    || $actualSheets >= $liningThreshold;

                if (! $liningIsOptional) {
                    $albumLining = true;
                } elseif ($wantsLining) {
                    $albumLining = true;
                    $liningPrice = $adjust((int) (SettingField::where('slug', 'album_lining_price')->value('value') ?? 50000));
                    $liningNote = 'Phụ kiện: Lót album (+'.number_format($liningPrice).'đ)';
                    $item['print_note'] = ltrim(trim((string) ($item['print_note'] ?? '')).' - '.$liningNote, ' -');
                }
            }

            // Hộp đựng ẢNH PHÓNG đếm theo MỖI ẢNH IN RA (khách chốt 2026-09-09), không
            // theo số bộ như các phụ kiện khác.
            //
            // Sự cố: khách gửi 2 ảnh 60x90 trong 1 "bộ" thì ảnh thứ hai rơi vào
            // `extra_quantity`, mà công thức cũ chỉ nhân `$packageQuantity` nên đơn chỉ thu
            // MỘT hộp cho HAI ảnh. Xưởng vẫn phải đóng đủ hai hộp. Quét đĩa 09/09/2026 tìm
            // ra 3 đơn thu thiếu 30.000đ: 26016M, 2601BI, 2601HA.
            //
            // ⚠️ Hộp ALBUM (`standard` / `premium`) thì NGƯỢC LẠI — một hộp đựng cả quyển
            // album, nên vẫn đếm theo bộ. Đừng gộp hai loại hộp làm một luật.
            $boxQuantity = $albumBoxType === 'photo' ? $printedPhotos : $packageQuantity;

            // Giá combo bao trọn tiền khung + phụ thu ảnh vượt + chiết khấu, KHÔNG bao hộp
            // và lót. BKTC hôm nay không có hai thứ đó (chúng gác sau `$isAlbum` /
            // `$isPhotoEnlargement`) nên hai dòng này chưa đổi số của đơn nào — chúng ở đây
            // để "combo = số cuối cùng" là bất biến đọc được tại chỗ, không phải suy ra từ
            // ba khối điều kiện phía trên.
            //
            // CHÂN ĐẾ thì NGƯỢC LẠI, cố ý không nằm trong khối này: bộ ăn combo vẫn thu đủ
            // 20.000đ cộng thêm (khách chốt 2026-09-10) — xem khối `$hasStand` ở trên.
            if ($combo) {
                $boxPrice = 0;
                $liningPrice = 0;
            }

            // Tiền hàng của dòng = giá bộ + phụ kiện, CHƯA gồm phụ thu ảnh vượt cỡ.
            $goodsSubtotal = $packageQuantity * ($basePrice + $standPrice + $liningPrice)
                + $boxQuantity * $boxPrice;

            // Chiết khấu ăn cả tiền hàng lẫn phụ thu ảnh vượt, nhưng phải kẹp RIÊNG từng
            // phần chứ không kẹp ở tổng. Đây không phải chuyện thẩm mỹ mà là ràng buộc của
            // sổ kế toán: SyncOrderToAccountantJob TÁCH `line_total` thành dòng sản phẩm và
            // các dòng `PHU_THU_ANH`. Kẹp ở tổng thì một phần vẫn có thể âm trong khi tổng
            // vẫn dương — kế toán validate `items.*.line_total` với `min:0` → 422 → job
            // release(30) ba lần rồi chết → đơn KHÔNG có SO, KHÔNG có HD, và dấu vết duy
            // nhất là một failed job không ai đọc.
            //
            // Kẹp ở ĐÂY (nguồn) chứ không kẹp lúc đồng bộ: kẹp dòng sản phẩm về 0 lúc đồng
            // bộ sẽ phá bất biến vàng sum(items[].line_total) === order.total_amount.
            //
            // Hôm nay cả hai nhánh đều đã được `CustomerProductDiscount::calculateDiscountAmount()`
            // kẹp sẵn (về `basePrice` cho tiền hàng, về đơn giá từng cỡ cho phụ thu) nên hai
            // dòng `min()` dưới đây chưa bao giờ chạy thật. Nhưng bảo đảm đó nằm ở một class
            // khác và hoàn toàn ngầm: chỉ cần ai đó cho chiết khấu áp lên cả giá phụ kiện,
            // hoặc bỏ `min()` trong đó, là đơn im lặng biến mất khỏi sổ kế toán. Giữ kẹp tại
            // đây để "không bao giờ có dòng âm" là bất biến CỤC BỘ, đọc một chỗ là thấy.
            $discountOnGoods = min($discountOnGoods, $goodsSubtotal);
            $discountOnExtra = min($totalExtraDiscount, $totalExtraPriceAmount);
            $discountTotal = $discountOnGoods + $discountOnExtra;

            // Khoản TĂNG không cần kẹp: cộng tiền thì dòng hàng không thể âm, nên mọi lý do
            // tồn tại của hai `min()` ở trên đều không áp dụng.
            $increaseTotal = $increaseOnGoods + $totalExtraIncrease;

            // Viết thành hai cụm để thấy rõ mỗi cụm đều >= 0 sau khi kẹp — đó chính là điều
            // kiện để dòng sản phẩm và các dòng phụ thu gửi sang kế toán không bao giờ âm.
            $lineTotal = ($goodsSubtotal - $discountOnGoods + $increaseOnGoods)
                + ($totalExtraPriceAmount - $discountOnExtra + $totalExtraIncrease);

            return [
                ...$item,
                'images' => $combinedImages,
                'client_filenames' => $combinedClientFilenames,
                'resolved_product' => $product,
                'resolved_base_price' => $basePrice,
                'resolved_discount_type' => $discountType,
                'resolved_discount_value' => $discountValue,
                // ⚠️ Với kiểu TĂNG, cột `order_items.discount_amount` mang ĐỘ LỚN KHOẢN
                // CỘNG, không phải khoản trừ — cột đó `unsigned` nên không chở được dấu.
                // Hạ nguồn (`SyncOrderToAccountantJob`, hoá đơn PDF) PHẢI đọc
                // `discount_type` qua `CustomerProductDiscount::typeIsIncrease()` để biết
                // cộng hay trừ; đọc mỗi con số là trừ ngược một khoản đáng lẽ phải cộng.
                'resolved_discount_amount' => $isIncreaseAdjustment ? $increaseTotal : $discountTotal,
                'resolved_has_stand' => $hasStand,
                'resolved_has_hook' => $hasHook,
                'resolved_album_box' => $albumBox,
                'resolved_album_box_type' => $albumBoxType !== '' ? $albumBoxType : null,
                'resolved_album_lining' => $albumLining,
                'resolved_stand_price' => $standPrice,
                'is_material' => $isMaterial,
                'resolved_box_price' => $boxPrice,
                'resolved_box_quantity' => $boxQuantity,
                'resolved_lining_price' => $liningPrice,
                'required_quantity' => $totalIncludedTotal,
                'included_quantity' => $totalIncludedQuantity,
                'uploaded_quantity' => $totalUploadedQuantity,
                'extra_quantity' => $totalExtraQuantity,
                // Dòng đã áp combo thì đơn giá ảnh vượt phải là 0, không phải giá gốc của
                // mã khung: cột này là đường DỰ PHÒNG của `SyncOrderToAccountantJob` khi
                // `display_size_breakdown` rỗng (`extraQty × extraPrice`). Để nguyên giá gốc
                // là một ngày nào đó chứng từ mọc thêm dòng phụ thu cho bộ đã trả trọn gói.
                'resolved_extra_image_price' => $combo ? 0 : $adjust((int) $product->extra_image_price),
                'resolved_line_total' => $lineTotal,
                'resolved_display_size_breakdown' => $resolvedBreakdown,
                // Snapshot combo: chép cả mã/tên/giá chứ không chỉ id, để admin sửa hay xoá
                // combo về sau KHÔNG làm đơn cũ hiển thị một mức giá khác mức đã thu.
                'resolved_frame_combo_id' => $combo?->id,
                'resolved_frame_combo_code' => $combo?->code,
                'resolved_frame_combo_name' => $combo?->name,
                'resolved_frame_combo_price' => $combo ? (int) $combo->price : null,
                'is_custom_size' => $isCustomSize,
                'custom_width_cm' => $customWidth,
                'custom_height_cm' => $customHeight,
                'pricing_size_label' => $pricingSizeLabel,
                'resolved_face_price' => $customFacePrice,
                'resolved_frame_price' => $customFramePrice,
            ];
        })->values()->all();
    }

    /**
     * Categories có nghiệp vụ "in N bản từ cùng 1 ảnh" — yêu cầu upload chỉ tính 1 set
     * nhưng giá nhân theo packageQuantity.
     */
    /**
     * Chuyên mục "Bộ khung T" — bộ dựng sẵn, bán theo BỘ.
     *
     * ⚠️ KHÁC HẲN `$isBKTC` ("bộ khung TỰ CHỌN", code `BKTC`) dù tên tiếng Việt na ná.
     * Hai frontend đã phân biệt sẵn hai khái niệm này từ trước:
     *   - web khách: `isFrameSet` vs `isBKTC` (`OrderItemGroup.tsx`)
     *   - admin:     `isFixedFrameSetCategory()` vs `isFrameSetPickerCategory()`
     *                (`orders/components/_utils/orderForm.ts`)
     * Nhận diện ở đây SAO Y hai chỗ đó — so tên chuyên mục BẰNG chuỗi `bộ khung t`,
     * KHÔNG dùng `contains` (kẻo nuốt luôn mọi chuyên mục bắt đầu bằng "bộ khung").
     *
     * Khách chỉ nêu ngoại lệ cho Album và "Bộ khung T"; BKTC cố ý KHÔNG nằm trong đây.
     */
    private function isFixedFrameSetCategory(?string $categoryName): bool
    {
        return mb_strtolower(trim((string) $categoryName)) === 'bộ khung t';
    }

    private function isCopyBasedCategory(?string $categoryName, ?string $categoryCode = null): bool
    {
        return ProductCategory::isCopyBasedName($categoryName, $categoryCode);
    }

    /**
     * Ảnh đã upload nhưng file KHÔNG còn trên đĩa lúc bấm tạo đơn.
     *
     * Đường đi của lỗi: khách bỏ một ảnh khỏi ô upload → app khách gọi
     * `DELETE /v1/user/upload` kèm đường dẫn PREVIEW → ảnh gốc thành mồ côi →
     * `storage:cleanup-public` dọn nốt sau 1 giờ. Form vẫn giữ URL preview đã
     * chết, và trước 2026-08-20 `moveOrderItemImages()` lặng lẽ giữ nguyên URL đó:
     * đơn vẫn tạo, `original_images` = null, rồi `ComposeOrderImagesJob` gửi bản
     * `_preview.webp` (≤1600px, q75) xuống máy in ở xưởng. Đơn 2600LC dính đúng
     * vậy và chỉ lộ ra khi thợ nhìn thấy tên file `1_preview.webp`.
     *
     * Giữ NGUYÊN shape lỗi của buildMinimumImagesErrors() để form khách tô đỏ đúng
     * ô sản phẩm (xem `mapApiItemValidationErrors` bên Next.js) — chỉ khác câu chữ:
     * tải LẠI ảnh cũ chứ không phải tải THÊM ảnh mới.
     *
     * @param  array<int, array<string, mixed>>  $resolvedItems
     * @return array<int, array{item_index: int, product_id: int, required_quantity: int, uploaded_quantity: int, missing_quantity: int, message: string}>
     */
    private function buildMissingImageFilesErrors(array $resolvedItems, User $owner): array
    {
        $itemErrors = [];

        foreach ($resolvedItems as $index => $item) {
            if (! empty($item['is_material'])) {
                continue;
            }
            $images = is_array($item['images'] ?? null) ? $item['images'] : [];
            $presentQuantity = 0;
            $missingImages = [];

            foreach ($images as $imageUrl) {
                if (! is_string($imageUrl) || trim($imageUrl) === '') {
                    continue;
                }

                // A photo that is not the owner's counts as missing: same answer whether it exists or not.
                $path = $this->publicDiskPath($imageUrl);
                if ($this->isOwnImageSource($path, $owner) && Storage::disk('public')->exists($path)) {
                    $presentQuantity++;

                    continue;
                }

                $missingImages[] = trim($imageUrl);
            }

            if ($missingImages === []) {
                continue;
            }

            $missingQuantity = count($missingImages);

            Log::error('[OrderCreation] Ảnh đã mất trên máy chủ, chặn tạo đơn', [
                'owner_id' => $owner->id,
                'item_index' => $index,
                'product_id' => (int) ($item['product_id'] ?? 0),
                'images' => $missingImages,
            ]);

            $itemErrors[$index] = [
                'item_index' => $index,
                'product_id' => (int) ($item['product_id'] ?? 0),
                'required_quantity' => $presentQuantity + $missingQuantity,
                'uploaded_quantity' => $presentQuantity,
                'missing_quantity' => $missingQuantity,
                'message' => 'Sản phẩm '.($index + 1).' có '.$missingQuantity.' ảnh không còn trên máy chủ — vui lòng tải lại ảnh đó.',
            ];
        }

        return $itemErrors;
    }

    /**
     * Đổi URL ảnh (`/storage/...`) thành đường dẫn tương đối của public disk.
     *
     * Dùng CHUNG cho khâu kiểm tra trước khi tạo đơn và khâu dọn ảnh vào thư mục
     * đơn — hai bên tính đường dẫn khác nhau là kiểm tra một file rồi dọn một file
     * khác. `public` vì `AdminOrderEditService` cũng phải đổi URL → đường dẫn đúng như
     * vậy để biết ảnh nào đang nằm trong thư mục đơn (xem `stageOrderFolderSources()`).
     */
    public function publicDiskPath(string $imageUrl): string
    {
        $path = trim(explode('?', $imageUrl, 2)[0]);

        if (str_starts_with($path, '/storage/')) {
            return substr($path, strlen('/storage/'));
        }

        return $path;
    }

    /**
     * Whether an image may be copied into an order (and its source purged afterwards): it must sit in the
     * owner's draft folder (walk-in owners also take the anonymous `guest/` retail drafts), in a folder of the
     * order or its parent (an order code as a directory segment, any layout or day), or be one of
     * `$ownedPaths`, the files the edited line already points at. `..` and backslashes are refused because the
     * disk normalises them, which would let a path leave the checked prefix.
     *
     * @param  array<int, string|null>  $orderCodes
     * @param  array<int, string>  $ownedPaths
     */
    private function isOwnImageSource(string $relativePath, User $owner, array $orderCodes = [], array $ownedPaths = []): bool
    {
        if ($relativePath === '' || str_contains($relativePath, '..') || str_contains($relativePath, '\\')) {
            return false;
        }

        if (str_starts_with($relativePath, $owner->draftFolder().'/') || ($owner->is_walk_in && str_starts_with($relativePath, 'guest/'))) {
            return true;
        }

        if (in_array($relativePath, $ownedPaths, true)) {
            return true;
        }

        $folders = array_slice(explode('/', $relativePath), 0, -1);

        return array_intersect(array_filter($orderCodes), $folders) !== [];
    }

    /**
     * Danh sách sản phẩm chưa đủ ảnh tối thiểu. Mảng RỖNG = hợp lệ.
     *
     * Giữ nguyên khoá mảng = vị trí sản phẩm trong đơn: form khách dựa vào đó để
     * tô đỏ đúng ô đang thiếu ảnh.
     *
     * ⚠️ KHOÁ MẢNG TRẢ VỀ = VỊ TRÍ ITEM trong `$resolvedItems` (giữ nguyên `$index`,
     * KHÔNG `array_values`). Caller bên ngoài dựa vào đúng bất biến đó để nối lỗi
     * ngược về tên thư mục Drive. Đừng "dọn cho gọn".
     *
     * @param  array<int, array<string, mixed>>  $resolvedItems
     * @return array<int, array<string, mixed>>
     */
    public function buildMinimumImagesErrors(array $resolvedItems): array
    {
        $itemErrors = [];

        foreach ($resolvedItems as $index => $item) {
            if (! empty($item['is_material'])) {
                continue;
            }
            $requiredQuantity = max((int) ($item['required_quantity'] ?? 0), 0);
            $uploadedQuantity = max((int) ($item['uploaded_quantity'] ?? 0), 0);

            $breakdown = $item['resolved_display_size_breakdown'] ?? [];
            if (count($breakdown) > 1) {
                $hasSizeError = false;
                $sizeErrorMsgs = [];
                foreach ($breakdown as $sizeInfo) {
                    $reqQty = max((int) ($sizeInfo['included_total'] ?? 0), 0);
                    $upQty = max((int) ($sizeInfo['uploaded_quantity'] ?? 0), 0);
                    if ($upQty < $reqQty) {
                        $hasSizeError = true;
                        $missing = $reqQty - $upQty;
                        $sizeErrorMsgs[] = "cỡ {$sizeInfo['width_cm']}x{$sizeInfo['height_cm']} thiếu {$missing}/{$reqQty} ảnh";
                    }
                }
                if ($hasSizeError) {
                    $itemErrors[$index] = [
                        'item_index' => $index,
                        'product_id' => (int) ($item['product_id'] ?? 0),
                        'required_quantity' => $requiredQuantity,
                        'uploaded_quantity' => $uploadedQuantity,
                        'missing_quantity' => max($requiredQuantity - $uploadedQuantity, 0),
                        'message' => 'Sản phẩm '.($index + 1).' còn: '.implode(', ', $sizeErrorMsgs),
                    ];
                }
            } else {
                if ($requiredQuantity > 0 && $uploadedQuantity < $requiredQuantity) {
                    $missingQuantity = max($requiredQuantity - $uploadedQuantity, 0);

                    $itemErrors[$index] = [
                        'item_index' => $index,
                        'product_id' => (int) ($item['product_id'] ?? 0),
                        'required_quantity' => $requiredQuantity,
                        'uploaded_quantity' => $uploadedQuantity,
                        'missing_quantity' => $missingQuantity,
                        'message' => 'Sản phẩm '.($index + 1).' còn thiếu '.$missingQuantity.'/'.$requiredQuantity.' ảnh',
                    ];
                }
            }
        }

        return $itemErrors;
    }

    private function buildPhotoFilename(OrderItem $orderItem, int $sequence, string $imageUrl): string
    {
        $size = null;
        $breakdown = $orderItem->display_size_breakdown;
        if (is_array($breakdown) && ! empty($breakdown)) {
            foreach ($breakdown as $sizeInfo) {
                $images = $sizeInfo['uploaded_images'] ?? [];
                if (in_array($imageUrl, $images, true)) {
                    $size = $sizeInfo['width_cm'].'x'.$sizeInfo['height_cm'];
                    break;
                }
            }
        }

        if (! $size) {
            $size = $this->formatDimensionLabel($orderItem) ?? '';
        }

        $material = $orderItem->frame_type_name ?? '';
        $itemId = $orderItem->id;
        $sequenceCode = Str::padLeft((string) $sequence, 3, '0');

        // Extract extension from original URL
        $extension = pathinfo(explode('?', $imageUrl, 2)[0], PATHINFO_EXTENSION);
        $extension = $extension !== '' ? $extension : 'jpg';

        $sizeSlug = $size !== '' ? preg_replace('/[^0-9a-zA-Z._-]/', '_', $size) : '';

        // Build filename parts, filter empty values
        $parts = array_filter([
            $sizeSlug,
            Str::slug($material, '_'),
            'ITEM'.$itemId,
            $sequenceCode,
        ], static fn ($part) => $part !== '');

        return implode('_', $parts).'.'.$extension;
    }

    private function buildPhotoCode(string $orderCode, int $itemIndex, int $sequence): string
    {
        $itemPart = Str::padLeft((string) $itemIndex, 2, '0');
        $sequencePart = Str::padLeft((string) $sequence, 3, '0');

        return $orderCode.'-'.$itemPart.'-'.$sequencePart;
    }

    /**
     * Sắp ảnh theo TÊN FILE GỐC khách gửi (so tự nhiên, không phân biệt hoa-thường).
     *
     * Số tờ 001..N đánh bám ĐÚNG thứ tự mảng này (xem `moveOrderItemImages()`), mà mảng
     * lại là thứ tự file nằm trong khung upload chứ không phải thứ tự tên — khách thả
     * làm nhiều lượt, hoặc thả lại sau khi lỗi mạng, là số tờ lệch. Ca thật: đơn 2600IZ
     * (16/08/2026) khách gửi `My New Project_01..10`, `_01` vào lượt sau nên nằm cuối
     * pond ⇒ in ra tờ 1 rơi xuống cuối album, tờ 2..10 dồn lên thành 001..009.
     *
     * Đọc lại được tên gốc là nhờ `OrderImageUploadService::store()` lấy
     * `getClientOriginalName()` (đã slug) làm tên file tạm — đừng đổi sang tên ngẫu
     * nhiên, đổi là hàm này mù.
     *
     * ⚠️ CHỈ sắp TRONG TỪNG nhóm cỡ, TUYỆT ĐỐI không sắp mảng gộp: `$combinedImages` =
     * `array_merge($images, $extraImages, $extraImages3)`, rồi khi lưu lại
     * `array_slice($movedImages, $offset, $sizeCount)` cắt theo đúng biên nhóm — trộn
     * nhóm là ảnh nhảy sang nhầm cỡ in.
     *
     * ⚠️ Ảnh bìa (`/covers/`) ghim ĐẦU nhóm. Bìa không mang số thứ tự nên tên nó sắp vào
     * đâu cũng không đổi số tờ; ghim đầu để thứ tự lưu giống hệt lúc chưa có hàm này.
     *
     * `usort` PHP 8 ổn định ⇒ hai tên trùng khoá vẫn giữ nguyên thứ tự khách thả.
     *
     * @param  array<int, string>  $images
     * @return array<int, string>
     */
    private function sortImagesByOriginalName(array $images, array &$clientFilenames = []): array
    {
        $pairs = [];
        $rawClientFilenames = array_values($clientFilenames);
        foreach (array_values($images) as $idx => $image) {
            if (! is_string($image) || trim($image) === '') {
                continue;
            }
            $pairs[] = [
                'url' => trim($image),
                'cf' => isset($rawClientFilenames[$idx]) && is_string($rawClientFilenames[$idx])
                    ? $rawClientFilenames[$idx]
                    : null,
            ];
        }

        $sortKey = static function (string $url): string {
            $path = parse_url($url, PHP_URL_PATH) ?: $url;
            $base = pathinfo($path, PATHINFO_FILENAME);

            // URL có thể trỏ bản preview `{base}_preview.webp` — bỏ hậu tố để ảnh gốc và
            // ảnh preview cùng rơi về một khoá.
            return preg_replace('/_preview$/', '', $base) ?? $base;
        };

        usort($pairs, function (array $aPair, array $bPair) use ($sortKey): int {
            $a = $aPair['url'];
            $b = $bPair['url'];

            $aIsCover = $this->isCoverImageUrl($a);
            $bIsCover = $this->isCoverImageUrl($b);
            if ($aIsCover !== $bIsCover) {
                return $aIsCover ? -1 : 1;
            }
            if ($aIsCover && $bIsCover) {
                $aName = (string) ($aPair['cf'] ?? basename(parse_url($a, PHP_URL_PATH) ?: $a));
                $bName = (string) ($bPair['cf'] ?? basename(parse_url($b, PHP_URL_PATH) ?: $b));
                $aSide = FolderNameParser::coverFileSide($aName)
                    ?? FolderNameParser::coverFileSide($a);
                $bSide = FolderNameParser::coverFileSide($bName)
                    ?? FolderNameParser::coverFileSide($b);
                $aRank = $aSide === 'front' ? 1 : ($aSide === 'back' ? 2 : 3);
                $bRank = $bSide === 'front' ? 1 : ($bSide === 'back' ? 2 : 3);
                if ($aRank !== $bRank) {
                    return $aRank <=> $bRank;
                }
            }

            $aIsBox = $this->isBoxImageUrl($a);
            $bIsBox = $this->isBoxImageUrl($b);
            if ($aIsBox !== $bIsBox) {
                return $aIsBox ? -1 : 1;
            }

            return strnatcasecmp($sortKey($a), $sortKey($b));
        });

        $sortedUrls = array_column($pairs, 'url');
        if ($clientFilenames !== []) {
            $clientFilenames = array_column($pairs, 'cf');
        }

        return $sortedUrls;
    }

    /**
     * Move images to order folder structure: {user}/{month}/{day}/{order_code}/{item_code}/
     * Rename files to: {size}_{material}_{sequence}.ext
     *
     * Thư mục lấy theo tài khoản ĐỨNG TÊN đơn (storageFolderSlug tự quy về chủ shop),
     * không theo người bấm nút — admin tạo hộ vẫn phải rơi vào thư mục của khách.
     *
     * KHÔNG xoá file nguồn trong vòng lặp. Từ khi `OrderImageUploadService` khử trùng
     * lặp theo nội dung, MỘT đường dẫn nháp bị tham chiếu nhiều lần là chuyện thường:
     * khách xếp cùng một tấm vào nhiều trang album thì mọi ô đều trỏ về đúng file đó
     * (trước đây mỗi ô là một bản gốc riêng, đó chính là 14,55 GB rác trên đĩa).
     * Xoá ngay sau `copy()` đầu tiên là vòng sau thấy nguồn biến mất → ném
     * `OrderItemImagesMissingException`, tức tạo đơn sập đúng ca hợp lệ. Nguồn được
     * gom vào `$consumedSources` rồi dọn MỘT LẦN bằng `purgeConsumedDraftSources()`
     * sau khi mọi dòng đã xong — xem `create()` và `AdminOrderEditService`.
     *
     * @param  array<int, string>  $images
     * @param  array<int, string>  $consumedSources  Gom đường dẫn nháp đã dùng, để caller dọn sau
     * @return array<int, string>
     */
    private function moveOrderItemImages(
        User $owner,
        string $orderCode,
        string $itemCode,
        array $images,
        ?string $sizeLabel = null,
        ?string $material = null,
        ?array $breakdown = null,
        array &$originalImages = [],
        int $copies = 1,
        int $itemPosition = 0,
        int $productId = 0,
        array &$consumedSources = [],
        ?array $inputClientFilenames = null,
        array &$resolvedClientFilenames = [],
        array $ownedPaths = []
    ): array {
        if (empty($images)) {
            return [];
        }

        // New folder: {month}/{day}/{user}/{order_code}/{item_code}/
        $newDirectory = $this->orderImageDirectory($owner, $orderCode).'/'.$itemCode;

        $movedImages = [];
        $originalImages = [];
        $resolvedClientFilenames = [];
        $sequence = 0;

        $totalCoverImages = 0;
        foreach ($images as $candidateUrl) {
            if (! is_string($candidateUrl) || trim($candidateUrl) === '') {
                continue;
            }
            $u = trim($candidateUrl);
            if ($this->isCoverImageUrl($u)) {
                $totalCoverImages++;
            }
        }
        $usedCoverLabels = [];
        $coverIndex = 0;

        foreach ($images as $imgIdx => $imageUrl) {
            if (! is_string($imageUrl) || trim($imageUrl) === '') {
                continue;
            }

            $imageUrl = trim($imageUrl);

            // Ảnh bìa album được upload riêng qua subfolder `covers` (xem
            // UploadController::storeUploadFile) nên nhận diện được ngay từ đường
            // dẫn tạm. Bìa KHÔNG lấy số thứ tự — xưởng cần đọc ra "ảnh bìa" thay vì
            // phải nhớ tờ 001 là bìa; ảnh ruột vì thế đánh lại từ 001.
            // Nhánh `_ANH-BIA` để ảnh đã đổi tên rồi (đơn sửa lại) không bị đánh số.
            $isCoverImage = $this->isCoverImageUrl($imageUrl);
            $isBoxImage = $this->isBoxImageUrl($imageUrl);

            if ($isCoverImage) {
                $coverIndex++;
                if ($totalCoverImages <= 1) {
                    $sequenceLabel = self::COVER_IMAGE_LABEL;
                } else {
                    $rawCoverName = '';
                    if (is_array($inputClientFilenames) && isset($inputClientFilenames[$imgIdx])) {
                        $rawCoverName = trim((string) $inputClientFilenames[$imgIdx]);
                    }
                    $side = FolderNameParser::coverFileSide($rawCoverName)
                        ?? FolderNameParser::coverFileSide($imageUrl);

                    if ($side === 'front' && ! isset($usedCoverLabels[self::COVER_FRONT_IMAGE_LABEL])) {
                        $sequenceLabel = self::COVER_FRONT_IMAGE_LABEL;
                    } elseif ($side === 'back' && ! isset($usedCoverLabels[self::COVER_BACK_IMAGE_LABEL])) {
                        $sequenceLabel = self::COVER_BACK_IMAGE_LABEL;
                    } elseif (! isset($usedCoverLabels[self::COVER_FRONT_IMAGE_LABEL])) {
                        $sequenceLabel = self::COVER_FRONT_IMAGE_LABEL;
                    } elseif (! isset($usedCoverLabels[self::COVER_BACK_IMAGE_LABEL])) {
                        $sequenceLabel = self::COVER_BACK_IMAGE_LABEL;
                    } else {
                        $sequenceLabel = 'BIA-'.$coverIndex.'_'.self::COVER_IMAGE_LABEL;
                    }
                    $usedCoverLabels[$sequenceLabel] = true;
                }
            } elseif ($isBoxImage) {
                $sequenceLabel = self::BOX_IMAGE_LABEL;
            } else {
                $sequence++;
                $sequenceLabel = str_pad((string) $sequence, 3, '0', STR_PAD_LEFT);
            }

            // Determine size label dynamically for this image if breakdown is available
            $currentSizeLabel = $sizeLabel;
            if (is_array($breakdown) && ! empty($breakdown)) {
                foreach ($breakdown as $sizeInfo) {
                    $sizeImgList = $sizeInfo['uploaded_images'] ?? [];
                    if (in_array($imageUrl, $sizeImgList, true)) {
                        $currentSizeLabel = $sizeInfo['width_cm'].'x'.$sizeInfo['height_cm'];
                        break;
                    }
                }
            }

            // Prepare filename prefix: 35x50_khung_go or 40.5x66.5_q1
            $sizeSlug = $currentSizeLabel ? preg_replace('/[^0-9a-zA-Z._-]/', '_', $currentSizeLabel) : '';
            $materialSlug = $material ? Str::slug($material, '_') : '';
            $prefix = trim("{$sizeSlug}_{$materialSlug}", '_') ?: 'img';

            $relativePath = $this->publicDiskPath($imageUrl);

            // Không còn file để dọn. `create()` đã chặn từ trước bằng
            // buildMissingImageFilesErrors(), nên tới được đây là có đường tạo đơn
            // nào đó lách qua — phải KÊU, đừng nuốt. Nuốt chính là cách đơn 2600LC
            // ra đời với URL tạm đã chết rồi gửi `_preview.webp` xuống xưởng in.
            // Someone else's photo is refused like a missing one: it would be copied here and then purged.
            if (! $this->isOwnImageSource($relativePath, $owner, [$orderCode], $ownedPaths) || ! Storage::disk('public')->exists($relativePath)) {
                Log::error('[OrderCreation] Ảnh không còn trên đĩa lúc dọn vào thư mục đơn', [
                    'order_code' => $orderCode,
                    'item_code' => $itemCode,
                    'image' => $imageUrl,
                ]);

                throw new OrderItemImagesMissingException(
                    [$itemPosition => $this->missingImageFileError($itemPosition, $productId, count($images))],
                    OrderItemImagesMissingException::FILES_GONE_MESSAGE
                );
            }

            // Get extension from original file
            $extension = pathinfo($relativePath, PATHINFO_EXTENSION) ?: 'jpg';

            // The URL is a `_preview.webp` only when UploadController managed to build
            // a preview. For >50MP uploads preview generation is skipped, so the URL
            // points straight at the ORIGINAL file (jpg/png/webp as the customer sent).
            $isPreview = str_ends_with($relativePath, '_preview.webp');

            // Find the original image sibling only when this URL is a preview.
            $originalPath = $isPreview ? $this->resolveOriginalPathFromPreview($relativePath) : null;
            $originalExtension = $originalPath ? pathinfo($originalPath, PATHINFO_EXTENSION) : $extension;

            // X?c ??nh t?n file g?c c?a kh?ch:
            // 1. ?u ti?n t? m?ng $inputClientFilenames do client/bot truy?n l?n
            $clientFilename = null;
            if (is_array($inputClientFilenames) && isset($inputClientFilenames[$imgIdx])) {
                $candidate = trim((string) $inputClientFilenames[$imgIdx]);
                if ($candidate !== '') {
                    $clientFilename = $candidate;
                }
            }

            // 2. N?u kh?ng c?, tr?ch xu?t t? t?n file t?m tr??c khi move (b? hash _[a-f0-9]{12})
            if ($clientFilename === null) {
                $base = basename($relativePath);
                $clean = preg_replace('/_[a-f0-9]{12}(?:_preview)?(?:\.[^.]+)?$/i', '', $base);
                if ($clean !== '' && $clean !== $base && ! preg_match('/^\d+x\d+/i', $clean) && ! str_starts_with($clean, 'img_')) {
                    $origExt = $originalExtension ?: 'jpg';
                    $clientFilename = "{$clean}.{$origExt}";
                } else {
                    $clientFilename = $base;
                }
            }

            $resolvedClientFilenames[] = $clientFilename;

            // Số lượng bản in của item (số lượng bản). Nhét `_x{n}` vào tên file để
            // bên xưởng/máy upscale nhìn thấy ngay cần in bao nhiêu bản (vd khách đặt
            // 2 khung ảnh phóng). Chỉ hiện khi >1 để đơn 1 bản giữ nguyên tên cũ.
            // Đặt trên CẢ preview lẫn original nên cặp preview↔gốc vẫn khớp
            // (resolveOriginalPathFromPreview / hasSiblingPreview so theo cùng base).
            $copiesSuffix = $copies > 1 ? '_x'.$copies : '';

            // New filenames ($sequenceLabel = 001/002/... hoặc ANH-BIA cho ảnh bìa):
            // Original: {size}_{material}_{sequenceLabel}[_x{copies}].{originalExtension}
            // Preview: {size}_{material}_{sequenceLabel}[_x{copies}]_preview.webp
            $newFilenameOriginal = $prefix.'_'.$sequenceLabel.$copiesSuffix.'.'.$originalExtension;
            $newFilenamePreview = $prefix.'_'.$sequenceLabel.$copiesSuffix.'_preview.webp';

            $newPathOriginal = "{$newDirectory}/{$newFilenameOriginal}";
            $newPathPreview = "{$newDirectory}/{$newFilenamePreview}";

            // Move files (copy then delete to be safe)
            try {
                if (! $isPreview) {
                    // Keep the file in its ORIGINAL format for the upscaler (`original_images`),
                    // and also generate a 50% `_preview.webp` sibling so >50MB / PSD / cover files
                    // always have a lightweight preview kept for 2 months while the original is deleted after 24h.
                    $this->copyIntoOrderFolder($relativePath, $newPathOriginal, $consumedSources);

                    $generatedPreview = false;
                    try {
                        $generatedPreview = app(OrderImageUploadService::class)
                            ->generateWebpPreview($newPathOriginal, $newPathPreview, 1600, 1600, 50);
                    } catch (Throwable) {
                        $generatedPreview = false;
                    }

                    $movedImages[] = '/storage/'.($generatedPreview ? $newPathPreview : $newPathOriginal);
                    $originalImages[] = '/storage/'.$newPathOriginal;
                } else {
                    // Normal case: move the small webp preview (display) and its full-res
                    // original sibling (upscaler) side by side.
                    $this->copyIntoOrderFolder($relativePath, $newPathPreview, $consumedSources);

                    // Move original if exists, and remember its permanent path so the
                    // upscaler (ComposeOrderImagesJob) can send the full-res file instead
                    // of the small _preview.webp. Null when no original was found.
                    $movedOriginal = null;
                    if ($originalPath && Storage::disk('public')->exists($originalPath)) {
                        $this->copyIntoOrderFolder($originalPath, $newPathOriginal, $consumedSources);
                        $movedOriginal = '/storage/'.$newPathOriginal;
                    }

                    $movedImages[] = '/storage/'.$newPathPreview;
                    $originalImages[] = $movedOriginal;
                }
            } catch (Throwable $e) {
                // Đây là nhánh đã đẻ ra 7 đơn mang URL nháp chết (2600LC, 2600LL,
                // 2600QD, 2600WK, 2600X6, 2600ZT — quét 31/08/2026). `copy()` hỏng khi
                // ĐĨA ĐẦY, mà đĩa đầy 100% là chuyện đã xảy ra thật; nuốt xong thì đơn
                // vẫn ra đời trỏ vào thư mục nháp, để rồi cleanup dọn thư mục đó và
                // xưởng nhận về một URL 404. (Disk `public` để `'throw' => false` nên
                // `copy()` TRẢ `false` chứ không ném — `copyIntoOrderFolder()` đổi nó
                // thành ngoại lệ để rơi được vào đây.)
                //
                // Tải lại ảnh KHÔNG cứu được ca này (đĩa vẫn đầy) nên đừng trả lỗi
                // "tải lại ảnh" cho khách — để nó nổ thành 500 và vào log/cảnh báo.
                Log::error('[OrderCreation] Dọn ảnh vào thư mục đơn THẤT BẠI', [
                    'order_code' => $orderCode,
                    'item_code' => $itemCode,
                    'image' => $imageUrl,
                    'target' => $isPreview ? $newPathPreview : $newPathOriginal,
                    'error' => $e->getMessage(),
                ]);

                throw new RuntimeException(
                    "Không dọn được ảnh vào thư mục đơn {$orderCode} ({$itemCode}): ".$e->getMessage(),
                    0,
                    $e
                );
            }
        }

        return $movedImages;
    }

    /**
     * Thư mục ảnh của đơn trong NGÀY HÔM NAY: `{tháng}/{ngày}/{shop}/{mã đơn}` — nơi
     * `moveOrderItemImages()` dọn ảnh vào (mỗi dòng một thư mục con `itemCode()`).
     *
     * `public` để `AdminOrderEditService` biết trước ảnh nào đang nằm đúng chỗ sắp bị
     * ghi. Hai bên tự dựng công thức riêng là lệch nhau đúng ngày có người sửa một bên.
     */
    public function orderImageDirectory(User $owner, string $orderCode): string
    {
        $now = now();

        // {month}/{day}/{user}/{order_code} — vd February2026/06/<shop>/<mã đơn>
        return $now->format('FY').'/'.$now->format('d').'/'.$owner->storageFolderSlug().'/'.$orderCode;
    }

    /** Mã dòng `<mã đơn>-NN` — cũng chính là tên thư mục ảnh của dòng đó. */
    public function itemCode(string $orderCode, int $itemIndex): string
    {
        return $orderCode.'-'.str_pad((string) $itemIndex, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Chép MỘT file vào thư mục đơn và ghi nhận nguồn để `purgeConsumedDraftSources()`
     * dọn sau commit.
     *
     * Hai chốt, cả hai đều từng làm mất ảnh thật — đừng gỡ chốt nào:
     *
     *  - Nguồn TRÙNG đích ⇒ không chép, và KHÔNG ghi nhận là nguồn đã dùng. Flysystem
     *    local coi chép-lên-chính-nó là thành công mà không làm gì; ghi nhận vào là bước
     *    dọn xoá luôn ảnh của đơn. Đơn 2602DT (21/09/2026): admin sửa đơn lần hai trong
     *    cùng ngày ⇒ đơn còn URL mà hết file, upscale báo "No images were successfully
     *    downloaded." (`AdminOrderEditService` nay chép nguồn ra chỗ tạm trước nên đường
     *    đó không còn tới đây; chốt này để không đường nào khác tái diễn được.)
     *  - `copy()` trả `false` ⇒ ném. Disk `public` để `'throw' => false` nên lỗi thật
     *    (đĩa đầy…) bị nuốt thành `false`; bỏ qua là đơn trỏ vào file không có, còn file
     *    nháp thì bị dọn mất.
     *
     * @param  array<int, string>  $consumedSources
     */
    private function copyIntoOrderFolder(string $from, string $to, array &$consumedSources): void
    {
        $normalize = static fn (string $path): string => ltrim(preg_replace('#/+#', '/', $path) ?? $path, '/');

        if ($normalize($from) === $normalize($to)) {
            return;
        }

        if (! Storage::disk('public')->copy($from, $to)) {
            throw new RuntimeException("copy() trả false: {$from} → {$to}");
        }

        $consumedSources[] = $from;
    }

    /**
     * Dọn các file nháp đã được copy vào thư mục đơn.
     *
     * Chạy SAU khi mọi dòng của đơn đã dọn xong, vì cùng một file nháp có thể phục vụ
     * nhiều dòng/nhiều ô (xem ghi chú ở `moveOrderItemImages()`). `array_unique` nên
     * mỗi file chỉ bị xoá một lần; thư mục nháp rỗng thì bỏ luôn.
     *
     * Nuốt lỗi ở đây là CỐ Ý và khác hẳn nhánh `copy()`: tới bước này ảnh đã nằm an
     * toàn trong thư mục đơn rồi, xoá hụt chỉ để lại rác cho `storage:cleanup-public`
     * hốt, không được phép làm hỏng đơn đã tạo.
     *
     * @param  array<int, string>  $paths
     */
    public function purgeConsumedDraftSources(array $paths): void
    {
        $disk = Storage::disk('public');
        $directories = [];

        foreach (array_unique($paths) as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }

            try {
                $disk->delete($path);
                $directories[dirname($path)] = true;
            } catch (Throwable $e) {
                Log::warning('[OrderCreation] Không xoá được ảnh nháp sau khi dọn vào thư mục đơn', [
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        foreach (array_keys($directories) as $directory) {
            try {
                if ($directory !== '' && $directory !== '.' && $disk->exists($directory) && $disk->files($directory) === []) {
                    $disk->deleteDirectory($directory);
                }
            } catch (Throwable $e) {
                Log::warning('[OrderCreation] Không xoá được thư mục nháp rỗng', [
                    'directory' => $directory,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Dựng lỗi "ảnh không còn trên máy chủ" cho MỘT dòng sản phẩm, đúng shape mà
     * buildMissingImageFilesErrors() trả về — form khách (`mapApiItemValidationErrors`
     * bên Next.js) dựa vào `item_index` để tô đỏ đúng ô, nên hai chỗ lệch shape là
     * khách thấy lỗi chung chung không biết sản phẩm nào hỏng.
     *
     * @return array{item_index: int, product_id: int, required_quantity: int, uploaded_quantity: int, missing_quantity: int, message: string}
     */
    private function missingImageFileError(int $itemPosition, int $productId, int $requiredQuantity): array
    {
        return [
            'item_index' => $itemPosition,
            'product_id' => $productId,
            'required_quantity' => $requiredQuantity,
            'uploaded_quantity' => max($requiredQuantity - 1, 0),
            'missing_quantity' => 1,
            'message' => 'Sản phẩm '.($itemPosition + 1).' có 1 ảnh không còn trên máy chủ — vui lòng tải lại ảnh đó.',
        ];
    }

    private function formatDimensionLabel(object $item): ?string
    {
        $width = (float) ($item->width_cm ?? 0);
        $height = (float) ($item->height_cm ?? 0);

        if ($width <= 0 || $height <= 0) {
            return null;
        }

        $widthStr = (floor($width) == $width) ? (string) ((int) $width) : (string) $width;
        $heightStr = (floor($height) == $height) ? (string) ((int) $height) : (string) $height;

        return $widthStr.'x'.$heightStr;
    }

    /**
     * Đọc cờ boolean từ payload y như `Request::boolean()` ("1"/"true"/"on"/"yes"),
     * để đơn admin tạo hộ và đơn khách tự đặt hiểu payload giống hệt nhau.
     *
     * @param  array<string, mixed>  $payload
     */
    private function payloadBoolean(array $payload, string $key): bool
    {
        return filter_var($payload[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
