<?php

use App\Http\Controllers\SystemAlertController;
use App\Services\Order\FamiliarCarrierService;
use App\Services\Order\MonthlyCustomerRevenueReportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Ổ VPS nhỏ: ảnh gốc chỉ giữ 30 phút sau khi xưởng nhận đơn (bản thật nằm ở ổ xưởng),
// nên quét 10 phút một lần thay vì mỗi giờ.
Schedule::command('storage:cleanup-public --hours=1 --preview-days=62 --order-days=62 --original-hours=24 --original-minutes=30')->everyTenMinutes()->withoutOverlapping();
Schedule::command('storage:cleanup-public --hours=1 --preview-days=62 --order-days=62 --original-hours=24 --midnight-yesterday')->dailyAt('00:00');

// Lưới an toàn cho lỗi "đơn trỏ vào thư mục nháp" (xem AuditOrderImagePaths):
// URL kiểu đó sống được vài ngày rồi chết khi cleanup dọn thư mục nháp, nên phải
// bắt SỚM. Sạch tuyệt đối tính đến 31/08/2026 — hễ kêu là có đơn mới hỏng.
Schedule::command('orders:audit-image-paths')->dailyAt('06:30');
Schedule::command('orders:rescue-zerotier-stuck')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

// Đồng bộ danh mục khách sang phần mềm kế toán — chiều BÁN HÀNG → KẾ TOÁN.
// Bên bán hàng là NGUỒN CHUẨN (quyết định của khách 05/09/2026): trùng mã thì kế toán
// bị GHI ĐÈ tên cửa hàng / người liên hệ / SĐT / email; thiếu mã thì kế toán tạo mới.
//
// Hàng giờ: danh mục khách đổi vài
// lần một ngày chứ không đổi từng phút, trễ tối đa 59 phút không ai thấy — mà quét mỗi
// phút thì mỗi ngày thêm 1440 lượt gọi HTTP sang kế toán cho một việc gần như luôn
// không có gì để làm. Khách thêm/sửa trên màn admin vẫn được đẩy NGAY trong
// `CustomerController::store()/update()`, nên lịch này chỉ là lưới vét phần tồn.
//
// `withoutOverlapping(10)`: mỗi lượt đẩy 224 khách (và còn tăng) thành nhiều lô HTTP;
// kế toán chậm một nhịp là lô này chưa xong đã tới lô sau, hai tiến trình cùng ghi đè
// một đối tượng. TTL 10 phút là BẮT BUỘC — mặc định của Laravel là 1440 phút, process
// bị kill (OOM/restart) giữa chừng là lịch treo nguyên ngày mà không ai biết.
//
// `runInBackground()` để lượt đẩy chậm không giữ chân `schedule:run` (cron mỗi phút).
//
// LỊCH NÀY (và chỉ nó cùng nút "Đồng bộ kế toán") gửi `overwrite = true`. Đường admin bấm
// Lưu một hồ sơ khách (`CustomerController::pushToAccountant()`) gửi `overwrite = false`,
// tức vẫn là nếp cũ "chỉ điền ô trống" — nên tắt lịch này là thật sự tắt việc ghi đè, chứ
// không phải tắt nửa vời rồi vẫn bị đè qua đường bấm Lưu.
//
// ⚠️ HỆ QUẢ PHẢI BÁO TRƯỚC CHO KẾ TOÁN — "tên tự quay về sau mỗi giờ".
// Kế toán sửa tên đối tượng trên phần mềm kế toán → `System\PartnerController::update()`
// đẩy sang đây với `create_if_missing = false` → `AccountantPartnerService::fillBlanks()`
// CHỈ điền `phone`/`tax_code` còn trống và KHÔNG bao giờ chạm `shop_name` → bên bán hàng
// vẫn giữ tên cũ → 60 phút sau lịch này đẩy tên cũ về và đè lại. Sửa bao nhiêu lần cũng
// vậy, không một dòng cảnh báo nào trên màn hình. (Chỉ đúng khi lịch này BẬT — nó là chỗ
// duy nhất chạy tự động với `overwrite = true`.)
// ĐÂY KHÔNG PHẢI LỖI mà là hệ quả trực tiếp của "bán hàng là nguồn chuẩn + đẩy mỗi giờ"
// (khách chốt 05/09/2026): từ nay đổi tên cửa hàng phải đổi Ở HỆ BÁN HÀNG. Muốn tên kế
// toán thắng thì phải sửa `fillBlanks()` cho nó cập nhật `shop_name` — tức là đảo ngược
// chính quyết định trên, nên đừng tự ý làm.
// KHÔNG có vòng lặp vô tận: `PartnerSyncService` bên kế toán ghi bằng Eloquent và
// `Partner` KHÔNG có observer nào, nên nhận xong không đẩy ngược lại.
//
// 🚨 `when(...)` MẶC ĐỊNH TẮT — xem khối `accountant_sync` trong `config/services.php`.
// Lịch này gọi `--apply`, tức GHI ĐÈ THẬT vào sổ kế toán: bật lên là trong vòng 59 phút
// hơn 100 đối tượng bị đổi tên/SĐT mà không ai kịp nhìn, và không có nút hoàn tác. Đặt
// `ACCOUNTANT_SYNC_HOURLY_CATALOG=true` trong .env SAU KHI đã chạy thử, sao lưu bảng
// `partners`, và đẩy tay một lượt để đọc danh sách bị đè.
//
// CỐ Ý vẫn khai lịch (thay vì comment cả khối ra): `schedule:list` phải nhìn thấy được
// nó — một lịch bị xoá là một lịch không ai nhớ để bật lại.
Schedule::command('customer:push-accountant --apply')
    ->hourly()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn () => (bool) config('services.accountant_sync.hourly_catalog_push'));

// Đồng bộ danh mục SẢN PHẨM sang phần mềm kế toán — chiều BÁN HÀNG → KẾ TOÁN.
// Bên bán hàng là NGUỒN CHUẨN của 4 ô: tên mặt hàng, giá bán, nhóm vật tư, trạng thái
// bán. 18 ô kế toán tự khai (đơn vị tính, 6 tài khoản hạch toán, định mức tồn, quy đổi)
// KHÔNG nằm trong payload nên không có gì để đè nhầm — xem docblock `ProductPushService`.
//
// Hàng giờ, cùng lý lẽ với lịch khách hàng ở trên: bảng giá đổi vài lần một ngày chứ
// không đổi từng phút. Admin thêm/sửa/xoá/nhập Excel trên màn Sản phẩm vẫn được đẩy NGAY
// qua 6 hook trong `ProductController`, nên lịch này chỉ là lưới vét phần tồn — và là
// đường DUY NHẤT chạy tự động có quét mã thừa.
//
// `withoutOverlapping(10)`: mỗi lượt đẩy 2.177 sản phẩm thành nhiều lô HTTP cộng một lượt
// quét mang cả danh mục; kế toán chậm một nhịp là lượt này chưa xong đã tới lượt sau, hai
// tiến trình cùng ghi đè một mặt hàng. TTL 10 phút là BẮT BUỘC — mặc định của Laravel là
// 1440 phút, process bị kill (OOM/restart) giữa chừng là lịch treo nguyên ngày.
//
// `runInBackground()` để lượt đẩy chậm không giữ chân `schedule:run` (cron mỗi phút).
//
// 🚨 `--apply` KHÔNG kèm `--no-deactivate`, tức lịch này TẮT mã thừa. Đó là chủ ý: mã
// ngừng bán mà vẫn hiện trong ô chọn của kế toán là nguồn của những dòng chứng từ sai mà
// không ai phát hiện. Nhưng cũng chính vì thế nó là lịch nguy hiểm nhất trong file này —
// TẮT không phải XOÁ (chứng từ cũ giữ nguyên mã hàng, `ProductPushService` không có một
// đường nào gọi `delete()`), song một mã bị tắt là một mã kế toán không lập được chứng từ
// mới cho tới khi có ai bật tay lại.
//
// ⚠️ HỆ QUẢ PHẢI BÁO TRƯỚC CHO KẾ TOÁN — "giá tự quay về sau mỗi giờ".
// Kế toán sửa giá bán / tên mặt hàng trên phần mềm kế toán thì 60 phút sau lịch này đẩy
// giá bên in ảnh về và đè lại, không một dòng cảnh báo nào trên màn hình. ĐÂY KHÔNG PHẢI
// LỖI mà là hệ quả trực tiếp của "bán hàng là nguồn chuẩn + đẩy mỗi giờ": từ nay đổi giá
// bán phải đổi Ở MÀN SẢN PHẨM bên in ảnh.
// KHÔNG có vòng lặp vô tận: chiều này là MỘT CHIỀU, không có đường nào bên kế toán đẩy
// mặt hàng ngược về đây.
//
// 🚨 `when(...)` MẶC ĐỊNH TẮT — xem khối `accountant_sync` trong `config/services.php`.
// Đặt `ACCOUNTANT_SYNC_HOURLY_ITEMS=true` SAU KHI đã chạy thử và đọc HẾT bảng "SẼ BỊ TẮT".
//
// CỐ Ý vẫn khai lịch (thay vì comment cả khối ra): `schedule:list` phải nhìn thấy được nó —
// một lịch bị xoá là một lịch không ai nhớ để bật lại.
Schedule::command('product:push-accountant --apply')
    ->hourly()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn () => (bool) config('services.accountant_sync.hourly_item_push'));

// Tự động gán số xe có sẵn và chuyển sang Đã giao sau 1 tiếng (60 phút) kể từ khi nhân viên quầy
// quét mã QR sang Đang giao (`delivering`) đối với các khách hàng trong danh sách "Khách hàng xe quen".
Artisan::command('orders:auto-assign-familiar-carrier', function () {
    $count = app(FamiliarCarrierService::class)->autoAssignOverdue(60);
    if ($count > 0) {
        $this->info("Đã tự động gán số xe có sẵn cho {$count} đơn hàng (Khách hàng xe quen).");
    }
})->purpose('Tự động gán số xe có sẵn và chuyển Đã giao sau 1 tiếng cho Khách hàng xe quen');

Schedule::command('orders:auto-assign-familiar-carrier')
    ->everyMinute()
    ->withoutOverlapping(5);

// Tự động tổng hợp & gửi báo cáo doanh thu cuối tháng (hoặc ngày/giờ tùy chọn) của các khách hàng được tích chọn cho Sếp (thông báo trong app).
Artisan::command('reports:send-monthly-selected-revenue {--force : Gửi ngay báo cáo tháng hiện tại không chờ lịch}', function () {
    $service = app(MonthlyCustomerRevenueReportService::class);
    if ($this->option('force')) {
        $now = Carbon::now('Asia/Ho_Chi_Minh');
        $res = $service->sendReport((int) $now->year, (int) $now->month, false);
        $this->info((string) ($res['message'] ?? 'Done'));

        return;
    }
    if ($service->checkAndRunScheduledReport()) {
        $this->info('Đã gửi báo cáo doanh thu cuối tháng cho Sếp.');
    }
})->purpose('Tự động tổng hợp và gửi báo cáo doanh thu tháng của khách được chọn cho Sếp');

Schedule::command('reports:send-monthly-selected-revenue')
    ->everyMinute()
    ->withoutOverlapping(5);

// Tự động nhắc qua hệ thống loa xưởng lúc 09:30 và 10:00 sáng hôm sau cho các đơn tạo từ hôm trước
// thuộc diện: Khách tích Gấp, Khách Quầy tích gấp mà chưa hoàn thành sản xuất.
Artisan::command('orders:remind-yesterday-priority {--stage=0930 : Mốc giờ nhắc (0930 hoặc 1000)} {--date= : Ngày tạo đơn cần quét (YYYY-MM-DD, mặc định hôm qua)}', function () {
    $stage = (string) ($this->option('stage') ?: '0930');
    $date = $this->option('date') ? (string) $this->option('date') : null;
    $res = app(SystemAlertController::class)
        ->triggerYesterdayPriorityOrderReminders($stage, $date);
    $this->info(sprintf(
        'Đã chạy nhắc loa mốc %s cho đơn ngày %s: %d đơn, %d cảnh báo.',
        $res['stage'] ?? $stage,
        $res['date'] ?? '',
        (int) ($res['triggered_orders'] ?? 0),
        (int) ($res['created_alerts'] ?? 0)
    ));
})->purpose('Nhắc loa xưởng lúc 09:30 và 10:00 sáng cho đơn Gấp / Ưu tiên / Quầy tích gấp từ hôm trước chưa sản xuất xong');

Schedule::command('orders:remind-yesterday-priority --stage=0930')
    ->dailyAt('09:30')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(5);

Schedule::command('orders:remind-yesterday-priority --stage=1000')
    ->dailyAt('10:00')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(5);
