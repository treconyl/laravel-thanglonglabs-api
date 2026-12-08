<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DebtStatementController extends Controller
{
    /**
     * Bảng kê công nợ và số dư nợ hiện tại cho khách hàng.
     * Nguồn sự thật: accountant/api/partner-statement
     */
    public function show(Request $request): JsonResponse
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return $this->apiResponse(false, 'Không có quyền truy cập', null, 401);
        }

        // Chỉ tài khoản chủ hoặc tài khoản có quyền tài chính mới được xem công nợ
        if (! $user->isOwnerAccount() && ! $user->can_view_finance) {
            return $this->apiResponse(false, 'Chỉ tài khoản chủ cửa hàng mới có quyền xem công nợ.', null, 403);
        }

        /** @var User $owner */
        $owner = $user->parentAccount ?: $user;
        $partnerCode = trim((string) ($owner->customer_code ?? ''));

        if ($partnerCode === '') {
            return $this->notLinked($owner);
        }

        $dateFrom = $request->input('date_from', '2026-01-01');
        $dateTo = $request->input('date_to', date('Y-m-d'));

        try {
            $token = config('services.accountant_sync.token', env('ACCOUNTANT_SYNC_TOKEN'));
            $url = config('brand.accountant_url').'/api/partner-statement?partner_code='
                .urlencode($partnerCode)
                .'&date_from='.urlencode($dateFrom)
                .'&date_to='.urlencode($dateTo);

            $response = Http::withoutVerifying()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-WORKSHOP-TOKEN' => $token,
                ])
                ->timeout(8)
                ->get($url);

            if ($response->successful()) {
                $json = $response->json();
                $result = $json['result'] ?? [];
                $rows = $result['rows'] ?? [];
                $totals = $result['totals'] ?? [];
                $closingBalance = (int) ($totals['closing_balance'] ?? 0);
                $totalDebit = (int) ($totals['debit'] ?? 0);
                $totalCredit = (int) ($totals['credit'] ?? 0);
                $openingBalance = (int) ($result['opening_balance'] ?? 0);

                // Tìm khoản thanh toán / trừ nợ gần nhất (credit > 0)
                $recentPayment = null;
                for ($i = count($rows) - 1; $i >= 0; $i--) {
                    if (($rows[$i]['credit'] ?? 0) > 0) {
                        $recentPayment = $rows[$i];
                        break;
                    }
                }

                return $this->apiResponse(true, 'Thành công', [
                    'has_accountant_link' => true,
                    'customer_code' => $partnerCode,
                    'customer_name' => $result['partner']['name'] ?? $owner->name,
                    'shop_name' => $owner->shop_name,
                    'period' => $result['period'] ?? ['from' => $dateFrom, 'to' => $dateTo],
                    'opening_balance' => $openingBalance,
                    'closing_balance' => $closingBalance,
                    'total_debit' => $totalDebit,
                    'total_credit' => $totalCredit,
                    'rows' => $rows,
                    'recent_payment' => $recentPayment,
                ]);
            }

            // Every owner has a code, but the accountant has no partner until the first push or order.
            if ($response->status() === 404) {
                return $this->notLinked($owner);
            }

            Log::warning('[DebtStatement] Không lấy được bảng kê từ accountant: HTTP '.$response->status(), [
                'body' => $response->body(),
                'partner_code' => $partnerCode,
            ]);

            return $this->apiResponse(false, 'Hệ thống kế toán phản hồi không thành công.', null, 502);
        } catch (\Throwable $e) {
            Log::error('[DebtStatement] Lỗi kết nối accountant: '.$e->getMessage());

            return $this->apiResponse(false, 'Không thể kết nối đến hệ thống kế toán: '.$e->getMessage(), null, 500);
        }
    }

    private function notLinked(User $owner): JsonResponse
    {
        return $this->apiResponse(true, 'Khách hàng chưa liên kết mã kế toán.', [
            'has_accountant_link' => false,
            'customer_code' => null,
            'customer_name' => $owner->name,
            'shop_name' => $owner->shop_name,
            'opening_balance' => 0,
            'closing_balance' => 0,
            'total_debit' => 0,
            'total_credit' => 0,
            'rows' => [],
            'recent_payment' => null,
        ]);
    }
}
