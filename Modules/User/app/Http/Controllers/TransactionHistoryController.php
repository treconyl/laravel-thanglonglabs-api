<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Wallet\TransactionResource;
use App\Models\Wallet\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TransactionHistoryController extends Controller
{
    /**
     * Wallet transactions of the signed-in shop owner, newest first. Same access rule as the debt statement.
     */
    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        $user = $request->user();

        if (! $user->can_view_finance) {
            return $this->apiResponse(false, 'Chỉ tài khoản chủ cửa hàng mới có quyền xem giao dịch ví.', null, 403);
        }

        return TransactionResource::collection(Transaction::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->input('per_page', 20), 1), 100)));
    }
}
