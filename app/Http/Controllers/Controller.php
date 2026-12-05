<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

class Controller extends \Illuminate\Routing\Controller
{
    use AuthorizesRequests, ValidatesRequests;

    public const UNAUTHENTICATED_MESSAGE = 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.';

    public function apiResponse($status = true, $message = 'Thành công', $result = [], int $httpStatus = 200): JsonResponse
    {
        return response()->json([
            'status' => $status,
            'message' => $message,
            'result' => $result,
        ], $httpStatus);
    }

    /**
     * Bulk `?ids=1,2&action=delete|status`. Pass `$ownerId` on customer routes so a caller can only touch its own rows.
     */
    public function action($params, string $table, ?int $ownerId = null): JsonResponse
    {
        Validator::make($params, [
            'ids' => 'required|string',
            'action' => 'required|in:delete,status',
            'status' => 'required_if:action,status|string',
        ], [
            'action.required' => 'Thiếu thao tác hàng loạt.',
            'action.in' => 'Thao tác hàng loạt không hợp lệ.',
            'status.required_if' => 'Thiếu trạng thái cần cập nhật.',
        ])->validate();

        DB::beginTransaction();
        try {
            $rows = $table::query()
                ->whereIn('id', explode(',', $params['ids']))
                ->when($ownerId !== null, fn ($query) => $query->where('user_id', $ownerId))
                ->get();

            if ($params['action'] == 'delete') {
                $rows->each->delete();
            }
            if ($params['action'] == 'status') {
                $rows->each->update([
                    'status' => $params['status'],
                ]);
            }

            DB::commit();

            return $this->apiResponse(true, 'Thành công');
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, $exception->getMessage());
        }
    }

    /**
     * Only a super-admin may grant the super-admin role or change / delete a super-admin account; otherwise any
     * holder of the user keys could take over the top account.
     */
    protected function denySuperAdminEscalation(Request $request, ?User $target = null): ?JsonResponse
    {
        if ($request->user()->isSuperAdmin()) {
            return null;
        }

        // Resolve the role the way store/update do, so a case variant of the name cannot slip past.
        $grantsSuperAdmin = $request->filled('role') && Role::where('name', $request->input('role'))->value('name') === User::ROLE_SUPER_ADMIN;

        if ($grantsSuperAdmin || $target?->isSuperAdmin()) {
            return $this->apiResponse(false, 'Chỉ Quản trị hệ thống (super-admin) mới được thao tác với tài khoản super-admin.', null, 403);
        }

        return null;
    }
}
