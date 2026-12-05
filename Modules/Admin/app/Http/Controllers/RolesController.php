<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Roles\RolesCollection;
use App\Http\Resources\Roles\RolesResource;
use App\Models\Role;
use App\Models\User;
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
            // This GET also bulk-deletes / re-statuses roles, so it needs the write key the route cannot demand.
            if (! $request->user()->isSuperAdmin() && ! $request->user()->hasPermission('update-user')) {
                return $this->apiResponse(false, 'Bạn không có quyền thực hiện thao tác này (yêu cầu quyền "update-user").', null, 403);
            }

            return $this->denySuperAdminRole($request, explode(',', (string) $request->ids))
                ?? $this->action($request->all(), Role::class);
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
        if ($denied = $this->denySuperAdminRole($request, [$id])) {
            return $denied;
        }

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

    public function destroy(Request $request, $id): JsonResponse
    {
        if ($denied = $this->denySuperAdminRole($request, [$id])) {
            return $denied;
        }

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

    /** Only a super-admin may rename, re-permission or delete the super-admin role. */
    private function denySuperAdminRole(Request $request, array $roleIds): ?JsonResponse
    {
        if ($request->user()->isSuperAdmin() || ! Role::whereIn('id', $roleIds)->where('name', User::ROLE_SUPER_ADMIN)->exists()) {
            return null;
        }

        return $this->apiResponse(false, 'Chỉ Quản trị hệ thống (super-admin) mới được sửa hoặc xoá vai trò super-admin.', null, 403);
    }
}
