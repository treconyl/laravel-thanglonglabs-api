<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accountant\AccountantPartnerRequest;
use App\Services\Accountant\AccountantPartnerService;
use Illuminate\Http\JsonResponse;

/**
 * Response bám đúng hình dạng của `OrderSyncController` bên kế toán (`status` boolean +
 * `message` + `result`), vì `SalesCustomerPushService` bên đó chỉ coi là thành công khi
 * HTTP 2xx VÀ body `status` truthy.
 */
class AccountantPartnerController extends Controller
{
    public function store(AccountantPartnerRequest $request, AccountantPartnerService $service): JsonResponse
    {
        $result = $service->sync($request->validated());

        $status = $result['status'] ?? 'error';

        return response()->json([
            'status' => $status !== 'error',
            'message' => $result['message'] ?? '',
            'result' => $result['data'] ?? [],
        ], $status === 'error' ? 500 : 200);
    }
}
