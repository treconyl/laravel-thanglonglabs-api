<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ForbidShipper
{
    /**
     * Exact routes (method => URI as registered) a shipper may call: own profile, the delivery
     * list and its reads, photo upload, package count and the two delivery-proof actions. The
     * shipper app logs in on /v1/admin, where the order controllers scope a shipper to his own
     * deliveries; on /v1/user a staff account sees every customer's orders, so nothing there is
     * listed. Matching the registered URI (not a path substring) keeps `orders/{id}/status` and
     * every other admin write out.
     */
    private const SHIPPER_ROUTES = [
        'GET' => [
            'api/v1/admin/me',
            'api/v1/admin/orders',
            'api/v1/admin/orders/stats',
            'api/v1/admin/orders/hub-stats',
            'api/v1/admin/orders/shippers',
            'api/v1/admin/orders/overdue-scan-alerts',
            'api/v1/admin/orders/latest-carrier-info',
            'api/v1/admin/orders/{id}',
            'api/v1/admin/orders/by-code/{code}',
            'api/v1/admin/orders/{code}/qr',
            'api/v1/admin/orders/{id}/a5-slips/history',
            'api/v1/admin/orders/by-code/{code}/a5-slips/history',
        ],
        'POST' => [
            'api/v1/admin/logout',
            'api/v1/admin/upload',
            'api/v1/admin/uploads',
            'api/v1/admin/orders/{id}/package-count',
            'api/v1/admin/orders/{id}/delivery-proof',
            'api/v1/admin/orders/{id}/delivery-proof/confirm',
        ],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->isShipper() && ! $this->isAllowedForShipper($request)) {
            return response()->json([
                'status' => false,
                'message' => 'Tài khoản giao hàng không có quyền thực hiện thao tác này.',
                'result' => null,
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }

    private function isAllowedForShipper(Request $request): bool
    {
        $uri = $request->route()?->uri();

        return $uri !== null && in_array($uri, self::SHIPPER_ROUTES[$request->method()] ?? [], true);
    }
}
