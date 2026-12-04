<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Lookup\LookupOptionCollection;
use App\Http\Resources\Lookup\LookupOptionResource;
use App\Models\FrameType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Admin\Http\Requests\FrameType\FrameTypeStoreRequest;
use Modules\Admin\Http\Requests\FrameType\FrameTypeUpdateRequest;
use Throwable;

class FrameTypeController extends Controller
{
    public function index(Request $request)
    {
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);

        $query = FrameType::query()
            ->keywords(urldecode((string) $request->input('keywords')))
            ->orderBy('id', 'DESC');

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $data = $query->paginate($perPage, ['*'], 'page', $page);

        return LookupOptionCollection::collection($data);
    }

    public function show($id): JsonResponse
    {
        try {
            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new LookupOptionResource(FrameType::query()->findOrFail($id)));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    public function store(FrameTypeStoreRequest $request): JsonResponse
    {
        try {
            $data = FrameType::query()->create([
                'code' => strtoupper(trim((string) $request->input('code'))),
                'name' => $request->input('name'),
                'image' => $request->input('image'),
                'is_active' => $request->boolean('is_active', true),
            ]);

            return $this->apiResponse(true, 'Tạo thành công', new LookupOptionResource($data));
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    public function update(FrameTypeUpdateRequest $request, $id): JsonResponse
    {
        try {
            $data = FrameType::query()->findOrFail($id);
            $data->update([
                'code' => strtoupper(trim((string) $request->input('code'))),
                'name' => $request->input('name'),
                'image' => $request->input('image'),
                'is_active' => $request->boolean('is_active', true),
            ]);

            return $this->apiResponse(true, 'Cập nhật thành công', new LookupOptionResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $data = FrameType::query()->findOrFail($id);
            $data->delete();

            return $this->apiResponse(true, 'Xóa thành công');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xóa thất bại: '.$exception->getMessage());
        }
    }
}
