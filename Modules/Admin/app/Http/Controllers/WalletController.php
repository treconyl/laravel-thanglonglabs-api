<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Wallet\Transaction;
use App\Models\Wallet\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Http\Requests\Admin\UpdateWalletRequest;
use Throwable;

class WalletController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function update(UpdateWalletRequest $request, $id): JsonResponse
    {
        try {
            return DB::transaction(function () use ($request, $id) {

                if (! $request->filled('wallet_action') || ! $request->filled('wallet_amount')) {
                    return $this->apiResponse(false, 'Không có thao tác ví.', []);
                }

                $rawAction = $request->input('wallet_action');
                $actionMap = [
                    'topup' => 'deposit',
                    'deduct' => 'withdraw',
                ];
                if (! isset($actionMap[$rawAction])) {
                    return $this->apiResponse(false, 'Hành động ví không hợp lệ.');
                }
                $type = $actionMap[$rawAction];

                $amount = (float) $request->input('wallet_amount');
                if ($amount <= 0) {
                    return $this->apiResponse(false, 'Số tiền không hợp lệ.');
                }

                $note = $request->input('wallet_note', null);
                $currency = $request->input('wallet_currency', 'VND');
                $provider = $request->input('wallet_provider', null);
                // `reference` is unique: a per-second default made two admin wallet ops in the same second collide.
                $reference = $request->input('wallet_reference') ?: 'admin-'.Str::ulid();
                $metadata = $request->input('wallet_metadata', null);

                $wallet = Wallet::where('id', $id)->lockForUpdate()->first();

                if (! $wallet) {
                    return $this->apiResponse(false, 'Ví không tồn tại.', []);
                }

                $userId = $wallet->user_id;

                $balanceBefore = (float) $wallet->balance;
                $balanceAfter = $balanceBefore;

                if ($type === 'deposit') {
                    $balanceAfter = $balanceBefore + $amount;
                    $status = 'completed';
                } else {
                    if ($balanceBefore < $amount) {
                        return $this->apiResponse(false, 'Số dư không đủ để rút!');
                    }
                    $balanceAfter = $balanceBefore - $amount;
                    $status = 'completed';
                }

                $wallet->balance = $balanceAfter;
                $wallet->save();

                if (is_array($metadata) || is_object($metadata)) {
                    $metadataToStore = json_encode($metadata);
                } elseif (is_string($metadata) && $metadata !== '') {
                    $metadataToStore = $metadata;
                } else {
                    $metadataToStore = null;
                }

                Transaction::create([
                    'user_id' => $userId,
                    'type' => $type,
                    'status' => $status,
                    'amount' => $amount,
                    'currency' => $currency,
                    'provider' => $provider,
                    'reference' => $reference,
                    'metadata' => $metadataToStore,
                    'note' => $note,
                ]);

                return $this->apiResponse(true, 'Giao dịch ví thành công', [
                    'wallet_id' => $wallet->id,
                    'user_id' => $userId,
                    'balance_before' => number_format($balanceBefore, 2, '.', ''),
                    'balance_after' => number_format($balanceAfter, 2, '.', ''),
                    'type' => $type,
                    'amount' => number_format($amount, 2, '.', ''),
                ]);
            }, 5);
        } catch (Throwable $e) {
            report($e);

            return $this->apiResponse(false, 'Cập nhật thất bại: '.$e->getMessage());
        }
    }
}
