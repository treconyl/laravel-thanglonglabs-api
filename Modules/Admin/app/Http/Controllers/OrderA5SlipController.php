<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\Order;
use App\Models\OrderA5PrintLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OrderA5SlipController extends Controller
{
    /**
     * Kiểm tra quyền sử dụng chức năng in phiếu A5 (Quầy hoặc Admin / Super Admin).
     */
    protected function canAccessA5Slip(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->isAdminOrSuperAdmin() || $user->isDeliveryStaff() || $user->is_staff === User::IS_STAFF || (string) $user->is_staff === '1') {
            return true;
        }

        $roleNames = $user->relationLoaded('roles')
            ? $user->roles->pluck('name')->all()
            : $user->roles()->pluck('name')->all();

        foreach ($roleNames as $rn) {
            $lower = mb_strtolower($rn);
            if (str_contains($lower, 'quầy') || str_contains($lower, 'quay') || str_contains($lower, 'admin')) {
                return true;
            }
        }

        $uName = mb_strtolower($user->username ?? '');
        if (str_contains($uName, 'quay') || str_contains($uName, 'admin')) {
            return true;
        }

        return false;
    }

    /**
     * Lưu lịch sử in phiếu A5 (In lần đầu, In lại, In thêm).
     * Tuyệt đối không làm thay đổi trạng thái đơn hàng (Requirement 19).
     */
    public function storeLog(Request $request, int $id): JsonResponse
    {
        $user = $request->user() ?: Auth::user();
        if (! $this->canAccessA5Slip($user)) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền in phiếu A5.',
            ], 403);
        }

        $order = Order::findOrFail($id);

        $request->validate([
            'action_type' => 'required|string|in:initial,reprint,additional',
            'print_type' => 'required|string|in:auto,manual',
            'package_count' => 'nullable|integer|min:1|max:999',
            'slip_count' => 'required|integer|min:1|max:999',
            'slips_printed' => 'nullable|array',
            'printer_name' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:1000',
        ]);

        $packageCount = $request->input('package_count');
        if ($packageCount !== null && (int) $packageCount > 0) {
            $order->package_count = (int) $packageCount;
            // Không đổi trạng thái đơn hàng (Requirement 19)
            $order->save();
        }

        $configuredPrinter = function_exists('get_setting_from_cache')
            ? get_setting_from_cache('a5_printer_name', env('A5_PRINTER_NAME', 'A5-QUAY'))
            : env('A5_PRINTER_NAME', 'A5-QUAY');

        $printerName = trim((string) $request->input('printer_name')) ?: $configuredPrinter;

        $slipsPrinted = $request->input('slips_printed', []);
        if (empty($slipsPrinted)) {
            $slipCount = (int) $request->input('slip_count', 1);
            $printType = $request->input('print_type');
            if ($printType === 'auto' && $packageCount) {
                $slipsPrinted = array_map(fn ($i) => "{$i}/{$packageCount}", range(1, $slipCount));
            } else {
                $slipsPrinted = array_fill(0, $slipCount, 'Số kiện: ');
            }
        }

        $log = OrderA5PrintLog::create([
            'order_id' => $order->id,
            'order_code' => $order->code,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'username' => $user->username,
            'action_type' => $request->input('action_type', 'initial'),
            'print_type' => $request->input('print_type', 'auto'),
            'package_count' => $order->package_count ?: (int) $packageCount,
            'slip_count' => (int) $request->input('slip_count', count($slipsPrinted)),
            'slips_printed' => $slipsPrinted,
            'printer_name' => $printerName,
            'note' => $request->input('note'),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Lưu lịch sử in phiếu A5 thành công.',
            'result' => $log,
        ]);
    }

    /**
     * Lấy lịch sử in phiếu A5 và thông tin người nhận mới nhất của đơn hàng.
     */
    public function history(Request $request, int $id): JsonResponse
    {
        $user = $request->user() ?: Auth::user();
        if (! $this->canAccessA5Slip($user)) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền truy cập thông tin in phiếu A5.',
            ], 403);
        }

        $order = Order::findOrFail($id);

        return $this->buildHistoryResponse($order);
    }

    /**
     * Lấy lịch sử in phiếu A5 theo mã đơn.
     */
    public function historyByCode(Request $request, string $code): JsonResponse
    {
        $user = $request->user() ?: Auth::user();
        if (! $this->canAccessA5Slip($user)) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền truy cập thông tin in phiếu A5.',
            ], 403);
        }

        $cleanCode = ltrim(trim($code), '#');
        $order = Order::where('code', $cleanCode)->firstOrFail();

        return $this->buildHistoryResponse($order);
    }

    protected function buildHistoryResponse(Order $order): JsonResponse
    {
        $logs = OrderA5PrintLog::where('order_id', $order->id)
            ->orderByDesc('id')
            ->get();

        $configuredPrinter = function_exists('get_setting_from_cache')
            ? get_setting_from_cache('a5_printer_name', env('A5_PRINTER_NAME', 'A5-QUAY'))
            : env('A5_PRINTER_NAME', 'A5-QUAY');

        $userAddress = null;
        if ($order->user_id) {
            $userAddress = Address::where('user_id', $order->user_id)
                ->where(function ($q) {
                    $q->whereNull('address_type')->orWhere('address_type', '!=', 'carrier');
                })
                ->where('is_default', true)
                ->first();

            if (! $userAddress) {
                $userAddress = Address::where('user_id', $order->user_id)
                    ->where(function ($q) {
                        $q->whereNull('address_type')->orWhere('address_type', '!=', 'carrier');
                    })
                    ->orderByDesc('id')
                    ->first();
            }
        }

        // Tên khách: Lấy từ mục "Người nhận" trong Danh sách địa chỉ giao nhận (ảnh chuẩn)
        $customerName = trim($userAddress?->name ?? '') ?: ($order->delivery_name ?: ($order->customer_name ?: ($order->shop_name ?: 'Chưa có tên')));

        // Số điện thoại: Lấy từ mục "Số điện thoại nhận" trong Danh sách địa chỉ giao nhận
        $customerPhone = trim($userAddress?->phone ?? '') ?: ($order->delivery_phone ?: ($order->customer_phone ?: 'Chưa có số điện thoại'));

        // The order's address wins; the profile list is the fallback. Never use
        // order->delivery_address here: that field is the carrier / bus number.
        $customerAddress = $order->addressText($userAddress) ?: 'Chưa có địa chỉ';

        return response()->json([
            'status' => true,
            'result' => [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'order_status' => $order->status,
                'package_count' => $order->package_count ?: 1,
                'configured_printer' => $configuredPrinter,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'customer_address' => $customerAddress,
                'logs' => $logs,
            ],
        ]);
    }
}
