<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductCategory\ProductCategoryCollection;
use App\Http\Resources\ProductCategory\ProductCategoryResource;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class ProductCategoryController extends Controller
{
    public function index(Request $request)
    {
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);

        $data = ProductCategory::query()
            ->withCount(['products' => fn ($query) => $query->where('is_active', true)])
            ->where('is_active', true)
            ->keywords(urldecode((string) $request->input('keywords')))
            ->orderBy('name')
            ->paginate($perPage, ['*'], 'page', $page);

        return ProductCategoryCollection::collection($data);
    }

    public function show($id): JsonResponse
    {
        try {
            $data = ProductCategory::query()
                ->withCount(['products' => fn ($query) => $query->where('is_active', true)])
                ->where('is_active', true)
                ->findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new ProductCategoryResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }
}
