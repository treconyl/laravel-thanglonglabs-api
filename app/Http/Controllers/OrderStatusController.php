<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\JsonResponse;

class OrderStatusController extends Controller
{
    /**
     * Metadata trạng thái đơn (tiêu đề + mô tả + nhóm pipeline + cờ shipper thao
     * tác được) — NGUỒN CHUẨN cho toàn bộ frontend (admin, user, RN) tải về 1 lần
     * rồi cache phía client. Dữ liệu tĩnh, dựng từ Order::statusMeta() nên không
     * truy vấn DB; sửa ở model là endpoint phản ánh ngay.
     */
    public function index(): JsonResponse
    {
        return $this->apiResponse(true, 'Lấy danh sách trạng thái đơn thành công', [
            'statuses' => Order::statusMetaList(),
        ]);
    }
}
