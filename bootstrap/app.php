<?php

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAdminPermission;
use App\Http\Middleware\ForbidShipper;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'forbid.shipper' => ForbidShipper::class,
            // Chặn route admin theo quyền lấy từ DB: ->middleware('admin.permission:create-order')
            'admin.permission' => EnsureAdminPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API speaks Vietnamese only: swap the framework's English texts. Apps branch on the status (and
        // `code`), never on the text.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            if (! $response instanceof JsonResponse) {
                return $response;
            }

            if ($e instanceof ValidationException && $request->is('api/v1/user/login', 'api/v1/user/forgot-password', 'api/v1/user/reset-password')) {
                return $response->setData([...$response->getData(true), 'status' => false, 'code' => 'invalid']);
            }

            $message = $response->getData(true)['message'] ?? '';
            if (preg_match('/[^\x00-\x7F]/', (string) $message)) {
                return $response;
            }

            $vietnamese = match ($response->getStatusCode()) {
                401 => Controller::UNAUTHENTICATED_MESSAGE,
                403 => 'Bạn không có quyền thực hiện thao tác này.',
                404 => 'Không tìm thấy dữ liệu.',
                405 => 'Phương thức không được hỗ trợ.',
                419 => 'Phiên làm việc đã hết hạn. Vui lòng thử lại.',
                429 => 'Bạn thao tác quá nhanh. Vui lòng thử lại sau.',
                503 => 'Hệ thống đang bảo trì. Vui lòng thử lại sau.',
                500 => config('app.debug') ? null : 'Đã có lỗi hệ thống. Vui lòng thử lại sau.',
                default => null,
            };

            return $vietnamese === null ? $response : $response->setData([...$response->getData(true), 'message' => $vietnamese]);
        });
    })->create();
