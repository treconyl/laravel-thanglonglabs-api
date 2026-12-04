<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Product\ProductCollection;
use App\Http\Resources\Product\ProductResource;
use App\Models\Product;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);

        $query = Product::query()
            ->with(['category', 'faceType', 'frameGroup', 'frameType'])
            ->where('is_active', true)
            ->keywords(urldecode((string) $request->input('keywords')))
            ->orderBy('name');

        if ($request->filled('category_id')) {
            $query->where('product_category_id', (int) $request->input('category_id'));
        }

        if ($request->filled('frame_group_id')) {
            $query->where('frame_group_id', (int) $request->input('frame_group_id'));
        }

        if ($request->filled('category_code')) {
            $categoryCode = strtoupper(trim((string) $request->input('category_code')));
            $query->whereHas('category', fn ($builder) => $builder->where('code', $categoryCode));
        }

        $data = $query->paginate($perPage, ['*'], 'page', $page);

        return ProductCollection::collection($data);
    }

    public function show($id): JsonResponse
    {
        try {
            $data = Product::query()
                ->with(['category', 'faceType', 'frameGroup', 'frameType'])
                ->where('is_active', true)
                ->findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new ProductResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }
}
