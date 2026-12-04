<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Permission\PermissionCollection;
use App\Http\Resources\Permission\PermissionResource;
use App\Models\Permission;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Admin\Http\Requests\Permissions\StorePermissionRequest;
use Modules\Admin\Http\Requests\Permissions\UpdatePermissionRequest;
use Throwable;

class PermissionsController extends Controller
{
    public function index(Request $request)
    {
        $perPage = (int) ($request->per_page ?? 50);
        $page = (int) ($request->page ?? 1);

        $resource = Permission::query()
            ->when($request->keywords, function ($q, $keywords) {
                $q->whereLike('name', "%{$keywords}%")
                    ->orWhereLike('key', "%{$keywords}%");
            })
            ->orderBy('id', 'DESC')
            ->paginate($perPage, ['*'], 'page', $page);

        return PermissionCollection::collection($resource);
    }

    public function show($id): JsonResponse
    {
        try {
            $resource = Permission::findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new PermissionResource($resource));
        } catch (ModelNotFoundException) {
            return $this->apiResponse(false, 'Không tìm thấy');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Error: '.$e->getMessage());
        }
    }

    public function store(StorePermissionRequest $request): JsonResponse
    {
        try {
            $resource = Permission::create($request->validated());

            return $this->apiResponse(true, 'Tạo thành công', new PermissionResource($resource));
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Tạo thất bại: '.$e->getMessage());
        }
    }

    public function update(UpdatePermissionRequest $request, $id): JsonResponse
    {
        try {
            $permission = Permission::findOrFail($id);
            $permission->update($request->validated());

            return $this->apiResponse(true, 'Cập nhật thành công', new PermissionResource($permission));
        } catch (ModelNotFoundException) {
            return $this->apiResponse(false, 'Không tìm thấy quyền');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$e->getMessage());
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $permission = Permission::findOrFail($id);
            $permission->delete();

            return $this->apiResponse(true, 'Xóa thành công');
        } catch (ModelNotFoundException) {
            return $this->apiResponse(false, 'Không tìm thấy quyền');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Xóa thất bại: '.$e->getMessage());
        }
    }
}
