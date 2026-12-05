<?php

use Illuminate\Support\Facades\Route;
use Modules\Admin\Http\Controllers\ActivityHistoryController;
use Modules\Admin\Http\Controllers\AdminController;
use Modules\Admin\Http\Controllers\AnnouncementController;
use Modules\Admin\Http\Controllers\AuthController;
use Modules\Admin\Http\Controllers\BuilderController;
use Modules\Admin\Http\Controllers\BuilderItemController;
use Modules\Admin\Http\Controllers\CategoryController;
use Modules\Admin\Http\Controllers\CustomerController;
use Modules\Admin\Http\Controllers\CustomerConventionController;
use Modules\Admin\Http\Controllers\CustomerDiscountController;
use Modules\Admin\Http\Controllers\CustomerPolicyController;
use Modules\Admin\Http\Controllers\DailyReportController;
use Modules\Admin\Http\Controllers\DeviceTokenController;
use Modules\Admin\Http\Controllers\DiscountController;
use Modules\Admin\Http\Controllers\FaceTypeController;
use Modules\Admin\Http\Controllers\FrameComboController;
use Modules\Admin\Http\Controllers\FrameGroupController;
use Modules\Admin\Http\Controllers\FrameTypeController;
use Modules\Admin\Http\Controllers\ImageController;
use Modules\Admin\Http\Controllers\MaterialController;
use Modules\Admin\Http\Controllers\MobileOpsController;
use Modules\Admin\Http\Controllers\MonthlyRevenueReportController;
use Modules\Admin\Http\Controllers\NotificationController;
use Modules\Admin\Http\Controllers\OrderA5SlipController;
use Modules\Admin\Http\Controllers\OrderController;
use Modules\Admin\Http\Controllers\OrderUploadController;
use Modules\Admin\Http\Controllers\OverviewController;
use Modules\Admin\Http\Controllers\PageController;
use Modules\Admin\Http\Controllers\PermissionsController;
use Modules\Admin\Http\Controllers\PostController;
use Modules\Admin\Http\Controllers\ProductCategoryController;
use Modules\Admin\Http\Controllers\ProductController;
use Modules\Admin\Http\Controllers\RolesController;
use Modules\Admin\Http\Controllers\SettingController;
use Modules\Admin\Http\Controllers\SettingFieldController;
use Modules\Admin\Http\Controllers\SupplyOrderController;
use Modules\Admin\Http\Controllers\TicketController as AdminTicketController;
use Modules\Admin\Http\Controllers\TransportAddressController;
use Modules\Admin\Http\Controllers\WalletController;
use Modules\User\Http\Controllers\ConfigController;

Route::middleware(['auth:sanctum', 'admin.permission', 'forbid.shipper'])->prefix('v1/admin')->name('api.admin.')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->withoutMiddleware(['auth:sanctum', 'admin.permission', 'forbid.shipper']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AdminController::class, 'Me']);
    Route::get('overview', [OverviewController::class, 'index']);
    Route::post('overview', [OverviewController::class, 'handlePost']);
    Route::get('monthly-revenue-report', [MonthlyRevenueReportController::class, 'index']);
    Route::post('monthly-revenue-report', [MonthlyRevenueReportController::class, 'handlePost']);

    // Quản lý Vật tư (Materials)
    Route::get('materials/overview', [MaterialController::class, 'overview']);
    Route::get('materials/transactions', [MaterialController::class, 'transactions']);
    Route::get('materials/stats', [MaterialController::class, 'stats']);
    Route::get('materials/categories', [MaterialController::class, 'categories']);
    Route::post('materials/categories', [MaterialController::class, 'saveCategory']);
    Route::post('materials/categories/reorder', [MaterialController::class, 'reorderCategories']);
    Route::put('materials/categories', [MaterialController::class, 'renameCategory']);
    Route::put('materials/categories/{id}', [MaterialController::class, 'renameCategory']);
    Route::post('materials/reorder', [MaterialController::class, 'reorder']);
    Route::post('materials/import', [MaterialController::class, 'import']);
    Route::post('materials/adjust', [MaterialController::class, 'adjust']);
    Route::post('materials/reset-cycle', [MaterialController::class, 'resetConsumptionCycle']);
    Route::post('materials/sync-box-t', [MaterialController::class, 'syncBoxTConsumption']);
    Route::post('materials/export-manual', [MaterialController::class, 'exportManual']);
    Route::get('materials/precut-frames', [MaterialController::class, 'precutFrames']);
    Route::post('materials/precut-frames', [MaterialController::class, 'savePrecutFrame']);
    Route::delete('materials/precut-frames/{id}', [MaterialController::class, 'deletePrecutFrame']);
    Route::post('materials/log-cut', [MaterialController::class, 'logCut']);
    Route::delete('materials/frame-rules/{id}', [MaterialController::class, 'deleteFrameRule']);
    Route::post('materials/frame-rules/copy', [MaterialController::class, 'copyFrameRules']);
    Route::get('materials/frame-rules', [MaterialController::class, 'frameRules']);
    Route::post('materials/frame-rules', [MaterialController::class, 'saveFrameRule']);
    Route::get('materials/frame-scraps', [MaterialController::class, 'frameScraps']);
    Route::put('materials/frame-scraps/{id}', [MaterialController::class, 'updateFrameScrap']);
    Route::get('materials/product-rules', [MaterialController::class, 'productRules']);
    Route::post('materials/product-rules', [MaterialController::class, 'saveProductRule']);
    Route::get('materials/{id}', [MaterialController::class, 'show']);
    Route::put('materials/{id}', [MaterialController::class, 'update']);
    Route::delete('materials/{id}', [MaterialController::class, 'destroy']);
    Route::apiResource('materials', MaterialController::class);

    // ??t v?t t? (Supply Orders)
    Route::get('supply-orders', [SupplyOrderController::class, 'index']);
    Route::post('supply-orders', [SupplyOrderController::class, 'store']);
    Route::put('supply-orders/{id}', [SupplyOrderController::class, 'update']);
    Route::post('supply-orders/{id}/receive', [SupplyOrderController::class, 'receive']);

    // Bảng giá phụ kiện (chân đế / hộp / lót album) cho form admin tạo đơn hộ khách.
    // TÁI DÙNG đúng controller của Modules/User — bảng giá đọc từ `setting_fields`,
    // hai bản sao là sớm muộn form admin báo một giá còn đơn tính một giá khác.
    Route::get('app-config', [ConfigController::class, 'index']);

    Route::apiResource('post', PostController::class);
    Route::apiResource('page', PageController::class);
    Route::apiResource('category', CategoryController::class);
    // Tạo NHANH khách vãng lai từ modal trong form admin đặt đơn hộ (tên + SĐT +
    // địa chỉ). PHẢI đứng TRƯỚC `apiResource('customer')`: đường dẫn tĩnh mà nằm
    // sau nhóm `customer/{customer}` là sớm muộn bị nuốt thành tham số route.
    // Quyền gác ở đây vì nhóm /v1/admin chỉ có `auth:sanctum` — token khách cũng lọt.
    Route::post('customer/quick', [CustomerController::class, 'quickStore'])->middleware('admin.permission:create-customer');
    // Xuat danh sach khach ra .xlsx. Cung ly do voi `customer/quick`: duong dan TINH
    // phai dung TRUOC `apiResource('customer')`, khong thi `customer/{customer}` nuot
    // thanh id = "export".
    Route::get('customer/export', [CustomerController::class, 'export'])->middleware('admin.permission');
    // Nút "Đồng bộ kế toán" trên màn Khách hàng — đẩy CẢ danh mục sang phần mềm kế toán.
    // Cùng lý do phải đứng TRƯỚC `apiResource('customer')` như `customer/quick` ở trên.
    //
    // Quyền `update-customer` là BẮT BUỘC chứ không phải trang trí: một cú bấm ghi đè tên /
    // người liên hệ / SĐT / email của hơn 100 đối tượng trong sổ kế toán THẬT và không có
    // nút hoàn tác. Nhóm /v1/admin chỉ có `auth:sanctum` nên không gác ở đây là mọi khách
    // hàng đang đăng nhập app đều tự châm được một lượt ghi đè.
    Route::post('customer/sync-accountant', [CustomerController::class, 'syncAllToAccountant'])
        ->middleware('admin.permission:update-customer');
    Route::get('customer/priority-list', [CustomerController::class, 'priorityList'])
        ->middleware('admin.permission:view-customer');
    Route::get('customer/familiar-carrier-list', [CustomerController::class, 'familiarCarrierList'])
        ->middleware('admin.permission');
    Route::apiResource('customer', CustomerController::class)->except(['destroy', 'update']);
    Route::put('customer/{customer}', [CustomerController::class, 'update'])->middleware('admin.permission:update-customer');
    Route::post('customer/{user}/toggle-priority', [CustomerController::class, 'togglePriority'])
        ->middleware('admin.permission:update-customer');
    Route::post('customer/{user}/toggle-familiar-carrier', [CustomerController::class, 'toggleFamiliarCarrier'])
        ->middleware('admin.permission');
    Route::delete('customer/{customer}', [CustomerController::class, 'destroy'])
        ->middleware('admin.permission:delete-customer');
    Route::post('customer/{user}/reset-payout', [CustomerController::class, 'resetPayout']);
    Route::get('customer/{user}/transactions', [CustomerController::class, 'transactions']);
    Route::get('customer/{user}/staffs', [CustomerController::class, 'staffs']);
    // Danh bạ địa chỉ giao hàng của khách (nhân viên thì trả địa chỉ của chủ shop)
    // — form admin tạo đơn hộ dùng để chọn sẵn địa chỉ giống form khách.
    Route::get('customer/{user}/addresses', [CustomerController::class, 'addresses']);
    // Sua so dia chi trong HO SO khach (khong dung toi dia chi da chot tren don cu —
    // don snapshot `address_line`/`province` ngay luc tao, khong tro FK sang bang nay).
    // `admin.permission` khong kem quyen = chi chan "phai la nhan su noi bo": nhom
    // /v1/admin chi co `auth:sanctum` nen token KHACH cung cham toi controller duoc.
    Route::post('customer/{user}/addresses', [CustomerController::class, 'storeAddress'])->middleware('admin.permission');
    Route::put('customer/{user}/addresses/{address}', [CustomerController::class, 'updateAddress'])->middleware('admin.permission');
    Route::delete('customer/{user}/addresses/{address}', [CustomerController::class, 'deleteAddress'])->middleware('admin.permission');
    Route::get('customer/{user}/discounts', [CustomerDiscountController::class, 'index']);
    Route::post('customer/{user}/discounts', [CustomerDiscountController::class, 'store']);
    Route::put('customer/{user}/discounts/{discount}', [CustomerDiscountController::class, 'update']);
    Route::delete('customer/{user}/discounts/{discount}', [CustomerDiscountController::class, 'destroy']);
    // CHÍNH SÁCH KHÁCH HÀNG (13/09/2026): % điều chỉnh giá + thanh toán trước khi sản xuất.
    // Gác quyền ở route vì nhóm /v1/admin chỉ có `auth:sanctum` (token khách cũng lọt tới).
    // Sửa đòi `update-customer`: đổi % là đổi GIÁ của mọi đơn khách đặt từ lúc đó.
    Route::get('customer/{user}/policy', [CustomerPolicyController::class, 'show'])
        ->middleware('admin.permission:view-customer');
    Route::put('customer/{user}/policy', [CustomerPolicyController::class, 'update'])
        ->middleware('admin.permission:update-customer');
    // QUY ƯỚC NHẬN DIỆN & CHÂN ĐẾ RIÊNG TỪNG KHÁCH HÀNG (05/10/2026)
    Route::get('customer/{user}/conventions', [CustomerConventionController::class, 'show'])
        ->middleware('admin.permission:view-customer');
    Route::put('customer/{user}/conventions', [CustomerConventionController::class, 'update'])
        ->middleware('admin.permission:update-customer');

    // Chiết khấu — tổng quan toàn hệ thống + import/export Excel
    Route::get('discounts/export', [DiscountController::class, 'export']);
    Route::get('discounts/import-template', [DiscountController::class, 'importTemplate']);
    Route::post('discounts/import', [DiscountController::class, 'import']);
    Route::get('discounts', [DiscountController::class, 'index']);
    Route::post('discounts', [DiscountController::class, 'store']);
    Route::put('discounts/{discount}', [DiscountController::class, 'update']);
    Route::delete('discounts/{discount}', [DiscountController::class, 'destroy']);

    // Quản lý Combo khách hàng — combo "Bộ khung tự chọn" giá trọn gói riêng theo khách.
    // Xem `App\Models\CustomerFrameCombo` để biết luật khớp.
    Route::get('frame-combos', [FrameComboController::class, 'index']);
    Route::post('frame-combos', [FrameComboController::class, 'store']);
    Route::get('frame-combos/{combo}', [FrameComboController::class, 'show']);
    Route::put('frame-combos/{combo}', [FrameComboController::class, 'update']);
    Route::delete('frame-combos/{combo}', [FrameComboController::class, 'destroy']);
    // Staff accounts, roles and permissions: the `user` permission module (the "Quản trị" screen).
    Route::apiResource('admin', AdminController::class)
        ->middlewareFor('index', 'admin.permission:viewAny-user')
        ->middlewareFor('show', 'admin.permission:view-user')
        ->middlewareFor('store', 'admin.permission:create-user')
        ->middlewareFor('update', 'admin.permission:update-user')
        ->middlewareFor('destroy', 'admin.permission:delete-user');
    Route::get('products/export', [ProductController::class, 'export']);
    Route::get('products/import-template', [ProductController::class, 'importTemplate']);
    Route::post('products/import', [ProductController::class, 'import']);
    Route::post('products/duplicate', [ProductController::class, 'duplicate']);
    Route::post('products/toggle-active', [ProductController::class, 'toggleActive']);
    Route::post('products/ai-command', [ProductController::class, 'aiCommand']);
    Route::post('products/frame-set-image', [ProductController::class, 'updateFrameSetImage']);
    Route::post('products/album-color-image', [ProductController::class, 'updateAlbumColorImage']);
    Route::post('products-bulk-duplicate', [ProductController::class, 'duplicate']);
    Route::apiResource('product-categories', ProductCategoryController::class);
    Route::apiResource('face-types', FaceTypeController::class);
    Route::apiResource('frame-groups', FrameGroupController::class);
    Route::apiResource('frame-types', FrameTypeController::class);
    // Nút "Đồng bộ kế toán" trên màn Sản phẩm — đẩy CẢ danh mục vật tư sang phần mềm kế
    // toán. PHẢI đứng TRƯỚC `apiResource('products')`: đường dẫn TĨNH mà nằm sau
    // `products/{product}` là bị nuốt thành id = "sync-accountant" ⇒ 404 model-not-found.
    //
    // 🚨 Quyền `update-product` là BẮT BUỘC, và nhóm route product hiện KHÔNG có route nào
    // gác quyền cả (khác hẳn nhóm customer) — đừng chép cái nếp đó sang đây. Nhóm /v1/admin
    // chỉ có `auth:sanctum` nên token của KHÁCH HÀNG vẫn qua được tầng auth, mà một cú bấm ở
    // đây ghi đè tên/giá/nhóm của 2.177 mặt hàng trong sổ kế toán THẬT và TẮT những mã không
    // còn bán — không có nút hoàn tác.
    Route::post('products/sync-accountant', [ProductController::class, 'syncAllToAccountant'])
        ->middleware('admin.permission:update-product');
    Route::apiResource('products', ProductController::class);
    Route::get('orders/stats', action: [OrderController::class, 'stats']);
    Route::get('orders/hub-stats', [OrderController::class, 'hubStats']);
    Route::get('orders/shippers', [OrderController::class, 'shippers']);
    Route::get('orders/overdue-scan-alerts', [OrderController::class, 'overdueScanAlerts']);
    Route::get('orders', action: [OrderController::class, 'index']);
    Route::get('orders/{id}', action: [OrderController::class, 'show']);
    Route::get('orders/by-code/{code}', [OrderController::class, 'showByCode']);
    Route::get('orders/{code}/qr', [OrderController::class, 'qr']);
    Route::post('orders/scan-photo', [OrderController::class, 'scanPhoto']);
    Route::post('orders/identify-photo', [Modules\User\Http\Controllers\OrderController::class, 'identify']);

    // Admin tạo đơn hộ khách. Quyền gác Ở TẦNG ROUTE: nhóm /v1/admin chỉ có
    // `auth:sanctum` nên token của khách cũng chui qua được; `admin.permission`
    // vừa kiểm is_staff vừa đọc quyền `create-order` từ DB.
    Route::post('orders', [OrderController::class, 'store'])->middleware('admin.permission:create-order');
    // Ảnh của đơn tạo hộ đi đường RIÊNG, không dùng `POST upload` (ImageController)
    // ở dưới: ảnh đơn phải nằm trong thư mục theo shop của KHÁCH và phải có bản
    // `_preview.webp`. Phải đứng trước mọi route `orders/{...}` cùng độ dài.
    Route::post('orders/upload', [OrderUploadController::class, 'upload'])->middleware('admin.permission:create-order');

    Route::post('orders/{id}/move-up', [OrderController::class, 'moveUp']);
    Route::post('orders/{id}/move-top', [OrderController::class, 'moveTop']);
    Route::post('orders/items/{orderItemId}/toggle-print-confirm', [OrderController::class, 'togglePrintConfirm']);
    Route::post('orders/items/{orderItemId}/toggle-cnc-confirm', [OrderController::class, 'toggleCncConfirm']);
    Route::post('orders/{id}/next-status', [OrderController::class, 'advanceStatus']);
    Route::post('orders/{id}/resume-to-printing', [OrderController::class, 'resumeToPrinting']);
    Route::post('orders/{id}/rush', [OrderController::class, 'markRush']);
    Route::post('orders/{id}/delivery-info', [OrderController::class, 'updateDeliveryInfo']);
    Route::post('orders/{id}/package-count', [OrderController::class, 'updatePackageCount']);
    Route::post('orders/{id}/a5-slips/log', [OrderA5SlipController::class, 'storeLog']);
    Route::get('orders/{id}/a5-slips/history', [OrderA5SlipController::class, 'history']);
    Route::get('orders/by-code/{code}/a5-slips/history', [OrderA5SlipController::class, 'historyByCode']);
    Route::post('orders/{id}/delivery-proof', [OrderController::class, 'addDeliveryProof']);
    Route::post('orders/{id}/delivery-proof/confirm', [OrderController::class, 'confirmDelivery']);
    Route::get('orders/latest-carrier-info', [OrderController::class, 'latestCarrierInfo']);
    Route::post('orders/{id}/assign-shipper', [OrderController::class, 'assignShipper']);
    Route::post('orders/batch-assign-shipper', [OrderController::class, 'batchAssignShipper']);
    Route::post('orders/batch-rush', [OrderController::class, 'batchRush']);
    Route::post('orders/{id}/status', [OrderController::class, 'setStatus']);
    Route::post('orders/{id}/sync-accountant', [OrderController::class, 'syncAccountant']);
    Route::post('orders/{id}/accountant-invoice', [OrderController::class, 'createAccountantInvoice']);
    Route::post('orders/{id}/notes', [OrderController::class, 'updateNotes']);
    // Admin sửa đơn ĐANG IN. Quyền gác Ở TẦNG ROUTE bằng `admin.permission` — cùng
    // lý do với `orders` (tạo đơn hộ) phía trên: nhóm /v1/admin chỉ có `auth:sanctum`
    // nên token của khách cũng chui qua được tầng auth.
    //
    // ⚠️ Quyền `update-order` PHẢI được tạo trong bảng `permissions` và gán cho role
    // Admin, nếu không middleware sẽ từ chối MỌI người (fail-closed — cố ý). Cũng vì
    // nó là quyền RIÊNG mà nhân viên xưởng / shipper không tự nhiên có, đúng yêu cầu
    // "không mở quyền này cho staff/sub-account".
    Route::put('orders/{id}/items', [OrderController::class, 'updateItems'])
        ->middleware('admin.permission:update-order');
    // Xem trước thay đổi (trước/sau/chênh lệch) — KHÔNG ghi DB. Cùng quyền với bước ghi:
    // preview để lộ giá vốn/chiết khấu của khách nên không thể nới lỏng hơn.
    Route::post('orders/{id}/items/preview', [OrderController::class, 'previewItems'])
        ->middleware('admin.permission:update-order');
    // Gửi lại ảnh của đơn xuống xưởng. Nút RIÊNG, cố ý không tự chạy sau khi sửa.
    Route::post('orders/{id}/resend-compose', [OrderController::class, 'resendCompose'])
        ->middleware('admin.permission:update-order');
    // "[ĐÃ NHẬN TIỀN]" — mở khoá sản xuất cho đơn của khách thuộc diện thanh toán trước.
    Route::post('orders/{id}/confirm-payment', [OrderController::class, 'confirmPayment'])
        ->middleware('admin.permission:update-order');
    // Admin xác nhận hộ khách cho đơn đang trong cửa sổ chờ.
    Route::post('orders/{id}/confirm-on-behalf', [OrderController::class, 'confirmOnBehalf']);
    Route::post('orders/{id}/split', [OrderController::class, 'split']);
    Route::delete('orders/{id}', [OrderController::class, 'destroy']);
    Route::post('orders/sort', [OrderController::class, 'updateSortOrder']);
    Route::apiResource('announcements', AnnouncementController::class);
    Route::get('daily-reports', [DailyReportController::class, 'index']);
    Route::post('daily-reports/orders/{id}/retry-invoice', [DailyReportController::class, 'retryInvoice']);
    Route::apiResource('roles', RolesController::class)->only(['index', 'show'])->middleware('admin.permission:viewAny-user');
    Route::apiResource('roles', RolesController::class)->except(['index', 'show'])->middleware('admin.permission:update-user');
    Route::apiResource('permissions', PermissionsController::class)->only(['index', 'show'])->middleware('admin.permission:viewAny-user');
    Route::apiResource('permissions', PermissionsController::class)->except(['index', 'show'])->middleware('admin.permission:update-user');
    Route::apiResource('builder', BuilderController::class);
    Route::apiResource('builder.items', BuilderItemController::class);
    Route::post('builder/{builder}/order', [BuilderController::class, 'updateOrder']);
    Route::apiResource('activity-logs', ActivityHistoryController::class)->only(['index', 'show']);
    Route::apiResource('transport-addresses', TransportAddressController::class);

    // Upload file
    Route::post('upload', [ImageController::class, 'upload']);
    Route::post('uploads', [ImageController::class, 'uploads']);

    // Settings
    Route::prefix('settings')->name('settings.')->group(function () {
        Route::apiResource('/', SettingController::class)->only(['index', 'show'])->middleware('admin.permission:viewAny-setting');
    });
    Route::prefix('settings')->name('settings.')->middleware('admin.permission:update-setting')->group(function () {
        Route::apiResource('/', SettingController::class)->only(['store', 'destroy']);
        Route::put('update-all', [SettingController::class, 'updateAll']);
        Route::post('update-order', [SettingController::class, 'updateOrder']);
        Route::post('update-field-order', [SettingController::class, 'updateFieldOrder']);

        Route::prefix('fields')->name('fields.')->group(function () {
            Route::post('/', [SettingFieldController::class, 'store']);
            Route::put('/{id}', [SettingFieldController::class, 'update']);
            Route::delete('/{id}', [SettingFieldController::class, 'destroy']);
        });
    });

    // Notifications
    Route::prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('{id}/read', [NotificationController::class, 'markAsRead'])->whereUuid('id');
        Route::post('read-all', [NotificationController::class, 'markAllAsRead']);
        Route::delete('{id}', [NotificationController::class, 'destroy'])->whereUuid('id');
    });
    // No wallet key exists: top-ups happen from the customer edit form, so they ride on `update-customer`.
    Route::put('wallet/{id}', [WalletController::class, 'update'])->middleware('admin.permission:update-customer');
    Route::apiResource('tickets', AdminTicketController::class);

    // Push notification (FCM) — app nội bộ nhân viên đăng ký device token để nhận đổ chuông.
    Route::post('device-tokens', [DeviceTokenController::class, 'store']);
    Route::delete('device-tokens', [DeviceTokenController::class, 'destroy']);

    // Trạm Điều Khiển Di Động & AI Ops (chỉ dành cho Quản trị hệ thống super-admin)
    Route::prefix('mobile-ops')->name('mobile-ops.')->group(function () {
        Route::get('control-center', [MobileOpsController::class, 'controlCenter']);
        Route::post('control-center', [MobileOpsController::class, 'controlCenter']);
        Route::get('dashboard', [MobileOpsController::class, 'dashboard']);
        Route::post('quick-action', [MobileOpsController::class, 'quickAction']);
        Route::get('order-lookup', [MobileOpsController::class, 'orderLookup']);
        Route::get('logs', [MobileOpsController::class, 'logs']);
        Route::post('ai-chat', [MobileOpsController::class, 'aiChat']);
        Route::post('proposals/{id}/{action}', [MobileOpsController::class, 'handleProposal'])->where('id', '[A-Za-z0-9_-]+');

        Route::get('compositor-toggles', [MobileOpsController::class, 'compositorTogglesStatus']);
        Route::post('compositor-toggles', [MobileOpsController::class, 'compositorTogglesAction']);

        Route::get('retail-channel', [MobileOpsController::class, 'retailChannelStatus']);
        Route::post('retail-channel', [MobileOpsController::class, 'retailChannelAction']);
    });
});
