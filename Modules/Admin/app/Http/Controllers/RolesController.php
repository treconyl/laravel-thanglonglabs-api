<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Roles\RolesCollection;
use App\Http\Resources\Roles\RolesResource;
use App\Models\Role;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Http\Requests\Roles\StoreRoleRequest;
use Modules\Admin\Http\Requests\Roles\UpdateRoleRequest;
use Throwable;

class RolesController extends Controller
{
    public function index(Request $request)
    {
        if ($request->ids) {
            return $this->action($request->all(), Role::class);
        }

        $perPage = (int) ($request->per_page ?? 20);
        $page = (int) ($request->page ?? 1);

        $resource = Role::keywords($request->keywords)
            ->orderBy('id', 'DESC')
            ->paginate($perPage, ['*'], 'page', $page);

        return RolesCollection::collection($resource);
    }

    public function show($id): JsonResponse
    {
        try {
            $resource = Role::with('permissions')->findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new RolesResource($resource));
        } catch (ModelNotFoundException) {
            return $this->apiResponse(false, 'Không tìm thấy');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    public function store(StoreRoleRequest $request): JsonResponse
    {
        try {
            $resource = DB::transaction(function () use ($request) {
                $role = Role::create([
                    'name' => $request->name,
                    'description' => $request->description,
                ]);
                $role->permissions()->sync($request->input('permission_ids', []));

                return $role->load('permissions');
            });

            return $this->apiResponse(true, 'Tạo thành công', new RolesResource($resource));
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Tạo thất bại: '.$e->getMessage());
        }
    }

    public function update(UpdateRoleRequest $request, $id): JsonResponse
    {
        try {
            $resource = DB::transaction(function () use ($request, $id) {
                $role = Role::findOrFail($id);
                $role->update([
                    'name' => $request->name,
                    'description' => $request->description,
                ]);
                $role->permissions()->sync($request->input('permission_ids', []));

                return $role->fresh()->load('permissions');
            });

            return $this->apiResponse(true, 'Cập nhật thành công', new RolesResource($resource));
        } catch (ModelNotFoundException) {
            return $this->apiResponse(false, 'Không tìm thấy vai trò');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$e->getMessage());
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $resource = Role::findOrFail($id);
            $resource->permissions()->detach();
            $resource->delete();

            return $this->apiResponse(true, 'Xóa thành công');
        } catch (ModelNotFoundException) {
            return $this->apiResponse(false, 'Không tìm thấy vai trò');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Xóa thất bại: '.$e->getMessage());
        }
    }
}
