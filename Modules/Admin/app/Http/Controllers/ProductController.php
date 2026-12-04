<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Product\ProductCollection;
use App\Http\Resources\Product\ProductResource;
use App\Models\CustomerFrameCombo;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Accountant\ProductPushService;
use App\Services\ProductCatalog\ExportProductWorkbookService;
use App\Services\ProductCatalog\ImportProductWorkbookService;
use App\Services\ProductCatalog\ProductAiCommandService;
use App\Support\Xlsx\Exceptions\XlsxWorkbookException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Admin\Http\Requests\Product\ProductDuplicateRequest;
use Modules\Admin\Http\Requests\Product\ProductImportRequest;
use Modules\Admin\Http\Requests\Product\ProductStoreRequest;
use Modules\Admin\Http\Requests\Product\ProductToggleActiveRequest;
use Modules\Admin\Http\Requests\Product\ProductUpdateRequest;
use Throwable;

class ProductController extends Controller
{
    /**
     * Số sản phẩm mỗi lượt gọi kế toán ở đường NÚT BẤM.
     *
     * Lớn hơn `SYNC_CHUNK = 50` của nút Khách hàng vì hai danh mục lệch nhau một bậc: 2.177
     * sản phẩm đang bán so với 224 khách (đo 08/09/2026). Chia 50 là 44 lượt gọi HTTP nối
     * nhau trong MỘT request PHP-FPM có trần 100 giây — chỉ riêng chi phí bắt tay đã ăn hết
     * ngân sách. Dòng sản phẩm cũng nhẹ hơn dòng khách (7 khoá, không có địa chỉ).
     */
    private const SYNC_CHUNK = 200;

    /** Trần chờ MỖI lô. Xem `ProductPushService::withTimeout()`. */
    private const SYNC_TIMEOUT_SECONDS = 15;

    /**
     * Trần chờ riêng cho LƯỢT QUÉT MÃ THỪA: nó gửi cả 2.177 dòng trong một request, tức nặng
     * gấp mười một lô thường, nên dùng chung 15 giây với các lô là cầm chắc hết giờ ở đúng
     * lượt gọi mà cả tính năng "tắt mã chết" phụ thuộc vào.
     */
    private const SYNC_SWEEP_TIMEOUT_SECONDS = 30;

    /**
     * Ngân sách thời gian cho CẢ lượt bấm nút, phải thấp hơn hẳn
     * `request_terminate_timeout = 100` của PHP-FPM: hết giờ thì tự dừng và TRẢ LỜI phần đã
     * làm, thay vì để FPM giết request và admin nhìn thấy "lỗi mạng" trong khi kế toán đã ghi
     * xong một nửa danh mục.
     */
    private const SYNC_TIME_BUDGET_SECONDS = 70;

    /**
     * Số sản phẩm mỗi lượt gọi ở đường HOOK (bấm Lưu / nhập Excel / nhân đôi).
     *
     * Hook thường chỉ có 1 dòng, nhưng `import()` một tệp bảng giá có thể chạm hàng trăm —
     * dồn hết vào một request là dựng lên đúng loại lỗi không ai thử: payload vượt
     * `post_max_size` bên kế toán, trả 413, và admin thấy "nhập Excel thành công" trong khi
     * không dòng nào sang tới sổ.
     */
    private const HOOK_PUSH_CHUNK = 100;

    /**
     * Trần chờ MỖI lô ở đường HOOK, và ngân sách cho CẢ chuỗi lô.
     *
     * 🚨 ĐƯỜNG HOOK CÓ THỂ NẶNG HƠN CẢ NÚT BẤM, mà tới 08/09/2026 nó là đường DUY NHẤT
     * không có lưới nào: `app(ProductPushService::class)` trần ⇒ 30 giây/lô mặc định.
     * `import()` một tệp Excel cả danh mục (2.177 dòng — `ProductImportRequest` chỉ kiểm
     * `mimes:xlsx`, không chặn số dòng, và đây chính là đường đổi giá hàng loạt) là 22 lô
     * nối nhau ⇒ trần lý thuyết 660 giây, cộng thời gian đọc xlsx và 2.177 `updateOrCreate`.
     * `request_terminate_timeout = 100` của PHP-FPM giết request GIỮA vòng lặp:
     *
     *   - admin nhận "lỗi mạng" cho một lượt nhập đã `DB::commit()` xong, và sẽ nhập lại;
     *   - các lô chưa kịp gửi im lặng không sang kế toán, mà `catch (Throwable)` bên dưới
     *     KHÔNG bắt được — bị kill thì không có exception nào để mà bắt, nên không một dòng
     *     log nào nói lô nào còn thiếu.
     *
     * Vì thế đường này được cấp đúng hai lưới mà nút bấm đã có: trần chờ mỗi lô, và ngân
     * sách cho cả chuỗi. Hết ngân sách thì DỪNG gửi và KÊU TO kèm danh sách mã chưa đi —
     * đó là thứ duy nhất nối được "nhập Excel lúc 9h" với "kế toán vẫn thấy giá cũ".
     *
     * Mặc định 45 giây, thấp hơn hẳn 70 của nút bấm: nút bấm mở đầu request, còn hook chạy
     * SAU khi request đã tiêu phần lớn ngân sách vào việc đọc tệp và ghi DB. Ngân sách nằm ở
     * `config/services.php` vì nó phải bám `request_terminate_timeout` của từng môi trường.
     */
    private const HOOK_TIMEOUT_SECONDS = 10;

    private const HOOK_TIME_BUDGET_SECONDS = 45;

    public function __construct(
        private readonly ExportProductWorkbookService $exportProductWorkbook,
        private readonly ImportProductWorkbookService $importProductWorkbook
    ) {}

    public function index(Request $request)
    {
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);

        $query = Product::query()
            ->with(['category', 'faceType', 'frameGroup', 'frameType'])
            ->keywords(urldecode((string) $request->input('keywords')))
            ->orderBy('id', 'DESC');

        if ($request->filled('product_category_id')) {
            $query->where('product_category_id', (int) $request->input('product_category_id'));
        }

        if ($request->filled('frame_group_id')) {
            $query->where('frame_group_id', (int) $request->input('frame_group_id'));
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $data = $query->paginate($perPage, ['*'], 'page', $page);

        return ProductCollection::collection($data);
    }

    public function show($id): JsonResponse
    {
        try {
            $data = Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])->findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new ProductResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    public function store(ProductStoreRequest $request): JsonResponse
    {
        try {
            $payload = $this->payload($request);
            if (empty($payload['image']) && ! empty($payload['product_category_id'])) {
                $cat = ProductCategory::query()->find((int) $payload['product_category_id']);
                if ($this->isFrameSetCategoryModel($cat) && ! empty($payload['size_summary'])) {
                    $existingImage = $this->resolveFrameSetSiblingImage(
                        (int) $payload['product_category_id'],
                        (string) $payload['size_summary'],
                    );
                    if ($existingImage) {
                        $payload['image'] = $existingImage;
                    }
                } elseif ($this->isAlbumCategoryModel($cat) && ! empty($payload['color_name'])) {
                    $existingColorImage = $this->resolveCanonicalAlbumColorImage(
                        (int) $payload['product_category_id'],
                        (string) $payload['color_name'],
                    );
                    if ($existingColorImage) {
                        $payload['image'] = $existingColorImage;
                    }
                }
            }

            $data = Product::query()->create($payload);
            $data->load(['category', 'faceType', 'frameGroup', 'frameType']);

            if ($request->has('image')) {
                $this->syncFrameSetSiblingsImage($data);
                $this->syncAlbumColorSiblingsImage($data);
            }

            $this->pushToAccountant($data);

            return $this->apiResponse(true, 'Tạo thành công', new ProductResource($data));
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    public function update(ProductUpdateRequest $request, $id): JsonResponse
    {
        try {
            $data = Product::query()->findOrFail($id);
            $oldColorName = trim((string) $data->color_name);
            $oldCategoryId = (int) $data->product_category_id;
            $payload = $this->payload($request);

            if (! $request->has('image') && ! empty($payload['product_category_id']) && Schema::hasColumn('products', 'image')) {
                $cat = ProductCategory::query()->find((int) $payload['product_category_id']);
                if ($this->isAlbumCategoryModel($cat)) {
                    $newColorName = trim((string) ($payload['color_name'] ?? ''));
                    if ($newColorName === '') {
                        if ($oldColorName !== '') {
                            $payload['image'] = null;
                        }
                    } elseif ($newColorName !== $oldColorName || (int) $payload['product_category_id'] !== $oldCategoryId || empty($data->image)) {
                        $payload['image'] = $this->resolveCanonicalAlbumColorImage(
                            (int) $payload['product_category_id'],
                            $newColorName,
                            (int) $data->id,
                        );
                    }
                } elseif ($this->isFrameSetCategoryModel($cat) && ! empty($payload['size_summary']) && empty($data->image)) {
                    $existingImage = $this->resolveFrameSetSiblingImage(
                        (int) $payload['product_category_id'],
                        (string) $payload['size_summary'],
                        (int) $data->id,
                    );
                    if ($existingImage) {
                        $payload['image'] = $existingImage;
                    }
                }
            }

            $data->update($payload);
            $data->load(['category', 'faceType', 'frameGroup', 'frameType']);

            if ($request->has('image')) {
                $this->syncFrameSetSiblingsImage($data);
                $this->syncAlbumColorSiblingsImage($data);
            }

            $this->pushToAccountant($data);

            return $this->apiResponse(true, 'Cập nhật thành công', new ProductResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function updateFrameSetImage(Request $request): JsonResponse
    {
        try {
            $sizeSummary = trim((string) $request->input('size_summary', ''));
            $categoryId = $request->filled('product_category_id') ? (int) $request->input('product_category_id') : null;
            $image = $request->filled('image') ? trim((string) $request->input('image')) : null;

            if ($sizeSummary === '') {
                return $this->apiResponse(false, 'Vui lòng chọn bộ khung T cần cập nhật ảnh.');
            }

            $normTarget = mb_strtolower(preg_replace('/\s+/u', ' ', $sizeSummary) ?? $sizeSummary, 'UTF-8');

            $query = Product::query();
            if ($categoryId) {
                $query->where('product_category_id', $categoryId);
            } else {
                $query->whereHas('category', function ($q) {
                    $q->where('code', 'BK')->orWhere('name', 'LIKE', '%KHUNG T%');
                });
            }

            $products = $query->get();
            $matchedIds = $products->filter(function (Product $p) use ($normTarget) {
                $summary = trim((string) $p->buildSizeSummary());
                $norm = mb_strtolower(preg_replace('/\s+/u', ' ', $summary) ?? $summary, 'UTF-8');

                return $norm === $normTarget;
            })->pluck('id')->all();

            if (empty($matchedIds)) {
                return $this->apiResponse(false, 'Không tìm thấy sản phẩm nào thuộc bộ khung T này.');
            }

            Product::query()->whereIn('id', $matchedIds)->update(['image' => $image]);

            return $this->apiResponse(true, 'Đã cập nhật ảnh cho bộ khung T thành công.', [
                'size_summary' => $sizeSummary,
                'image' => $image,
                'updated_count' => count($matchedIds),
            ]);
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật ảnh bộ khung T thất bại: '.$exception->getMessage());
        }
    }

    private function syncFrameSetSiblingsImage(Product $product): void
    {
        $catName = mb_strtolower(trim((string) ($product->category?->name ?? '')), 'UTF-8');
        $catCode = strtoupper(trim((string) ($product->category?->code ?? '')));
        $isFrameSet = $catCode === 'BK' || str_contains($catName, 'khung t');
        $sizeSummary = trim((string) $product->size_summary);

        if (! $isFrameSet || $sizeSummary === '') {
            return;
        }

        $normTarget = mb_strtolower(preg_replace('/\s+/u', ' ', $sizeSummary) ?? $sizeSummary, 'UTF-8');
        $siblingIds = Product::query()
            ->where('product_category_id', $product->product_category_id)
            ->get(['id', 'size_summary'])
            ->filter(function (Product $p) use ($normTarget) {
                $s = trim((string) $p->size_summary);
                $norm = mb_strtolower(preg_replace('/\s+/u', ' ', $s) ?? $s, 'UTF-8');

                return $norm === $normTarget;
            })
            ->pluck('id')
            ->all();

        if (! empty($siblingIds)) {
            Product::query()->whereIn('id', $siblingIds)->update(['image' => $product->image]);
        }
    }

    public function updateAlbumColorImage(Request $request): JsonResponse
    {
        try {
            $colorName = trim((string) $request->input('color_name', ''));
            $categoryId = $request->filled('product_category_id') ? (int) $request->input('product_category_id') : null;
            $image = $request->filled('image') ? trim((string) $request->input('image')) : null;

            if ($colorName === '') {
                return $this->apiResponse(false, 'Vui lòng chọn mã màu da cần cập nhật ảnh.');
            }

            $normTarget = mb_strtolower(preg_replace('/\s+/u', ' ', $colorName) ?? $colorName, 'UTF-8');

            $query = Product::query();
            if ($categoryId) {
                $query->where('product_category_id', $categoryId);
            } else {
                $query->whereHas('category', function ($q) {
                    $q->whereIn('code', ['ALBUM', 'ABM'])->orWhere('name', 'LIKE', '%ALBUM%');
                });
            }

            $products = $query->get(['id', 'color_name']);
            $matchedIds = $products->filter(function (Product $p) use ($normTarget) {
                $c = trim((string) $p->color_name);
                if ($c === '') {
                    return false;
                }
                $norm = mb_strtolower(preg_replace('/\s+/u', ' ', $c) ?? $c, 'UTF-8');

                return $norm === $normTarget;
            })->pluck('id')->all();

            if (empty($matchedIds)) {
                return $this->apiResponse(false, 'Không tìm thấy sản phẩm nào thuộc mã màu da này.');
            }

            Product::query()->whereIn('id', $matchedIds)->update(['image' => $image]);

            return $this->apiResponse(true, 'Đã cập nhật ảnh cho mã màu da thành công.', [
                'color_name' => $colorName,
                'image' => $image,
                'updated_count' => count($matchedIds),
            ]);
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật ảnh mã màu da thất bại: '.$exception->getMessage());
        }
    }

    private function syncAlbumColorSiblingsImage(Product $product): void
    {
        $catName = mb_strtolower(trim((string) ($product->category?->name ?? '')), 'UTF-8');
        $catCode = strtoupper(trim((string) ($product->category?->code ?? '')));
        $isAlbum = $catCode === 'ALBUM' || $catCode === 'ABM' || str_contains($catName, 'album');
        $colorName = trim((string) $product->color_name);

        if (! $isAlbum || $colorName === '') {
            return;
        }

        $normTarget = mb_strtolower(preg_replace('/\s+/u', ' ', $colorName) ?? $colorName, 'UTF-8');
        $siblingIds = Product::query()
            ->where('product_category_id', $product->product_category_id)
            ->get(['id', 'color_name'])
            ->filter(function (Product $p) use ($normTarget) {
                $c = trim((string) $p->color_name);
                if ($c === '') {
                    return false;
                }
                $norm = mb_strtolower(preg_replace('/\s+/u', ' ', $c) ?? $c, 'UTF-8');

                return $norm === $normTarget;
            })
            ->pluck('id')
            ->all();

        if (! empty($siblingIds)) {
            Product::query()->whereIn('id', $siblingIds)->update(['image' => $product->image]);
        }
    }

    private function isFrameSetCategoryModel(?ProductCategory $category): bool
    {
        if (! $category) {
            return false;
        }
        $catName = mb_strtolower(trim((string) $category->name), 'UTF-8');
        $catCode = strtoupper(trim((string) $category->code));

        return $catCode === 'BK' || str_contains($catName, 'khung t');
    }

    private function isAlbumCategoryModel(?ProductCategory $category): bool
    {
        if (! $category) {
            return false;
        }
        $catName = mb_strtolower(trim((string) $category->name), 'UTF-8');
        $catCode = strtoupper(trim((string) $category->code));

        return $catCode === 'ALBUM' || $catCode === 'ABM' || str_contains($catName, 'album');
    }

    private function resolveFrameSetSiblingImage(int $categoryId, string $sizeSummary, ?int $excludeProductId = null): ?string
    {
        $trimmed = trim($sizeSummary);
        if ($trimmed === '' || ! Schema::hasColumn('products', 'image')) {
            return null;
        }

        $exact = Product::query()
            ->where('product_category_id', $categoryId)
            ->when($excludeProductId !== null, fn ($q) => $q->where('id', '!=', $excludeProductId))
            ->where('size_summary', $trimmed)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->selectRaw('image, COUNT(*) as cnt')
            ->groupBy('image')
            ->orderByDesc('cnt')
            ->value('image');
        if ($exact) {
            return (string) $exact;
        }

        $normTarget = mb_strtolower(preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed, 'UTF-8');
        $counts = [];
        Product::query()
            ->where('product_category_id', $categoryId)
            ->when($excludeProductId !== null, fn ($q) => $q->where('id', '!=', $excludeProductId))
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->get(['size_summary', 'image'])
            ->each(function (Product $p) use ($normTarget, &$counts) {
                $s = trim((string) $p->size_summary);
                $norm = mb_strtolower(preg_replace('/\s+/u', ' ', $s) ?? $s, 'UTF-8');
                if ($norm === $normTarget) {
                    $img = (string) $p->image;
                    $counts[$img] = ($counts[$img] ?? 0) + 1;
                }
            });

        if (empty($counts)) {
            return null;
        }
        arsort($counts);

        return (string) array_key_first($counts);
    }

    private function resolveCanonicalAlbumColorImage(int $categoryId, string $colorName, ?int $excludeProductId = null): ?string
    {
        $trimmed = trim($colorName);
        if ($trimmed === '' || ! Schema::hasColumn('products', 'image')) {
            return null;
        }

        $exact = Product::query()
            ->where('product_category_id', $categoryId)
            ->when($excludeProductId !== null, fn ($q) => $q->where('id', '!=', $excludeProductId))
            ->where('color_name', $trimmed)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->selectRaw('image, COUNT(*) as cnt')
            ->groupBy('image')
            ->orderByDesc('cnt')
            ->value('image');
        if ($exact) {
            return (string) $exact;
        }

        $normTarget = mb_strtolower(preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed, 'UTF-8');
        $counts = [];
        Product::query()
            ->where('product_category_id', $categoryId)
            ->when($excludeProductId !== null, fn ($q) => $q->where('id', '!=', $excludeProductId))
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->get(['color_name', 'image'])
            ->each(function (Product $p) use ($normTarget, &$counts) {
                $c = trim((string) $p->color_name);
                if ($c === '') {
                    return;
                }
                $norm = mb_strtolower(preg_replace('/\s+/u', ' ', $c) ?? $c, 'UTF-8');
                if ($norm === $normTarget) {
                    $img = (string) $p->image;
                    $counts[$img] = ($counts[$img] ?? 0) + 1;
                }
            });

        if (empty($counts)) {
            return null;
        }
        arsort($counts);

        return (string) array_key_first($counts);
    }

    public function destroy($id): JsonResponse
    {
        try {
            $data = Product::query()->findOrFail($id);

            // Mã khung đang nằm trong combo khách thì KHÔNG cho xoá. Khoá ngoại
            // `customer_frame_combo_items.product_id` đã `restrictOnDelete()` nên DB cũng
            // chặn — nhưng chặn ở đó chỉ ra một chuỗi SQLSTATE, còn admin cần biết combo
            // NÀO đang giữ mã này để đi sửa. Lý do phải chặn: cho cascade thì combo âm thầm
            // rụng một dòng và quay ra khớp với một bộ nhỏ hơn ⇒ sai tiền, không báo lỗi.
            $blockingCombos = CustomerFrameCombo::query()
                ->whereHas('items', fn ($query) => $query->where('product_id', $data->id))
                ->pluck('code');

            if ($blockingCombos->isNotEmpty()) {
                return $this->apiResponse(
                    false,
                    'Không xoá được: mã này đang nằm trong combo khách hàng ('.$blockingCombos->implode(', ').'). Hãy sửa hoặc xoá combo trước.'
                );
            }

            $data->delete();

            // 🚨 TẮT, KHÔNG XOÁ. `$data` vừa bị xoá CỨNG khỏi `products` (model này không
            // dùng SoftDeletes) nhưng thuộc tính còn nguyên trong bộ nhớ, đủ để dựng payload.
            // `forceDeactivate` là bắt buộc: `is_active` trong bộ nhớ vẫn đang là `true`, để
            // mặc thì hook đẩy sang kế toán một mặt hàng ĐANG BÁN mà bên in ảnh không còn.
            $this->pushToAccountant($data, forceDeactivate: true);

            return $this->apiResponse(true, 'Xóa thành công');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xóa thất bại: '.$exception->getMessage());
        }
    }

    public function export(Request $request)
    {
        $query = Product::query()->with(['category', 'faceType', 'frameGroup', 'frameType'])->orderBy('code');

        if ($request->filled('keywords')) {
            $query->keywords(urldecode((string) $request->input('keywords')));
        }

        if ($request->filled('ids')) {
            $ids = collect(explode(',', (string) $request->input('ids')))
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->values();
            $query->whereIn('id', $ids);
        }

        try {
            $filePath = $this->exportProductWorkbook->createExportFile($query->get());
        } catch (XlsxWorkbookException $exception) {
            return $this->apiResponse(false, 'Xuất Excel thất bại: '.$exception->getMessage());
        }

        return response()->download(
            $filePath,
            'products-export-'.now()->format('Ymd-His').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend(true);
    }

    public function toggleActive(ProductToggleActiveRequest $request): JsonResponse
    {
        try {
            $ids = $request->input('ids');
            $products = Product::whereIn('id', $ids)->get();

            foreach ($products as $product) {
                $product->is_active = ! $product->is_active;
                $product->save();
            }

            // Lô này TRỘN hai chiều: cái vừa bật và cái vừa tắt nằm chung một lượt bấm.
            // `pushToAccountant()` tự tách theo `is_active` SAU vòng lặp trên, nên trạng thái
            // đọc được ở đây đã là trạng thái mới.
            $this->pushToAccountant($products);

            return $this->apiResponse(true, 'Đã đổi trạng thái cho '.count($ids).' sản phẩm thành công.');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Thao tác thất bại: '.$exception->getMessage());
        }
    }

    public function aiCommand(Request $request, ProductAiCommandService $aiCommandService): JsonResponse
    {
        try {
            $outcome = $aiCommandService->handle(
                $request,
                function (Enumerable $products, bool $forceDeactivate = false): void {
                    $this->pushToAccountant($products, $forceDeactivate);
                }
            );

            return $this->apiResponse(
                (bool) ($outcome['status'] ?? false),
                (string) ($outcome['message'] ?? ''),
                $outcome['result'] ?? null
            );
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Thao tác thất bại: '.$exception->getMessage());
        }
    }

    public function importTemplate()
    {
        try {
            $filePath = $this->exportProductWorkbook->createTemplateFile();
        } catch (XlsxWorkbookException $exception) {
            return $this->apiResponse(false, 'Tạo file mẫu thất bại: '.$exception->getMessage());
        }

        return response()->download(
            $filePath,
            'products-import-template.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend(true);
    }

    public function import(ProductImportRequest $request): JsonResponse
    {
        DB::beginTransaction();

        try {
            $imports = $this->importProductWorkbook->parse($request->file('file'));

            foreach ($imports['categories'] as $payload) {
                ProductCategory::query()->updateOrCreate(
                    ['code' => $payload['code']],
                    ['name' => $payload['name'], 'is_active' => $payload['is_active']]
                );
            }

            foreach ($imports['face_types'] as $payload) {
                FaceType::query()->updateOrCreate(
                    ['code' => $payload['code']],
                    ['name' => $payload['name'], 'is_active' => $payload['is_active']]
                );
            }

            foreach ($imports['frame_groups'] as $payload) {
                FrameGroup::query()->updateOrCreate(
                    ['code' => $payload['code']],
                    ['name' => $payload['name'], 'is_active' => $payload['is_active']]
                );
            }

            foreach ($imports['frame_types'] as $payload) {
                FrameType::query()->updateOrCreate(
                    ['code' => $payload['code']],
                    ['name' => $payload['name'], 'is_active' => $payload['is_active']]
                );
            }

            $categories = ProductCategory::query()->get()->keyBy('code');
            $faceTypes = FaceType::query()->get()->keyBy('code');
            $frameGroups = FrameGroup::query()->get()->keyBy('code');
            $frameTypes = FrameType::query()->get()->keyBy('code');

            // Hứng lại model vừa ghi để đẩy sang kế toán SAU `DB::commit()`. Bản trước vứt
            // giá trị trả về của `updateOrCreate()` đi, nên không có gì để đẩy — mà nhập Excel
            // chính là đường thay giá hàng loạt, đúng thứ kế toán cần thấy nhất.
            $touched = collect();
            $albumColorImageCache = [];

            foreach ($imports['products'] as $payload) {
                $catModel = $categories[$payload['category_code']];
                $catId = (int) $catModel->id;
                $attributes = [
                    'name' => $payload['name'],
                    'product_category_id' => $catId,
                    'face_type_id' => $faceTypes[$payload['face_type_code']]->id,
                    'frame_group_id' => $frameGroups[$payload['frame_group_code']]->id,
                    'frame_type_id' => $frameTypes[$payload['frame_type_code']]->id,
                    'width_cm' => $payload['width_cm'],
                    'height_cm' => $payload['height_cm'],
                    'price' => $payload['price'],
                    'quantity' => $payload['quantity'],
                    'display_sizes' => $payload['display_sizes'] ?? [],
                    'extra_image_price' => $payload['extra_image_price'],
                    'color_name' => $payload['color_name'],
                    'size_summary' => $payload['size_summary'] ?? null,
                    'orientation' => $payload['orientation'] ?? null,
                    'description' => $payload['description'],
                    'is_active' => $payload['is_active'],
                ];

                if ($this->isAlbumCategoryModel($catModel)) {
                    $importedColor = trim((string) ($payload['color_name'] ?? ''));
                    if ($importedColor !== '') {
                        $cacheKey = $catId.'::'.mb_strtolower(preg_replace('/\s+/u', ' ', $importedColor) ?? $importedColor, 'UTF-8');
                        if (! array_key_exists($cacheKey, $albumColorImageCache)) {
                            $albumColorImageCache[$cacheKey] = $this->resolveCanonicalAlbumColorImage($catId, $importedColor);
                        }
                        if ($albumColorImageCache[$cacheKey] !== null) {
                            $attributes['image'] = $albumColorImageCache[$cacheKey];
                        }
                    }
                }

                $touched->push(Product::query()->updateOrCreate(
                    ['code' => $payload['code']],
                    $attributes
                ));
            }

            DB::commit();

            $this->pushToAccountant($touched);

            return $this->apiResponse(true, 'Import thành công.', [
                'categories' => count($imports['categories']),
                'face_types' => count($imports['face_types']),
                'frame_groups' => count($imports['frame_groups']),
                'frame_types' => count($imports['frame_types']),
                'products' => count($imports['products']),
            ]);
        } catch (XlsxWorkbookException $exception) {
            // Bắt class CHA: `ProductWorkbookException` (file sai cấu trúc/dữ liệu) kế thừa nó,
            // và `SimpleXlsxWorkbook` ném thẳng class cha khi file .xlsx hỏng ở tầng đọc/ghi.
            // Bắt hẹp ở lớp con thì lỗi file hỏng rơi xuống `Throwable` và mất mảng `errors`.
            DB::rollBack();

            return $this->apiResponse(false, $exception->getMessage(), [
                'errors' => $exception->errors(),
            ]);
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Import thất bại: '.$exception->getMessage());
        }
    }

    public function duplicate(ProductDuplicateRequest $request): JsonResponse
    {
        DB::beginTransaction();

        try {
            $products = Product::query()
                ->with(['category', 'faceType', 'frameGroup', 'frameType'])
                ->whereIn('id', $request->input('ids', []))
                ->orderBy('id')
                ->get();

            $duplicates = collect();
            // `$duplicates` chứa `ProductResource` (khuôn trả về cho FE), KHÔNG phải model —
            // `ProductPushService` cần model thật để đọc `category` và `is_active`, nên gom
            // riêng một collection nữa thay vì bóc ngược Resource ra.
            $duplicatedModels = collect();

            foreach ($products as $product) {
                $payload = collect($product->only([
                    'product_category_id',
                    'face_type_id',
                    'frame_group_id',
                    'frame_type_id',
                    'width_cm',
                    'height_cm',
                    'price',
                    'quantity',
                    'display_sizes',
                    'extra_image_price',
                    'color_name',
                    'size_summary',
                    'description',
                    'is_active',
                ]))->all();

                if ($this->isAlbumCategoryModel($product->category) && ! empty($payload['color_name'])) {
                    $payload['image'] = $this->resolveCanonicalAlbumColorImage(
                        (int) $product->product_category_id,
                        (string) $payload['color_name'],
                    ) ?? $product->image;
                } elseif ($this->isFrameSetCategoryModel($product->category) && ! empty($product->image)) {
                    $payload['image'] = $product->image;
                }

                $duplicate = Product::query()->create([
                    ...$payload,
                    // Trần 50 chứ không 80: mã dài hơn `ProductPushService::MAX_CODE_LENGTH`
                    // không sang được kế toán, và một mã như thế nằm trong danh mục là đủ hạ
                    // cờ `deactivate_missing` VĨNH VIỄN (xem docblock của hằng đó). Mã thật
                    // dài nhất 30 ký tự nên `-COPY` vẫn thừa chỗ.
                    'code' => $this->makeDuplicateValue((string) $product->code, 'code', ProductPushService::MAX_CODE_LENGTH, '-COPY'),
                    'name' => $this->makeDuplicateValue((string) $product->name, 'name', 255, ' (Copy)', ' (Copy %d)'),
                ]);

                $duplicate->load(['category', 'faceType', 'frameGroup', 'frameType']);
                $duplicates->push(new ProductResource($duplicate));
                $duplicatedModels->push($duplicate);
            }

            DB::commit();

            $this->pushToAccountant($duplicatedModels);

            return $this->apiResponse(true, 'Nhân đôi sản phẩm thành công.', $duplicates->all());
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Nhân đôi sản phẩm thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Gieo sản phẩm vừa ghi sang danh mục vật tư hàng hoá bên kế toán.
     *
     * MỘT hàm cho CẢ SÁU đường ghi (`store`, `update`, `destroy`, `toggleActive`, `import`,
     * `duplicate`). Chép sáu lần là sớm muộn có một đường quên — mà đường quên thì im lặng
     * tuyệt đối: admin thấy "Lưu thành công", kế toán vẫn xuất hoá đơn theo giá cũ, và không
     * ai biết cho tới kỳ đối chiếu.
     *
     * 🚨 KHÔNG BAO GIỜ ĐƯỢC CHẶN VIỆC LƯU. Sản phẩm đã ghi xong (hai đường có transaction thì
     * hàm này được gọi SAU `DB::commit()`), kế toán có sập cũng không được rollback hay ném
     * lỗi ra màn hình admin. Vì thế `catch (Throwable)` ôm trọn: `ProductPushService` đã tự
     * nuốt lỗi mạng rồi, nhưng `store()`/`import()` gọi hàm này TRONG khối `try` của chúng —
     * một exception lọt ra là `import()` chạy `DB::rollBack()` trên transaction đã commit và
     * trả về "Import thất bại" cho một lượt nhập đã thành công.
     *
     * Gác bằng `ACCOUNTANT_SYNC_ENABLED` — cùng công tắc với đường đẩy khách lúc bấm Lưu
     * (`CustomerController::pushToAccountant()`), và CỐ Ý không dùng công tắc của lịch chạy
     * mỗi giờ: hai việc đó khác nhau về mức độ. Ở đây chỉ đụng đúng mã vừa sửa và KHÔNG bao
     * giờ mang `deactivate_missing`, nên không có đường nào rà cả danh mục kế toán.
     *
     * ⚠️ `forceDeactivate` chỉ dành cho `destroy()`. Sáu đường còn lại tự tách theo `is_active`
     * đọc từ chính model, nên một sản phẩm vừa bị bỏ tick "đang bán" cũng được tắt bên kế toán
     * ngay chứ không phải chờ lượt quét hàng giờ.
     *
     * @param  Product|Enumerable<int, Product>  $products
     * @param  bool  $forceDeactivate  Ép gửi `is_active = false` bất kể model đang nói gì.
     */
    private function pushToAccountant(Product|Enumerable $products, bool $forceDeactivate = false): void
    {
        // HAI công tắc, cả hai phải BẬT. `enabled` là công tắc chung của mọi đường sang kế
        // toán (đơn hàng, khách hàng, sản phẩm); `item_auto_push` là công tắc RIÊNG của
        // đường sản phẩm, để người vận hành ngừng đẩy sản phẩm mà không đụng tới đơn hàng.
        // Cả hai đọc qua `config()` nên `AccountantSyncSettingsServiceProvider` đè được từ
        // trang Cài đặt — sửa ô là có hiệu lực ngay, không phải mở .env trên máy chủ.
        if (! config('services.accountant_sync.enabled') || ! config('services.accountant_sync.item_auto_push')) {
            return;
        }

        try {
            $items = $products instanceof Product ? collect([$products]) : collect($products);

            if ($items->isEmpty()) {
                return;
            }

            $service = app(ProductPushService::class)->withTimeout(self::HOOK_TIMEOUT_SECONDS);
            $budget = (float) config('services.accountant_sync.item_hook_budget_seconds', self::HOOK_TIME_BUDGET_SECONDS);
            $deadline = microtime(true) + $budget;
            $skipped = [];

            // Hạ lô xuống trần của kế toán nếu trần đó thấp hơn: vượt trần là 422 cho CẢ lô
            // — rớt sạch chứ không rớt bớt dòng, và hook thì nuốt lỗi nên không ai thấy gì.
            $chunkSize = min(self::HOOK_PUSH_CHUNK, $service->maxRowsPerRequest());

            foreach ($items->chunk($chunkSize) as $chunk) {
                if (microtime(true) > $deadline) {
                    // `continue` chứ không `break`: vòng lặp chạy nốt để GOM ĐỦ danh sách mã
                    // chưa gửi cho dòng log bên dưới. Không gửi thêm request nào.
                    $skipped = array_merge($skipped, $chunk->pluck('code')->map(strval(...))->all());

                    continue;
                }

                if ($forceDeactivate) {
                    $service->pushDeactivations($chunk);

                    continue;
                }

                [$onSale, $stopped] = $chunk->partition(
                    static fn (Product $product): bool => (bool) $product->is_active,
                );

                if ($onSale->isNotEmpty()) {
                    $service->pushMany($onSale, overwrite: true);
                }

                if ($stopped->isNotEmpty()) {
                    $service->pushDeactivations($stopped);
                }
            }

            if ($skipped !== []) {
                // Kênh `important` (60 ngày) chứ không phải kênh mặc định: hậu quả là "kế
                // toán xuất hoá đơn theo giá cũ", và cái đó lộ ra ở kỳ đối chiếu cuối tháng
                // — quá 14 ngày là log đã xoay mất đúng lúc cần nhất.
                Log::channel('important')->warning('[AccountantSync] Hook hết ngân sách thời gian — CÒN sản phẩm chưa đẩy sang kế toán.', [
                    'budget_seconds' => $budget,
                    'force_deactivate' => $forceDeactivate,
                    'skipped_count' => count($skipped),
                    'skipped_codes' => array_slice($skipped, 0, 100),
                    'skipped_codes_truncated' => count($skipped) > 100,
                    'recovery' => 'Chạy `php artisan product:push-accountant` (không cờ) đọc bảng xem trước, rồi `--apply` để đẩy nốt.',
                ]);
            }
        } catch (Throwable $exception) {
            Log::error('[AccountantSync] Hook đẩy sản phẩm sang kế toán hỏng — BỎ QUA, dữ liệu bên in ảnh đã lưu xong.', [
                'force_deactivate' => $forceDeactivate,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * NÚT "Đồng bộ kế toán" trên màn Sản phẩm — đẩy CẢ DANH MỤC sang kế toán một lượt.
     *
     * Cùng tập sản phẩm và cùng luật với lệnh `product:push-accountant` (cả hai gọi
     * `ProductPushService::pushableQuery()`), nên bấm nút hay chờ cron đều ra một kết quả.
     *
     * CHẠY ĐỒNG BỘ, không đẩy vào queue — dù repo có worker sống. Lý do giống nút bên Khách
     * hàng: nút phải hiện được DANH SÁCH MÃ BỊ GHI ĐÈ và DANH SÁCH MÃ BỊ TẮT ngay lúc bấm;
     * đẩy vào queue thì chỉ trả lời được "đã nhận" và hai danh sách đó không bao giờ tới màn
     * hình.
     *
     * Hai lưới an toàn cho trần `request_terminate_timeout = 100` của PHP-FPM:
     *   1. `withTimeout(15)` thay vì 30 mặc định — một lô treo không nuốt hết ngân sách.
     *   2. `SYNC_TIME_BUDGET_SECONDS` — quá giờ thì DỪNG và báo phần đã làm.
     *
     * 🚨 HAI PHA, VÀ PHA HAI KHÔNG BAO GIỜ ĐI CHUNG VỚI PHA MỘT.
     *   Pha ĐẨY: chia lô `SYNC_CHUNK`, `overwrite = true`, KHÔNG mang `deactivate_missing`.
     *   Pha QUÉT: đúng MỘT lượt `sweepMissing()` mang cả 2.177 mã đang bán và cờ
     *       `deactivate_missing = true`.
     * Bên kế toán so "mã thừa" với chính danh sách trong payload, nên gửi cờ đó kèm một lô
     * 200 dòng là ra lệnh tắt 1.977 mã còn lại — trong đó `AP60904K-VB` đang nằm trên 247
     * dòng hoá đơn với dòng gần nhất là hôm nay. `ProductPushService::pushMany()` có chốt
     * đếm chặn việc này, nhưng chốt là lưới an toàn chứ không phải giấy phép viết ẩu.
     *
     * Pha QUÉT bị BỎ khi pha ĐẨY dừng sớm hoặc có lô hỏng: danh sách mã còn bán vẫn đầy đủ
     * (nó đọc lại từ DB), nhưng đường truyền đang chập chờn thì tắt hàng loạt là việc cuối
     * cùng nên làm. Fail-safe về phía KHÔNG LÀM GÌ.
     *
     * 🚨 FORWARD ĐỦ, ĐỪNG VỨT BỚT — modal chi tiết bên admin đọc thẳng từ đây, và giữ đúng
     * hình dạng của nút Khách hàng để frontend chỉ phải đổi URL:
     *
     *   total, sent, stopped_early, swept   cỡ lượt chạy, có dừng giữa chừng, có quét mã thừa
     *   created[], updated[]                mã, dạng chuỗi
     *   unchanged                           SỐ ĐẾM
     *   overwritten[]                       ['code', 'changes' => [cột => ['from','to']], 'fields', 'old', 'new']
     *   filled[]                            ['code', 'fields' => [...]] — ô ĐANG TRỐNG được điền thêm
     *   restored[]                          ['code', 'name', 'deleted_at'] — mặt hàng xoá mềm sống lại
     *   deactivated[]                       ['code', 'name', 'reason'] — mã bị TẮT ở pha quét
     *   errors[]                            ['code', 'message'] — dòng bị TỪ CHỐI
     *
     * `deactivated` là nhóm quan trọng nhất của cả màn hình này: nó là danh sách thứ mà một
     * cú bấm vừa lấy ra khỏi ô chọn của kế toán. Không forward thì người bấm thấy "đã đồng
     * bộ" và không bao giờ biết 144 mã vừa bị tắt.
     */
    public function syncAllToAccountant(Request $request): JsonResponse
    {
        $service = app(ProductPushService::class)->withTimeout(self::SYNC_TIMEOUT_SECONDS);

        if ($service->resolveEndpoint() === null || (string) config('services.accountant_sync.token') === '') {
            return $this->apiResponse(false, 'Chưa cấu hình đường đồng bộ sang kế toán (endpoint / token).');
        }

        $query = $service->pushableQuery();
        $total = (clone $query)->count();

        if ($total === 0) {
            return $this->apiResponse(true, 'Không có sản phẩm đang bán nào để đồng bộ.');
        }

        $created = [];
        $updated = [];
        $overwritten = [];
        $filled = [];
        $restored = [];
        $deactivated = [];
        $unchanged = 0;
        $errors = [];
        $sent = 0;
        $stoppedEarly = false;
        $failedBatch = false;
        $deadline = microtime(true) + self::SYNC_TIME_BUDGET_SECONDS;

        // Cùng lý do với đường hook: trần của kế toán thắng hằng ở đây, vì vượt trần là 422
        // cho cả lô và người bấm nhận về một lượt "thất bại" mà không hiểu vì sao.
        $chunkSize = min(self::SYNC_CHUNK, $service->maxRowsPerRequest());

        foreach ($query->lazyById($chunkSize)->chunk($chunkSize) as $batch) {
            if (microtime(true) > $deadline) {
                $stoppedEarly = true;
                break;
            }

            // `overwrite: true` — CHÍNH LÀ ý nghĩa của nút này. Nút nằm sau quyền
            // `admin.permission:update-product` và người bấm biết mình đang đồng bộ cả danh
            // mục. `deactivate_missing` thì KHÔNG: xem docblock, pha quét đứng riêng.
            $result = $service->pushMany($batch, overwrite: true);

            if (! $result['status']) {
                // 🚨 KHÔNG cộng `$sent` ở nhánh này — cả lô này chưa hề vào sổ kế toán, và
                // chính chỗ `sent` lệch `total` là thứ modal dùng để bật cảnh báo "còn N sản
                // phẩm chưa được gửi". Cộng vào cho tròn số là xoá mất cảnh báo đó.
                $failedBatch = true;
                $errors[] = [
                    'code' => '*',
                    'message' => sprintf(
                        'Cả lô %d sản phẩm KHÔNG gửi được sang kế toán: %s',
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
            // `count()` một chuỗi là TypeError ⇒ 500 cho cả lượt bấm, chỉ vì kế toán trả
            // `"unchanged": ""`. Cùng lý do với `detailRowsFrom()` ở các dòng trên.
            $unchangedRows = $result['data']['unchanged'] ?? [];
            $unchanged += is_array($unchangedRows) ? count($unchangedRows) : 0;
            $errors = array_merge($errors, $service->detailRowsFrom($result['data'], 'errors'));
            $sent += $batch->count();
        }

        $swept = false;

        if (! $stoppedEarly && ! $failedBatch && microtime(true) <= $deadline) {
            $sweep = $service->withTimeout(self::SYNC_SWEEP_TIMEOUT_SECONDS)->sweepMissing();

            if ($sweep['status']) {
                $swept = true;
                $deactivated = $service->detailRowsFrom($sweep['data'], 'deactivated');
                $errors = array_merge($errors, $service->detailRowsFrom($sweep['data'], 'errors'));
            } else {
                $errors[] = [
                    'code' => '*',
                    'message' => 'Đã đẩy xong danh mục nhưng KHÔNG quét được mã thừa (mã chết bên kế toán vẫn còn trong ô chọn): '.$sweep['message'],
                ];
            }
        }

        // "Cập nhật N" là cách nói SAI ở chỗ này: kế toán đếm vào `updated` cả dòng bị GHI ĐÈ
        // lẫn dòng chỉ được ĐIỀN vào ô đang trống, mà hai việc đó khác nhau một trời vực — một
        // cái thay giá bán đang có, một cái không đụng gì tới nó. Hai con số đếm MẶT HÀNG, và
        // một mặt hàng có thể nằm ở CẢ HAI nhóm (đè giá, đồng thời điền nhóm vật tư đang
        // trống) — nên đừng "sửa" thành phép cộng phải bằng số dòng cập nhật.
        $message = sprintf(
            'Đã đồng bộ %d sản phẩm: ghi đè %d, điền thêm %d, tạo mới %d, giữ nguyên %d, TỪ CHỐI %d.',
            $sent, count($overwritten), count($filled), count($created), $unchanged, count($errors),
        );

        if ($deactivated !== []) {
            // Thứ duy nhất trong lượt này LẤY BỚT khả năng chọn của kế toán — nói ngay ở dòng
            // tóm tắt, đừng giấu trong danh sách.
            $message .= ' TẮT '.count($deactivated).' mã không còn bán.';
        }

        if ($restored !== []) {
            $message .= ' Khôi phục '.count($restored).' mặt hàng kế toán đã xoá.';
        }

        if (! $swept) {
            $message .= ' CHƯA quét mã thừa.';
        }

        if ($stoppedEarly) {
            // KHÔNG hứa "bấm lại để chạy tiếp": endpoint này không có con trỏ, mỗi lượt bấm
            // đều `pushableQuery()` lại từ đầu theo `orderBy('id')`. Bấm lại chỉ gửi lại đúng
            // phần vừa gửi rồi hết giờ ở cùng một chỗ.
            $message .= sprintf(
                ' DỪNG SỚM ở %d/%d sản phẩm do quá %ds — phần còn lại CHƯA gửi. Lượt bấm sau chạy lại TỪ ĐẦU, nên phần tồn hãy chạy bằng lệnh `product:push-accountant --apply`.',
                $sent, $total, self::SYNC_TIME_BUDGET_SECONDS,
            );
        }

        // Ai bấm, lúc nào, đè lên cái gì, tắt mất cái gì. Đây là thao tác sửa danh mục kế toán
        // bằng MỘT cú bấm và không có nút hoàn tác.
        //
        // 🚨 Kênh `important` (giữ 60 NGÀY) chứ không phải kênh mặc định (`daily`, 14 ngày):
        // kế toán phát hiện "mã hàng biến mất khỏi ô chọn" vào kỳ đối chiếu cuối tháng — quá
        // 14 ngày là log đã xoay mất đúng lúc cần nhất. Mức `warning` vì một người vừa sửa
        // hàng nghìn dòng danh mục sổ kế toán bằng một cú bấm.
        Log::channel('important')->warning('[AccountantSync] Đồng bộ danh mục sản phẩm THỦ CÔNG từ màn admin.', [
            'actor_id' => $request->user()?->id,
            'actor_name' => $request->user()?->name,
            'total' => $total,
            'sent' => $sent,
            'created' => $created,
            'updated' => $updated,
            'overwritten' => $overwritten,
            'filled' => $filled,
            'restored' => $restored,
            'deactivated' => $deactivated,
            'unchanged' => $unchanged,
            'errors' => $errors,
            'stopped_early' => $stoppedEarly,
            'swept' => $swept,
        ]);

        return $this->apiResponse($errors === [], $message, [
            'total' => $total,
            'sent' => $sent,
            'stopped_early' => $stoppedEarly,
            'swept' => $swept,
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            // Khoá `changes` (`{cột: {from, to}}`) phải đi nguyên vẹn tới đây. Làm phẳng thành
            // `{old, new}` là modal chỉ nói được "đã đổi tên" trong khi lượt đó vừa thay cả
            // giá bán lẫn nhóm vật tư.
            'overwritten' => $overwritten,
            'filled' => $filled,
            'restored' => $restored,
            'deactivated' => $deactivated,
            'errors' => $errors,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        return [
            'code' => strtoupper(trim((string) $request->input('code'))),
            'name' => $request->input('name'),
            'product_category_id' => (int) $request->input('product_category_id'),
            'face_type_id' => (int) $request->input('face_type_id'),
            'frame_group_id' => (int) $request->input('frame_group_id'),
            'frame_type_id' => (int) $request->input('frame_type_id'),
            'width_cm' => (int) $request->input('width_cm'),
            'height_cm' => (int) $request->input('height_cm'),
            'price' => (int) $request->input('price'),
            'quantity' => (int) $request->input('quantity'),
            'display_sizes' => $this->normalizeDisplaySizes(
                $request->input('display_sizes'),
                (int) $request->input('width_cm'),
                (int) $request->input('height_cm'),
                (int) $request->input('quantity'),
                (int) $request->input('extra_image_price'),
            ),
            'extra_image_price' => (int) $request->input('extra_image_price'),
            'color_name' => $request->filled('color_name') ? trim((string) $request->input('color_name')) : null,
            'size_summary' => $request->filled('size_summary') ? trim((string) $request->input('size_summary')) : null,
            ...($request->has('image') ? ['image' => $request->filled('image') ? trim((string) $request->input('image')) : null] : []),
            'orientation' => $request->filled('orientation') ? trim((string) $request->input('orientation')) : null,
            'description' => $request->input('description'),
            'is_active' => $request->boolean('is_active', true),
        ];
    }

    /**
     * @return array<int, array{width_cm: int, height_cm: int, quantity: int, extra_image_price: ?int}>
     */
    private function normalizeDisplaySizes(mixed $input, int $fallbackWidth, int $fallbackHeight, int $fallbackQuantity, int $fallbackExtraImagePrice): array
    {
        $sizes = collect(is_array($input) ? $input : [])
            ->map(function ($item) {
                if (! is_array($item)) {
                    return null;
                }

                $width = (int) ($item['width_cm'] ?? 0);
                $height = (int) ($item['height_cm'] ?? 0);
                $quantity = (int) ($item['quantity'] ?? 0);
                $extraImagePrice = isset($item['extra_image_price']) && $item['extra_image_price'] !== ''
                    ? (int) $item['extra_image_price']
                    : null;

                if ($width < 1 || $height < 1 || $quantity < 1) {
                    return null;
                }

                return [
                    'width_cm' => $width,
                    'height_cm' => $height,
                    'quantity' => $quantity,
                    'extra_image_price' => $extraImagePrice,
                ];
            })
            ->filter()
            ->values();

        if ($sizes->isEmpty() && $fallbackWidth > 0 && $fallbackHeight > 0 && $fallbackQuantity > 0) {
            $sizes = collect([[
                'width_cm' => $fallbackWidth,
                'height_cm' => $fallbackHeight,
                'quantity' => $fallbackQuantity,
                'extra_image_price' => $fallbackExtraImagePrice,
            ]]);
        }

        return $sizes->all();
    }

    private function makeDuplicateValue(
        string $value,
        string $column,
        int $maxLength,
        string $firstSuffix,
        ?string $nextSuffixFormat = null
    ): string {
        $baseValue = trim($value);
        $baseValue = $baseValue !== '' ? $baseValue : 'PRODUCT';
        $counter = 1;

        do {
            $counterSuffix = $counter === 1
                ? $firstSuffix
                : ($nextSuffixFormat ? sprintf($nextSuffixFormat, $counter) : $firstSuffix.'-'.$counter);
            $candidate = mb_substr($baseValue, 0, max(1, $maxLength - mb_strlen($counterSuffix))).$counterSuffix;
            $exists = Product::query()->where($column, $candidate)->exists();
            $counter++;
        } while ($exists);

        return $candidate;
    }
}
