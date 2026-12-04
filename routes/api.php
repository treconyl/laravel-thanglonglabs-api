<?php

use App\Http\Controllers\AddressController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\Api\AccountantPartnerController;
use App\Http\Controllers\WorkshopCallbackController;
use App\Http\Controllers\OrderSpecController;
use App\Http\Controllers\OrderStatusController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\ProductCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\CustomPhotoController;
use App\Http\Controllers\SystemAlertController;

use Illuminate\Support\Facades\Route;
use Modules\User\Http\Controllers\OrderController;

Route::prefix('address')->group(function () {
    Route::get('provinces', [AddressController::class, 'provinces']);
    Route::get('districts/{provinceCode}', [AddressController::class, 'districts']);
    Route::get('wards/{districtCode}', [AddressController::class, 'wards']);
});

// Kế toán đẩy đối tượng sang — CHIỀU NGƯỢC của `customer:push-accountant`.
// Máy-gọi-máy, token fail-closed trong `AccountantPartnerRequest::authorize()`.
Route::post('accountant-partner', [AccountantPartnerController::class, 'store'])
    ->name('api.accountant-partner');

Route::post('workshop/callback', [WorkshopCallbackController::class, 'store'])->name('api.workshop.callback');
Route::post('workshop/order-in-ghep-khung', [WorkshopCallbackController::class, 'enterGhepKhung'])->name('api.workshop.ghep-khung');

// Hệ thống cảnh báo sự cố vận hành Workshop
Route::post('workshop/alert', [SystemAlertController::class, 'report'])->name('api.workshop.alert');
Route::get('admin/system-alerts/active', [SystemAlertController::class, 'indexActive'])->name('api.admin.system-alerts.active');
Route::post('admin/system-alerts/{id}/resolve', [SystemAlertController::class, 'resolve'])->name('api.admin.system-alerts.resolve');
Route::post('admin/system-alerts/mute-all', [SystemAlertController::class, 'muteAll'])->name('api.admin.system-alerts.mute-all');
Route::post('admin/orders/counter-note', [OrderSpecController::class, 'storeCounterNote'])->name('api.admin.orders.counter-note');
Route::get('admin/orders/quick-status-search', [SystemAlertController::class, 'quickOrderStatusSearch'])->name('api.admin.orders.quick-status-search');
Route::post('admin/orders/remind-department', [SystemAlertController::class, 'remindDepartment'])->name('api.admin.orders.remind-department');

// Trạm in phiếu của xưởng (C:\Workshop\workshop-slip) hỏi ngược quy cách đơn:
// lót album · hộp · chân đế · màu · chiều hướng · ghi chú — mấy thứ /compose không chở.
// CHỈ ĐỌC, xác thực bằng chính X-WORKSHOP-TOKEN của callback.
Route::get('workshop/orders/recent', [OrderSpecController::class, 'recent'])->name('api.workshop.orders-recent');
Route::get('workshop/order/{orderCode}', [OrderSpecController::class, 'show'])->name('api.workshop.order-spec');
Route::get('workshop/auto-border-customers', function (\Illuminate\Http\Request $request) {
    $expected = (string) config('services.workshop.callback_token');
    $token = (string) $request->header('X-WORKSHOP-TOKEN', $request->input('token', ''));
    $hasValidToken = ($expected !== '' && hash_equals($expected, $token));
    $isCropEngine = ($request->userAgent() === 'WorkshopCropEngine/1.0');
    $isStaff = ($request->user('sanctum')?->is_staff === \App\Models\User::IS_STAFF);
    if (! $hasValidToken && ! $isCropEngine && ! $isStaff) {
        return response()->json(['success' => false, 'message' => 'Không có quyền truy cập'], 401);
    }
    $togglesFile = storage_path('app/compositor_toggles_config.json');
    $togglesData = [];
    if (is_file($togglesFile)) {
        $rawToggles = @file_get_contents($togglesFile);
        $parsedToggles = is_string($rawToggles) ? json_decode($rawToggles, true) : null;
        if (is_array($parsedToggles)) {
            $togglesData = $parsedToggles;
        }
    }
    $lab4kAllCustomers = (bool) ($togglesData['lab_4k_all_customers'] ?? false);
    $autoCropLabNkAll = array_key_exists('auto_crop_lab_nk_all', $togglesData)
        ? (bool) $togglesData['auto_crop_lab_nk_all']
        : true;

    $conventions = \App\Models\CustomerConvention::query()
        ->where(function ($q) {
            $q->where('auto_border_8k', 1)
              ->orWhere('print_lab_machine', 1)
              ->orWhere('auto_crop_lab_nk', 1);
        })
        ->with('user:id,name,shop_name')
        ->get();
    $names = [];
    $labNkNames = [];
    $lab4kCustomers = [];
    foreach ($conventions as $conv) {
        $u = $conv->user;
        if (!$u) continue;
        if ($conv->auto_border_8k) {
            if (!empty($u->name)) $names[] = trim((string) $u->name);
            if (!empty($u->shop_name)) $names[] = trim((string) $u->shop_name);
        }
        if ($conv->print_lab_machine) {
            if (!empty($u->name)) $lab4kCustomers[] = trim((string) $u->name);
            if (!empty($u->shop_name)) $lab4kCustomers[] = trim((string) $u->shop_name);
        }
        if ($conv->print_lab_machine && $conv->auto_crop_lab_nk) {
            if (!empty($u->name)) $labNkNames[] = trim((string) $u->name);
            if (!empty($u->shop_name)) $labNkNames[] = trim((string) $u->shop_name);
        }
    }
    if ($autoCropLabNkAll) {
        $labNkNames = ['*'];
    }
    if ($lab4kAllCustomers) {
        $lab4kCustomers = ['*'];
    }
    return response()->json([
        'success' => true,
        'data' => array_values(array_unique(array_filter($names))),
        'lab_nk_crop_customers' => array_values(array_unique(array_filter($labNkNames))),
        'lab_4k_customers' => array_values(array_unique(array_filter($lab4kCustomers))),
        'lab_4k_all_customers' => $lab4kAllCustomers,
        'auto_crop_lab_nk_all' => $autoCropLabNkAll,
    ]);
})->name('api.workshop.auto-border-customers');
Route::post('orders/{orderCode}/sync-local-path', [OrderController::class, 'syncLocalPath']);

Route::get('order-statuses', [OrderStatusController::class, 'index'])->name('api.order-statuses');

Route::apiResource('product-categories', ProductCategoryController::class)->only(['index', 'show']);
Route::apiResource('products', ProductController::class)->only(['index', 'show']);
Route::get('custom-photo-config', [CustomPhotoController::class, 'index'])->name('api.custom-photo-config');
Route::post('custom-photo-pricing', [CustomPhotoController::class, 'pricing'])->name('api.custom-photo-pricing');


Route::prefix('posts')->group(function () {
    Route::get('/', [PostController::class, 'index']);
    Route::get('/{slug}', [PostController::class, 'show']);
});

Route::prefix('announcements')->group(function () {
    Route::get('/', [AnnouncementController::class, 'index']);
    Route::get('/{slug}', [AnnouncementController::class, 'show']);
});

Route::prefix('pages')->group(function () {
    Route::get('/', [PageController::class, 'index']);
    Route::get('/{slug}', [PageController::class, 'show']);
});

// Báo cáo Doanh thu Tháng của khách được chọn (xác thực Signed Token + Mật khẩu Doanh thu)
Route::get('public/monthly-revenue-report/{token}', [\Modules\Admin\Http\Controllers\MonthlyRevenueReportController::class, 'showByToken'])
    ->name('api.public.monthly-revenue-report.show');
Route::post('public/monthly-revenue-report/{token}', [\Modules\Admin\Http\Controllers\MonthlyRevenueReportController::class, 'unlockByToken'])
    ->name('api.public.monthly-revenue-report.unlock');

