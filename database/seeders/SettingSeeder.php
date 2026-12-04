<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SettingSeeder extends Seeder
{
    /**
     * ⚠️ CHỈ DÙNG CHO BẢN CÀI MỚI — seeder này TRUNCATE sạch `settings` +
     * `setting_fields` rồi dựng lại từ đầu.
     *
     * TUYỆT ĐỐI KHÔNG chạy trên production: sẽ xoá cấu hình
     * Telegram, AI chatbot, giá phụ kiện admin đã nhập... Muốn thêm/sửa field
     * trên môi trường đang chạy thì viết SQL `INSERT ... WHERE NOT EXISTS`
     * theo slug, đừng đụng seeder.
     */
    public function run(): void
    {
        // Plain deletes, children first: `truncate()` on Postgres is `RESTART IDENTITY CASCADE`
        // and would also wipe every table holding a foreign key to these two.
        DB::table('setting_fields')->delete();
        DB::table('settings')->delete();

        $settings = [
            [
                'name' => 'Hệ thống',
                'slug' => 'system',
                'description' => 'Cấu hình hệ thống',
                'parent_id' => null,
                'order' => 2,
            ],
            [
                'name' => 'Sản phẩm',
                'slug' => 'product-settings',
                'description' => 'Cấu hình giá phụ kiện và quy tắc đơn hàng',
                'parent_id' => null,
                'order' => 1,
            ],
            [
                'name' => 'Quy trình tự động',
                'slug' => 'system-settings',
                'description' => 'Cấu hình hệ thống',
                'parent_id' => null,
                'order' => 1,
            ],
            [
                'name' => 'Quản lý thông báo',
                'slug' => 'notifications',
                'description' => 'Cấu hình gửi thông báo',
                'parent_id' => null,
                'order' => 2,
            ],
            [
                'name' => 'Telegram',
                'slug' => 'notifications-telegram',
                'description' => 'Cấu hình gửi tin nhắn qua Telegram',
                'parent_slug' => 'system-settings',
                'order' => 1,
            ],
            [
                'name' => 'AI Chatbot',
                'slug' => 'ai-chatbot-settings',
                'description' => 'Cấu hình tự động trả lời bằng AI',
                'parent_slug' => 'system-settings',
                'order' => 2,
            ],
            // Admin UI chỉ render fields qua group.children[].fields[] — field gắn
            // thẳng vào group cha (parent_id = null) sẽ KHÔNG hiện, tab trống.
            // `company-info` từng mắc đúng lỗi này nên phải có group cha bọc ngoài.
            [
                'name' => 'Thông tin công ty',
                'slug' => 'company',
                'description' => 'Thông tin doanh nghiệp in trên chứng từ',
                'parent_id' => null,
                'order' => 3,
            ],
            [
                'name' => 'Thông tin trên hoá đơn',
                'slug' => 'company-info',
                'description' => 'Thông tin in trên hoá đơn bán hàng',
                'parent_slug' => 'company',
                'order' => 1,
            ],
            [
                'name' => 'Quy tắc đơn hàng',
                'slug' => 'product-order-rules',
                'description' => 'Cấu hình quy tắc khách thao tác trên đơn (sửa, hủy).',
                'parent_slug' => 'product-settings',
                'order' => 1,
            ],
            [
                'name' => 'Giá phụ kiện',
                'slug' => 'product-accessory-prices',
                'description' => 'Giá phụ thu chân đế, hộp đựng, lót album.',
                'parent_slug' => 'product-settings',
                'order' => 2,
            ],
        ];

        /** @var array<string, int> $idsBySlug */
        $idsBySlug = [];

        foreach ($settings as $setting) {
            // `parent_slug`: groups have no fixed ids (explicit ids do not advance the
            // Postgres sequence, so the next insert would hit the primary key).
            if (isset($setting['parent_slug'])) {
                $setting['parent_id'] = $idsBySlug[$setting['parent_slug']] ?? null;
                unset($setting['parent_slug']);
            }

            $settingId = DB::table('settings')->insertGetId(
                array_merge($setting, ['created_at' => now(), 'updated_at' => now()])
            );

            $idsBySlug[$setting['slug']] = $settingId;

            $fields = $this->getSettingFields($setting['slug']);
            foreach ($fields as $field) {
                DB::table('setting_fields')->insert(
                    array_merge($field, [
                        'group_id' => $settingId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ])
                );
            }
        }
    }

    private function getSettingFields(string $slug): array
    {
        $fieldsMap = [
            'product-order-rules' => [
                [
                    'name' => 'Thời gian cho phép sửa/hủy đơn (phút)',
                    'slug' => 'order_edit_window_minutes',
                    'type' => 'number',
                    'options' => null,
                    'value' => '20',
                    'is_required' => true,
                    'placeholder' => '20',
                    'description' => 'Hết cửa sổ này đơn mới được đẩy sang AI xử lý và khách không sửa/hủy được nữa',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 0]),
                    'attributes' => null,
                    'order' => 1,
                ],
            ],
            'product-accessory-prices' => [
                [
                    'name' => 'Giá chân đế khung',
                    'slug' => 'frame_stand_price',
                    'type' => 'number',
                    'options' => null,
                    'value' => '20000',
                    'is_required' => true,
                    'placeholder' => '20000',
                    'description' => 'Giá phụ thu khi khách chọn lắp chân đế cho khung ảnh',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 0]),
                    'attributes' => null,
                    'order' => 1,
                ],
                [
                    'name' => 'Giá hộp album nhỏ (20x30)',
                    'slug' => 'album_box_standard_price',
                    'type' => 'number',
                    'options' => null,
                    'value' => '130000',
                    'is_required' => true,
                    'placeholder' => '130000',
                    'description' => 'Giá phụ thu hộp đựng Album nhỏ 20x30 (Standard)',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 0]),
                    'attributes' => null,
                    'order' => 2,
                ],
                [
                    'name' => 'Giá hộp album to (25x35)',
                    'slug' => 'album_box_premium_price',
                    'type' => 'number',
                    'options' => null,
                    'value' => '150000',
                    'is_required' => true,
                    'placeholder' => '150000',
                    'description' => 'Giá phụ thu hộp đựng Album to 25x35 (Premium)',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 0]),
                    'attributes' => null,
                    'order' => 3,
                ],
                [
                    'name' => 'Giá hộp đựng ảnh phóng',
                    'slug' => 'photo_box_price',
                    'type' => 'number',
                    'options' => null,
                    'value' => '0',
                    'is_required' => true,
                    'placeholder' => '0',
                    'description' => 'Giá hộp đựng cho Ảnh Phóng. Khung "Viền" khách tự chọn có/không, các khung còn lại mặc định luôn có hộp và luôn tính tiền.',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 0]),
                    'attributes' => null,
                    'order' => 4,
                ],
                [
                    'name' => 'Giá lót album',
                    'slug' => 'album_lining_price',
                    'type' => 'number',
                    'options' => null,
                    'value' => '50000',
                    'is_required' => true,
                    'placeholder' => '50000',
                    'description' => 'Giá phụ thu khi khách chọn lót album (chỉ áp dụng khi số tờ vượt ngưỡng)',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 0]),
                    'attributes' => null,
                    'order' => 5,
                ],
                [
                    'name' => 'Số tờ tối thiểu để tính lót album',
                    'slug' => 'album_lining_min_sheets',
                    'type' => 'number',
                    'options' => null,
                    'value' => '15',
                    'is_required' => true,
                    'placeholder' => '15',
                    'description' => 'Album có số ảnh upload ĐẠT giá trị này mới được chọn lót và bị tính phí lót',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 0]),
                    'attributes' => null,
                    'order' => 6,
                ],
            ],
            'notifications-telegram' => [
                [
                    'name' => 'Telegram Bot Token',
                    'slug' => 'telegram_bot_token',
                    'type' => 'text',
                    'options' => null,
                    'value' => '',
                    'is_required' => true,
                    'placeholder' => 'Nhập Telegram Bot Token',
                    'description' => 'Token của bot Telegram để gửi tin nhắn',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 1,
                ],
                [
                    'name' => 'Chat ID - Nhật ký hoạt động',
                    'slug' => 'telegram_chat_id_activity',
                    'type' => 'text',
                    'options' => null,
                    'value' => '',
                    'is_required' => true,
                    'placeholder' => 'VD: -1001234567890',
                    'description' => 'Chat ID nhận thông báo hoạt động (activity)',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 2,
                ],
                [
                    'name' => 'Chat ID - Số dư',
                    'slug' => 'telegram_chat_id_balance',
                    'type' => 'text',
                    'options' => null,
                    'value' => '',
                    'is_required' => true,
                    'placeholder' => 'VD: -1009876543210',
                    'description' => 'Chat ID nhận thông báo số dư (balance)',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 3,
                ],
                [
                    'name' => 'Ngưỡng spam (tin/phút)',
                    'slug' => 'telegram_spam_threshold_per_min',
                    'type' => 'number',
                    'options' => null,
                    'value' => '20',
                    'is_required' => true,
                    'placeholder' => 'Ví dụ: 20',
                    'description' => 'Tối đa số tin nhắn mỗi phút trước khi bị block',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 1]),
                    'attributes' => null,
                    'order' => 10,
                ],
                [
                    'name' => 'Thời gian block (phút)',
                    'slug' => 'telegram_block_minutes',
                    'type' => 'number',
                    'options' => null,
                    'value' => '10',
                    'is_required' => true,
                    'placeholder' => 'Ví dụ: 10',
                    'description' => 'Số phút sẽ chặn gửi nếu vượt ngưỡng spam',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 1]),
                    'attributes' => null,
                    'order' => 11,
                ],
            ],
            'company-info' => [
                [
                    'name' => 'Tên công ty',
                    'slug' => 'company_name',
                    'type' => 'text',
                    'options' => null,
                    'value' => config('company.legal_name'),
                    'is_required' => true,
                    'placeholder' => 'CÔNG TY TNHH ...',
                    'description' => 'Tên công ty hiển thị trên hoá đơn',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 1,
                ],
                [
                    'name' => 'Địa chỉ',
                    'slug' => 'company_address',
                    'type' => 'text',
                    'options' => null,
                    'value' => config('company.address'),
                    'is_required' => true,
                    'placeholder' => 'Số nhà, đường, phường, quận, thành phố',
                    'description' => 'Địa chỉ công ty hiển thị trên hoá đơn',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 2,
                ],
                [
                    'name' => 'Điện thoại',
                    'slug' => 'company_phone',
                    'type' => 'text',
                    'options' => null,
                    'value' => '',
                    'is_required' => false,
                    'placeholder' => 'VD: 0901234567',
                    'description' => 'Số điện thoại công ty hiển thị trên hoá đơn',
                    'validation' => json_encode(['nullable' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 3,
                ],
            ],
            'ai-chatbot-settings' => [
                [
                    'name' => 'OpenAI API Key',
                    'slug' => 'ai_openai_api_key',
                    'type' => 'text',
                    'options' => null,
                    'value' => '',
                    'is_required' => true,
                    'placeholder' => 'sk-...',
                    'description' => 'API key lấy tại platform.openai.com. Lưu thẳng trong DB, không cần sửa .env.',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 1,
                ],
                [
                    'name' => 'Model GPT',
                    'slug' => 'ai_openai_model',
                    'type' => 'text',
                    'options' => null,
                    'value' => 'gpt-4o-mini',
                    'is_required' => true,
                    'placeholder' => 'gpt-4o-mini',
                    'description' => 'Tên model dùng để trả lời khách. gpt-4o-mini rẻ và đủ tốt cho tư vấn; đổi sang model mạnh hơn nếu cần.',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 2,
                ],
                [
                    'name' => 'Base URL',
                    'slug' => 'ai_openai_base_url',
                    'type' => 'text',
                    'options' => null,
                    'value' => 'https://api.openai.com/v1',
                    'is_required' => true,
                    'placeholder' => 'https://api.openai.com/v1',
                    'description' => 'Chỉ đổi khi dùng proxy hoặc dịch vụ tương thích OpenAI. Mặc định giữ nguyên.',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 3,
                ],
                [
                    'name' => 'API Timeout (giây)',
                    'slug' => 'ai_timeout',
                    'type' => 'number',
                    'options' => null,
                    'value' => '60',
                    'is_required' => true,
                    'placeholder' => '60',
                    'description' => 'Thời gian chờ tối đa phản hồi từ GPT',
                    'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 1]),
                    'attributes' => null,
                    'order' => 4,
                ],
                [
                    'name' => 'System Prompt (Kịch bản)',
                    'slug' => 'ai_system_prompt',
                    'type' => 'textarea',
                    'options' => null,
                    'value' => 'Bạn là nhân viên tư vấn ảo của '.config('brand.name').', tên là trợ lý '.config('brand.short').'. Nhiệm vụ của bạn là hỗ trợ khách hàng trả lời về sản phẩm, trạng thái đơn hàng một cách thân thiện, ngắn gọn và chính xác. Trả lời trực tiếp vào vấn đề, không dài dòng. Không bao giờ tiết lộ bạn là AI trừ khi bị ép.',
                    'is_required' => true,
                    'placeholder' => 'Nhập kịch bản...',
                    'description' => 'Chỉ dẫn cách AI trả lời, không cần nhập biến. Hệ thống sẽ tự ghép context đơn hàng vào.',
                    'validation' => json_encode(['required' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 5,
                ],
                [
                    'name' => 'Các tình huống tư vấn mẫu',
                    'slug' => 'ai_knowledge_base',
                    'type' => 'textarea',
                    'options' => null,
                    'value' => "DƯỚI ĐÂY LÀ CÁC QUY TẮC TƯ VẤN SẢN PHẨM KHUNG & ẢNH BẮT BUỘC TUÂN THỦ:\n\n1. Khung LT4 (gồm LT4A, LT4B): CHỈ lắp được cho ảnh từ cỡ 70x110 trở xuống. Ảnh 80x120 KHÔNG lắp được loại này.\n2. Ảnh 100x150: Phải tư vấn lắp khung từ Q2 trở lên. KHÔNG TƯ VẤN KHUNG Q1 vì yếu dễ gãy. Đồng thời loại này KHÔNG LẮP ĐƯỢC mã LT4.\n3. Mã khung Q4: Do có bản to hơn 10cm, CHỈ lắp cho cỡ từ 60x90 trở lên. Nếu khách kiên quyết lắp cho cỡ 50x75 thì báo giá như cỡ 60x90.\n4. Ưu đãi Ảnh 8k phẳng: Nếu làm ảnh từ 90x130 trở lên và tráng 8k phẳng sẽ ĐƯỢC TẶNG KÈM gông sắt bắt phía sau (trị giá 350k) giúp hạn chế cong nhênh khi treo lâu dài.\n5. Ảnh bọc viền: CHỈ lắp được vào khung dòng Q, LT1, LT2, LT3. Các khung khác từ chối.\n6. Ảnh 8k phẳng & Viền: CHỈ lắp được các mã khung thông thường, TUYỆT ĐỐI KHÔNG làm bọc viền được vì meca dày sẽ không nhét vừa viền.\n7. Kích thước tiêu chuẩn ảnh 8k phẳng chỉ cố định ở các mốc: 20x30, 30x45, 60x90, 70x110, 80x120, 90x130, 100x150, 120x180, 120x240. KHÁCH IN LỠ CỠ THÌ PHẢI BÁO GIÁ THEO CỠ TO HƠN GẦN NHẤT.\n8. Các mã khung LT1, LT2, LT3: Cấu tạo là bắn đinh ghim vào ảnh nên việc tháo ra thay khung cực kỳ bất tiện. Khách muốn tự thay thì Lab sẽ gửi kèm Vít, Lá Sắt và hướng dẫn, hoặc khách phải gửi về xưởng nhờ thay hộ.\n9. Khung hợp kim (AL1, AL2, AL3, AL4): Bắn đinh xuyên thủng qua khung, nên mài mòn tháo ra sẽ HỎNG KHUNG, KHÔNG DÙNG LẠI được khung cũ nếu lỡ tháo.\n10. Ảnh LED & Viền Đen: LUÔN PHẢI CÓ một viền đen dày tầm 1.3cm bao quanh để che giấu thanh đèn hắt LED bên dưới kính. Giải thích cho khách là KHÔNG THỂ BỎ ĐƯỢC cái viền phào đen này.\n11. Bề mặt Kính & LED: Do được in trực tiếp lên kính cường lực nên chống va chạm và khả năng chịu xước cực kỳ xuất sắc.\n12. Kích thước Ảnh Kính (không LED): CHỈ cố định ở 2 cỡ là 60x90 và 80x120. KHÔNG LÀM RA NGOÀI HAI CỠ NÀY!",
                    'is_required' => false,
                    'placeholder' => 'Nhập các tình huống xử lý oái ăm của khách hàng...',
                    'description' => 'Nhập các ví dụ, chính sách cụ thể để AI dựa vào trả lời.',
                    'validation' => json_encode(['nullable' => true, 'string' => true]),
                    'attributes' => null,
                    'order' => 6,
                ],
            ],
        ];

        return $fieldsMap[$slug] ?? [];
    }
}
