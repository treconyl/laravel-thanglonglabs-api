<?php

use Illuminate\Support\Facades\Route;
use Modules\User\Http\Controllers\ActivityHistoryController;
use Modules\User\Http\Controllers\AuthController;
use Modules\User\Http\Controllers\ConfigController;
use Modules\User\Http\Controllers\DebtStatementController;
use Modules\User\Http\Controllers\FrameComboController;
use Modules\User\Http\Controllers\NotificationController;
use Modules\User\Http\Controllers\OrderController;
use Modules\User\Http\Controllers\OverviewController;
use Modules\User\Http\Controllers\ProductCategoryController;
use Modules\User\Http\Controllers\ProductController;
use Modules\User\Http\Controllers\ProductDiscountController;
use Modules\User\Http\Controllers\RetailOrderController;
use Modules\User\Http\Controllers\SocialAuthController;
use Modules\User\Http\Controllers\TeamMemberController;
use Modules\User\Http\Controllers\TicketController;
use Modules\User\Http\Controllers\TransactionHistoryController;
use Modules\User\Http\Controllers\UploadController;
use Modules\User\Http\Controllers\UserAddressController;
use Modules\User\Http\Controllers\UserController;

Route::prefix('v1/user')->name('api.user.')->group(function () {
    Route::prefix('social')->name('social.')->group(function () {
        Route::get('{provider}', [SocialAuthController::class, 'redirectToProvider'])->name('redirect');
        Route::get('{provider}/callback', [SocialAuthController::class, 'handleProviderCallback'])->name('callback');
        Route::post('google-onetap', [SocialAuthController::class, 'handleGoogleOneTap'])->name('google.one.tap');
    });

    Route::post('login', [AuthController::class, 'login']);
    Route::post('register', [AuthController::class, 'register']);
    Route::post('email/verify', [AuthController::class, 'verifyEmailOtp']);
    Route::post('email/resend', [AuthController::class, 'resendEmailOtp']);
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('reset-password', [AuthController::class, 'resetPassword']);
    Route::apiResource('product-categories', ProductCategoryController::class)->only(['index', 'show']);
    Route::apiResource('products', ProductController::class)->only(['index', 'show']);
    Route::get('app-config', [ConfigController::class, 'index']);
});

Route::prefix('v1/retail')->name('api.retail.')->group(function () {
    Route::middleware('throttle:30,1')->group(function () {
        Route::get('config', [RetailOrderController::class, 'config'])->name('config');
        Route::get('catalog', [RetailOrderController::class, 'catalog'])->name('catalog');
        Route::get('orders/track', [RetailOrderController::class, 'track'])->name('orders.track');
    });

    Route::middleware('throttle:15,10')->post('upload', [RetailOrderController::class, 'upload'])->name('upload');
    Route::middleware('throttle:5,60')->post('orders', [RetailOrderController::class, 'store'])->name('orders.store');
});

Route::middleware(['auth:sanctum'])->prefix('v1/user')->name('api.user.')->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);

    Route::get('social-accounts', [SocialAuthController::class, 'linkedAccounts']);
    Route::post('social-accounts/google', [SocialAuthController::class, 'link']);
    Route::delete('social-accounts/google', [SocialAuthController::class, 'unlink']);

    Route::get('me', [UserController::class, 'Me']);
    Route::get('product-discounts', [ProductDiscountController::class, 'index']);
    // Combo BKTC riêng của khách — trang tạo đơn cần để tạm tính khớp số backend thu.
    Route::get('frame-combos', [FrameComboController::class, 'index']);
    Route::get('overview', [OverviewController::class, 'index']);
    Route::get('debt-statement', [DebtStatementController::class, 'show'])->name('debt-statement');
    Route::get('transaction-history', [TransactionHistoryController::class, 'index'])->name('transaction-history');
    Route::get('team-members', [TeamMemberController::class, 'index']);
    Route::post('team-members', [TeamMemberController::class, 'store']);
    Route::put('team-members/{id}', [TeamMemberController::class, 'update']);
    Route::post('team-members/{id}/reset-password', [TeamMemberController::class, 'resetPassword']);
    Route::post('update', [UserController::class, 'update']);
    Route::delete('destroy', [UserController::class, 'destroy']);
    Route::get('activity-history', [ActivityHistoryController::class, 'index']);

    Route::get('notification-settings', [UserController::class, 'getNotificationSettings']);
    Route::post('notification-settings', [UserController::class, 'notificationSettings']);
    Route::post('update-notification-settings', [UserController::class, 'notificationSettings']);
    Route::post('change-password', [AuthController::class, 'changePassword']);

    Route::apiResource('tickets', TicketController::class);
    Route::apiResource('addresses', UserAddressController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::post('upload', [UploadController::class, 'upload']);
    Route::delete('upload', [UploadController::class, 'destroy']);
    Route::post('uploads', [UploadController::class, 'uploads']);

    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('read-all', [NotificationController::class, 'markAllAsRead']);
        Route::post('{id}/read', [NotificationController::class, 'markAsRead'])->whereUuid('id');
        Route::delete('{id}', [NotificationController::class, 'destroy'])->whereUuid('id');
    });

    Route::prefix('orders')->group(function () {
        // Khâu giao hàng nằm ở /v1/admin (app shipper đăng nhập ở đó); các route
        // shipping cũ ở đây không client nào gọi và đã gỡ (khách đọc/chốt được đơn người khác).

        // Đọc / in ấn — dùng chung (shipper cần in nhãn, xem hoá đơn, QR).
        Route::post('{id}/print', [OrderController::class, 'printReceipt']);
        Route::get('{id}/invoice', [OrderController::class, 'downloadInvoice']);
        Route::get('{code}/qr', [OrderController::class, 'qr']);

        // Thao tác xưởng & sửa đơn — CẤM shipper (chặn ở tầng server).
        Route::middleware('forbid.shipper')->group(function () {
            Route::post('identify', [OrderController::class, 'identify']);
            Route::get('scan-history', [OrderController::class, 'scanHistory']);
            Route::post('scan-photo', [OrderController::class, 'scanPhoto']);
            Route::post('scan-item', [OrderController::class, 'scanItem']);
            Route::get('{id}/scan-items', [OrderController::class, 'scanItems']);
            Route::post('items/{orderItemId}/toggle-print-confirm', [OrderController::class, 'togglePrintConfirm']);
            Route::post('items/{orderItemId}/toggle-cnc-confirm', [OrderController::class, 'toggleCncConfirm']);
            Route::post('items/{orderItemId}/toggle-confirm', [OrderController::class, 'toggleItemConfirm']);
            Route::post('items/{orderItemId}/confirm-scan', [OrderController::class, 'confirmScan']);
            Route::post('{id}/produced', [OrderController::class, 'markProduced']);
            Route::put('{id}/items', [OrderController::class, 'updateItems']);
            Route::put('{id}/delivery', [OrderController::class, 'updateDelivery']);
            Route::post('{id}/confirm', [OrderController::class, 'confirmNow']);
            Route::post('{id}/cancel', [OrderController::class, 'cancel']);
            Route::post('{id}/check-progress', [OrderController::class, 'checkOrderProgress']);
            Route::post('{id}/confirm-cancel', [OrderController::class, 'confirmSidebarCancel']);
            Route::post('{id}/stop-meka-only', [OrderController::class, 'stopAtPrintedMekaOnly']);
            Route::post('{id}/pause-for-edit', [OrderController::class, 'pauseForEdit']);
            Route::post('{id}/resume-after-edit', [OrderController::class, 'resumeAfterEdit']);
            Route::post('{id}/reprint-photo', [OrderController::class, 'reprintPhoto']);
        });
    });

    // Danh sách & tạo đơn: cấm shipper. Xem chi tiết đơn vẫn cho phép (cần để giao hàng).
    Route::get('orders', [OrderController::class, 'index'])->middleware('forbid.shipper')->name('orders.index');
    Route::post('orders', [OrderController::class, 'store'])->middleware('forbid.shipper')->name('orders.store');
    Route::get('orders/{id}', [OrderController::class, 'show'])->name('orders.show');
});
