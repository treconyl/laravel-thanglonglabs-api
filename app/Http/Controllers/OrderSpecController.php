<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\DriveIntake\FolderCatalogDictionary;
use App\Services\Order\PriorityCustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Quy cách đơn cho TRẠM IN PHIẾU của xưởng (`C:\Workshop\workshop-slip`).
 *
 * Vì sao cần: Đơn đẩy sang máy xưởng qua `/compose` chỉ chở url + cỡ + face_type +
 * copies, KHÔNG chở lót album / hộp / chân đế / màu / chiều hướng / ghi chú. Phiếu
 * lệnh sản xuất in ở xưởng vì thế thiếu đúng mấy dòng thợ cần. Route này để trạm in
 * hỏi ngược lại, CHỈ ĐỌC, không động gì tới luồng `/compose` đang chạy.
 *
 * Máy-gọi-máy: xác thực bằng chính `X-WORKSHOP-TOKEN` mà WorkshopCallbackController
 * đang dùng — không thêm bí mật mới.
 *
 * ĐÃ KHÁC WorkshopCallbackRequest một điểm CỐ Ý: callback cho qua khi token chưa
 * được cấu hình (fail-open), ở đây thì TỪ CHỐI. Đây là route ĐỌC dữ liệu khách
 * hàng; cấu hình thiếu phải thành đóng, không được thành mở.
 */
class OrderSpecController extends Controller
{
    private function resolveCouple($order): ?string
    {
        $couple = trim((string) ($order->couple_name ?? ''));
        if ($couple !== '') {
            return $couple;
        }

        $parts = array_filter([
            trim((string) ($order->groom_name ?? '')),
            trim((string) ($order->bride_name ?? '')),
        ]);

        return $parts ? implode(' & ', $parts) : null;
    }

    private function counterNotesPath(): string
    {
        return storage_path('app/pos_counter_notes.json');
    }

    private function readCounterNotes(bool $excludeSettledPrinted = false): array
    {
        $path = $this->counterNotesPath();
        if (! is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }
        $cutoff = now('Asia/Ho_Chi_Minh')->startOfDay()->timestamp;
        $nowTs = time();

        return array_values(array_filter($decoded, static function ($item) use ($cutoff, $excludeSettledPrinted, $nowTs) {
            if (! is_array($item) || empty($item['code'])) {
                return false;
            }
            if (((int) ($item['created_ts'] ?? 0)) < $cutoff) {
                return false;
            }
            if ($excludeSettledPrinted && ! empty($item['printed_ts']) && ($nowTs - (int) $item['printed_ts']) > 60) {
                return false;
            }

            return true;
        }));
    }

    private function markCounterNotePrinted(string $cleanCode): void
    {
        try {
            $path = $this->counterNotesPath();
            if (! is_file($path)) {
                return;
            }
            $notes = $this->readCounterNotes(false);
            $changed = false;
            foreach ($notes as &$item) {
                if (strtoupper((string) ($item['code'] ?? '')) === $cleanCode && empty($item['printed_ts'])) {
                    $item['printed_ts'] = time();
                    $changed = true;
                }
            }
            unset($item);
            if ($changed) {
                @file_put_contents(
                    $path,
                    json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
                    LOCK_EX
                );
            }
        } catch (\Throwable) {
            // Bỏ qua lỗi ghi file phụ để không chặn luồng trả phiếu in
        }
    }

    public function storeCounterNote(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        if (! $user || $user->is_staff !== User::IS_STAFF) {
            return response()->json([
                'success' => false,
                'message' => self::UNAUTHENTICATED_MESSAGE,
            ], 401);
        }

        $content = trim((string) ($request->input('content') ?? $request->input('note') ?? ''));
        if ($content === '') {
            return response()->json([
                'success' => false,
                'message' => 'Vui lòng nhập nội dung ghi chú cho Quầy.',
            ], 422);
        }

        $notes = $this->readCounterNotes(false);
        $existingCodes = array_flip(array_map(
            static fn ($n) => strtoupper((string) ($n['code'] ?? '')),
            $notes
        ));

        $baseCode = 'GC'.now('Asia/Ho_Chi_Minh')->format('His');
        $code = $baseCode;
        $attempt = 1;
        while (isset($existingCodes[$code])) {
            $code = $baseCode.($attempt % 10);
            $attempt++;
            if ($attempt > 9) {
                $code = 'GC'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                break;
            }
        }

        $nowUtc = now()->utc();
        $authorInput = trim((string) ($request->input('author') ?? ''));
        $resolvedAuthor = $authorInput !== '' ? $authorInput : ($user?->name ?: $user?->username ?: 'Admin');
        $cleanContent = $content;
        if (! str_contains($cleanContent, 'TK gửi') && ! str_contains($cleanContent, 'Người gửi')) {
            $cleanContent .= "\nTK gửi: ".$resolvedAuthor;
        }

        $note = [
            'id' => (int) round(microtime(true) * 1000),
            'code' => $code,
            'title' => trim((string) ($request->input('title') ?? 'GHI CHÚ CHO QUẦY')) ?: 'GHI CHÚ CHO QUẦY',
            'content' => mb_substr($cleanContent, 0, 2000),
            'author' => $resolvedAuthor,
            'created_at' => $nowUtc->format('Y-m-d H:i:s'),
            'created_ts' => time(),
        ];

        array_unshift($notes, $note);
        $notes = array_slice($notes, 0, 50);

        $path = $this->counterNotesPath();
        @file_put_contents(
            $path,
            json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            LOCK_EX
        );

        return response()->json([
            'success' => true,
            'message' => 'Đã gửi lệnh in phiếu Ghi chú cho Quầy.',
            'data' => $note,
        ]);
    }

    public function recent(Request $request): JsonResponse
    {
        $expected = (string) config('services.workshop.callback_token');
        $token = (string) $request->header('X-WORKSHOP-TOKEN', '');
        if ($expected === '' || ! hash_equals($expected, $token)) {
            return response()->json(['success' => false, 'message' => 'Không có quyền truy cập'], 401);
        }

        $date = $request->query('date');
        if ($date) {
            $limit = 10000; // Nếu có lọc ngày, trả hết đơn trong ngày đó
        } else {
            $limit = min(max((int) $request->query('limit', 40), 1), 100);
        }

        $orders = Order::query()
            ->with(['items.product.category'])
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get();

        $list = $orders->map(function ($order) {
            $hasImages = false;
            $items = $order->items->map(function ($item) use ($order, &$hasImages) {
                $images = array_values(array_filter(
                    (array) ($item->images ?? []),
                    static fn ($u) => is_string($u) && trim($u) !== ''
                ));
                if (! empty($images)) {
                    $hasImages = true;
                }

                return [
                    'id' => $item->id,
                    'quantity' => (int) ($item->quantity ?? 1),
                    'qr' => $order->code.'-ITEM'.$item->id,
                    'product_code' => $item->product_code,
                    'product_name' => $item->product_name,
                    'ghi_chu' => trim((string) ($item->notes ?? '')) ?: null,
                ];
            });

            return [
                'order_code' => $order->code,
                'customer_name' => $order->customer_name,
                'shop_name' => $order->shop_name,
                'status' => $order->status,
                'rush' => (bool) $order->rush,
                'is_staff_rush' => (bool) $order->is_staff_rush,
                'priority_mark' => PriorityCustomerService::resolvePriorityMark($order),
                'created_at' => $order->created_at?->copy()->utc()->format('Y-m-d H:i:s'),
                'age_min' => $order->created_at ? (int) $order->created_at->diffInMinutes(now()) : -1,
                'is_material_only' => ! $hasImages,
                'has_images' => $hasImages,
                'items' => $items,
            ];
        });

        $counterNotes = collect($this->readCounterNotes(true))->map(function (array $note) {
            $createdTs = (int) ($note['created_ts'] ?? time());
            $noteTitle = ! empty($note['title']) ? (string) $note['title'] : 'GHI CHÚ CHO QUẦY';

            return [
                'order_code' => $note['code'],
                'customer_name' => $noteTitle,
                'shop_name' => $noteTitle,
                'status' => 'printing',
                'rush' => false,
                'created_at' => $note['created_at'],
                'age_min' => max(0, (int) floor((time() - $createdTs) / 60)),
                'is_material_only' => true,
                'has_images' => false,
                'is_counter_note' => true,
                'author' => ! empty($note['author']) ? (string) $note['author'] : 'Admin',
                'items' => [
                    [
                        'id' => (int) ($note['id'] ?? $createdTs),
                        'quantity' => 1,
                        'qr' => $note['code'],
                        'product_code' => 'GHI-CHU',
                        'product_name' => $noteTitle,
                        'ghi_chu' => $note['content'],
                    ],
                ],
            ];
        });

        $merged = $counterNotes->concat($list)->take($limit)->values();

        return response()->json([
            'success' => true,
            'orders' => $merged,
        ]);
    }

    public function show(Request $request, string $orderCode): JsonResponse
    {
        $expected = (string) config('services.workshop.callback_token');
        $token = (string) $request->header('X-WORKSHOP-TOKEN', '');
        if ($expected === '' || ! hash_equals($expected, $token)) {
            return response()->json(['success' => false, 'message' => 'Không có quyền truy cập'], 401);
        }

        $cleanCode = strtoupper(trim($orderCode));
        if (str_starts_with($cleanCode, 'GC')) {
            foreach ($this->readCounterNotes(false) as $note) {
                if (strtoupper((string) ($note['code'] ?? '')) === $cleanCode) {
                    $this->markCounterNotePrinted($cleanCode);
                    $rawContent = trim((string) ($note['content'] ?? ''));
                    $noteAuthor = ! empty($note['author']) ? (string) $note['author'] : 'Admin';
                    if (! str_contains($rawContent, 'TK gửi') && ! str_contains($rawContent, 'Người gửi')) {
                        $rawContent .= "\nTK gửi: ".$noteAuthor;
                    }
                    $pad = str_repeat("\u{1CBC}", 8);
                    $noteTitle = ! empty($note['title']) ? (string) $note['title'] : 'GHI CHÚ CHO QUẦY';
                    $formattedShop = $pad.$noteTitle.$pad.' Nội dung : '.$rawContent;

                    return response()->json([
                        'success' => true,
                        'data' => [
                            'order_code' => ' ',
                            'is_counter_note' => true,
                            'title' => $noteTitle,
                            'content' => $formattedShop,
                            'raw_content' => $rawContent,
                            'created_at' => $note['created_at'],
                            'author' => $noteAuthor,
                            'customer_name' => '',
                            'shop_name' => $formattedShop,
                            'couple' => null,
                            'dien_thoai' => null,
                            'dia_chi' => null,
                            'nha_xe' => null,
                            'rush' => false,
                            'is_staff_rush' => false,
                            'priority_mark' => null,
                            'ghi_chu' => null,
                            'ghi_chu_giao' => null,
                            'ghi_chu_khach_goc' => null,
                            'ghi_chu_vat_tu' => null,
                            'items' => [],
                        ],
                    ]);
                }
            }
        }

        $order = Order::query()
            ->with(['items.product.category', 'user.addresses', 'user.parentAccount.addresses'])
            ->where('code', trim($orderCode))
            ->first();

        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Không tìm thấy đơn hàng'], 404);
        }

        $materialNotes = [];
        $totalItemsCount = $order->items->count();

        $items = $order->items->map(function ($item) use ($order, &$materialNotes, $totalItemsCount) {
            $album = $item->isAlbum();
            $images = array_values(array_filter(
                (array) ($item->images ?? []),
                static fn ($u) => is_string($u) && trim($u) !== ''
            ));
            $isMaterial = ProductCategory::isMaterialCategory(
                $item->product?->category?->code,
                $item->product?->category?->name
            ) || (int) ($item->product?->product_category_id ?? 0) === 19 || empty($images);

            $itemNote = trim((string) ($item->notes ?? ''));
            if ($isMaterial && $itemNote !== '') {
                $label = trim((string) ($item->product_name ?: $item->product_code ?: 'Vật tư'));
                $materialNotes[] = $totalItemsCount > 1 ? "{$label}: {$itemNote}" : $itemNote;
            }

            return [
                'item_id' => $item->id,
                // Khóa GHÉP với phiếu: trạm in gom ảnh theo `group_qr_payload`, và
                // chuỗi đó chính là "<mã đơn>-ITEM<order_items.id>".
                'qr' => $order->code.'-ITEM'.$item->id,
                'product_code' => $item->product_code,
                'product_name' => $item->product_name,
                'width_cm' => $item->width_cm,
                'height_cm' => $item->height_cm,
                'is_custom_size' => (bool) $item->is_custom_size,
                'is_material' => $isMaterial,
                'pricing_size_label' => $item->pricing_size_label,
                'face_price' => $item->face_price,
                'frame_price' => $item->frame_price,
                'face_type' => $item->face_type_name,
                'loai_bia' => $item->frame_group_name,
                'ma_bia' => $item->frame_type_name,
                'mau_sac' => $item->color_name,
                'chieu_huong' => $item->orientation,
                'is_album' => $album,
                // Ba thứ dưới đây chỉ có nghĩa với ALBUM. Trả null cho loại khác chứ
                // KHÔNG trả "Không": ảnh phóng vốn không có khái niệm lót/hộp, in ra
                // chữ "Không" là trả lời một câu chưa ai hỏi.
                'lot_album' => $album ? ($item->album_lining ? 'Có lót' : 'Không lót') : null,
                'hop_dung' => $album
                    ? ($item->album_box
                        ? trim('Có hộp '.(string) $item->album_box_type)
                        : 'Không mua hộp')
                    : null,
                // Album keeps its explicit "Không chân" line (ORDER-SPEC.md, 2026-09-13).
                'chan_de' => $album
                    ? ($item->has_stand ? 'Có chân' : 'Không chân')
                    : ((($item->width_cm >= 38 && $item->height_cm >= 58) || ($item->height_cm >= 38 && $item->width_cm >= 58) || max((float) ($item->width_cm ?? 0), (float) ($item->height_cm ?? 0)) >= 60 || FolderCatalogDictionary::isStandExcludedCategory($item->product?->product_category_id, $item->product?->category?->code, $item->product?->category?->name))
                        ? null
                        : ($item->has_stand ? 'Có chân' : null)),
                'has_hook' => (bool) $item->has_hook,
                'moc_treo' => $item->has_hook ? 'Có móc treo' : null,
                'quantity' => $item->quantity,
                'uploaded_quantity' => $item->uploaded_quantity,
                'ghi_chu' => $itemNote !== '' ? $itemNote : null,
            ];
        })->values();

        $materialNoteText = implode(' | ', $materialNotes);
        $deliveryNote = trim((string) ($order->delivery_notes ?? ''));
        $combinedCustomerNote = $deliveryNote;
        if ($materialNoteText !== '') {
            $matLabel = 'Ghi chú vật tư: '.$materialNoteText;
            $combinedCustomerNote = $deliveryNote !== ''
                ? ($deliveryNote.' | '.$matLabel)
                : $matLabel;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'order_code' => $order->code,
                'created_at' => $order->created_at?->copy()->utc()->format('Y-m-d H:i:s'),
                // Cùng công thức ComposeOrderImagesJob dùng cho `customer_name`,
                // để phiếu và thư mục xưởng gọi khách bằng đúng một cái tên.
                'customer_name' => trim((string) ($order->delivery_name ?? ''))
                    ?: trim((string) ($order->customer_name ?? '')),
                'shop_name' => $order->shop_name,
                // Tên cô dâu chú rể — cùng công thức `resolveCouple` của phiếu quét
                // bên admin, để hai phiếu không gọi một đơn bằng hai cái tên.
                'couple' => $this->resolveCouple($order),
                // Điện thoại + địa chỉ CỦA CHÍNH ĐƠN NÀY — trạm in cần để dán lên
                // phiếu lệnh sản xuất.
                //
                // ĐÃ ĐỌC THẲNG dòng `orders`, TUYỆT ĐỐI KHÔNG join sang `users`:
                // bảng đơn giữ bản sao riêng cho từng đơn, và đo trên 1.245 đơn thật
                // thì 185 đơn có số liên hệ KHÁC số của tài khoản đặt (tài khoản shop
                // đặt hộ, người nhận là khách lẻ ở địa chỉ khác). Lấy theo tài khoản là in sai người.
                //
                // Thứ tự ưu tiên giống hệt `customer_name` ngay trên: người NHẬN
                // trước, người ĐẶT sau. Đo: 357/1.245 đơn không có `delivery_phone`
                // (khách tự tới lấy) nhưng 1.072 đơn có `customer_phone`.
                'dien_thoai' => trim((string) ($order->delivery_phone ?? ''))
                    ?: (trim((string) ($order->customer_phone ?? '')) ?: null),
                // Tách riêng 2 trường độc lập:
                // 1. dia_chi: Địa chỉ giao hàng của đơn (address_line + province); đơn trống mới lấy sổ địa chỉ
                // 2. nha_xe: Thông tin nhà xe / số xe / ĐT xe (lấy từ delivery_address gán theo đơn hoặc carrier trên admin)
                ...($this->resolveAddressAndCarrier($order)),
                'rush' => (bool) $order->rush,
                'is_staff_rush' => (bool) $order->is_staff_rush,
                'priority_mark' => PriorityCustomerService::resolvePriorityMark($order),
                'ghi_chu' => trim((string) ($order->notes ?? '')) ?: null,
                'ghi_chu_giao' => $combinedCustomerNote !== '' ? $combinedCustomerNote : null,
                'ghi_chu_khach_goc' => $deliveryNote !== '' ? $deliveryNote : null,
                'ghi_chu_vat_tu' => $materialNoteText !== '' ? $materialNoteText : null,
                'items' => $items,
            ],
        ]);
    }

    /**
     * Tách riêng địa chỉ thực của khách (`dia_chi`) và thông tin nhà xe (`nha_xe`).
     *
     * @return array{dia_chi: ?string, nha_xe: ?string}
     */
    private function resolveAddressAndCarrier(Order $order): array
    {
        $owner = $order->user?->parentAccount ?? $order->user;

        // 1. Delivery address: the order's own; the profile address only when the order has none.
        $adminHomeAddr = $owner?->addresses?->first(fn ($a) => $a->address_type !== 'carrier' && $a->is_default)
            ?? $owner?->addresses?->first(fn ($a) => $a->address_type !== 'carrier');
        $orderAddressStr = $order->addressText(null);
        $diaChi = $order->addressText($adminHomeAddr) ?: null;

        $isCarrierText = static function (string $text): bool {
            $lower = mb_strtolower($text);
            foreach ([
                'xe', 'nhà xe', 'nha xe', 'bx', 'bến xe', 'ben xe', 'bến', 'ben',
                'giáp bát', 'giap bat', 'mỹ đình', 'my dinh', 'nước ngầm', 'nuoc ngam',
                'yên nghĩa', 'yen nghia', 'gia lâm', 'gia lam', 'lục sơn', 'luc son',
                'văn phòng', 'van phong', 'vp', 'gửi xe', 'gui xe', 'tài xế', 'tai xe',
                'chành xe', 'chanh xe', 'ô tô', 'o to',
            ] as $kw) {
                if (str_contains($lower, $kw)) {
                    return true;
                }
            }

            return false;
        };

        // 2. Số xe / thông tin xe và địa chỉ nhà xe:
        // - Ưu tiên lấy từ thông tin khách hàng trên trang Admin nếu đã có.
        // - Nếu đơn hàng đã được nhân viên gán thông tin trong mục Đơn ship, thì phải lấy đúng thông tin số xe/địa chỉ nhà xe mà nhân viên đã gán cho đơn đó.
        $adminCarrierAddr = $owner?->addresses?->first(fn ($a) => $a->address_type === 'carrier');
        $adminCarrierStr = $adminCarrierAddr ? trim((string) $adminCarrierAddr->address_line) : '';

        $orderCarrierStr = trim((string) ($order->delivery_address ?? ''));

        $isOrderCarrierDuplicateHome = ($diaChi !== null && $orderCarrierStr !== '' && (
            mb_strtolower($orderCarrierStr) === mb_strtolower($diaChi) ||
            str_starts_with(mb_strtolower($orderCarrierStr), mb_strtolower($diaChi)) ||
            str_starts_with(mb_strtolower($diaChi), mb_strtolower($orderCarrierStr))
        ) && ! $isCarrierText($orderCarrierStr));

        $isAdminCarrierDuplicateHome = ($diaChi !== null && $adminCarrierStr !== '' && (
            mb_strtolower($adminCarrierStr) === mb_strtolower($diaChi) ||
            str_starts_with(mb_strtolower($adminCarrierStr), mb_strtolower($diaChi)) ||
            str_starts_with(mb_strtolower($diaChi), mb_strtolower($adminCarrierStr))
        ) && ! $isCarrierText($adminCarrierStr));

        if ($orderCarrierStr !== '' && ! $isOrderCarrierDuplicateHome) {
            // Đơn được gán thông tin xe/nhà xe (nhân viên gán ở Đơn ship hoặc nhập theo đơn)
            $nhaXe = $orderCarrierStr;
        } elseif ($adminCarrierStr !== '' && ! $isAdminCarrierDuplicateHome) {
            // Lấy từ thông tin nhà xe của khách trên Admin
            $nhaXe = $adminCarrierStr;
        } elseif ($orderAddressStr !== '' && $isCarrierText($orderAddressStr)) {
            $nhaXe = $orderAddressStr;
        } else {
            $nhaXe = null;
        }

        return [
            'dia_chi' => $diaChi ?: null,
            'nha_xe' => $nhaXe ?: null,
        ];
    }
}
