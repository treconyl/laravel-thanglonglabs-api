<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductCategory\ProductCategoryCollection;
use App\Http\Resources\ProductCategory\ProductCategoryResource;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Admin\Http\Requests\ProductCategory\ProductCategoryStoreRequest;
use Modules\Admin\Http\Requests\ProductCategory\ProductCategoryUpdateRequest;
use Throwable;

class ProductCategoryController extends Controller
{
    public function index(Request $request)
    {
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);

        $query = ProductCategory::query()
            ->withCount('products')
            ->keywords(urldecode((string) $request->input('keywords')))
            ->orderBy('id', 'DESC');

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $data = $query->paginate($perPage, ['*'], 'page', $page);

        return ProductCategoryCollection::collection($data);
    }

    public function show($id): JsonResponse
    {
        try {
            $data = ProductCategory::query()->withCount('products')->findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new ProductCategoryResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    public function store(ProductCategoryStoreRequest $request): JsonResponse
    {
        try {
            $data = ProductCategory::query()->create([
                'code' => strtoupper(trim((string) $request->input('code'))),
                'name' => $request->input('name'),
                'is_active' => $request->boolean('is_active', true),
            ]);

            return $this->apiResponse(true, 'Tạo thành công', new ProductCategoryResource($data));
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    public function update(ProductCategoryUpdateRequest $request, $id): JsonResponse
    {
        try {
            $data = ProductCategory::query()->findOrFail($id);
            $data->update([
                'code' => strtoupper(trim((string) $request->input('code'))),
                'name' => $request->input('name'),
                'is_active' => $request->boolean('is_active', true),
            ]);

            return $this->apiResponse(true, 'Cập nhật thành công', new ProductCategoryResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $data = ProductCategory::query()->findOrFail($id);
            $data->delete();

            return $this->apiResponse(true, 'Xóa thành công');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xóa thất bại: '.$exception->getMessage());
        }
    }
}
