<?php

namespace App\Services\ProductCatalog;

use App\Models\CustomerFrameCombo;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Accountant\ProductPushService;
use App\Services\Ai\OpenAiChatClient;
use App\Support\CustomPhotoConfig;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class ProductAiCommandService
{
    /**
     * Bảng ánh xạ nguyên âm tiếng Việt tường minh (theo chuẩn skill vietnamese-slug-safe:
     * tuyệt đối bảo toàn khoảng trắng, không dùng regex class mojibake).
     *
     * @var array<string, string>
     */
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

    public function __construct(
        private readonly OpenAiChatClient $chatClient
    ) {}

    /**
     * Xử lý các chế độ:
     * - preview: Chỉ đọc DB (100% Read-Only), trả về danh sách sản phẩm khớp / loại trừ / dự kiến tạo mới.
     * - execute: Thực thi danh sách ID hoặc danh sách sản phẩm mới do Admin xác nhận.
     * - undo: Hoàn tác thao tác gần nhất.
     * - history: Lấy thông tin thao tác gần nhất để hiển thị nút Hoàn tác.
     *
     * @param  Closure(Collection<int, Product>, bool): void  $pushToAccountant
     * @return array<string, mixed>
     */
    public function handle(Request $request, Closure $pushToAccountant): array
    {
        $mode = strtolower(trim((string) $request->input('mode', 'preview')));

        return match ($mode) {
            'preview' => $this->preview($request),
            'execute' => $this->execute($request, $pushToAccountant),
            'undo' => $this->undo($request, $pushToAccountant),
            'toggle_odd_size_frames' => $this->toggleOddSizeFrames($request),
            'history' => [
                'status' => true,
                'message' => 'OK',
                'result' => [
                    'last_action' => $this->getLastUndoableAction(),
                    'lookups' => $this->loadLookupMetadata(),
                    'odd_size_frames' => CustomPhotoConfig::getCatalogRows(),
                    'odd_size_disabled_frames' => CustomPhotoConfig::getDisabledFrames(),
                ],
            ],
            default => [
                'status' => false,
                'message' => "Chế độ không hợp lệ: {$mode}",
            ],
        };
    }

    /**
     * BƯỚC 1: Phân tích câu lệnh tự nhiên (giọng nói / viết tay) & Chạy thử trên DB (CHỈ ĐỌC 100%).
     *
     * @return array<string, mixed>
     */
    private function preview(Request $request): array
    {
        $rawCommand = trim((string) $request->input('command', ''));
        if ($rawCommand === '') {
            return [
                'status' => false,
                'message' => 'Vui lòng nhập hoặc nói nội dung yêu cầu (ví dụ: "Ẩn hết sản phẩm sần và 4k có kèm mã khung nk3a, trừ 2 cỡ 13x18 và 15x21").',
            ];
        }

        // Cho phép giao diện bật/tắt nhanh tùy chọn gộp 4K Mờ (4KM) và Bộ Khung T (BK)
        $include4kMo = $request->has('include_4k_mo')
            ? $request->boolean('include_4k_mo')
            : true;
        $includeFrameSetT = $request->has('include_frame_set_t')
            ? $request->boolean('include_frame_set_t')
            : true;

        $normalizedText = $this->normalizeVoiceCommand($rawCommand);
        $parsed = $this->parseCommand($normalizedText, $include4kMo, $includeFrameSetT);

        // Nếu bộ phân tích nhanh chưa tìm được tiêu chí rõ ràng, hỏi thêm AI (nếu có cấu hình OpenAI)
        if ($parsed['intent'] !== 'create' && empty($parsed['include']['face_ids']) && empty($parsed['include']['frame_type_ids']) && empty($parsed['include']['frame_group_ids']) && empty($parsed['include']['category_ids']) && empty($parsed['include']['sizes']) && empty($parsed['include']['codes'])) {
            $aiParsed = $this->tryAiParse($rawCommand, $include4kMo, $includeFrameSetT);
            if ($aiParsed !== null) {
                $parsed = $aiParsed;
            }
        }

        if ($parsed['intent'] === 'create') {
            return $this->buildCreatePreview($rawCommand, $normalizedText, $parsed);
        }

        return $this->buildTogglePreview($rawCommand, $normalizedText, $parsed, $include4kMo, $includeFrameSetT);
    }

    /**
     * Xây dựng bảng Xem trước (Dry-Run) cho lệnh ẨN hoặc MỞ LẠI sản phẩm.
     *
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function buildTogglePreview(
        string $rawCommand,
        string $normalizedText,
        array $parsed,
        bool $include4kMo,
        bool $includeFrameSetT
    ): array {
        $inc = $parsed['include'];
        $exc = $parsed['exclude'];

        $hasAnyFilter = ! empty($inc['face_ids'])
            || ! empty($inc['frame_type_ids'])
            || ! empty($inc['frame_group_ids'])
            || ! empty($inc['category_ids'])
            || ! empty($inc['sizes'])
            || ! empty($inc['codes'])
            || ! empty($inc['keywords']);

        if (! $hasAnyFilter) {
            return [
                'status' => false,
                'message' => 'Hệ thống chưa nhận diện được điều kiện lọc sản phẩm (mặt ảnh, mã khung, chuyên mục hoặc kích thước) trong câu lệnh. Vui lòng nói/viết cụ thể hơn.',
                'result' => [
                    'normalized_command' => $normalizedText,
                    'parsed' => $parsed,
                ],
            ];
        }

        $targetActive = $parsed['intent'] === 'activate';

        $query = Product::query()
            ->with(['category', 'faceType', 'frameGroup', 'frameType'])
            ->orderBy('product_category_id')
            ->orderBy('width_cm')
            ->orderBy('height_cm')
            ->orderBy('id');

        if (! empty($inc['face_ids'])) {
            $query->whereIn('face_type_id', $inc['face_ids']);
        }

        if (! empty($inc['category_ids'])) {
            $query->whereIn('product_category_id', $inc['category_ids']);
        }

        if (! empty($inc['frame_type_ids']) || ! empty($inc['frame_group_ids']) || ! empty($inc['frame_codes'])) {
            $ftIds = $inc['frame_type_ids'];
            $fgIds = $inc['frame_group_ids'];
            $fCodes = $inc['frame_codes'];

            $query->where(function ($q) use ($ftIds, $fgIds, $fCodes) {
                if (! empty($ftIds)) {
                    $q->orWhereIn('frame_type_id', $ftIds);
                }
                if (! empty($fgIds)) {
                    $q->orWhereIn('frame_group_id', $fgIds);
                }
                foreach ($fCodes as $fc) {
                    $q->orWhere('code', 'LIKE', "%{$fc}%")
                        ->orWhere('name', 'LIKE', "%{$fc}%");
                }
            });
        }

        if (! empty($inc['codes'])) {
            $codes = $inc['codes'];
            $query->where(function ($q) use ($codes) {
                foreach ($codes as $c) {
                    $q->orWhere('code', $c)
                        ->orWhere('code', 'LIKE', "{$c}%");
                }
            });
        }

        $candidates = $query->get();

        // Lọc theo kích thước include (nếu có) và phân tách danh sách Khớp vs Ngoại trừ (Exclude)
        $matchedItems = [];
        $excludedItems = [];

        foreach ($candidates as $product) {
            $catId = (int) $product->product_category_id;
            $isFrameSetT = $catId === 4 || mb_strtoupper((string) ($product->category?->code ?? '')) === 'BK';
            $sizeKey = $this->normalizeSizeKey((int) $product->width_cm, (int) $product->height_cm);

            // 1. Nếu câu lệnh chỉ định danh sách cỡ CẦN LẤY (include sizes):
            if (! empty($inc['sizes'])) {
                if ($isFrameSetT) {
                    // Nếu câu lệnh chỉ định lấy cỡ lẻ cụ thể mà không nhắc tới Bộ khung T thì bỏ qua Bộ T
                    if (empty($inc['category_ids']) || ! in_array(4, $inc['category_ids'], true)) {
                        continue;
                    }
                } elseif (! in_array($sizeKey, $inc['sizes'], true)) {
                    continue;
                }
            }

            // 2. Kiểm tra điều kiện NGOẠI TRỪ (Exclude):
            $excludeReason = null;

            if (! empty($exc['category_ids']) && in_array($catId, $exc['category_ids'], true)) {
                $excludeReason = 'Trừ chuyên mục '.($product->category?->name ?? '');
            } elseif ($isFrameSetT && ! $includeFrameSetT) {
                $excludeReason = 'Bỏ chọn nhóm Bộ Khung T';
            } elseif (! empty($exc['face_ids']) && in_array((int) $product->face_type_id, $exc['face_ids'], true)) {
                $excludeReason = 'Trừ mặt ảnh '.($product->faceType?->name ?? '');
            } elseif (! empty($exc['frame_type_ids']) && in_array((int) $product->frame_type_id, $exc['frame_type_ids'], true)) {
                $excludeReason = 'Trừ mã khung '.($product->frameType?->code ?? '');
            } elseif (! empty($exc['frame_group_ids']) && in_array((int) $product->frame_group_id, $exc['frame_group_ids'], true)) {
                $excludeReason = 'Trừ nhóm khung '.($product->frameGroup?->code ?? '');
            } elseif (! empty($exc['codes'])) {
                foreach ($exc['codes'] as $ec) {
                    if (strtoupper((string) $product->code) === $ec || str_starts_with(strtoupper((string) $product->code), $ec)) {
                        $excludeReason = "Trừ mã {$ec}";
                        break;
                    }
                }
            }

            // Kiểm tra ngoại trừ kích thước (QUY TẮC SỐ 2 CỦA ANH THIÊN:
            // Khi loại trừ cỡ lẻ như "trừ 13x18 và 15x21", nhóm Bộ Khung T (catId=4) VẪN ĐƯỢC ĐƯA VÀO XỬ LÝ,
            // không bị loại trừ nhầm bởi kích thước 15x21 lưu ở cột width_cm/height_cm của Bộ T).
            if ($excludeReason === null && ! empty($exc['sizes'])) {
                if (! $isFrameSetT && in_array($sizeKey, $exc['sizes'], true)) {
                    $excludeReason = "Trừ cỡ {$sizeKey}";
                }
            }

            $formatted = $this->formatProductRow($product, $targetActive, $excludeReason);

            if ($excludeReason !== null) {
                $excludedItems[] = $formatted;
            } else {
                $matchedItems[] = $formatted;
            }
        }

        // Bổ sung xử lý chuyên mục Ảnh Cỡ Lẻ (Category ID = 12):
        // Chuyên mục Ảnh Cỡ Lẻ quản lý các mã khung từ CustomPhotoConfig::getCatalogRows()
        if (in_array(12, $inc['category_ids'] ?? [], true)) {
            $reqFrameCodes = array_values(array_unique(array_map(
                'strtoupper',
                array_merge($inc['frame_type_labels'] ?? [], $inc['frame_group_labels'] ?? [], $inc['frame_codes'] ?? [])
            )));
            $excFrameCodes = array_values(array_unique(array_map(
                'strtoupper',
                array_merge($exc['frame_type_labels'] ?? [], $exc['frame_group_labels'] ?? [], $exc['frame_codes'] ?? [])
            )));

            foreach (CustomPhotoConfig::getCatalogRows() as $row) {
                $rCode = strtoupper((string) $row['code']);
                $rGroup = strtoupper((string) $row['frame_group_code']);

                if (! empty($reqFrameCodes)) {
                    $isExactMatch = in_array($rCode, $reqFrameCodes, true);
                    $isGroupMatch = in_array($rGroup, $reqFrameCodes, true) && ! in_array($rGroup, ['Q4', 'AL5'], true);
                    if (! $isExactMatch && ! $isGroupMatch) {
                        continue;
                    }
                }

                $oddExcludeReason = null;
                if (in_array(12, $exc['category_ids'] ?? [], true)) {
                    $oddExcludeReason = 'Trừ chuyên mục Ảnh Cỡ Lẻ';
                } elseif (in_array($rCode, $excFrameCodes, true)) {
                    $oddExcludeReason = "Trừ mã khung {$rCode}";
                }

                $currentActive = (bool) $row['is_active'];
                $formattedOdd = [
                    'id' => (int) $row['id'],
                    'code' => $rCode,
                    'name' => $row['name'].' (Ảnh Cỡ Lẻ)',
                    'product_category_id' => 12,
                    'category_code' => 'ACL',
                    'category_name' => 'Ảnh Cỡ Lẻ',
                    'face_type_code' => '4K / 8K',
                    'face_type_name' => '4K / 8K',
                    'frame_group_code' => $rGroup,
                    'frame_type_code' => (string) $row['frame_type_code'],
                    'width_cm' => (int) $row['min_w'],
                    'height_cm' => (int) $row['min_h'],
                    'size_label' => (string) $row['size_label'],
                    'price' => 0,
                    'is_active' => $currentActive,
                    'target_is_active' => $targetActive,
                    'will_change' => $oddExcludeReason === null && ($currentActive !== $targetActive),
                    'is_frame_set_t' => false,
                    'exclude_reason' => $oddExcludeReason,
                ];

                if ($oddExcludeReason !== null) {
                    $excludedItems[] = $formattedOdd;
                } else {
                    $matchedItems[] = $formattedOdd;
                }
            }
        }

        $willChangeCount = count(array_filter($matchedItems, fn (array $item) => $item['will_change']));
        $alreadyInStateCount = count($matchedItems) - $willChangeCount;

        return [
            'status' => true,
            'message' => 'Đã phân tích câu lệnh (Chế độ Xem trước — Chưa thay đổi dữ liệu).',
            'result' => [
                'intent' => $parsed['intent'], // 'deactivate' | 'activate'
                'target_is_active' => $targetActive,
                'raw_command' => $rawCommand,
                'normalized_command' => $normalizedText,
                'summary' => $parsed['summary'],
                'options' => [
                    'include_4k_mo' => $include4kMo,
                    'has_4k_filter' => (bool) ($parsed['has_4k_filter'] ?? false),
                    'include_frame_set_t' => $includeFrameSetT,
                ],
                'stats' => [
                    'total_matched' => count($matchedItems),
                    'will_change_count' => $willChangeCount,
                    'already_in_state_count' => $alreadyInStateCount,
                    'excluded_count' => count($excludedItems),
                ],
                'matched_items' => $matchedItems,
                'excluded_items' => $excludedItems,
                'last_action' => $this->getLastUndoableAction(),
            ],
        ];
    }

    /**
     * Xây dựng bảng Xem trước (Dry-Run) cho lệnh THÊM SẢN PHẨM MỚI.
     *
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function buildCreatePreview(string $rawCommand, string $normalizedText, array $parsed): array
    {
        $lookups = $this->loadLookupMetadata();
        $draftItems = $this->generateCreateDrafts($normalizedText, $parsed, $lookups);

        if (empty($draftItems)) {
            return [
                'status' => false,
                'message' => 'Chưa đủ thông tin để dựng sản phẩm mới. Anh có thể nói/viết theo 2 cách: (1) "Thêm ảnh bàn 13x18, 15x21 mặt 4K và Sần khung NK3A giá 35k, 40k" hoặc (2) "Thêm sản phẩm khung NK5A mặt 4K và Sần giống khung NK3A".',
                'result' => [
                    'intent' => 'create',
                    'raw_command' => $rawCommand,
                    'normalized_command' => $normalizedText,
                    'lookups' => $lookups,
                ],
            ];
        }

        return [
            'status' => true,
            'message' => 'Đã tạo bảng xem trước sản phẩm mới (Chưa lưu vào Database). Anh có thể kiểm tra/chỉnh sửa trước khi bấm Xác nhận.',
            'result' => [
                'intent' => 'create',
                'raw_command' => $rawCommand,
                'normalized_command' => $normalizedText,
                'summary' => $parsed['summary'],
                'new_frame_type_code' => $parsed['new_frame_type_code'] ?? null,
                'draft_items' => $draftItems,
                'lookups' => $lookups,
                'last_action' => $this->getLastUndoableAction(),
            ],
        ];
    }

    /**
     * BƯỚC 2: Thực thi sau khi Super-Admin bấm nút [Xác nhận thực hiện] trên giao diện.
     *
     * @param  Closure(Collection<int, Product>, bool): void  $pushToAccountant
     * @return array<string, mixed>
     */
    private function execute(Request $request, Closure $pushToAccountant): array
    {
        $intent = strtolower(trim((string) $request->input('intent', '')));
        $rawCommand = trim((string) $request->input('command', 'Thao tác bằng Trợ lý Sản phẩm'));

        if (in_array($intent, ['deactivate', 'activate'], true)) {
            $rawIds = collect((array) $request->input('ids', []))
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id !== 0)
                ->unique()
                ->values()
                ->all();

            $ids = array_values(array_filter($rawIds, fn ($id) => $id > 0));
            $oddSizeIds = array_values(array_filter($rawIds, fn ($id) => $id < 0));

            if (empty($ids) && empty($oddSizeIds)) {
                return [
                    'status' => false,
                    'message' => 'Vui lòng tích chọn ít nhất 1 sản phẩm hoặc mã khung để thực hiện.',
                ];
            }

            $targetActive = $intent === 'activate';

            DB::beginTransaction();
            try {
                $snapshotStates = [];
                $changedProducts = collect();
                $oldDisabledFrames = null;
                $newDisabledFrames = null;

                if (! empty($ids)) {
                    $products = Product::query()
                        ->with(['category', 'faceType', 'frameGroup', 'frameType'])
                        ->whereIn('id', $ids)
                        ->get();

                    foreach ($products as $product) {
                        $oldActive = (bool) $product->is_active;
                        $snapshotStates[] = [
                            'id' => $product->id,
                            'code' => $product->code,
                            'name' => $product->name,
                            'old_is_active' => $oldActive,
                            'new_is_active' => $targetActive,
                        ];

                        if ($oldActive !== $targetActive) {
                            $product->is_active = $targetActive;
                            $product->save();
                            $changedProducts->push($product);
                        } else {
                            $changedProducts->push($product);
                        }
                    }
                }

                if (! empty($oddSizeIds)) {
                    $catalogById = collect(CustomPhotoConfig::getCatalogRows())->keyBy('id');
                    $codesToToggle = [];
                    foreach ($oddSizeIds as $oid) {
                        $row = $catalogById->get($oid);
                        if ($row) {
                            $codesToToggle[] = (string) $row['code'];
                            $snapshotStates[] = [
                                'id' => (int) $row['id'],
                                'code' => (string) $row['code'],
                                'name' => (string) $row['name'].' (Ảnh Cỡ Lẻ)',
                                'old_is_active' => (bool) $row['is_active'],
                                'new_is_active' => $targetActive,
                            ];
                        }
                    }

                    if (! empty($codesToToggle)) {
                        $oldDisabledFrames = CustomPhotoConfig::getDisabledFrames();
                        $newDisabledFrames = $this->applyOddSizeFramesToggle($codesToToggle, $targetActive);
                    }
                }

                DB::commit();

                if ($changedProducts->isNotEmpty()) {
                    // Đẩy sang phần mềm kế toán giống hệt toggleActive chuẩn
                    $pushToAccountant($changedProducts, false);
                }

                $historyEntry = [
                    'id' => 'cmd_'.Carbon::now()->format('Ymd_His').'_'.Str::lower(Str::random(4)),
                    'type' => $intent,
                    'command' => $rawCommand,
                    'target_is_active' => $targetActive,
                    'total_count' => count($snapshotStates),
                    'changed_count' => count(array_filter($snapshotStates, fn ($s) => $s['old_is_active'] !== $s['new_is_active'])),
                    'snapshots' => $snapshotStates,
                    'old_disabled_frames' => $oldDisabledFrames,
                    'new_disabled_frames' => $newDisabledFrames,
                    'created_product_ids' => [],
                    'created_at' => Carbon::now()->format('H:i:s d/m/Y'),
                    'undone' => false,
                ];
                $this->saveHistoryAction($historyEntry);

                $actionLabel = $targetActive ? 'MỞ LẠI (Hiện)' : 'ẨN (Ngừng bán)';

                return [
                    'status' => true,
                    'message' => sprintf(
                        'Đã %s thành công %d mục (trong đó %d mục đổi trạng thái mới).',
                        $actionLabel,
                        count($snapshotStates),
                        $historyEntry['changed_count']
                    ),
                    'result' => [
                        'last_action' => $historyEntry,
                        'odd_size_frames' => CustomPhotoConfig::getCatalogRows(),
                        'odd_size_disabled_frames' => CustomPhotoConfig::getDisabledFrames(),
                    ],
                ];
            } catch (Throwable $e) {
                DB::rollBack();

                return [
                    'status' => false,
                    'message' => 'Thực thi thất bại: '.$e->getMessage(),
                ];
            }
        }

        if ($intent === 'create') {
            $itemsInput = (array) $request->input('items', []);
            if (empty($itemsInput)) {
                return [
                    'status' => false,
                    'message' => 'Không có dòng sản phẩm nào được chọn để tạo.',
                ];
            }

            DB::beginTransaction();
            try {
                $createdModels = collect();
                $updatedSnapshots = [];
                $createdIds = [];

                foreach ($itemsInput as $idx => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $code = strtoupper(trim((string) ($row['code'] ?? '')));
                    $name = trim((string) ($row['name'] ?? ''));
                    if ($code === '' || $name === '') {
                        throw new \RuntimeException('Dòng #'.($idx + 1).' thiếu Mã hoặc Tên sản phẩm.');
                    }
                    if (mb_strlen($code) > ProductPushService::MAX_CODE_LENGTH) {
                        throw new \RuntimeException("Mã sản phẩm '{$code}' vượt quá ".ProductPushService::MAX_CODE_LENGTH.' ký tự.');
                    }

                    $catId = (int) ($row['product_category_id'] ?? 0);
                    $faceId = (int) ($row['face_type_id'] ?? 0);
                    $fgId = (int) ($row['frame_group_id'] ?? 0);
                    $ftId = (int) ($row['frame_type_id'] ?? 0);
                    $newFrameTypeCode = strtoupper(trim((string) ($row['new_frame_type_code'] ?? '')));

                    if ($ftId <= 0 && $newFrameTypeCode !== '') {
                        $ftModel = FrameType::query()->firstOrCreate(
                            ['code' => $newFrameTypeCode],
                            ['name' => $newFrameTypeCode, 'is_active' => true]
                        );
                        $ftId = (int) $ftModel->id;
                    }

                    if ($catId <= 0 || $faceId <= 0 || $fgId <= 0 || $ftId <= 0) {
                        throw new \RuntimeException("Dòng '{$code}' chưa chọn đủ Chuyên mục, Mặt ảnh, Nhóm khung hoặc Loại khung.");
                    }

                    $widthCm = max(1, (int) ($row['width_cm'] ?? 15));
                    $heightCm = max(1, (int) ($row['height_cm'] ?? 21));
                    $price = max(0, (int) ($row['price'] ?? 0));
                    $quantity = max(1, (int) ($row['quantity'] ?? 1));
                    $extraPrice = isset($row['extra_image_price']) && $row['extra_image_price'] !== ''
                        ? max(0, (int) $row['extra_image_price'])
                        : $price;
                    $isActive = isset($row['is_active']) ? (bool) $row['is_active'] : true;

                    $displaySizes = is_array($row['display_sizes'] ?? null) && ! empty($row['display_sizes'])
                        ? $row['display_sizes']
                        : [[
                            'width_cm' => $widthCm,
                            'height_cm' => $heightCm,
                            'quantity' => $quantity,
                            'extra_image_price' => $extraPrice,
                        ]];

                    $colorName = isset($row['color_name']) && $row['color_name'] !== '' ? (string) $row['color_name'] : null;
                    if (! $colorName && preg_match('/-(?:DA|MKDA|Da)(\d{1,2})$/i', $code, $cm)) {
                        $colorName = sprintf('%02d', (int) $cm[1]);
                    }
                    $hasImageCol = Schema::hasColumn('products', 'image');
                    $colorImage = null;
                    if ($catId === 6 && $colorName && $hasImageCol) {
                        $colorImage = Product::query()->where('product_category_id', 6)
                            ->where('color_name', $colorName)
                            ->whereNotNull('image')
                            ->where('image', '!=', '')
                            ->selectRaw('image, COUNT(*) as cnt')
                            ->groupBy('image')
                            ->orderByDesc('cnt')
                            ->value('image');
                    }

                    $existing = Product::query()->where('code', $code)->first();
                    if ($existing) {
                        $updatedSnapshots[] = [
                            'id' => $existing->id,
                            'code' => $existing->code,
                            'name' => $existing->name,
                            'old_is_active' => (bool) $existing->is_active,
                            'new_is_active' => $isActive,
                        ];
                        $updateData = [
                            'name' => $name,
                            'product_category_id' => $catId,
                            'face_type_id' => $faceId,
                            'frame_group_id' => $fgId,
                            'frame_type_id' => $ftId,
                            'width_cm' => $widthCm,
                            'height_cm' => $heightCm,
                            'price' => $price,
                            'quantity' => $quantity,
                            'display_sizes' => $displaySizes,
                            'extra_image_price' => $extraPrice,
                            'size_summary' => $row['size_summary'] ?? null,
                            'is_active' => $isActive,
                        ];
                        if ($colorName !== null) {
                            $updateData['color_name'] = $colorName;
                        }
                        if ($hasImageCol) {
                            if ($catId === 6 && $colorName !== null && ($colorName !== trim((string) $existing->color_name) || empty($existing->image))) {
                                $updateData['image'] = $colorImage;
                            } elseif ($colorImage && empty($existing->image)) {
                                $updateData['image'] = $colorImage;
                            }
                        }
                        $existing->update($updateData);
                        $existing->load(['category', 'faceType', 'frameGroup', 'frameType']);
                        $createdModels->push($existing);
                    } else {
                        $createData = [
                            'code' => $code,
                            'name' => $name,
                            'product_category_id' => $catId,
                            'face_type_id' => $faceId,
                            'frame_group_id' => $fgId,
                            'frame_type_id' => $ftId,
                            'width_cm' => $widthCm,
                            'height_cm' => $heightCm,
                            'price' => $price,
                            'quantity' => $quantity,
                            'color_name' => $colorName,
                            'display_sizes' => $displaySizes,
                            'extra_image_price' => $extraPrice,
                            'size_summary' => $row['size_summary'] ?? null,
                            'is_active' => $isActive,
                        ];
                        if ($hasImageCol) {
                            $createData['image'] = $colorImage;
                        }
                        $newProd = Product::query()->create($createData);
                        $newProd->load(['category', 'faceType', 'frameGroup', 'frameType']);
                        $createdModels->push($newProd);
                        $createdIds[] = $newProd->id;
                    }
                }

                DB::commit();

                $pushToAccountant($createdModels, false);

                $historyEntry = [
                    'id' => 'cmd_'.Carbon::now()->format('Ymd_His').'_'.Str::lower(Str::random(4)),
                    'type' => 'create',
                    'command' => $rawCommand,
                    'target_is_active' => true,
                    'total_count' => $createdModels->count(),
                    'changed_count' => count($createdIds) + count($updatedSnapshots),
                    'snapshots' => $updatedSnapshots,
                    'created_product_ids' => $createdIds,
                    'created_at' => Carbon::now()->format('H:i:s d/m/Y'),
                    'undone' => false,
                ];
                $this->saveHistoryAction($historyEntry);

                return [
                    'status' => true,
                    'message' => sprintf(
                        'Đã tạo mới %d sản phẩm%s và đồng bộ sang Kế toán thành công!',
                        count($createdIds),
                        count($updatedSnapshots) > 0 ? (' (cập nhật '.count($updatedSnapshots).' mã sẵn có)') : ''
                    ),
                    'result' => [
                        'last_action' => $historyEntry,
                    ],
                ];
            } catch (Throwable $e) {
                DB::rollBack();

                return [
                    'status' => false,
                    'message' => 'Tạo sản phẩm thất bại: '.$e->getMessage(),
                ];
            }
        }

        return [
            'status' => false,
            'message' => 'Loại thao tác không hợp lệ.',
        ];
    }

    /**
     * Hoàn tác (Undo) lệnh gần nhất về đúng trạng thái trước khi chạy.
     *
     * @param  Closure(Collection<int, Product>, bool): void  $pushToAccountant
     * @return array<string, mixed>
     */
    private function undo(Request $request, Closure $pushToAccountant): array
    {
        $last = $this->getLastUndoableAction();
        if (! $last) {
            return [
                'status' => false,
                'message' => 'Không có thao tác nào gần đây để hoàn tác.',
            ];
        }

        $fullEntry = null;
        foreach ($this->loadHistory() as $entry) {
            if (($entry['id'] ?? '') === $last['id']) {
                $fullEntry = $entry;
                break;
            }
        }
        if (! $fullEntry) {
            return [
                'status' => false,
                'message' => 'Không tìm thấy dữ liệu bản ghi lịch sử để hoàn tác.',
            ];
        }

        DB::beginTransaction();
        try {
            $touched = collect();
            $deletedModels = collect();

            // 1. Khôi phục trạng thái is_active của các sản phẩm đã đổi
            foreach ($fullEntry['snapshots'] ?? [] as $snap) {
                $snapId = (int) ($snap['id'] ?? 0);
                if ($snapId <= 0) {
                    continue;
                }
                $prod = Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])->find($snapId);
                if ($prod) {
                    $prod->is_active = (bool) ($snap['old_is_active'] ?? true);
                    $prod->save();
                    $touched->push($prod);
                }
            }

            // 1b. Khôi phục trạng thái mã khung của chuyên mục Ảnh Cỡ Lẻ (nếu có)
            if (array_key_exists('old_disabled_frames', $fullEntry) && is_array($fullEntry['old_disabled_frames'])) {
                CustomPhotoConfig::setDisabledFrames($fullEntry['old_disabled_frames']);
            }

            // 2. Nếu thao tác trước là tạo mới sản phẩm, xóa các sản phẩm vừa tạo (nếu chưa nằm trong đơn/combo)
            foreach ($fullEntry['created_product_ids'] ?? [] as $createdId) {
                $prod = Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])->find((int) $createdId);
                if (! $prod) {
                    continue;
                }
                $inCombo = CustomerFrameCombo::query()
                    ->whereHas('items', fn ($q) => $q->where('product_id', $prod->id))
                    ->exists();
                if ($inCombo) {
                    $prod->is_active = false;
                    $prod->save();
                    $touched->push($prod);
                } else {
                    $deletedModels->push(clone $prod);
                    $prod->delete();
                }
            }

            DB::commit();

            if ($touched->isNotEmpty()) {
                $pushToAccountant($touched, false);
            }
            if ($deletedModels->isNotEmpty()) {
                $pushToAccountant($deletedModels, true);
            }

            $this->markHistoryUndone((string) $last['id']);

            return [
                'status' => true,
                'message' => 'Đã hoàn tác lệnh "'.($last['command'] ?? '').'" về nguyên trạng ban đầu thành công!',
                'result' => [
                    'last_action' => $this->getLastUndoableAction(),
                    'odd_size_frames' => CustomPhotoConfig::getCatalogRows(),
                    'odd_size_disabled_frames' => CustomPhotoConfig::getDisabledFrames(),
                ],
            ];
        } catch (Throwable $e) {
            DB::rollBack();

            return [
                'status' => false,
                'message' => 'Hoàn tác thất bại: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Bật / Tắt trực tiếp 1 hoặc nhiều mã khung trong chuyên mục Ảnh Cỡ Lẻ.
     *
     * @return array<string, mixed>
     */
    private function toggleOddSizeFrames(Request $request): array
    {
        $rawCodes = $request->input('codes', $request->input('frame_codes', []));
        $codes = collect((array) $rawCodes)
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter(fn ($c) => $c !== '')
            ->unique()
            ->values()
            ->all();

        if (empty($codes)) {
            return [
                'status' => false,
                'message' => 'Vui lòng chọn ít nhất 1 mã khung Ảnh Cỡ Lẻ để thực hiện.',
            ];
        }

        $targetActive = $request->boolean('target_is_active', false);
        $oldDisabled = CustomPhotoConfig::getDisabledFrames();
        $catalogBefore = collect(CustomPhotoConfig::getCatalogRows())->keyBy('code');

        $snapshots = [];
        foreach ($codes as $code) {
            $row = $catalogBefore->get($code);
            $oldActive = $row ? (bool) $row['is_active'] : ! in_array($code, $oldDisabled, true);
            $snapshots[] = [
                'id' => $row ? (int) $row['id'] : -1000,
                'code' => $code,
                'name' => ($row['name'] ?? "Khung {$code}").' (Ảnh Cỡ Lẻ)',
                'old_is_active' => $oldActive,
                'new_is_active' => $targetActive,
            ];
        }

        $newDisabled = $this->applyOddSizeFramesToggle($codes, $targetActive);

        $actionVerb = $targetActive ? 'Mở mã khung' : 'Tắt mã khung';
        $commandLabel = $actionVerb.' '.implode(', ', $codes).' cho Ảnh Cỡ Lẻ';

        $historyEntry = [
            'id' => 'cmd_'.Carbon::now()->format('Ymd_His').'_'.Str::lower(Str::random(4)),
            'type' => $targetActive ? 'activate' : 'deactivate',
            'command' => $commandLabel,
            'target_is_active' => $targetActive,
            'total_count' => count($snapshots),
            'changed_count' => count(array_filter($snapshots, fn ($s) => $s['old_is_active'] !== $s['new_is_active'])),
            'snapshots' => $snapshots,
            'old_disabled_frames' => $oldDisabled,
            'new_disabled_frames' => $newDisabled,
            'created_product_ids' => [],
            'created_at' => Carbon::now()->format('H:i:s d/m/Y'),
            'undone' => false,
        ];
        $this->saveHistoryAction($historyEntry);

        return [
            'status' => true,
            'message' => sprintf(
                'Đã %s %s trong chuyên mục Ảnh Cỡ Lẻ thành công!',
                $targetActive ? 'MỞ LẠI' : 'TẮT (Ẩn)',
                implode(', ', $codes)
            ),
            'result' => [
                'last_action' => $historyEntry,
                'odd_size_frames' => CustomPhotoConfig::getCatalogRows(),
                'odd_size_disabled_frames' => $newDisabled,
            ],
        ];
    }

    /**
     * Cập nhật danh sách mã khung bị tắt của chuyên mục Ảnh Cỡ Lẻ.
     *
     * @param  array<int, string>  $codesToToggle
     * @return array<int, string>
     */
    private function applyOddSizeFramesToggle(array $codesToToggle, bool $targetActive): array
    {
        $disabledSet = collect(CustomPhotoConfig::getDisabledFrames())
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter()
            ->flip()
            ->all();

        $groupMap = [
            'AL5' => ['AL5X', 'AL5V', 'AL5B', 'AL5D'],
            'LT1' => ['LT1A', 'LT1B'],
            'LT2' => ['LT2A', 'LT2B'],
        ];

        foreach ($codesToToggle as $rawCode) {
            $code = strtoupper(trim((string) $rawCode));
            if ($code === '') {
                continue;
            }

            if ($targetActive) {
                unset($disabledSet[$code]);
                if (isset($groupMap[$code])) {
                    foreach ($groupMap[$code] as $c) {
                        unset($disabledSet[$c]);
                    }
                } else {
                    foreach ($groupMap as $parentCode => $subCodes) {
                        if (in_array($code, $subCodes, true) && isset($disabledSet[$parentCode])) {
                            unset($disabledSet[$parentCode]);
                            foreach ($subCodes as $c) {
                                if ($c !== $code) {
                                    $disabledSet[$c] = true;
                                }
                            }
                        }
                    }
                }
            } else {
                $disabledSet[$code] = true;
                if (isset($groupMap[$code])) {
                    foreach ($groupMap[$code] as $c) {
                        $disabledSet[$c] = true;
                    }
                }
            }
        }

        return CustomPhotoConfig::setDisabledFrames(array_keys($disabledSet));
    }

    /**
     * Chuẩn hóa văn bản từ giọng nói tiếng Việt (Speech-to-Text) sang thuật ngữ chuẩn của xưởng.
     */
    private function normalizeVoiceCommand(string $text): string
    {
        $out = trim($text);

        // Chuẩn hóa phát âm chữ cái & mã kỹ thuật khi nói qua Mic
        $phoneticMap = [
            '/\bnờ\s*ca\b/iu' => 'NK',
            '/\bn\s*k\s*(\d)\s*([a-z])?\b/iu' => 'NK$1$2',
            '/\ba\s*lờ\b/iu' => 'AL',
            '/\ba\s*l\s*(\d)\s*([a-z])?\b/iu' => 'AL$1$2',
            '/\bbốn\s*ca\s*mờ\b/iu' => '4KM',
            '/\bbốn\s*k\s*mờ\b/iu' => '4KM',
            '/\bbốn\s*ca\b/iu' => '4K',
            '/\bbốn\s*k\b/iu' => '4K',
            '/\btám\s*ca\b/iu' => '8K',
            '/\btám\s*k\b/iu' => '8K',
            '/\bba\s*đê\s*sần\b/iu' => '3D Sần',
            '/\b3\s*d\s*sần\b/iu' => '3D Sần',
            '/\bbộ\s*khung\s*tê\b/iu' => 'bộ khung T',
            '/\bkhung\s*tê\b/iu' => 'khung T',
            '/\bbộ\s*tê\b/iu' => 'bộ T',
            '/\bmười\s*ba\s*(?:nhân|x|\*)?\s*mười\s*tám\b/iu' => '13x18',
            '/\bmười\s*lăm\s*(?:nhân|x|\*)?\s*hai\s*(?:mươi\s*)?mốt\b/iu' => '15x21',
            '/\bhai\s*mươi\s*(?:nhân|x|\*)?\s*hai\s*(?:mươi\s*)?lăm\b/iu' => '20x25',
            '/\bhai\s*mươi\s*(?:nhân|x|\*)?\s*ba\s*mươi\b/iu' => '20x30',
            '/\bhai\s*(?:mươi\s*)?lăm\s*(?:nhân|x|\*)?\s*ba\s*(?:mươi\s*)?lăm\b/iu' => '25x35',
            '/\bhai\s*(?:mươi\s*)?lăm\s*(?:nhân|x|\*)?\s*ba\s*(?:mươi\s*)?tám\b/iu' => '25x38',
            '/\bba\s*mươi\s*(?:nhân|x|\*)?\s*bốn\s*mươi\b/iu' => '30x40',
            '/\bba\s*mươi\s*(?:nhân|x|\*)?\s*bốn\s*(?:mươi\s*)?lăm\b/iu' => '30x45',
            '/\bba\s*(?:mươi\s*)?lăm\s*(?:nhân|x|\*)?\s*năm\s*mươi\b/iu' => '35x50',
            '/\bbốn\s*mươi\s*(?:nhân|x|\*)?\s*sáu\s*mươi\b/iu' => '40x60',
            '/\bnăm\s*mươi\s*(?:nhân|x|\*)?\s*bảy\s*(?:mươi\s*)?lăm\b/iu' => '50x75',
            '/\bsáu\s*mươi\s*(?:nhân|x|\*)?\s*chín\s*mươi\b/iu' => '60x90',
            '/\bbảy\s*mươi\s*(?:nhân|x|\*)?\s*một\s*trăm\s*mười\b/iu' => '70x110',
            '/\btám\s*mươi\s*(?:nhân|x|\*)?\s*một\s*trăm\s*hai\s*mươi\b/iu' => '80x120',
            '/(\d{1,3})\s*(?:nhân|nhan|\*)\s*(\d{1,3})/iu' => '$1x$2',
            '/(\d{1,3})\s+[xX]\s+(\d{1,3})/u' => '$1x$2',
        ];

        foreach ($phoneticMap as $pattern => $replacement) {
            $out = (string) preg_replace($pattern, $replacement, $out);
        }

        // Gộp các mã khung bị dấu cách tách giữa như "nk 3a", "nk3 a", "al 5d", "lt 1", "q 4"
        $out = (string) preg_replace_callback(
            '/\b(nk|al|lt|q)\s*(\d+)\s*([a-z])?\b/iu',
            fn ($m) => strtoupper($m[1].$m[2].($m[3] ?? '')),
            $out
        );

        return trim((string) preg_replace('/\s+/u', ' ', $out));
    }

    /**
     * Phân tích câu lệnh thành Intent + Điều kiện Include + Điều kiện Exclude.
     *
     * @return array<string, mixed>
     */
    private function parseCommand(string $text, bool $include4kMo, bool $includeFrameSetT): array
    {
        $asciiLower = $this->toSafeAsciiLower($text);

        // 1. Nhận diện hành động (Intent): create | activate | deactivate
        $intent = 'deactivate';
        if (preg_match('/^(?:\s*)(them|tao|tao moi|nhan ban|copy)\b/i', $asciiLower)
            || preg_match('/\b(them san pham|tao san pham|them ma khung|them khung moi)\b/i', $asciiLower)) {
            $intent = 'create';
        } elseif (preg_match('/\b(mo lai|hien lai|bat lai|ban lai|kich hoat|mo het|hien het|mo san pham|hien san pham|mo|hien|bat)\b/i', $asciiLower)
            && ! preg_match('/\b(an|tat|ngung ban|khoa)\b/i', substr($asciiLower, 0, 20))) {
            $intent = 'activate';
        }

        // 2. Tách mệnh đề BAO GỒM (Include) và NGOẠI TRỪ (Exclude)
        // Các từ khóa ngoại trừ: "trừ", "ngoại trừ", "không tính", "giữ lại", "bỏ qua"
        $includeText = $text;
        $excludeText = '';

        if (preg_match('/^(.*?)[\s,;.]+\b(?:ngoại\s+trừ|trừ\s+ra|trừ|không\s+tính|giữ\s+lại|bỏ\s+qua)\b\s*(.+)$/iu', $text, $splitMatch)) {
            $includeText = trim($splitMatch[1]);
            $excludeText = trim($splitMatch[2]);
        } elseif (preg_match('/^(.*?)[\s,;.]+\b(?:ngoai\s+tru|tru\s+ra|tru|khong\s+tinh|giu\s+lai|bo\s+qua)\b\s*(.+)$/i', $asciiLower, $splitMatchAscii)) {
            $includeText = trim($splitMatchAscii[1]);
            $excludeText = trim($splitMatchAscii[2]);
        }

        // Trường hợp câu lệnh là "Thêm ... giống khung X" thì chỉ trích xuất phần trước từ "giống" làm thông số đích,
        // tránh việc gộp luôn cả mã khung mẫu vào danh sách khung đích!
        $includeClauseForExtract = $includeText;
        if ($intent === 'create' && preg_match('/^(.*?)\b(?:giống|giong|theo\s*mẫu|theo\s*mau)\b/iu', $includeText, $cloneSplit)) {
            $includeClauseForExtract = trim($cloneSplit[1]);
            // Nếu phần kích thước nằm sau "giống khung NK3A cỡ 13x18 và 15x21" thì nối phần kích thước vào
            if (preg_match_all('/\b\d{1,3}x\d{1,3}\b/i', $includeText, $allSizes)) {
                $includeClauseForExtract .= ' '.implode(' ', $allSizes[0]);
            }
        }

        $includeEntities = $this->extractEntitiesFromClause($includeClauseForExtract, $include4kMo);
        $excludeEntities = $excludeText !== ''
            ? $this->extractEntitiesFromClause($excludeText, $include4kMo)
            : [
                'face_ids' => [],
                'face_labels' => [],
                'frame_type_ids' => [],
                'frame_type_labels' => [],
                'frame_group_ids' => [],
                'frame_group_labels' => [],
                'frame_codes' => [],
                'category_ids' => [],
                'category_labels' => [],
                'sizes' => [],
                'codes' => [],
                'keywords' => [],
                'has_4k_filter' => false,
            ];

        // Tạo câu tóm tắt dễ hiểu cho Super-Admin kiểm tra
        $summaryParts = [];
        $summaryParts[] = match ($intent) {
            'create' => 'THÊM SẢN PHẨM MỚI',
            'activate' => 'MỞ LẠI (HIỆN) SẢN PHẨM',
            default => 'ẨN SẢN PHẨM',
        };

        if (! empty($includeEntities['category_labels'])) {
            $summaryParts[] = 'Chuyên mục: '.implode(', ', $includeEntities['category_labels']);
        }
        if (! empty($includeEntities['face_labels'])) {
            $summaryParts[] = 'Mặt ảnh: '.implode(', ', $includeEntities['face_labels']);
        }
        $frameLabels = array_unique(array_merge($includeEntities['frame_type_labels'], $includeEntities['frame_group_labels'], $includeEntities['frame_codes']));
        if (! empty($frameLabels)) {
            $summaryParts[] = 'Mã/Nhóm khung: '.implode(', ', $frameLabels);
        }
        if (! empty($includeEntities['sizes'])) {
            $summaryParts[] = 'Cỡ: '.implode(', ', $includeEntities['sizes']);
        }
        if (! empty($includeEntities['codes'])) {
            $summaryParts[] = 'Mã SP: '.implode(', ', $includeEntities['codes']);
        }

        $excSummary = [];
        if (! empty($excludeEntities['sizes'])) {
            $excSummary[] = 'cỡ '.implode(', ', $excludeEntities['sizes']);
        }
        if (! empty($excludeEntities['category_labels'])) {
            $excSummary[] = 'chuyên mục '.implode(', ', $excludeEntities['category_labels']);
        }
        if (! empty($excludeEntities['face_labels'])) {
            $excSummary[] = 'mặt '.implode(', ', $excludeEntities['face_labels']);
        }
        $excFrames = array_unique(array_merge($excludeEntities['frame_type_labels'], $excludeEntities['frame_group_labels']));
        if (! empty($excFrames)) {
            $excSummary[] = 'khung '.implode(', ', $excFrames);
        }
        if (! empty($excludeEntities['codes'])) {
            $excSummary[] = 'mã '.implode(', ', $excludeEntities['codes']);
        }
        if (! $includeFrameSetT && $intent !== 'create') {
            $excSummary[] = 'nhóm Bộ Khung T';
        }
        if (! empty($excSummary)) {
            $summaryParts[] = 'NGOẠI TRỪ: '.implode(' | ', $excSummary);
        }

        return [
            'intent' => $intent,
            'include' => $includeEntities,
            'exclude' => $excludeEntities,
            'has_4k_filter' => (bool) ($includeEntities['has_4k_filter'] ?? false),
            'summary' => implode(' • ', $summaryParts),
        ];
    }

    /**
     * Bóc tách thực thể (Chuyên mục, Mặt ảnh, Nhóm khung, Loại khung, Cỡ, Mã SP) từ 1 mệnh đề.
     *
     * @return array<string, mixed>
     */
    private function extractEntitiesFromClause(string $clause, bool $include4kMo): array
    {
        $ascii = ' '.$this->toSafeAsciiLower($clause).' ';

        $faceTypes = FaceType::query()->get();
        $frameTypes = FrameType::query()->get();
        $frameGroups = FrameGroup::query()->get();
        $categories = ProductCategory::query()->get();

        $faceIds = [];
        $faceLabels = [];
        $has4kFilter = false;

        // 1. Nhận diện Mặt ảnh (FaceType)
        $mentions4kMo = (bool) preg_match('/\b(4km|4k\s*mo|go\s*lua)\b/i', $ascii);
        $mentions4k = (bool) preg_match('/\b4k\b/i', $ascii);
        $mentionsSan = (bool) preg_match('/\b(3d\s*san)\b/i', $ascii)
            || ((bool) preg_match('/\bsan\b/i', $ascii) && ! preg_match('/\b(?:co|da\s*co)\s*san\b/i', $ascii));
        $mentions8k = (bool) preg_match('/\b(8k|sieu\s*phang)\b/i', $ascii);
        $mentionsGpp = (bool) preg_match('/\b(gpp|giay\s*pp)\b/i', $ascii);
        $mentionsGb = (bool) preg_match('/\b(gb|giay\s*bong)\b/i', $ascii);
        $mentionsGlm = (bool) preg_match('/\bglm\b/i', $ascii);
        $mentionsKinh = (bool) preg_match('/\b(kinh\s*cuong\s*luc|anh\s*kinh)\b/i', $ascii);
        $mentionsDien = (bool) preg_match('/\b(anh\s*dien)\b/i', $ascii);

        foreach ($faceTypes as $ft) {
            $codeUpper = mb_strtoupper(trim((string) $ft->code));

            if ($codeUpper === '4K' && $mentions4k) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
                $has4kFilter = true;
            } elseif ($codeUpper === '4K MO' && ($mentions4kMo || ($mentions4k && $include4kMo))) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
                if ($mentions4k) {
                    $has4kFilter = true;
                }
            } elseif ($codeUpper === 'SAN' && $mentionsSan) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
            } elseif ($codeUpper === '8K' && $mentions8k) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
            } elseif ($codeUpper === 'GPP' && $mentionsGpp) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
            } elseif ($codeUpper === 'GB' && $mentionsGb) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
            } elseif ($codeUpper === 'GLM' && $mentionsGlm) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
            } elseif (in_array($codeUpper, ['AK', 'KÍNH CƯỜNG LỰC'], true) && $mentionsKinh) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
            } elseif ($codeUpper === 'AD' && $mentionsDien) {
                $faceIds[] = (int) $ft->id;
                $faceLabels[] = $ft->name;
            }
        }

        // 2. Nhận diện Chuyên mục (ProductCategory)
        $categoryIds = [];
        $categoryLabels = [];
        $catPatterns = [
            2 => '/\b(anh\s*phong|phong)\b/i',
            4 => '/\b(bo\s*khung\s*t|khung\s*t|bo\s*t)\b/i',
            5 => '/\b(anh\s*ban|de\s*ban)\b/i',
            6 => '/\b(album|ab\d|ab\s*\d|\d+t\b|bia|mau\s*da|da\s*\d)\b/i',
            7 => '/\b(anh\s*in\s*giay|in\s*giay)\b/i',
            8 => '/\b(bo\s*khung\s*tu\s*chon|bktc|tu\s*chon)\b/i',
            10 => '/\b(anh\s*led|den\s*led)\b/i',
            11 => '/\b(kinh\s*vo\s*cuc|anh\s*kinh\s*vo\s*cuc)\b/i',
            12 => '/\b(anh\s*co\s*le|co\s*le|acl)\b/i',
        ];
        foreach ($catPatterns as $cid => $regex) {
            if (preg_match($regex, $ascii)) {
                $cat = $categories->firstWhere('id', $cid);
                if ($cat) {
                    $categoryIds[] = (int) $cat->id;
                    $categoryLabels[] = $cat->name;
                }
            }
        }

        // 3. Nhận diện Loại khung (FrameType) và Nhóm khung (FrameGroup)
        $frameTypeIds = [];
        $frameTypeLabels = [];
        $sortedFrameTypes = $frameTypes->sortByDesc(fn ($item) => mb_strlen((string) $item->code));

        // Bỏ qua các mã trùng với từ thông thường nếu không có từ "khung" đi kèm
        $ambiguousShortCodes = ['in', 'bd', 'dt', 'mb', 'mt', 'gt', 'gb'];

        foreach ($sortedFrameTypes as $frameType) {
            $ftCodeAscii = $this->toSafeAsciiLower((string) $frameType->code);
            if ($ftCodeAscii === '' || in_array($ftCodeAscii, $ambiguousShortCodes, true)) {
                continue;
            }
            if (preg_match('/\b'.preg_quote($ftCodeAscii, '/').'\b/i', $ascii)) {
                $frameTypeIds[] = (int) $frameType->id;
                $frameTypeLabels[] = (string) $frameType->code;
            }
        }

        $frameGroupIds = [];
        $frameGroupLabels = [];
        $sortedFrameGroups = $frameGroups->sortByDesc(fn ($item) => mb_strlen((string) $item->code));
        foreach ($sortedFrameGroups as $fg) {
            $fgCodeAscii = $this->toSafeAsciiLower((string) $fg->code);
            if ($fgCodeAscii === '' || in_array($fgCodeAscii, ['in', 'bd', 'khung', 'giay', 'none', 'hop', 'cgh'], true)) {
                continue;
            }
            if ($fgCodeAscii === 'kv' && preg_match('/\b(kv|khong\s*vien|khong\s*boc\s*vien)\b/i', $ascii)) {
                $frameGroupIds[] = (int) $fg->id;
                $frameGroupLabels[] = (string) $fg->name;

                continue;
            }
            if (preg_match('/\b(?:khung|nhom|ma\s*khung)\s+'.preg_quote($fgCodeAscii, '/').'\b/i', $ascii)
                || (empty($frameTypeIds) && preg_match('/\b'.preg_quote($fgCodeAscii, '/').'\b/i', $ascii))) {
                $frameGroupIds[] = (int) $fg->id;
                $frameGroupLabels[] = (string) $fg->code;
            }
        }

        // Bắt thêm mã khung & mã bìa album dạng chữ+số (như NK3A, NK5A, AL5D, D01, D02, BMK, BLG, BDT, BDIC, BTK...)
        $frameCodes = [];
        if (preg_match_all('/\b(nk\d+[a-z]?|al\d+[a-z]?|lt\d+[a-z]?|q\d+[a-z]?|d0[1-9]|d[1-9]\d?|bmk|blg|bdt|bdic|btk)\b/i', $ascii, $fm)) {
            foreach ($fm[1] as $rawFc) {
                $fcUpper = strtoupper($rawFc);
                if (! in_array($fcUpper, $frameTypeLabels, true) && ! in_array($fcUpper, $frameGroupLabels, true)) {
                    $frameCodes[] = $fcUpper;
                }
            }
        }

        // 4. Nhận diện Kích thước (Sizes: 13x18, 15x21, 20x30, 30x40, ab30x40, 3040...)
        $sizes = [];
        if (preg_match_all('/(?:ab|bktc|ap|in)?\s*(\d{1,3})\s*[xX]\s*(\d{1,3})\b/i', $clause, $sm, PREG_SET_ORDER)) {
            foreach ($sm as $m) {
                $w = (int) $m[1];
                $h = (int) $m[2];
                if ($w > 0 && $h > 0) {
                    $sizes[] = $this->normalizeSizeKey($w, $h);
                }
            }
        }
        if (preg_match_all('/\b(?:ab|bktc|ap|in)?\s*(10|13|15|20|25|30|35|40|50|60|70|80|90)(15|18|20|21|25|30|35|38|40|45|50|60|70|75|85|90|100|110|120)\b/i', $ascii, $s4m, PREG_SET_ORDER)) {
            foreach ($s4m as $m) {
                $w = (int) $m[1];
                $h = (int) $m[2];
                if ($w > 0 && $h > 0) {
                    $sizes[] = $this->normalizeSizeKey($w, $h);
                }
            }
        }

        // 5. Nhận diện Mã bộ T cụ thể (T1, T2 ... T8) hoặc mã sản phẩm cụ thể (AP40604KNK3A, AB30X40-15T-D01-DA06...)
        $codes = [];
        if (preg_match_all('/\b(t[1-8])\b/i', $ascii, $tm)) {
            foreach ($tm[1] as $tCode) {
                $codes[] = strtoupper($tCode);
            }
        }
        if (preg_match_all('/\b((?:ap|ab|b|bktc)\d{4,6}[a-z0-9\-]+|ab\d{1,3}x\d{1,3}[a-z0-9\-]+)\b/i', $ascii, $pm)) {
            foreach ($pm[1] as $pCode) {
                $codes[] = strtoupper($pCode);
            }
        }

        // 6. Nhận diện Số tờ (Sheets) & Màu da (Leather color) cho Album
        $sheets = null;
        if (preg_match('/\b(\d{1,2})\s*(?:t|to|trang)\b/i', $ascii, $shm)) {
            $sheets = (int) $shm[1];
        }

        $leatherColors = [];
        if (preg_match_all('/\b(?:mau\s*da\s*)?da\s*(\d{1,2})\b/i', $ascii, $daM)) {
            foreach ($daM[1] as $dNum) {
                $leatherColors[] = 'DA'.sprintf('%02d', (int) $dNum);
            }
        }

        return [
            'face_ids' => array_values(array_unique($faceIds)),
            'face_labels' => array_values(array_unique($faceLabels)),
            'frame_type_ids' => array_values(array_unique($frameTypeIds)),
            'frame_type_labels' => array_values(array_unique($frameTypeLabels)),
            'frame_group_ids' => array_values(array_unique($frameGroupIds)),
            'frame_group_labels' => array_values(array_unique($frameGroupLabels)),
            'frame_codes' => array_values(array_unique($frameCodes)),
            'category_ids' => array_values(array_unique($categoryIds)),
            'category_labels' => array_values(array_unique($categoryLabels)),
            'sizes' => array_values(array_unique($sizes)),
            'codes' => array_values(array_unique($codes)),
            'sheets' => $sheets,
            'leather_colors' => array_values(array_unique($leatherColors)),
            'keywords' => [],
            'has_4k_filter' => $has4kFilter,
        ];
    }

    /**
     * Sinh danh sách bản nháp sản phẩm mới khi Super-Admin nói/viết lệnh "Thêm sản phẩm...".
     * Hỗ trợ cả 2 kiểu:
     * - Kiểu 1 (Clone theo khung mẫu): "Thêm sản phẩm khung NK5A mặt 4K và Sần giống khung NK3A"
     * - Kiểu 2 (Khai báo trực tiếp): "Thêm ảnh bàn 13x18, 15x21 mặt 4K và Sần khung NK3A giá 35k, 40k"
     *
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $lookups
     * @return array<int, array<string, mixed>>
     */
    private function generateCreateDrafts(string $normalizedText, array &$parsed, array $lookups): array
    {
        $ascii = $this->toSafeAsciiLower($normalizedText);
        $inc = $parsed['include'];

        // Kiểm tra xem có phải lệnh "giống khung X" / "theo mẫu khung X" không
        $templateFrameCode = null;
        $newFrameCode = null;

        if (preg_match('/\b(?:giong|theo\s*mau|nhu|bang\s*gia)\s+(?:ma\s*khung|khung)?\s*([a-z0-9]{2,10})\b/i', $ascii, $tm)) {
            $templateFrameCode = strtoupper($tm[1]);
        }

        // Tìm mã khung mới được nhắc tới trước từ "giống"
        if (preg_match('/\b(?:khung\s*moi|ma\s*khung|khung)\s+([a-z0-9]{2,10})\b/i', $ascii, $nm)) {
            $candidateNew = strtoupper($nm[1]);
            if ($candidateNew !== $templateFrameCode) {
                $newFrameCode = $candidateNew;
            }
        }

        // Bóc tách bảng giá trong câu lệnh:
        // Hỗ trợ cả: "13x18 giá 35k, 15x21 giá 40k" hoặc "giá 35k và 40k" hoặc "giá 180000"
        $sizePrices = [];
        if (preg_match_all('/(\d{1,3})x(\d{1,3})\s*(?:gia\s*)?(\d+(?:[\.,]\d+)?)\s*(k|nghin|ngan|tr|trieu)\b/i', $ascii, $spm, PREG_SET_ORDER)) {
            foreach ($spm as $m) {
                $sKey = $this->normalizeSizeKey((int) $m[1], (int) $m[2]);
                $priceVal = $this->parseVietnameseMoney($m[3], $m[4]);
                if ($priceVal > 0) {
                    $sizePrices[$sKey] = $priceVal;
                }
            }
        }

        $flatPrices = [];
        if (preg_match('/\bgia\b\s*(.+)$/i', $ascii, $giaTail)) {
            if (preg_match_all('/(\d+(?:[\.,]\d+)?)\s*(k|nghin|ngan|tr|trieu|d|dong)?\b/i', $giaTail[1], $pm, PREG_SET_ORDER)) {
                foreach ($pm as $m) {
                    $pval = $this->parseVietnameseMoney($m[1], $m[2] ?? '');
                    if ($pval >= 1000) {
                        $flatPrices[] = $pval;
                    }
                }
            }
        }

        // -------------------------------------------------------------
        // NHÁNH A: NHÂN BẢN DẢI MÃ BIẾN THỂ (Range Expansion)
        // Ví dụ: "copy ab30x40 15t D01 thành 14 mã nữa bao gồm từ da 01 đến da15 trừ da06 đã có sẵn"
        // hoặc: "copy ab30x40 15t D01 từ da 01 đến da 15 trừ da06"
        // -------------------------------------------------------------
        if (preg_match('/\b(?:tu|from)\s*([a-z]*)\s*(\d{1,2})\s*(?:den|to|toi)\s*([a-z]*)\s*(\d{1,2})/i', $ascii, $rangeMatch)) {
            $rawPrefix = trim($rangeMatch[1] ?: $rangeMatch[3]);
            $startNum = (int) $rangeMatch[2];
            $endNum = (int) $rangeMatch[4];

            if ($rawPrefix === '' && preg_match('/\bda\b/i', $ascii)) {
                $rawPrefix = 'da';
            }
            $prefixUpper = strtoupper($rawPrefix ?: 'DA');

            // Bóc tách danh sách trừ: trừ da06 đã có sẵn, trừ da06, da08...
            $excludedNums = [];
            if (preg_match('/\b(?:tru|ngoai\s*tru|bo\s*qua)\s+(.+?)(?:\s+(?:da\s*co\s*san|co\s*san)|$)/i', $ascii, $exMatch)) {
                if (preg_match_all('/\b(?:'.preg_quote(strtolower($prefixUpper), '/').')?\s*(\d{1,2})\b/i', $exMatch[1], $exNumMatches)) {
                    foreach ($exNumMatches[1] as $numStr) {
                        $excludedNums[] = (int) $numStr;
                    }
                }
            }

            if ($startNum <= $endNum && ($endNum - $startNum) <= 50) {
                $tokens = [];
                for ($i = $startNum; $i <= $endNum; $i++) {
                    if (in_array($i, $excludedNums, true)) {
                        continue;
                    }
                    $tokens[] = $prefixUpper.sprintf('%02d', $i);
                }

                // Tìm sản phẩm gốc / cùng loại trong hệ thống
                $prefCode = $excludedNums ? ($prefixUpper.sprintf('%02d', $excludedNums[0])) : null;
                $baseProd = $this->findSimilarProductCandidate($normalizedText, $ascii, $prefCode);

                if (! empty($tokens)) {
                    $customPrice = $this->extractPriceFromText($normalizedText);
                    $drafts = [];

                    // Nếu chưa có sản phẩm mẫu trong DB, lấy các thông số bóc tách được để dựng
                    $fallbackW = 30;
                    $fallbackH = 40;
                    if (preg_match('/(?:ab|bktc|ap|in)?\s*(\d{1,3})\s*[xX]\s*(\d{1,3})\b/i', $normalizedText, $sm)) {
                        $fallbackW = (int) $sm[1];
                        $fallbackH = (int) $sm[2];
                    }
                    $fallbackSheets = 15;
                    if (preg_match('/\b(\d{1,2})\s*(?:t|to)\b/i', $ascii, $shm)) {
                        $fallbackSheets = (int) $shm[1];
                    }
                    $fallbackCover = 'D01';
                    if (preg_match('/\b(d0[1-9]|d[1-9]\d?|bmk|btk|blg|bdt|bdic|tk)\b/i', $ascii, $cm)) {
                        $fallbackCover = strtoupper($cm[1]);
                    }

                    $catModel = $baseProd ? $baseProd->category : ProductCategory::query()->find(6);
                    $faceModel = $baseProd ? $baseProd->faceType : FaceType::query()->find(11);
                    $ftModel = $baseProd ? $baseProd->frameType : FrameType::query()->where('code', $fallbackCover)->first();
                    $fgModel = $baseProd ? $baseProd->frameGroup : FrameGroup::query()->find(42);

                    foreach ($tokens as $tok) {
                        $colorName = null;
                        if (preg_match('/^[A-Z]*0*(\d{1,2})$/i', $tok, $cm)) {
                            $colorName = sprintf('%02d', (int) $cm[1]);
                        }

                        if ($baseProd) {
                            $baseCode = (string) $baseProd->code;
                            $baseName = (string) $baseProd->name;

                            // Thay thế token màu da trong code và name
                            if (preg_match('/-'.preg_quote($prefixUpper, '/').'\d+$/i', $baseCode)) {
                                $newCode = preg_replace('/-'.preg_quote($prefixUpper, '/').'\d+$/i', "-{$tok}", $baseCode);
                                $newName = preg_replace('/-'.preg_quote($prefixUpper, '/').'\d+$/i', "-{$tok}", $baseName);
                            } elseif (preg_match('/'.preg_quote($prefixUpper, '/').'\d+/i', $baseCode)) {
                                $newCode = preg_replace('/'.preg_quote($prefixUpper, '/').'\d+/i', $tok, $baseCode);
                                $newName = preg_replace('/'.preg_quote($prefixUpper, '/').'\d+/i', $tok, $baseName);
                            } else {
                                $newCode = "{$baseCode}-{$tok}";
                                $newName = "{$baseName}-{$tok}";
                            }
                            $w = (int) $baseProd->width_cm;
                            $h = (int) $baseProd->height_cm;
                            $prodQuantity = (int) ($baseProd->quantity ?: ($fallbackSheets ?: 15));
                            $itemPrice = $customPrice ?: (int) $baseProd->price;
                            $extraPrice = (int) ($baseProd->extra_image_price ?: $itemPrice);
                            $dispSizes = $baseProd->display_sizes;

                            if ($baseProd->size_summary) {
                                $sizeSummary = preg_replace('/(\d+)\s*(?:TỜ|tờ|to)\b/iu', '$1 TỜ', (string) $baseProd->size_summary);
                            } else {
                                $sizeSummary = $prodQuantity > 1 ? "{$w}x{$h} {$prodQuantity} TỜ" : "{$w}x{$h}";
                            }
                        } else {
                            $newCode = "AB{$fallbackW}X{$fallbackH}-{$fallbackSheets}T-{$fallbackCover}-{$tok}";
                            $newName = "AB{$fallbackW}X{$fallbackH}-{$fallbackSheets}T-{$fallbackCover}-{$tok}";
                            $w = $fallbackW;
                            $h = $fallbackH;
                            $prodQuantity = $fallbackSheets;
                            $itemPrice = $customPrice ?: 1190000;
                            $extraPrice = $itemPrice;
                            $dispSizes = [['width_cm' => $w, 'height_cm' => $h, 'quantity' => $prodQuantity, 'extra_image_price' => $itemPrice]];
                            $sizeSummary = "{$fallbackW}x{$fallbackH} {$fallbackSheets} TỜ";
                        }

                        $existing = Product::query()->where('code', $newCode)->first();

                        $drafts[] = [
                            'code' => strtoupper($newCode),
                            'name' => $newName,
                            'product_category_id' => (int) ($catModel?->id ?? 6),
                            'category_name' => $catModel?->name ?? 'ALBUM',
                            'face_type_id' => (int) ($faceModel?->id ?? 11),
                            'face_type_name' => $faceModel?->name ?? 'Giấy PP',
                            'frame_group_id' => (int) ($fgModel?->id ?? 42),
                            'frame_group_name' => $fgModel?->name ?? 'Bìa Da',
                            'frame_type_id' => (int) ($ftModel?->id ?? 51),
                            'frame_type_name' => (string) ($ftModel?->code ?? $fallbackCover),
                            'new_frame_type_code' => null,
                            'width_cm' => $w,
                            'height_cm' => $h,
                            'quantity' => $prodQuantity,
                            'color_name' => $colorName,
                            'price' => $itemPrice,
                            'extra_image_price' => $extraPrice,
                            'display_sizes' => $dispSizes,
                            'size_summary' => $sizeSummary,
                            'is_active' => true,
                            'exists_in_db' => $existing !== null,
                            'existing_is_active' => $existing ? (bool) $existing->is_active : null,
                        ];
                    }

                    if (! empty($drafts)) {
                        $parsed['summary'] = 'COPY NHÂN BẢN '.count($drafts).' MÃ (TỪ '.$tokens[0].' ĐẾN '.end($tokens).') • DỰA THEO: '.($baseProd ? $baseProd->code : 'ALBUM '.$fallbackCover);

                        return $drafts;
                    }
                }
            }
        }

        // Nếu là lệnh Thêm / Tạo sản phẩm (hoặc có số tờ, bìa, màu da, chuyên mục Album)
        if (preg_match('/^(?:\s*)(them|tao|tao\s*moi)\b/i', $ascii)
            || ! empty($inc['sheets'])
            || in_array(6, $inc['category_ids'] ?? [], true)
            || preg_match('/\b(ab\d+|album|\d+t\b|bia|mau\s*da|da\s*\d+)\b/i', $ascii)) {
            $similarDrafts = $this->generateDraftBySimilarProduct($normalizedText, $ascii, $inc, $parsed);
            if (! empty($similarDrafts)) {
                return $similarDrafts;
            }
        }

        // NHÁNH 0: Copy nhanh từ sản phẩm sẵn có (ví dụ: "Copy sản phẩm 60x90 4K AL5V sang cỡ 70x110 giá 450k" hoặc "Copy mã B13184KNK3A")
        if (preg_match('/\b(copy|nhan\s*ban|sao\s*chep)\b/i', $ascii)) {
            $sourceClause = $normalizedText;
            $targetClause = '';
            if (preg_match('/^(.*?)\b(?:sang|thanh|ra|doi\s*sang|chuyen\s*sang)\b\s*(.+)$/iu', $normalizedText, $cpSplit)) {
                $sourceClause = trim($cpSplit[1]);
                $targetClause = trim($cpSplit[2]);
            } elseif (preg_match('/^(.*?)\b(?:sang|thanh|ra|doi\s*sang|chuyen\s*sang)\b\s*(.+)$/i', $ascii, $cpSplitAscii)) {
                $sourceClause = trim($cpSplitAscii[1]);
                $targetClause = trim($cpSplitAscii[2]);
            }

            $srcEnt = $this->extractEntitiesFromClause($sourceClause, false);
            $tgtEnt = $targetClause !== '' ? $this->extractEntitiesFromClause($targetClause, false) : null;

            $srcQuery = Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType']);
            $hasSrcFilter = false;

            if (! empty($srcEnt['codes'])) {
                $hasSrcFilter = true;
                $codes = $srcEnt['codes'];
                $srcQuery->where(function ($q) use ($codes) {
                    foreach ($codes as $c) {
                        $q->orWhere('code', $c)->orWhere('code', 'LIKE', "{$c}%");
                    }
                });
            } else {
                if (! empty($srcEnt['category_ids'])) {
                    $hasSrcFilter = true;
                    $srcQuery->whereIn('product_category_id', $srcEnt['category_ids']);
                }
                if (! empty($srcEnt['face_ids'])) {
                    $hasSrcFilter = true;
                    $srcQuery->whereIn('face_type_id', $srcEnt['face_ids']);
                }
                if (! empty($srcEnt['frame_type_ids'])) {
                    $hasSrcFilter = true;
                    $srcQuery->whereIn('frame_type_id', $srcEnt['frame_type_ids']);
                } elseif (! empty($srcEnt['frame_group_ids'])) {
                    $hasSrcFilter = true;
                    $srcQuery->whereIn('frame_group_id', $srcEnt['frame_group_ids']);
                }
                if (! empty($srcEnt['sizes'])) {
                    $hasSrcFilter = true;
                    $srcSizes = $srcEnt['sizes'];
                    $srcQuery->where(function ($q) use ($srcSizes) {
                        foreach ($srcSizes as $sz) {
                            [$sw, $sh] = array_map('intval', explode('x', $sz));
                            $q->orWhere(function ($q2) use ($sw, $sh) {
                                $q2->where('width_cm', $sw)->where('height_cm', $sh);
                            });
                        }
                    });
                }
            }

            if ($hasSrcFilter) {
                $srcProducts = $srcQuery->orderByDesc('is_active')->orderBy('id')->limit(30)->get();
                if ($srcProducts->isNotEmpty()) {
                    $drafts = [];
                    foreach ($srcProducts as $tp) {
                        $targetSizes = ($tgtEnt && ! empty($tgtEnt['sizes']))
                            ? $tgtEnt['sizes']
                            : [$this->normalizeSizeKey((int) $tp->width_cm, (int) $tp->height_cm)];

                        $targetFaceIds = ($tgtEnt && ! empty($tgtEnt['face_ids']))
                            ? $tgtEnt['face_ids']
                            : [(int) $tp->face_type_id];

                        $targetFtId = ($tgtEnt && ! empty($tgtEnt['frame_type_ids']))
                            ? (int) $tgtEnt['frame_type_ids'][0]
                            : (int) $tp->frame_type_id;
                        $targetFtModel = $targetFtId > 0 ? FrameType::query()->find($targetFtId) : $tp->frameType;
                        $targetFtCode = $targetFtModel ? (string) $targetFtModel->code : (string) ($tp->frameType?->code ?? 'KV');

                        foreach ($targetSizes as $sIdx => $tSizeKey) {
                            [$tw, $th] = array_map('intval', explode('x', $tSizeKey));
                            foreach ($targetFaceIds as $tFaceId) {
                                $tFaceModel = FaceType::query()->find($tFaceId) ?: $tp->faceType;
                                $faceShort = match (strtoupper((string) ($tFaceModel?->code ?? '4K'))) {
                                    '4K MO' => '4KM',
                                    'SAN' => 'SAN',
                                    '8K' => '8K',
                                    default => strtoupper((string) ($tFaceModel?->code ?? '4K')),
                                };

                                $catId = (int) $tp->product_category_id;
                                $catCode = strtoupper((string) ($tp->category?->code ?? 'AP'));
                                if ($catCode === 'AB' || $catId === 5) {
                                    $newCode = "B{$tw}{$th}{$faceShort}{$targetFtCode}";
                                    $newName = "B{$tw}x{$th} {$faceShort} {$targetFtCode}";
                                } elseif ($catCode === 'BKTC' || $catId === 8) {
                                    $newCode = "BKTC{$tw}{$th}{$faceShort}{$targetFtCode}";
                                    $newName = "BKTC {$tw}X{$th} {$faceShort} {$targetFtCode}";
                                } elseif ($tw === (int) $tp->width_cm && $th === (int) $tp->height_cm && $tFaceId === (int) $tp->face_type_id && $targetFtId === (int) $tp->frame_type_id) {
                                    $newCode = strtoupper((string) $tp->code).'COPY';
                                    $newName = (string) $tp->name.' (Bản sao)';
                                } else {
                                    $newCode = "{$catCode}{$tw}{$th}{$faceShort}{$targetFtCode}";
                                    $newName = "{$tw}x{$th} {$faceShort} {$targetFtCode}";
                                }

                                $newCode = preg_replace('/[^A-Z0-9\-]/', '', strtoupper($newCode)) ?: 'PRODUCT';
                                $price = $sizePrices[$tSizeKey] ?? ($flatPrices[$sIdx] ?? ($flatPrices[0] ?? (int) $tp->price));
                                $existing = Product::query()->where('code', $newCode)->first();

                                $prodQty = (int) ($tp->quantity ?: 1);
                                if ($tp->size_summary) {
                                    $sizeSummary = preg_replace('/(\d+)\s*(?:TỜ|tờ|to)\b/iu', '$1 TỜ', (string) $tp->size_summary);
                                } else {
                                    $sizeSummary = ($catId === 6 && $prodQty > 1)
                                        ? "{$tw}x{$th} {$prodQty} TỜ"
                                        : "{$tw}x{$th}";
                                }

                                $drafts[] = [
                                    'code' => $newCode,
                                    'name' => $newName,
                                    'product_category_id' => $catId,
                                    'category_name' => $tp->category?->name ?? '',
                                    'face_type_id' => (int) ($tFaceModel?->id ?? $tp->face_type_id),
                                    'face_type_name' => $tFaceModel?->name ?? ($tp->faceType?->name ?? ''),
                                    'frame_group_id' => (int) ($targetFtModel?->frame_group_id ?? $tp->frame_group_id),
                                    'frame_group_name' => $tp->frameGroup?->name ?? '',
                                    'frame_type_id' => (int) ($targetFtModel?->id ?? $tp->frame_type_id),
                                    'frame_type_name' => $targetFtCode,
                                    'new_frame_type_code' => null,
                                    'width_cm' => $tw,
                                    'height_cm' => $th,
                                    'quantity' => $prodQty,
                                    'price' => $price,
                                    'extra_image_price' => (int) ($tp->extra_image_price ?: $price),
                                    'display_sizes' => $tp->display_sizes,
                                    'size_summary' => $sizeSummary,
                                    'is_active' => true,
                                    'exists_in_db' => $existing !== null,
                                    'existing_is_active' => $existing ? (bool) $existing->is_active : null,
                                ];
                            }
                        }
                    }

                    if (! empty($drafts)) {
                        return $drafts;
                    }
                }
            }
        }

        // NHÁNH 1: Nhân bản theo khung mẫu (ví dụ "giống khung NK3A")
        if ($templateFrameCode !== null) {
            $templateFt = FrameType::query()->where('code', $templateFrameCode)->first();
            if ($templateFt) {
                $tplQuery = Product::query()
                    ->with(['category', 'faceType', 'frameGroup', 'frameType'])
                    ->where('frame_type_id', $templateFt->id);

                if (! empty($inc['face_ids'])) {
                    $tplQuery->whereIn('face_type_id', $inc['face_ids']);
                }
                if (! empty($inc['category_ids'])) {
                    $tplQuery->whereIn('product_category_id', $inc['category_ids']);
                }

                $tplProducts = $tplQuery->orderBy('product_category_id')->orderBy('width_cm')->get();
                $targetFrameCode = $newFrameCode ?: $templateFrameCode;
                $targetFt = FrameType::query()->where('code', $targetFrameCode)->first();
                if (! $targetFt) {
                    $parsed['new_frame_type_code'] = $targetFrameCode;
                }

                $drafts = [];
                foreach ($tplProducts as $tp) {
                    $catId = (int) $tp->product_category_id;
                    $isFrameSetT = $catId === 4 || mb_strtoupper((string) ($tp->category?->code ?? '')) === 'BK';
                    $sKey = $this->normalizeSizeKey((int) $tp->width_cm, (int) $tp->height_cm);
                    if (! empty($inc['sizes'])) {
                        if ($isFrameSetT && ! in_array(4, $inc['category_ids'] ?? [], true)) {
                            continue;
                        }
                        if (! $isFrameSetT && ! in_array($sKey, $inc['sizes'], true)) {
                            continue;
                        }
                    }

                    $newCode = str_ireplace($templateFrameCode, $targetFrameCode, (string) $tp->code);
                    $newName = str_ireplace($templateFrameCode, $targetFrameCode, (string) $tp->name);
                    if ($newName === (string) $tp->name && $targetFrameCode !== $templateFrameCode) {
                        $newName = (string) preg_replace('/\b'.preg_quote((string) ($tp->frameGroup?->code ?? 'NK'), '/').'\d+[A-Z]?\b/i', $targetFrameCode, $newName);
                    }
                    $price = $sizePrices[$sKey] ?? ($flatPrices[0] ?? (int) $tp->price);
                    $existing = Product::query()->where('code', $newCode)->first();

                    $drafts[] = [
                        'code' => strtoupper($newCode),
                        'name' => $newName,
                        'product_category_id' => (int) $tp->product_category_id,
                        'category_name' => $tp->category?->name ?? '',
                        'face_type_id' => (int) $tp->face_type_id,
                        'face_type_name' => $tp->faceType?->name ?? '',
                        'frame_group_id' => (int) $tp->frame_group_id,
                        'frame_group_name' => $tp->frameGroup?->name ?? '',
                        'frame_type_id' => $targetFt ? (int) $targetFt->id : 0,
                        'frame_type_name' => $targetFrameCode,
                        'new_frame_type_code' => $targetFt ? null : $targetFrameCode,
                        'width_cm' => (int) $tp->width_cm,
                        'height_cm' => (int) $tp->height_cm,
                        'quantity' => (int) $tp->quantity,
                        'price' => $price,
                        'extra_image_price' => (int) ($tp->extra_image_price ?: $price),
                        'display_sizes' => $tp->display_sizes,
                        'size_summary' => $tp->size_summary ? preg_replace('/(\d+)\s*(?:TỜ|tờ|to)\b/iu', '$1 TỜ', (string) $tp->size_summary) : null,
                        'is_active' => true,
                        'exists_in_db' => $existing !== null,
                        'existing_is_active' => $existing ? (bool) $existing->is_active : null,
                    ];
                }

                if (! empty($drafts)) {
                    return $drafts;
                }
            }
        }

        // NHÁNH 2: Tạo trực tiếp từ các thông số Chuyên mục + Mặt ảnh + Mã khung + Kích thước + Giá
        $sizes = $inc['sizes'];
        if (empty($sizes)) {
            return [];
        }

        // Xác định mặt ảnh (mặc định 4K nếu không nói)
        $faceIds = ! empty($inc['face_ids']) ? $inc['face_ids'] : [1];
        // Nếu người dùng nói "4K" khi tạo mới mà không nói "4K mờ", mặc định chỉ tạo bản 4K chính trừ khi câu lệnh có chữ "4k mờ" / "4km"
        if (! preg_match('/\b(4km|4k\s*mo|go\s*lua)\b/i', $ascii) && count($faceIds) > 1) {
            $face4kMo = FaceType::query()->where('code', '4K MO')->first();
            if ($face4kMo) {
                $faceIds = array_values(array_filter($faceIds, fn ($id) => $id !== (int) $face4kMo->id));
            }
        }

        // Xác định loại khung & nhóm khung
        $frameTypeId = $inc['frame_type_ids'][0] ?? 0;
        $frameGroupId = $inc['frame_group_ids'][0] ?? 0;
        $frameCodeStr = $inc['frame_type_labels'][0] ?? ($inc['frame_codes'][0] ?? ($newFrameCode ?? 'KV'));

        $ftModel = $frameTypeId > 0
            ? FrameType::query()->find($frameTypeId)
            : FrameType::query()->where('code', $frameCodeStr)->first();

        if ($ftModel) {
            $frameTypeId = (int) $ftModel->id;
            $frameCodeStr = (string) $ftModel->code;
        } else {
            $parsed['new_frame_type_code'] = $frameCodeStr;
        }

        if ($frameGroupId <= 0) {
            $sampleByFt = $frameTypeId > 0
                ? Product::query()->where('frame_type_id', $frameTypeId)->first()
                : null;
            if ($sampleByFt) {
                $frameGroupId = (int) $sampleByFt->frame_group_id;
            } elseif (preg_match('/^(NK|AL5|AL1|AL2|AL|LT[1-5]|Q[1-4]|KV|BV)/i', $frameCodeStr, $fgMatch)) {
                $fgModel = FrameGroup::query()->where('code', strtoupper($fgMatch[1]))->first();
                if ($fgModel) {
                    $frameGroupId = (int) $fgModel->id;
                }
            }
            if ($frameGroupId <= 0) {
                $frameGroupId = 2; // Mặc định NK nếu không đoán được
            }
        }

        $fgModel = FrameGroup::query()->find($frameGroupId);
        $catIds = $inc['category_ids'];

        $drafts = [];
        foreach ($sizes as $sIdx => $sKey) {
            [$w, $h] = array_map('intval', explode('x', $sKey));

            // Nếu không nói chuyên mục, tự chọn Ảnh Bàn (5) cho cỡ <= 20x30 và Ảnh Phóng (2) cho cỡ >= 25x35
            $effectiveCatIds = ! empty($catIds)
                ? $catIds
                : (($w <= 20 && $h <= 30) ? [5] : [2]);

            foreach ($effectiveCatIds as $catId) {
                $catModel = ProductCategory::query()->find($catId);
                foreach ($faceIds as $faceId) {
                    $faceModel = FaceType::query()->find($faceId);
                    if (! $faceModel || ! $catModel) {
                        continue;
                    }

                    $faceShort = match (strtoupper((string) $faceModel->code)) {
                        '4K MO' => '4KM',
                        'SAN' => 'SAN',
                        '8K' => '8K',
                        default => strtoupper((string) $faceModel->code),
                    };

                    $catCode = strtoupper((string) $catModel->code);
                    if ($catCode === 'AB' || $catId === 5) {
                        $code = "B{$w}{$h}{$faceShort}{$frameCodeStr}";
                        $name = "B{$w}x{$h} {$faceShort} {$frameCodeStr}";
                    } elseif ($catCode === 'BKTC' || $catId === 8) {
                        $code = "BKTC{$w}{$h}{$faceShort}{$frameCodeStr}";
                        $name = "BKTC {$w}X{$h} {$faceShort} {$frameCodeStr}";
                    } else {
                        $code = "{$catCode}{$w}{$h}{$faceShort}{$frameCodeStr}";
                        $name = "{$w}x{$h} {$faceShort} {$frameCodeStr}";
                    }

                    $code = preg_replace('/[^A-Z0-9\-]/', '', strtoupper($code)) ?: 'PRODUCT';

                    $price = $sizePrices[$sKey] ?? ($flatPrices[$sIdx] ?? ($flatPrices[0] ?? 0));
                    if ($price <= 0) {
                        $refProd = Product::query()
                            ->where('product_category_id', $catId)
                            ->where('face_type_id', $faceId)
                            ->where('frame_group_id', $frameGroupId)
                            ->where('width_cm', $w)
                            ->where('height_cm', $h)
                            ->orderByDesc('is_active')
                            ->first();
                        if ($refProd) {
                            $price = (int) $refProd->price;
                        }
                    }

                    $existing = Product::query()->where('code', $code)->first();
                    if (! $existing && $frameTypeId > 0) {
                        $existing = Product::query()
                            ->where('product_category_id', $catId)
                            ->where('face_type_id', $faceId)
                            ->where('frame_type_id', $frameTypeId)
                            ->where('width_cm', $w)
                            ->where('height_cm', $h)
                            ->first();
                        if ($existing) {
                            $code = (string) $existing->code;
                        }
                    }

                    $drafts[] = [
                        'code' => $code,
                        'name' => $name,
                        'product_category_id' => $catId,
                        'category_name' => $catModel->name,
                        'face_type_id' => $faceId,
                        'face_type_name' => $faceModel->name,
                        'frame_group_id' => $frameGroupId,
                        'frame_group_name' => $fgModel?->name ?? '',
                        'frame_type_id' => $frameTypeId,
                        'frame_type_name' => $frameCodeStr,
                        'new_frame_type_code' => $frameTypeId > 0 ? null : $frameCodeStr,
                        'width_cm' => $w,
                        'height_cm' => $h,
                        'quantity' => 1,
                        'price' => $price,
                        'extra_image_price' => $price,
                        'display_sizes' => [[
                            'width_cm' => $w,
                            'height_cm' => $h,
                            'quantity' => 1,
                            'extra_image_price' => $price,
                        ]],
                        'size_summary' => "{$w}x{$h}",
                        'is_active' => true,
                        'exists_in_db' => $existing !== null,
                        'existing_is_active' => $existing ? (bool) $existing->is_active : null,
                    ];
                }
            }
        }

        if (empty($drafts)) {
            $similarDrafts = $this->generateDraftBySimilarProduct($normalizedText, $ascii, $inc, $parsed);
            if (! empty($similarDrafts)) {
                return $similarDrafts;
            }
        }

        return $drafts;
    }

    /**
     * Dựng bản nháp sản phẩm dựa theo sản phẩm cùng loại trong hệ thống.
     * Áp dụng cho: Album da/bìa (Cat 6), Ảnh Phóng (Cat 2), Ảnh Bàn (Cat 5), In Giấy (Cat 7/25), Bộ Khung...
     *
     * @param  array<string, mixed>  $inc
     * @param  array<string, mixed>  $parsed
     * @return array<int, array<string, mixed>>
     */
    private function generateDraftBySimilarProduct(string $normalizedText, string $ascii, array $inc, array &$parsed): array
    {
        $customPrice = $this->extractPriceFromText($normalizedText);

        // 1. Kích thước
        $sizes = $inc['sizes'] ?? [];
        if (empty($sizes)) {
            // Thử bóc tách kích thước dạng ab30x40 hoặc 30x40 hoặc 3040
            if (preg_match('/(?:ab|bktc|ap|in)?\s*(\d{1,3})\s*[xX]\s*(\d{1,3})\b/i', $normalizedText, $sm)) {
                $sizes[] = $this->normalizeSizeKey((int) $sm[1], (int) $sm[2]);
            } elseif (preg_match('/\b(?:ab)?(10|13|15|20|25|30|35|40|50|60|70|80|90)(15|18|20|21|25|30|35|38|40|45|50|60|70|75|85|90|100|110|120)\b/i', $ascii, $s4m)) {
                $sizes[] = $this->normalizeSizeKey((int) $s4m[1], (int) $s4m[2]);
            }
        }
        if (empty($sizes)) {
            return [];
        }

        // 2. Chuyên mục
        $isAlbum = ! empty($inc['sheets'])
            || in_array(6, $inc['category_ids'] ?? [], true)
            || (bool) preg_match('/\b(album|ab\d|ab\s*\d|\d+t\b|bia|mau\s*da|da\s*\d)\b/i', $ascii);

        // 3. Số tờ (nếu là album)
        $sheets = $inc['sheets'] ?? null;
        if (! $sheets && preg_match('/\b(\d{1,2})\s*(?:t|to|trang)\b/i', $ascii, $shm)) {
            $sheets = (int) $shm[1];
        }

        // 4. Mã bìa / Loại khung
        $coverCode = null;
        if (! empty($inc['frame_codes'])) {
            $coverCode = strtoupper($inc['frame_codes'][0]);
        } elseif (! empty($inc['frame_type_labels'])) {
            $coverCode = strtoupper($inc['frame_type_labels'][0]);
        } elseif (preg_match('/\b(d0[1-9]|d[1-9]\d?|bmk|btk|blg|bdt|bdic|tk|mkda\d+)\b/i', $ascii, $cm)) {
            $coverCode = strtoupper($cm[1]);
        }

        // 5. Màu da (nếu có)
        $leatherColors = $inc['leather_colors'] ?? [];
        if (empty($leatherColors) && preg_match_all('/\b(?:mau\s*da\s*)?da\s*(\d{1,2})\b/i', $ascii, $daM)) {
            foreach ($daM[1] as $dNum) {
                $leatherColors[] = 'DA'.sprintf('%02d', (int) $dNum);
            }
        }

        // Tìm sản phẩm cùng loại
        $similar = $this->findSimilarProductCandidate($normalizedText, $ascii);

        $drafts = [];
        $catId = $isAlbum ? 6 : ($similar ? (int) $similar->product_category_id : 2);
        $catModel = ProductCategory::query()->find($catId) ?: ($similar ? $similar->category : null);

        // Frame Type & Group
        $ftModel = null;
        if ($coverCode) {
            $ftModel = FrameType::query()->where('code', $coverCode)->first();
        }
        if (! $ftModel && $similar && $similar->frame_type_id > 0) {
            $ftModel = $similar->frameType;
        }

        $frameTypeId = $ftModel ? (int) $ftModel->id : 0;
        $frameGroupId = (int) ($similar?->frame_group_id ?? ($isAlbum ? 42 : 2));
        $frameCodeStr = $coverCode ?: (string) ($ftModel?->code ?? $similar?->frameType?->code ?? ($isAlbum ? 'D01' : 'AL5V'));

        $fgModel = $frameGroupId > 0 ? FrameGroup::query()->find($frameGroupId) : ($similar ? $similar->frameGroup : null);

        // Face Type
        $faceId = ! empty($inc['face_ids']) ? $inc['face_ids'][0] : (int) ($similar?->face_type_id ?: ($isAlbum ? 11 : 1));
        $faceModel = FaceType::query()->find($faceId) ?: ($similar ? $similar->faceType : null);
        $faceShort = match (strtoupper((string) ($faceModel?->code ?? '4K'))) {
            '4K MO' => '4KM',
            'SAN' => 'SAN',
            '8K' => '8K',
            'GPP' => 'GPP',
            default => strtoupper((string) ($faceModel?->code ?? '4K')),
        };

        foreach ($sizes as $sKey) {
            [$w, $h] = array_map('intval', explode('x', $sKey));

            if ($isAlbum) {
                $sh = $sheets ?: ($similar ? (int) $similar->quantity : 15);
                $colorsToGen = ! empty($leatherColors) ? $leatherColors : ['DA01'];

                foreach ($colorsToGen as $colorCode) {
                    $code = "AB{$w}X{$h}-{$sh}T-{$frameCodeStr}-{$colorCode}";
                    $name = "AB{$w}X{$h}-{$sh}T-{$frameCodeStr}-{$colorCode}";

                    $itemPrice = $customPrice ?: ($similar ? (int) $similar->price : 1190000);
                    $existing = Product::query()->where('code', $code)->first();

                    $colorName = null;
                    if (preg_match('/^[A-Z]*0*(\d{1,2})$/i', $colorCode, $cm)) {
                        $colorName = sprintf('%02d', (int) $cm[1]);
                    }

                    $sizeSummary = "{$w}x{$h} {$sh} TỜ";
                    if ($similar && $similar->size_summary && $w === (int) $similar->width_cm && $h === (int) $similar->height_cm && $sh === (int) $similar->quantity) {
                        $sizeSummary = preg_replace('/(\d+)\s*(?:TỜ|tờ|to)\b/iu', '$1 TỜ', (string) $similar->size_summary);
                    }

                    $drafts[] = [
                        'code' => $code,
                        'name' => $name,
                        'product_category_id' => 6,
                        'category_name' => $catModel?->name ?? 'ALBUM',
                        'face_type_id' => $faceId,
                        'face_type_name' => $faceModel?->name ?? 'Giấy PP',
                        'frame_group_id' => $frameGroupId,
                        'frame_group_name' => $fgModel?->name ?? 'Bìa Da',
                        'frame_type_id' => $frameTypeId,
                        'frame_type_name' => $frameCodeStr,
                        'new_frame_type_code' => $frameTypeId > 0 ? null : $frameCodeStr,
                        'width_cm' => $w,
                        'height_cm' => $h,
                        'quantity' => $sh,
                        'color_name' => $colorName,
                        'price' => $itemPrice,
                        'extra_image_price' => (int) ($similar?->extra_image_price ?: $itemPrice),
                        'display_sizes' => [[
                            'width_cm' => $w,
                            'height_cm' => $h,
                            'quantity' => $sh,
                            'extra_image_price' => $itemPrice,
                        ]],
                        'size_summary' => $sizeSummary,
                        'is_active' => true,
                        'exists_in_db' => $existing !== null,
                        'existing_is_active' => $existing ? (bool) $existing->is_active : null,
                    ];
                }
            } else {
                $catCode = strtoupper((string) ($catModel?->code ?? 'AP'));
                if ($catCode === 'AB' || $catId === 5) {
                    $code = "B{$w}{$h}{$faceShort}{$frameCodeStr}";
                    $name = "B{$w}x{$h} {$faceShort} {$frameCodeStr}";
                } elseif ($catCode === 'BKTC' || $catId === 8) {
                    $code = "BKTC{$w}{$h}{$faceShort}{$frameCodeStr}";
                    $name = "BKTC {$w}X{$h} {$faceShort} {$frameCodeStr}";
                } else {
                    $code = "{$catCode}{$w}{$h}{$faceShort}{$frameCodeStr}";
                    $name = "{$w}x{$h} {$faceShort} {$frameCodeStr}";
                }

                $itemPrice = $customPrice ?: ($similar ? (int) $similar->price : 450000);
                $existing = Product::query()->where('code', $code)->first();

                $drafts[] = [
                    'code' => $code,
                    'name' => $name,
                    'product_category_id' => $catId,
                    'category_name' => $catModel?->name ?? 'ẢNH PHÓNG',
                    'face_type_id' => $faceId,
                    'face_type_name' => $faceModel?->name ?? '4K',
                    'frame_group_id' => $frameGroupId,
                    'frame_group_name' => $fgModel?->name ?? '',
                    'frame_type_id' => $frameTypeId,
                    'frame_type_name' => $frameCodeStr,
                    'new_frame_type_code' => $frameTypeId > 0 ? null : $frameCodeStr,
                    'width_cm' => $w,
                    'height_cm' => $h,
                    'quantity' => 1,
                    'price' => $itemPrice,
                    'extra_image_price' => (int) ($similar?->extra_image_price ?: $itemPrice),
                    'display_sizes' => [[
                        'width_cm' => $w,
                        'height_cm' => $h,
                        'quantity' => 1,
                        'extra_image_price' => $itemPrice,
                    ]],
                    'size_summary' => "{$w}x{$h}",
                    'is_active' => true,
                    'exists_in_db' => $existing !== null,
                    'existing_is_active' => $existing ? (bool) $existing->is_active : null,
                ];
            }
        }

        if (! empty($drafts)) {
            $parsed['summary'] = 'THÊM MỚI '.count($drafts).' SẢN PHẨM THEO MẪU CÙNG LOẠI ('.($similar ? $similar->code : 'ALBUM '.$frameCodeStr).')';
        }

        return $drafts;
    }

    /**
     * Tìm sản phẩm cùng loại gần nhất trong Catalog để kế thừa thông tin và cách viết.
     */
    private function findSimilarProductCandidate(string $rawText, string $ascii, ?string $preferredCode = null): ?Product
    {
        $isAlbum = (bool) preg_match('/\b(album|ab\d|ab\s*\d|\d+t\b|bia|mau\s*da|da\s*\d)\b/i', $ascii);
        $isAnhPhong = (bool) preg_match('/\b(ap|anh\s*phong|phong)\b/i', $ascii);
        $isAnhBan = (bool) preg_match('/\b(anh\s*ban|de\s*ban)\b/i', $ascii);

        // Kích thước
        $w = null;
        $h = null;
        if (preg_match('/(?:ab|bktc|ap|in)?\s*(\d{1,3})\s*[xX]\s*(\d{1,3})\b/i', $rawText, $sm)) {
            $w = (int) $sm[1];
            $h = (int) $sm[2];
        } elseif (preg_match('/\b(?:ab)?(10|13|15|20|25|30|35|40|50|60|70|80|90)(15|18|20|21|25|30|35|38|40|45|50|60|70|75|85|90|100|110|120)\b/i', $ascii, $s4m)) {
            $w = (int) $s4m[1];
            $h = (int) $s4m[2];
        }

        // Số tờ
        $sheets = null;
        if (preg_match('/\b(\d{1,2})\s*(?:t|to)\b/i', $ascii, $shm)) {
            $sheets = (int) $shm[1];
        }

        // Mã bìa / khung
        $coverCode = null;
        if (preg_match('/\b(d0[1-9]|d[1-9]\d?|bmk|btk|blg|bdt|bdic|tk|mkda\d+|nk\d+[a-z]?|al\d+[a-z]?|lt\d+[a-z]?|q\d+[a-z]?)\b/i', $ascii, $cm)) {
            $coverCode = strtoupper($cm[1]);
        }

        $query = Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType']);

        if ($isAlbum) {
            $query->where('product_category_id', 6);
        } elseif ($isAnhPhong) {
            $query->where('product_category_id', 2);
        } elseif ($isAnhBan) {
            $query->where('product_category_id', 3);
        }

        if ($w && $h) {
            $minD = min($w, $h);
            $maxD = max($w, $h);
            $query->where(function ($q) use ($minD, $maxD) {
                $q->where(function ($q2) use ($minD, $maxD) {
                    $q2->where('width_cm', $minD)->where('height_cm', $maxD);
                })->orWhere(function ($q2) use ($minD, $maxD) {
                    $q2->where('width_cm', $maxD)->where('height_cm', $minD);
                });
            });
        }

        if ($sheets) {
            $query->where(function ($q) use ($sheets) {
                $q->where('code', 'LIKE', "%{$sheets}T%")
                    ->orWhere('code', 'LIKE', "%{$sheets}t%")
                    ->orWhere('name', 'LIKE', "%{$sheets}T%")
                    ->orWhere('name', 'LIKE', "%{$sheets}t%");
            });
        }

        if ($coverCode) {
            $query->where(function ($q) use ($coverCode) {
                $q->where('code', 'LIKE', "%{$coverCode}%")
                    ->orWhere('name', 'LIKE', "%{$coverCode}%");
            });
        }

        if ($preferredCode) {
            $prefMatch = (clone $query)->where('code', 'LIKE', "%{$preferredCode}%")->first();
            if ($prefMatch) {
                return $prefMatch;
            }
        }

        $found = (clone $query)->orderByDesc('is_active')->first();
        if ($found) {
            return $found;
        }

        // Nới lỏng: tìm theo kích thước trong chuyên mục tương ứng
        if ($w && $h) {
            $minD = min($w, $h);
            $maxD = max($w, $h);
            $sizeProd = Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])
                ->when($isAlbum, fn ($q) => $q->where('product_category_id', 6))
                ->when($isAnhPhong, fn ($q) => $q->where('product_category_id', 2))
                ->when($isAnhBan, fn ($q) => $q->where('product_category_id', 3))
                ->where(function ($q) use ($minD, $maxD) {
                    $q->where(function ($q2) use ($minD, $maxD) {
                        $q2->where('width_cm', $minD)->where('height_cm', $maxD);
                    })->orWhere(function ($q2) use ($minD, $maxD) {
                        $q2->where('width_cm', $maxD)->where('height_cm', $minD);
                    });
                })
                ->orderByDesc('is_active')
                ->first();
            if ($sizeProd) {
                return $sizeProd;
            }
        }

        if ($isAlbum) {
            return Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])
                ->where('product_category_id', 6)
                ->orderByDesc('id')
                ->first();
        }
        if ($isAnhPhong) {
            return Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])
                ->where('product_category_id', 2)
                ->orderByDesc('id')
                ->first();
        }
        if ($isAnhBan) {
            return Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])
                ->where('product_category_id', 3)
                ->orderByDesc('id')
                ->first();
        }

        return Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])->orderByDesc('id')->first();
    }

    /**
     * Hỗ trợ phân tích bằng OpenAI trong trường hợp câu lệnh diễn đạt tự do vượt ngoài mẫu từ khóa.
     *
     * @return array<string, mixed>|null
     */
    private function tryAiParse(string $rawCommand, bool $include4kMo, bool $includeFrameSetT): ?array
    {
        try {
            $config = $this->chatClient->resolveConfig();
            if (! $config || empty($config['api_key'])) {
                return null;
            }

            $prompt = <<<'PROMPT'
Chuyển câu lệnh quản lý sản phẩm sau thành câu lệnh chuẩn ngắn gọn tiếng Việt gồm:
- Hành động: "ẩn", "mở lại", hoặc "thêm sản phẩm"
- Mặt ảnh (ví dụ: sần, 4k, 4k mờ, 8k)
- Mã khung (ví dụ: NK3A, NK1, AL5D)
- Cỡ (ví dụ: 13x18, 15x21)
- Mệnh đề ngoại trừ bắt đầu bằng chữ "trừ" (nếu có).
Chỉ trả về đúng 1 câu lệnh chuẩn hóa ngắn gọn, không giải thích.
PROMPT;

            $res = Http::withToken($config['api_key'])
                ->timeout(12)
                ->acceptJson()
                ->post(rtrim($config['base_url'], '/').'/chat/completions', [
                    'model' => $config['model'],
                    'messages' => [
                        ['role' => 'system', 'content' => $prompt],
                        ['role' => 'user', 'content' => $rawCommand],
                    ],
                    'max_completion_tokens' => 150,
                ]);

            if (! $res->successful()) {
                return null;
            }

            $rewritten = trim((string) data_get($res->json(), 'choices.0.message.content', ''));
            if ($rewritten === '') {
                return null;
            }

            return $this->parseCommand($this->normalizeVoiceCommand($rewritten), $include4kMo, $includeFrameSetT);
        } catch (Throwable $e) {
            Log::warning('[ProductAiCommandService] tryAiParse error: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formatProductRow(Product $product, bool $targetActive, ?string $excludeReason = null): array
    {
        $currentActive = (bool) $product->is_active;
        $catId = (int) $product->product_category_id;
        $isFrameSetT = $catId === 4 || mb_strtoupper((string) ($product->category?->code ?? '')) === 'BK';

        return [
            'id' => (int) $product->id,
            'code' => (string) $product->code,
            'name' => (string) $product->name,
            'product_category_id' => $catId,
            'category_code' => (string) ($product->category?->code ?? ''),
            'category_name' => (string) ($product->category?->name ?? ''),
            'face_type_code' => (string) ($product->faceType?->code ?? ''),
            'face_type_name' => (string) ($product->faceType?->name ?? ''),
            'frame_group_code' => (string) ($product->frameGroup?->code ?? ''),
            'frame_type_code' => (string) ($product->frameType?->code ?? ''),
            'width_cm' => (int) $product->width_cm,
            'height_cm' => (int) $product->height_cm,
            'size_label' => $isFrameSetT ? $product->buildSizeSummary() : "{$product->width_cm}x{$product->height_cm}",
            'price' => (int) $product->price,
            'is_active' => $currentActive,
            'target_is_active' => $targetActive,
            'will_change' => $excludeReason === null && ($currentActive !== $targetActive),
            'is_frame_set_t' => $isFrameSetT,
            'exclude_reason' => $excludeReason,
        ];
    }

    private function normalizeSizeKey(int $w, int $h): string
    {
        $min = min($w, $h);
        $max = max($w, $h);

        return "{$min}x{$max}";
    }

    private function parseVietnameseMoney(string $numStr, string $unit): int
    {
        $clean = (float) str_replace(',', '.', $numStr);
        $u = strtolower(trim($unit));
        if (in_array($u, ['k', 'nghin', 'ngan'], true)) {
            return (int) round($clean * 1000);
        }
        if (in_array($u, ['tr', 'trieu'], true)) {
            return (int) round($clean * 1000000);
        }
        if ($clean > 0 && $clean < 1000) {
            return (int) round($clean * 1000);
        }

        return (int) round($clean);
    }

    /**
     * Bóc tách giá tiền thông minh từ giọng nói hoặc chữ viết tiếng Việt.
     * Hỗ trợ: 1tr190, 1 triệu 190, 1tr190k, 1190k, 1.190.000, 35k, 450k...
     */
    private function extractPriceFromText(string $text): ?int
    {
        $ascii = $this->toSafeAsciiLower($text);

        // 0. Ưu tiên tuyệt đối khi có từ khóa "giá": "giá 450k", "giá 1tr190", "giá 1.190.000", "giá là 450 nghìn"...
        if (preg_match('/\bgia\s*(?:la|tien\s*la)?\s*([0-9.,]+)\s*(tr|trieu|k|nghin|ngan|d|dong|vnd)?\b/i', $ascii, $gm)) {
            $val = (float) str_replace(',', '.', $gm[1]);
            $unit = strtolower($gm[2] ?? '');
            if (in_array($unit, ['tr', 'trieu'], true)) {
                if (preg_match('/\bgia\s*(?:la\s*)?(\d+)\s*(?:tr|trieu)\s*(\d{1,3})/i', $ascii, $gmm)) {
                    $trieu = (int) $gmm[1];
                    $nghinStr = str_pad($gmm[2], 3, '0', STR_PAD_RIGHT);

                    return ($trieu * 1000000) + ((int) $nghinStr * 1000);
                }

                return (int) round($val * 1000000);
            }
            if (in_array($unit, ['k', 'nghin', 'ngan'], true)) {
                return (int) round($val * 1000);
            }
            $rawNum = (int) str_replace(['.', ','], '', $gm[1]);
            if ($rawNum >= 1000) {
                return $rawNum;
            }
        }

        // 1. Dạng kết hợp triệu + nghìn: "1tr190", "1tr190k", "1 trieu 190", "1 trieu 190 nghin"
        if (preg_match('/(\d+)\s*(?:tr|trieu)\s*(\d{1,3})\s*(?:k|nghin|ngan)?\b/i', $ascii, $m)) {
            $trieu = (int) $m[1];
            $nghinStr = str_pad($m[2], 3, '0', STR_PAD_RIGHT);

            return ($trieu * 1000000) + ((int) $nghinStr * 1000);
        }

        // 2. Dạng "1190k", "35k", "450k", "35 nghin" (bỏ qua 4k và 8k vì là chất liệu mặt ảnh Pha lê 4K / 8K)
        if (preg_match_all('/\b(\d+(?:[\.,]\d+)?)\s*(k|nghin|ngan)\b/i', $ascii, $allMatches, PREG_SET_ORDER)) {
            foreach ($allMatches as $m) {
                $clean = (float) str_replace(',', '.', $m[1]);
                $unit = strtolower($m[2]);
                if ($unit === 'k' && in_array((int) $clean, [4, 8], true)) {
                    continue; // Bỏ qua 4K / 8K chất liệu mặt ảnh
                }

                return (int) round($clean * 1000);
            }
        }

        // 3. Dạng "1tr", "2 trieu"
        if (preg_match('/(?:gia\s*)?(\d+(?:[\.,]\d+)?)\s*(tr|trieu)\b/i', $ascii, $m)) {
            $clean = (float) str_replace(',', '.', $m[1]);

            return (int) round($clean * 1000000);
        }

        // 4. Dạng số đầy đủ: "1.190.000", "1190000", "35000"
        if (preg_match('/(?:gia\s*)?(\d{1,3}(?:\.\d{3})+|\d{5,9})\s*(?:d|dong|vnd)?\b/i', $ascii, $m)) {
            $clean = (int) str_replace('.', '', $m[1]);
            if ($clean >= 1000) {
                return $clean;
            }
        }

        return null;
    }

    /**
     * Chuẩn hóa tiếng Việt sang ASCII thường an toàn tuyệt đối (bảo toàn khoảng trắng 100%, không dùng regex mojibake).
     */
    private function toSafeAsciiLower(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $lower = strtr($lower, self::VN_CHAR_MAP);
        $ascii = Str::ascii($lower);
        $ascii = (string) preg_replace('/[^a-z0-9\s\-]/', ' ', $ascii);

        return trim((string) preg_replace('/\s+/', ' ', $ascii));
    }

    /**
     * @return array<string, mixed>
     */
    private function loadLookupMetadata(): array
    {
        return [
            'categories' => ProductCategory::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['id', 'code', 'name'])
                ->all(),
            'face_types' => FaceType::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['id', 'code', 'name'])
                ->all(),
            'frame_groups' => FrameGroup::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['id', 'code', 'name'])
                ->all(),
            'frame_types' => FrameType::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['id', 'code', 'name'])
                ->all(),
        ];
    }

    private function historyFilePath(): string
    {
        return storage_path('app/product_ai_command_history.json');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadHistory(): array
    {
        $path = $this->historyFilePath();
        if (! is_file($path)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function saveHistoryAction(array $entry): void
    {
        $list = $this->loadHistory();
        array_unshift($list, $entry);
        $list = array_slice($list, 0, 20);
        @file_put_contents(
            $this->historyFilePath(),
            json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getLastUndoableAction(): ?array
    {
        foreach ($this->loadHistory() as $item) {
            if (empty($item['undone'])) {
                return [
                    'id' => $item['id'] ?? '',
                    'type' => $item['type'] ?? '',
                    'command' => $item['command'] ?? '',
                    'total_count' => $item['total_count'] ?? 0,
                    'changed_count' => $item['changed_count'] ?? 0,
                    'created_at' => $item['created_at'] ?? '',
                ];
            }
        }

        return null;
    }

    private function markHistoryUndone(string $id): void
    {
        $list = $this->loadHistory();
        foreach ($list as &$item) {
            if (($item['id'] ?? '') === $id) {
                $item['undone'] = true;
                $item['undone_at'] = Carbon::now()->format('H:i:s d/m/Y');
                break;
            }
        }
        unset($item);
        @file_put_contents(
            $this->historyFilePath(),
            json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }
}
