<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\User\UserCollection;
use App\Http\Resources\User\UserResource;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Admin\Http\Requests\Admin\CreateAdminRequest;
use Modules\Admin\Http\Requests\Admin\UpdateAdminRequest;
use Throwable;

class AdminController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $per_page = $request->per_page ?? 12;
        $page = $request->page ?? 1;

        // `with('roles')` là bắt buộc: UserCollection lấy `role`/`role_label` qua
        // whenLoaded(), không eager-load thì key bị bỏ khỏi JSON và FE hiển thị sai vai trò.
        $data = User::with('roles')
            ->where('is_staff', User::IS_STAFF)
            ->keywords(urldecode($request->keywords))
            ->status($request->status)
            ->date($request->start_date, $request->end_date)
            ->orderBy('id', 'DESC')
            ->paginate($per_page, ['*'], 'page', $page);

        return UserCollection::collection($data);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(CreateAdminRequest $request): JsonResponse
    {
        if ($denied = $this->denySuperAdminEscalation($request)) {
            return $denied;
        }

        DB::beginTransaction();

        try {
            $data = User::create([
                'username' => $request->username,
                'name' => $request->name,
                'shop_name' => $request->shop_name,
                'email' => $request->email,
                'is_staff' => User::IS_STAFF,
                'status' => $request->status,
                'image' => $request->image,
                'phone' => $request->phone,
                'gender' => $request->gender,
                'description' => $request->description,
                'password' => Hash::make($request->password),
            ]);
            if ($request->filled('role')) {
                $role = Role::where('name', $request->role)->first();
                if ($role) {
                    $data->roles()->sync([$role->id]);
                }
            }

            DB::commit();

            return $this->apiResponse(true, 'Tạo quản trị viên thành công', $data);
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo quản trị viên thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Show the specified resource.
     */
    public function show($id)
    {
        try {
            $data = User::with('wallet', 'roles')->where('is_staff', User::IS_STAFF)->findOrFail($id);

            return $this->apiResponse(true, 'Lấy thông tin quản trị viên thành công', new UserResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy quản trị viên');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy thông tin quản trị viên: '.$exception->getMessage());
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateAdminRequest $request, $id): JsonResponse
    {
        $user = User::where('is_staff', User::IS_STAFF)->findOrFail($id);

        if ($denied = $this->denySuperAdminEscalation($request, $user)) {
            return $denied;
        }

        DB::beginTransaction();

        try {

            $data = [
                'name' => $request->input('name'),
                'shop_name' => $request->input('shop_name'),
                'status' => $request->input('status'),
                'image' => $request->input('image'),
                'phone' => $request->input('phone'),
                'gender' => $request->input('gender'),
                'description' => $request->input('description'),
            ];

            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->input('password'));
            }

            if ($request->filled('email')) {
                $data['email'] = trim(strtolower($request->input('email')));
            }

            $user->update($data);

            if ($request->filled('role')) {
                $role = Role::where('name', $request->input('role'))->first();
                if ($role) {
                    $user->roles()->sync([$role->id]);
                }
            }

            DB::commit();

            return $this->apiResponse(true, 'Cập nhật quản trị viên thành công', $user);
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật quản trị viên thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, $id)
    {
        $data = User::where('is_staff', User::IS_STAFF)->findOrFail($id);

        if ($denied = $this->denySuperAdminEscalation($request, $data)) {
            return $denied;
        }

        $data->delete();

        return $this->apiResponse(true, 'Xóa quản trị viên thành công');
    }

    /**
     * Show the specified resource.
     */
    public function Me(): JsonResponse
    {
        try {
            $auth = Auth::user();
            // `roles.permissions` là bắt buộc: UserResource chỉ trả `role` + `permissions`
            // khi quan hệ đã eager-load. Load lồng ở đây để tránh lazy-load N+1 khi gộp
            // key quyền của từng role.
            $resource = User::with('roles.permissions')->where('is_staff', User::IS_STAFF)->findOrFail($auth->id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new UserResource($resource));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy thông tin quản trị viên: '.$exception->getMessage());
        }
    }
}
