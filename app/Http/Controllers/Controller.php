<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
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
}
