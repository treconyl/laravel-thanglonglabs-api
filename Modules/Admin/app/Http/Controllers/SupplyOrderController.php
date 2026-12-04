<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\SupplyOrder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class SupplyOrderController extends Controller
{
    /**
     * Kiểm tra quyền truy cập đặt vật tư:
     * - Admin / Super-Admin
     * - Mọi tài khoản nhân viên (is_staff = 'staff') hoặc thuộc các bộ phận: Quầy, Khung T, Gỗ, Album, Khác
     * - Các username phụ trách
     */
    private function isAuthorized($user): bool
    {
        if (! $user) {
            return false;
        }

        if (in_array($user->role, ['super-admin', 'admin'])) {
            return true;
        }

        if ($user->is_staff === 'staff' || $user->is_staff === '1' || $user->is_staff === 1) {
            return true;
        }

        $userRoles = [];
        if ($user->relationLoaded('roles')) {
            $userRoles = $user->roles->pluck('name')->map(fn ($n) => strtolower(trim($n)))->toArray();
        }

        if ($user->role) {
            $userRoles[] = strtolower(trim($user->role));
        }

        $allowed = ['super-admin', 'admin', 'quầy', 'quay', 'khung_t', 'khung t', 'gỗ', 'go', 'album', 'khác', 'khac'];
        foreach ($userRoles as $r) {
            if (in_array($r, $allowed)) {
                return true;
            }
        }

        if (in_array(mb_strtolower($user->username ?? ''), (array) config('brand.supply_order_usernames'), true)) {
            return true;
        }

        return false;
    }

    /**
     * Lấy danh sách đơn theo ngày & khâu.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->isAuthorized($user)) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền truy cập mục Đặt vật tư.',
            ], 403);
        }

        $date = $request->query('date');
        $department = $request->query('department');

        $query = SupplyOrder::query();
        if ($date && $date !== 'all') {
            $query->where('order_date', $date);
        }

        if ($department && $department !== 'all') {
            if ($department === 'khac') {
                $query->whereNotIn('department', ['go', 'khung_t', 'quay', 'album']);
            } else {
                $query->where('department', $department);
            }
        }

        $orders = $query->orderBy('id', 'desc')->limit(200)->get();
        $isAdmin = in_array($user->role, ['super-admin', 'admin']);

        $data = $orders->map(function ($order) use ($isAdmin) {
            $arr = $order->toArray();

            $canEdit = false;
            $secondsRemaining = 0;

            if ($isAdmin) {
                $canEdit = true;
            } elseif ($order->status !== 'received' && $order->submitted_at) {
                $elapsed = Carbon::parse($order->submitted_at)->diffInSeconds(now(), false);
                if ($elapsed <= 600) {
                    $canEdit = true;
                    $secondsRemaining = max(0, 600 - $elapsed);
                }
            }

            $arr['can_edit'] = $canEdit;
            $arr['edit_seconds_remaining'] = $secondsRemaining;

            return $arr;
        });

        return $this->apiResponse(true, 'Tải danh sách đơn đặt vật tư thành công', $data);
    }

    /**
     * Gửi đơn mới.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->isAuthorized($user)) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền gửi đơn đặt vật tư.',
            ], 403);
        }

        $validated = $request->validate([
            'order_date' => 'required|date',
            'department' => 'required|string',
            'items' => 'required|array',
            'staff_name' => 'nullable|string',
        ]);

        try {
            // Chuẩn hoá items: hỗ trợ material_name, unit, quantity, approved_quantity, expected_return_date, note
            $items = collect($validated['items'])
                ->filter(function ($item) {
                    return ! empty(trim($item['material_name'] ?? '')) || ! empty(trim($item['unit'] ?? $item['type'] ?? ''));
                })
                ->values()
                ->map(function ($item, $idx) {
                    $unit = trim($item['unit'] ?? $item['dvt'] ?? $item['type'] ?? '');
                    $rawQty = $item['quantity'] ?? '';
                    $qty = ($rawQty === '' || $rawQty === null)
                        ? ''
                        : (is_numeric($rawQty) ? (float) $rawQty : $rawQty);

                    return [
                        'stt' => $idx + 1,
                        'material_name' => trim($item['material_name'] ?? ''),
                        'unit' => $unit,
                        'type' => $unit, // Giữ type để tương thích ngược 100%
                        'quantity' => $qty,
                        'approved_quantity' => $item['approved_quantity'] ?? $item['duyet_don'] ?? null,
                        'expected_return_date' => trim($item['expected_return_date'] ?? $item['thoi_gian_tra'] ?? ''),
                        'note' => trim($item['note'] ?? $item['ghi_chu'] ?? ''),
                    ];
                })
                ->all();

            if (empty($items)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Vui lòng nhập ít nhất một dòng vật tư hợp lệ.',
                ], 422);
            }

            $creatorName = $request->filled('staff_name')
                ? trim($request->input('staff_name'))
                : ($user->name ?: $user->username);

            $order = SupplyOrder::create([
                'order_date' => $validated['order_date'],
                'department' => $validated['department'],
                'items' => $items,
                'status' => 'submitted',
                'created_by_user_id' => $user->id,
                'created_by_name' => $creatorName,
                'submitted_at' => now(),
            ]);

            return $this->apiResponse(true, 'Gửi đơn đặt vật tư thành công', $order);
        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Lỗi lưu đơn: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Chỉnh sửa đơn (trong vòng 10 phút đối với khâu sản xuất, hoặc admin).
     */
    public function update(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->isAuthorized($user)) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền chỉnh sửa đơn đặt vật tư.',
            ], 403);
        }

        $order = SupplyOrder::findOrFail($id);
        $isAdmin = in_array($user->role, ['super-admin', 'admin']);

        if (! $isAdmin) {
            if ($order->status === 'received') {
                return response()->json([
                    'status' => false,
                    'message' => 'Đơn đã được Admin nhận, không thể chỉnh sửa.',
                ], 403);
            }

            if ($order->submitted_at) {
                $elapsed = Carbon::parse($order->submitted_at)->diffInSeconds(now(), false);
                if ($elapsed > 600) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Đã quá 10 phút kể từ lúc gửi đơn, không thể chỉnh sửa.',
                    ], 403);
                }
            }
        }

        $validated = $request->validate([
            'items' => 'required|array',
            'department' => 'nullable|string',
            'staff_name' => 'nullable|string',
        ]);

        try {
            $items = collect($validated['items'])
                ->filter(function ($item) {
                    return ! empty(trim($item['material_name'] ?? '')) || ! empty(trim($item['unit'] ?? $item['type'] ?? ''));
                })
                ->values()
                ->map(function ($item, $idx) {
                    $unit = trim($item['unit'] ?? $item['dvt'] ?? $item['type'] ?? '');
                    $rawQty = $item['quantity'] ?? '';
                    $qty = ($rawQty === '' || $rawQty === null)
                        ? ''
                        : (is_numeric($rawQty) ? (float) $rawQty : $rawQty);

                    return [
                        'stt' => $idx + 1,
                        'material_name' => trim($item['material_name'] ?? ''),
                        'unit' => $unit,
                        'type' => $unit,
                        'quantity' => $qty,
                        'approved_quantity' => $item['approved_quantity'] ?? $item['duyet_don'] ?? null,
                        'expected_return_date' => trim($item['expected_return_date'] ?? $item['thoi_gian_tra'] ?? ''),
                        'note' => trim($item['note'] ?? $item['ghi_chu'] ?? ''),
                    ];
                })
                ->all();

            $order->items = $items;
            if (! empty($validated['department'])) {
                $order->department = $validated['department'];
            }
            if ($request->has('staff_name')) {
                $order->created_by_name = trim($validated['staff_name'] ?? '');
            }
            $order->save();

            return $this->apiResponse(true, 'Cập nhật đơn đặt vật tư thành công', $order);
        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Lỗi cập nhật: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Admin xác nhận nhận đơn (hoặc huỷ nhận).
     */
    public function receive(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        $isAdmin = in_array($user->role, ['super-admin', 'admin']);

        if (! $isAdmin) {
            return response()->json([
                'status' => false,
                'message' => 'Chỉ tài khoản Admin mới có quyền xác nhận nhận đơn.',
            ], 403);
        }

        $order = SupplyOrder::findOrFail($id);

        if ($request->boolean('cancel')) {
            $order->status = 'submitted';
            $order->received_by_user_id = null;
            $order->received_by_name = null;
            $order->received_at = null;
        } else {
            $order->status = 'received';
            $order->received_by_user_id = $user->id;
            $order->received_by_name = $user->name ?: $user->username;
            $order->received_at = now();
        }

        $order->save();

        return $this->apiResponse(true, 'Cập nhật trạng thái nhận đơn thành công', $order);
    }
}
