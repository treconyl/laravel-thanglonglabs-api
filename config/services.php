<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'workshop' => [
        'ip' => env('WORKSHOP_IP', '127.0.0.1'),
        // Empty = off (no guessed host; locally :8001 is the accountant). Readers skip or fail closed.
        'url' => env('WORKSHOP_URL', ''),
        'callback_token' => env('WORKSHOP_CALLBACK_TOKEN'),
        'success_status' => env('WORKSHOP_SUCCESS_STATUS', 'printing'),

        // Máy in phiếu POS-80 ở xưởng, nối qua SMB (mike42/escpos gọi `smbclient` bằng shell).
        //
        // PHẢI khai host tường minh. Đưa TÊN TRẦN "POS-80" cho WindowsPrintConnector thì thư
        // viện lấy `gethostname()` của chính VPS làm host SMB — hostname máy này là "workshop"
        // và /etc/hosts trỏ nó về 127.0.0.1, nên nó gọi SMB vào chính mình và ăn
        // NT_STATUS_CONNECTION_REFUSED: 697 lỗi/ngày, 146 đơn, 0 lần in được suốt 22/08→05/09.
        //
        // `host` cố ý KHÔNG có default localhost như `ip` ở trên: thiếu cấu hình thì job ghi
        // log lỗi rồi thôi, còn hơn im lặng gọi lại vào chính mình đúng như lỗi cũ.
        // `enabled` để tắt hẳn — phpunit.xml đặt WORKSHOP_PRINTER_ENABLED=false vì
        // Http::preventStrayRequests() KHÔNG chặn nổi thứ đi qua shell (03/09 bộ test đã
        // gọi smbclient thật 156 lần, thoát nạn chỉ vì máy in vốn đã hỏng sẵn).
        //
        // LƯU Ý VẬN HÀNH: máy xưởng phải chia sẻ máy in đúng tên `share` trên SMB — sửa host ở
        // đây CHƯA đủ để in được nếu máy Windows đó chưa chia sẻ máy in.
        'printer' => [
            // ĐỪNG "sửa" cho chuỗi rỗng thành BẬT (kiểu `env(...) ?: true`, hay coi rỗng là
            // chưa khai). PHPUnit giao `<env value="false">` xuống bằng `putenv("$name=$value")`
            // với $value là bool false, nội suy chuỗi ra RỖNG (PhpHandler.php:141) — nên
            // `WORKSHOP_PRINTER_ENABLED=false` trong phpunit.xml tới đây chính là ''. Coi '' là
            // BẬT tức là bật lại máy in cho cả bộ test, tái diễn 156 lệnh smbclient ngày 03/09.
            // (FILTER_NULL_ON_FAILURE cũng vô ích ở đây: '' vẫn ra false chứ không ra null.)
            'enabled' => filter_var(env('WORKSHOP_PRINTER_ENABLED', true), FILTER_VALIDATE_BOOL),
            'host' => env('WORKSHOP_PRINTER_HOST') ?: env('WORKSHOP_IP'),
            'share' => env('WORKSHOP_PRINTER_SHARE', 'POS-80'),
        ],

        // SMB share on the workshop AI machine (disk usage, code backups, compositor toggles).
        // Empty share = those SMB steps are skipped. `smb_dir` is the folder inside the share.
        'smb_share' => env('WORKSHOP_SMB_SHARE', ''),
        'smb_dir' => env('WORKSHOP_SMB_DIR', ''),
        // Comma-separated public IPs of the workshop network, only used to label sessions in
        // the ops dashboard. Empty = no IP is labelled as the workshop.
        'trusted_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('WORKSHOP_TRUSTED_IPS', ''))))),
    ],

    'recognition' => [
        'url' => env('RECOGNITION_SERVICE_URL', 'http://127.0.0.1:8011'),
        'extract_path' => env('RECOGNITION_EXTRACT_PATH', '/api/extract'),
        'timeout' => (int) env('RECOGNITION_SERVICE_TIMEOUT', 30),
        'min_confidence' => (float) env('RECOGNITION_MIN_CONFIDENCE', 0.82),
        'manual_review_confidence' => (float) env('RECOGNITION_MANUAL_REVIEW_CONFIDENCE', 0.9),
        'manual_review_margin' => (float) env('RECOGNITION_MANUAL_REVIEW_MARGIN', 0.03),
        'backfill_chunk' => (int) env('RECOGNITION_BACKFILL_CHUNK', 100),
        'backfill_queue' => env('RECOGNITION_BACKFILL_QUEUE', 'recognition'),
    ],

    // AI chat (GPT). Nguồn CHÍNH là admin settings (group "ai-chatbot-settings"),
    // các giá trị dưới đây chỉ là fallback khi DB chưa cấu hình.
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'timeout' => (int) env('OPENAI_TIMEOUT', 60),
    ],

    // Firebase Cloud Messaging (push notification cho app mobile).
    // credentials = đường dẫn tới file service-account JSON do team app gửi.
    // project_id để trống sẽ tự đọc từ chính file JSON đó.
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS', storage_path('app/firebase/service-account.json')),
        'project_id' => env('FCM_PROJECT_ID'),
        'android_channel_id' => env('FCM_ANDROID_CHANNEL_ID', 'chat_messages'),
        // Channel riêng cho thông báo đơn hàng — tách khỏi "Tin nhắn" để user tắt/bật
        // độc lập. App RN phải createChannel đúng id này (src/utils/push.ts).
        'android_order_channel_id' => env('FCM_ANDROID_ORDER_CHANNEL_ID', 'orders'),
    ],

    'accountant_sync' => [
        'enabled' => env('ACCOUNTANT_SYNC_ENABLED', false),
        'endpoint' => env('ACCOUNTANT_SYNC_ENDPOINT', 'http://127.0.0.1:8000/api/order-sync'),
        // Endpoint báo kế toán dựng Hoá đơn bán hàng (HD) khi đơn đạt "Sẵn sàng giao".
        // Bỏ trống thì CreateAccountantInvoiceJob tự suy ra từ `endpoint` ở trên
        // (đổi /order-sync → /order-invoice, cùng host kế toán).
        'invoice_endpoint' => env('ACCOUNTANT_INVOICE_ENDPOINT'),
        // POST /api/order-cancel when an already-synced order is cancelled; empty = derived (/order-sync → /order-cancel).
        'cancel_endpoint' => env('ACCOUNTANT_CANCEL_ENDPOINT'),
        // Endpoint gieo danh mục đối tượng (khách hàng) trước khi có đơn. Cùng quy tắc
        // suy ra như trên (/order-sync → /partner-sync) để production không chết lặng
        // vì thiếu một dòng .env.
        'partner_endpoint' => env('ACCOUNTANT_PARTNER_ENDPOINT'),
        // Endpoint gieo danh mục VẬT TƯ HÀNG HOÁ (sản phẩm) sang kế toán — chiều ĐẨY,
        // ngược với `accountant:sync-products` bên kế toán vẫn đang KÉO về qua
        // `GET /api/products`. Cùng quy tắc suy ra như hai dòng trên (/order-sync →
        // /item-sync) để production không chết lặng vì thiếu một dòng .env.
        'item_endpoint' => env('ACCOUNTANT_ITEM_ENDPOINT'),
        // Trần SỐ DÒNG mỗi lượt POST sang `/api/item-sync`, phải KHỚP
        // `ItemSyncRequest::MAX_PRODUCTS_PER_REQUEST` bên kế toán (hiện 5.000). Vượt trần là
        // HTTP 422 cho CẢ lô — rớt sạch chứ không rớt bớt dòng.
        //
        // 🚨 Chính trần này đã làm tính năng TẮT MÃ THỪA chưa từng chạy được: lượt quét gửi
        // TRỌN danh mục trong MỘT request (kế toán so mã thừa với chính payload đó nên không
        // chia lô được), mà 08/09/2026 có 2.177 sản phẩm đang bán trong khi hai bên còn khai
        // 500. Bên kế toán đổi trần thì đặt biến này cho bằng — sửa một bên là hai bên lệch
        // nhau đúng vào lúc không ai nhìn.
        'item_max_rows' => env('ACCOUNTANT_ITEM_MAX_ROWS', 5000),
        // Ngân sách thời gian cho CHUỖI lô ở đường HOOK (6 hook ghi trên màn Sản phẩm).
        //
        // Nằm ở config chứ không phải hằng trong controller vì nó phải THẤP HƠN
        // `request_terminate_timeout` của PHP-FPM, mà số đó khác nhau theo môi trường (VPS
        // này: 100 giây — đọc tại /www/server/php/83/etc/php-fpm.conf). Hết ngân sách thì
        // hook DỪNG gửi và ghi log kèm danh sách mã chưa đi; để FPM giết request thì không
        // có exception nào để bắt, tức không một dòng log nào nói lô nào còn thiếu.
        'item_hook_budget_seconds' => env('ACCOUNTANT_ITEM_HOOK_BUDGET', 45),
        // Công tắc ĐƯỜNG TỰ ĐỘNG THEO THAO TÁC: 6 hook trên màn Sản phẩm (thêm / sửa /
        // xoá / bật-tắt bán / nhập Excel / nhân đôi).
        //
        // 🚨 CỐ Ý TÁCH KHỎI `enabled`. Cờ `ACCOUNTANT_SYNC_ENABLED` gác CẢ đồng bộ ĐƠN HÀNG
        // và đồng bộ KHÁCH HÀNG; tắt nó để ngừng đẩy sản phẩm là ngừng luôn việc đơn hàng
        // vào sổ kế toán — hỏng nặng hơn nhiều lần thứ định sửa.
        //
        // Mặc định BẬT: từ 08/09/2026 đây là đường chính đưa mặt hàng sang sổ kế toán, tắt
        // sẵn thì tính năng im lặng không chạy và không ai biết vì sao.
        // Người vận hành bật/tắt ở trang Cài đặt (ô `accountant_item_auto_push`), .env chỉ
        // còn là van khẩn cấp.
        'item_auto_push' => env('ACCOUNTANT_ITEM_AUTO_PUSH', true),
        'token' => env('ACCOUNTANT_SYNC_TOKEN'),
        'token_header' => env('ACCOUNTANT_SYNC_TOKEN_HEADER', 'X-WORKSHOP-TOKEN'),
        // Cửa NHẬN đối tượng do bên kế toán đẩy sang — chiều ngược của `partner_endpoint`.
        // Mặc định dùng chung bí mật với chiều xuôi để không phải khai thêm biến; tách ra
        // chỉ khi muốn thu hồi riêng một chiều.
        'inbound_token' => env('ACCOUNTANT_INBOUND_TOKEN', env('ACCOUNTANT_SYNC_TOKEN')),
        'inbound_token_header' => env('ACCOUNTANT_INBOUND_TOKEN_HEADER', env('ACCOUNTANT_SYNC_TOKEN_HEADER', 'X-WORKSHOP-TOKEN')),
        // Công tắc RIÊNG cho lịch `customer:push-accountant --apply` chạy mỗi giờ.
        //
        // MẶC ĐỊNH TẮT, và đó là chủ ý: lượt đẩy đầu tiên GHI ĐÈ tên / người liên hệ /
        // SĐT của hơn 100 đối tượng trong sổ kế toán THẬT và KHÔNG có nút hoàn tác (đo
        // 05/09/2026: 103/224 dòng đổi tên, 46 dòng mất dấu `_OHĐ`, 26 dòng thay hẳn số
        // điện thoại). Trình tự bật: chạy `customer:push-accountant` (không cờ) xem bảng,
        // sao lưu bảng `partners` bên kế toán, đẩy tay một lượt `--apply` rồi đọc danh
        // sách bị đè — xong mới đặt biến này thành true.
        //
        // CỐ Ý không dùng chung `enabled` ở trên: cờ đó gác việc đẩy TỪNG khách lúc admin
        // bấm Lưu, và việc đó vô hại THẬT — `CustomerController::pushToAccountant()` gửi
        // `overwrite = false`, tức kế toán chỉ lấp ô đang trống. Ghi đè chỉ xảy ra ở hai
        // chỗ người ta chủ động: lịch dưới đây (`--apply`) và nút "Đồng bộ kế toán".
        // Tắt `enabled` để chặn ghi đè là chặn nhầm chỗ.
        'hourly_catalog_push' => env('ACCOUNTANT_SYNC_HOURLY_CATALOG', false),
        // Công tắc RIÊNG cho lịch `product:push-accountant --apply` chạy mỗi giờ.
        //
        // MẶC ĐỊNH TẮT, cùng lý lẽ với `hourly_catalog_push` ở trên và còn nặng hơn: lượt đẩy
        // đầu tiên vừa GHI ĐÈ tên / giá bán / nhóm vật tư của 2.177 mặt hàng trong sổ kế toán
        // THẬT, vừa TẮT 144 mã kế toán đang có mà bên in ảnh không còn bán — trong đó 42 mã
        // đang dùng thật (29 mã trên 542 dòng hoá đơn, 13 mã trong bảng giá; riêng
        // `AP60904K-VB` có 247 dòng, dòng gần nhất là hôm nay — đo 08/09/2026). Không có nút
        // hoàn tác. Trình tự bật: chạy `product:push-accountant` (không cờ) đọc HẾT bảng "SẼ
        // BỊ TẮT", sao lưu bảng `items` bên kế toán, đẩy tay một lượt `--apply` rồi đọc lại
        // danh sách — xong mới đặt biến này thành true.
        //
        // CỐ Ý không dùng chung `enabled`: cờ đó gác 6 hook lúc admin bấm Lưu, và 6 hook đó
        // chỉ đụng đúng mã vừa sửa, KHÔNG bao giờ mang `deactivate_missing`.
        'hourly_item_push' => env('ACCOUNTANT_SYNC_HOURLY_ITEMS', false),
    ],
];
