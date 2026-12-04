<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerDiscount\CustomerProductDiscountResource;
use App\Models\CustomerProductDiscount;
use App\Models\Product;
use App\Models\User;
use App\Services\CustomerDiscount\ExportDiscountWorkbookService;
use App\Services\CustomerDiscount\ImportDiscountWorkbookService;
use App\Support\Xlsx\Exceptions\XlsxWorkbookException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Http\Requests\Discount\DiscountImportRequest;
use Modules\Admin\Http\Requests\Discount\DiscountStoreRequest;
use Modules\Admin\Http\Requests\Discount\DiscountUpdateRequest;
use Throwable;

class DiscountController extends Controller
{
    public function __construct(
        private readonly ExportDiscountWorkbookService $exportDiscountWorkbook,
        private readonly ImportDiscountWorkbookService $importDiscountWorkbook
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);
        $keywords = trim(urldecode((string) $request->input('keywords')));

        $query = CustomerProductDiscount::query()
            ->with(['user:id,name,phone,shop_name', 'product:id,code,name,price'])
            ->orderByDesc('id');

        if ($keywords !== '') {
            $query->where(function ($outer) use ($keywords) {
                $outer->whereHas('user', function ($inner) use ($keywords) {
                    $inner->where('name', 'LIKE', "%{$keywords}%")
                        ->orWhere('phone', 'LIKE', "%{$keywords}%")
                        ->orWhere('shop_name', 'LIKE', "%{$keywords}%");
                })->orWhereHas('product', function ($inner) use ($keywords) {
                    $inner->where('code', 'LIKE', "%{$keywords}%")
                        ->orWhere('name', 'LIKE', "%{$keywords}%");
                });
            });
        }

        if ($request->filled('discount_type')) {
            $query->where('discount_type', $request->input('discount_type'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        $data = $query->paginate($perPage, ['*'], 'page', $page);

        return CustomerProductDiscountResource::collection($data);
    }

    public function store(DiscountStoreRequest $request): JsonResponse
    {
        try {
            DB::beginTransaction();

            $discount = CustomerProductDiscount::create([
                'user_id' => $request->integer('user_id'),
                'product_id' => $request->integer('product_id'),
                'discount_type' => $request->input('discount_type'),
                'discount_value' => $request->integer('discount_value'),
                'note' => $request->input('note'),
            ]);

            DB::commit();

            $discount->load(['user:id,name,phone,shop_name', 'product:id,code,name,price']);

            return $this->apiResponse(true, 'Tạo chiết khấu thành công', new CustomerProductDiscountResource($discount));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo chiết khấu thất bại: '.$exception->getMessage());
        }
    }

    public function update(DiscountUpdateRequest $request, $discountId): JsonResponse
    {
        $discount = CustomerProductDiscount::findOrFail($discountId);

        try {
            DB::beginTransaction();

            $discount->update([
                'discount_type' => $request->input('discount_type'),
                'discount_value' => $request->integer('discount_value'),
                'note' => $request->input('note'),
            ]);

            DB::commit();

            $discount->load(['user:id,name,phone,shop_name', 'product:id,code,name,price']);

            return $this->apiResponse(true, 'Cập nhật chiết khấu thành công', new CustomerProductDiscountResource($discount));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật chiết khấu thất bại: '.$exception->getMessage());
        }
    }

    public function destroy($discountId): JsonResponse
    {
        $discount = CustomerProductDiscount::findOrFail($discountId);

        $discount->delete();

        return $this->apiResponse(true, 'Đã xóa chiết khấu');
    }

    public function export(Request $request)
    {
        $query = CustomerProductDiscount::query()
            ->with(['user:id,phone', 'product:id,code'])
            ->orderByDesc('id');

        $keywords = trim(urldecode((string) $request->input('keywords')));
        if ($keywords !== '') {
            $query->where(function ($outer) use ($keywords) {
                $outer->whereHas('user', function ($inner) use ($keywords) {
                    $inner->where('name', 'LIKE', "%{$keywords}%")
                        ->orWhere('phone', 'LIKE', "%{$keywords}%")
                        ->orWhere('shop_name', 'LIKE', "%{$keywords}%");
                })->orWhereHas('product', function ($inner) use ($keywords) {
                    $inner->where('code', 'LIKE', "%{$keywords}%")
                        ->orWhere('name', 'LIKE', "%{$keywords}%");
                });
            });
        }

        if ($request->filled('ids')) {
            $ids = collect(explode(',', (string) $request->input('ids')))
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->values();
            $query->whereIn('id', $ids);
        }

        try {
            $filePath = $this->exportDiscountWorkbook->createExportFile($query->get());
        } catch (XlsxWorkbookException $exception) {
            return $this->apiResponse(false, 'Xuất Excel thất bại: '.$exception->getMessage());
        }

        return response()->download(
            $filePath,
            'chiet-khau-export-'.now()->format('Ymd-His').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend(true);
    }

    public function importTemplate()
    {
        try {
            $filePath = $this->exportDiscountWorkbook->createTemplateFile();
        } catch (XlsxWorkbookException $exception) {
            return $this->apiResponse(false, 'Tạo file mẫu thất bại: '.$exception->getMessage());
        }

        return response()->download(
            $filePath,
            'chiet-khau-import-template.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend(true);
    }

    public function import(DiscountImportRequest $request): JsonResponse
    {
        DB::beginTransaction();

        try {
            $rows = $this->importDiscountWorkbook->parse($request->file('file'));

            $phones = collect($rows)->pluck('phone')->unique()->values();
            $codes = collect($rows)->pluck('product_code')->unique()->values();

            $users = User::query()
                ->where('is_staff', User::IS_USER)
                ->whereIn('phone', $phones)
                ->get(['id', 'phone'])
                ->keyBy('phone');

            $products = Product::query()
                ->whereIn('code', $codes)
                ->get(['id', 'code'])
                ->keyBy('code');

            $errors = [];
            $resolved = [];

            foreach ($rows as $row) {
                $user = $users->get($row['phone']);
                if ($user === null) {
                    $errors[] = "Dòng {$row['row']}: không tìm thấy khách hàng với SĐT {$row['phone']}.";

                    continue;
                }

                $product = $products->get($row['product_code']);
                if ($product === null) {
                    $errors[] = "Dòng {$row['row']}: không tìm thấy sản phẩm với mã {$row['product_code']}.";

                    continue;
                }

                $resolved[] = [
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'discount_type' => $row['discount_type'],
                    'discount_value' => $row['discount_value'],
                    'note' => $row['note'],
                ];
            }

            if ($errors !== []) {
                DB::rollBack();

                return $this->apiResponse(false, 'File import chưa đúng dữ liệu.', [
                    'errors' => $errors,
                ]);
            }

            $created = 0;
            $updated = 0;

            foreach ($resolved as $payload) {
                $discount = CustomerProductDiscount::updateOrCreate(
                    ['user_id' => $payload['user_id'], 'product_id' => $payload['product_id']],
                    [
                        'discount_type' => $payload['discount_type'],
                        'discount_value' => $payload['discount_value'],
                        'note' => $payload['note'],
                    ]
                );

                if ($discount->wasRecentlyCreated) {
                    $created++;
                } else {
                    $updated++;
                }
            }

            DB::commit();

            return $this->apiResponse(true, "Import thành công: thêm mới {$created}, cập nhật {$updated}.", [
                'created' => $created,
                'updated' => $updated,
                'total' => count($resolved),
            ]);
        } catch (XlsxWorkbookException $exception) {
            // Bắt class CHA: `DiscountWorkbookException` (file sai cấu trúc/dữ liệu) kế thừa nó,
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
}
