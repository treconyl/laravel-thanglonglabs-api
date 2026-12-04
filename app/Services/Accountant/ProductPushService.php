<?php

namespace App\Services\Accountant;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Đẩy danh mục sản phẩm sang danh mục vật tư hàng hoá bên kế toán (`/api/item-sync`).
 *
 * MỘT CHIỀU, in ảnh → kế toán. Kế toán tự khai mặt hàng thì mặt hàng đó ở lại bên kế toán:
 * không có đường nào trong lớp này đọc hay ghi ngược về sổ của họ ngoài chính lượt POST này.
 *
 * Dùng chung cho ba chỗ: 6 hook ghi trên màn Sản phẩm (đẩy ngay cái vừa sửa), lệnh
 * `product:push-accountant` (lưới vét cả danh mục) và nút "Đồng bộ kế toán" trên màn admin.
 *
 * KHÔNG BAO GIỜ ném lỗi ra ngoài: admin bấm Lưu sản phẩm là việc của hệ bán hàng, kế toán
 * có sập cũng không được phép chặn hay rollback. Hỏng thì ghi log.
 *
 * ⚠️ BA CỜ, VÀ CẢ BA ĐỀU FAIL-SAFE VỀ PHÍA KHÔNG LÀM GÌ.
 * Gửi TƯỜNG MINH kể cả khi bằng false — bên kế toán đọc `false` rõ hơn là đọc "không thấy
 * khoá nào" rồi tự đoán; thiếu khoá thì hợp đồng bắt họ hiểu là false.
 *
 *   `overwrite` — cho kế toán THAY giá trị đang có của đúng 4 ô mà hệ bán hàng là nguồn
 *      chuẩn: `name`, `sale_price`, `product_group_id`, `is_active` (xem
 *      `OVERWRITABLE_FIELDS`). False = nếp cũ "chỉ điền ô trống".
 *   `dry_run` — kế toán tính hết rồi KHÔNG ghi gì, chỉ trả về danh sách sẽ đổi.
 *   `deactivate_missing` — mã bên kế toán không còn nằm trong danh sách đang bán thì bị đặt
 *      `is_active = false`. XEM CHỐT AN TOÀN Ở `pushMany()` TRƯỚC KHI ĐỤNG VÀO CỜ NÀY.
 *
 * 🚨 18 Ô KẾ TOÁN TỰ KHAI, TUYỆT ĐỐI KHÔNG ĐỘNG TỚI. Payload CỐ Ý không mang `uom`,
 * `uom_1`/`factor_1`, `uom_2`/`factor_2`, `min_stock`, `max_stock`, `cost_price`,
 * `item_type`, 6 tài khoản hạch toán, `default_warehouse_code`, `product_code`, `barcode` —
 * bên in ảnh không có khái niệm tương ứng nên mọi giá trị ta gửi cho chúng đều là số bịa.
 * Cơ chế KÉO VỀ hiện tại (`ProductSyncService` bên kế toán) ghi cứng `'uom' => 'Chiếc'` cho
 * mọi dòng và để `uom` trong danh sách cột được update — giữ nết đó là xoá sạch 38 dòng đơn
 * vị tính "Bộ" kế toán tự khai. Ta gửi đúng 7 khoá của hợp đồng dây, không hơn.
 *
 * 🚨 KHÔNG CÓ ĐƯỜNG NÀO XOÁ MẶT HÀNG. Đo trên sổ thật 08/09/2026: 144 mã bên kế toán không
 * còn trong danh sách đang bán, trong đó 42 mã ĐANG DÙNG THẬT — 29 mã nằm trên 542 dòng hoá
 * đơn, 13 mã nằm trong bảng giá, riêng `AP60904K-VB` có 247 dòng với dòng gần nhất là hôm
 * nay. Xoá là chứng từ cũ mất mã hàng. Mức mạnh nhất tính năng này được phép là TẮT
 * (`is_active = false`): chứng từ cũ giữ nguyên, ô chọn mới không còn mã chết. Thấy mình sắp
 * viết `delete()` cho một mặt hàng thì dừng lại, sai rồi.
 *
 * CỐ Ý không đọc `ACCOUNTANT_SYNC_ENABLED` ở đây: cờ đó gác luồng TỰ ĐỘNG (6 hook trong
 * `ProductController`), còn `product:push-accountant` là lệnh người gõ tay để xử phần tồn —
 * gõ rồi mà im lặng không gửi vì một biến .env là kiểu hỏng khó chịu nhất.
 */
class ProductPushService
{
    /**
     * Bốn ô mà hệ bán hàng được coi là NGUỒN CHUẨN, tức bốn ô `overwrite = true` cho phép
     * kế toán thay giá trị đang có. Thứ tự ở đây là thứ tự hiển thị trong bảng xem trước.
     *
     * Tên khoá bám đúng tên CỘT bên `items` (`sale_price`, không phải `price`) — đây là khoá
     * của `result.overwritten[].changes` mà kế toán trả về, chứ không phải khoá của payload
     * ta gửi đi (payload dùng `price`, xem `rowFor()`).
     *
     * 🚨 `is_active` là boolean NOT NULL bên kế toán nên KHÔNG có khái niệm "ô trống": với
     * `overwrite = false` thì trạng thái bán/ngừng bán KHÔNG BAO GIỜ đổi. Đó là lý do
     * `pushDeactivations()` ép `overwrite = true` — tắt một mã mà gửi kèm `overwrite = false`
     * là gửi một lượt không làm gì cả, và không một dòng lỗi nào báo.
     */
    public const OVERWRITABLE_FIELDS = ['name', 'sale_price', 'product_group_id', 'is_active'];

    /**
     * Trần độ dài của hợp đồng dây (`code` string max 50, `name` max 255).
     *
     * Đo 08/09/2026 trên 2.177 sản phẩm đang bán: mã dài nhất 30 ký tự, tên dài nhất 28 —
     * chưa dòng nào chạm trần. Vẫn phải chốt vì một dòng quá dài làm kế toán trả 422 cho CẢ
     * LÔ chứ không riêng dòng đó (đúng bài học `resolveEmail()` của `CustomerPushService`:
     * chuỗi rỗng ở một dòng đánh rớt 100 dòng còn lại).
     *
     * 🚨 PUBLIC vì đây là NGUỒN CHUẨN của câu hỏi "mã dài bao nhiêu thì còn đồng bộ được",
     * và bốn chỗ SINH RA mã phải bám theo nó: `ProductStoreRequest`, `ProductUpdateRequest`,
     * `ImportProductWorkbookService::parse()` và `ProductController::duplicate()`. Tới
     * 08/09/2026 cả bốn chỗ đó còn cho tới 80 ký tự trong khi `items.code` bên kế toán là
     * varchar(50) — và hậu quả KHÔNG dừng ở "một dòng không sang được":
     *
     *   một sản phẩm ĐANG BÁN mà `isPushable()` loại vì mã dài ⇒ payload thiếu đúng 1 dòng
     *   ⇒ `coversWholeCatalog()` sai ⇒ `pushMany()` HẠ cờ `deactivate_missing` ⇒ lượt quét
     *   mã thừa chết vĩnh viễn, cho cả nút bấm, cả lệnh, cả lịch chạy mỗi giờ.
     *
     * Tức một admin gõ mã 60 ký tự làm 144 mã chết bên kế toán ở lại trong ô chọn lập chứng
     * từ, mà không ai nối được hai việc đó với nhau. Vì thế luật hợp lệ ở BỐN chỗ trên đọc
     * thẳng hằng này chứ không chép lại con số.
     */
    public const MAX_CODE_LENGTH = 50;

    private const MAX_NAME_LENGTH = 255;

    /**
     * Trần SỐ DÒNG mỗi lượt POST, khi `.env` không khai gì.
     *
     * 🚨 KHÔNG phải con số chọn cho đẹp: nó là bản sao của
     * `ItemSyncRequest::MAX_PRODUCTS_PER_REQUEST` bên kế toán, và vượt trần là HTTP 422 cho
     * CẢ lượt gọi — rớt sạch chứ không rớt bớt dòng.
     *
     * Bản đầu của hai bên khai 500, và trần đó ĐÃ GIẾT tính năng tắt mã thừa từ lúc viết
     * ra: `sweepMissing()` phải gửi TRỌN danh mục trong MỘT request (kế toán so mã thừa với
     * chính payload đó nên không có cách nào chia lô), mà 08/09/2026 có 2.177 sản phẩm đang
     * bán. Mọi lượt quét ăn 422 ⇒ nút "Đồng bộ kế toán" báo thất bại SAU KHI đã ghi đè xong
     * cả danh mục, còn lệnh chạy thử thoát TRƯỚC khi kịp in bảng xem trước — đúng cái bảng
     * mà `config/services.php` bắt đọc hết trước khi bật lịch. Kế toán nay khai 5.000.
     *
     * Hai bên phải KHỚP. Bên kia đổi trần thì đặt `ACCOUNTANT_ITEM_MAX_ROWS` cho bằng chứ
     * đừng sửa số trong code: hai repo deploy lệch nhau, và số cứng ở bên gửi sẽ lệch số
     * cứng ở bên nhận đúng vào lúc không ai nhìn.
     */
    private const DEFAULT_MAX_ROWS_PER_REQUEST = 5000;

    private const MAX_CATEGORY_CODE_LENGTH = 50;

    private const MAX_CATEGORY_NAME_LENGTH = 255;

    /**
     * Trần chờ kế toán trả lời, tính bằng giây.
     *
     * Mặc định 30 cho lệnh cron (chạy nền, chậm cũng không ai đợi). Đường NÚT BẤM phải hạ
     * xuống: PHP-FPM có `request_terminate_timeout = 100`, nên vài lô chậm liên tiếp là
     * request chết lặng giữa chừng, admin nhìn thấy "lỗi mạng" trong khi kế toán đã ghi xong
     * một phần.
     */
    private int $timeoutSeconds = 30;

    /**
     * Đẩy MỘT sản phẩm (hook admin bấm Lưu).
     *
     * ⚠️ `overwrite` mặc định TRUE — NGƯỢC với `CustomerPushService::push()`, và có lý do.
     * Bốn ô ở `OVERWRITABLE_FIELDS` không phải thứ kế toán tự khai: tên mặt hàng, giá bán,
     * nhóm vật tư và trạng thái bán đều do bảng giá bên in ảnh quyết định, còn 18 ô kế toán
     * thật sự tự khai (đơn vị tính, tài khoản hạch toán, định mức tồn) thì payload này không
     * mang theo, nên không có gì để mà đè nhầm. Đổi giá một sản phẩm rồi kế toán vẫn xuất hoá
     * đơn theo giá cũ mới là cái hỏng.
     *
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    public function push(Product $product, bool $overwrite = true): array
    {
        return $this->pushMany(collect([$product]), $overwrite);
    }

    /**
     * Không phải singleton (không bind ở service provider nào) nên `app()` luôn trả bản mới —
     * đổi trần chờ ở một call-site không ảnh hưởng call-site khác.
     */
    public function withTimeout(int $seconds): self
    {
        $this->timeoutSeconds = max(5, $seconds);

        return $this;
    }

    /**
     * Trần chờ đang áp cho lớp này.
     *
     * PUBLIC để test canh được rằng ĐƯỜNG HOOK có hạ trần: `withTimeout()` không để lại dấu
     * vết nào trên request đã gửi (`Http::fake()` không ghi lại option), nên nếu không đọc
     * được ra thì "hook quên hạ trần chờ" là thứ không bài test nào bắt được — và đó đúng là
     * cách nó nằm im tới 08/09/2026.
     */
    public function timeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }

    /**
     * Đẩy một lô sản phẩm ĐANG BÁN.
     *
     * 🚨 SẢN PHẨM ĐÃ TẮT KHÔNG BAO GIỜ LỌT VÀO ĐÂY. `isPushable()` loại thẳng chúng, và đó
     * là chốt chứ không phải bộ lọc tiện tay: gửi một mã đã tắt qua đường này với
     * `overwrite = true` sẽ ghi `is_active = false` xuống sổ kế toán qua một hàm mà tên gọi
     * không hề nói rằng nó tắt mặt hàng. Muốn tắt thì gọi `pushDeactivations()` — tên hàm
     * phải nói ra việc nó làm, vì đây là đường duy nhất trong tính năng này làm mất một mã
     * khỏi ô chọn của kế toán.
     *
     * 🚨 CHỐT `deactivate_missing`: CỜ NÀY CHỈ ĐÚNG KHI PAYLOAD LÀ TOÀN BỘ DANH MỤC.
     * Bên kế toán so danh sách trong CHÍNH payload này với danh mục của họ, nên gửi kèm cờ
     * trên một lô 200/2.177 sản phẩm là ra lệnh tắt 1.977 mã còn lại — trong đó có những mã
     * đang nằm trên hoá đơn hôm nay. Không exception, không HTTP lỗi, kế toán làm đúng thứ
     * ta bảo. Vì vậy chốt nằm ở ĐÂY (trong service), không nằm ở chỗ gọi: một call-site mới
     * viết sau này không có cách nào vô tình bật nhầm.
     *
     * Chốt là phép đếm: số dòng thật sự gửi đi phải bằng `pushableQuery()->count()`. Nó bắt
     * luôn trường hợp thứ hai, kín hơn — một sản phẩm đang bán bị `isPushable()` loại vì mã
     * hỏng sẽ thành "mã thừa" dưới mắt kế toán và bị tắt oan. Không khớp thì HẠ cờ xuống
     * false (fail-safe về phía không làm gì) và kêu to trên kênh `important`.
     *
     * @param  Enumerable<int, Product>  $products
     * @param  bool  $overwrite  Cho phép kế toán THAY giá trị đang có của 4 ô nguồn-chuẩn.
     * @param  bool  $dryRun  Chỉ hỏi "chạy thật thì đổi cái gì" — kế toán KHÔNG ghi gì.
     * @param  bool  $deactivateMissing  Tắt mã thừa. CHỈ dùng khi `$products` là cả danh mục.
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    public function pushMany(
        Enumerable $products,
        bool $overwrite = true,
        bool $dryRun = false,
        bool $deactivateMissing = false,
    ): array {
        $payload = $this->payloadFrom($products, forceIsActive: null);

        if ($deactivateMissing && ! $this->coversWholeCatalog(count($payload))) {
            Log::channel('important')->warning('[AccountantSync] HẠ cờ deactivate_missing: lô gửi đi KHÔNG phải cả danh mục.', [
                'rows_in_payload' => count($payload),
                'products_on_sale' => $this->pushableQuery()->count(),
                'reason' => 'Kế toán so mã thừa với chính payload này; gửi cờ trên một lô con là ra lệnh tắt phần còn lại.',
            ]);

            $deactivateMissing = false;
        }

        return $this->send($payload, $overwrite, $dryRun, $deactivateMissing);
    }

    /**
     * TẮT các mã này bên kế toán — đường DUY NHẤT được phép gửi `is_active = false`.
     *
     * Ba chỗ gọi, cả ba đều là "vừa có thứ ngừng bán": `destroy()` (xoá sản phẩm bên in ảnh),
     * `toggleActive()` khi vừa tắt, và `update()`/`import()` khi ô "đang bán" vừa bị bỏ tick.
     *
     * Ép `overwrite = true` và KHÔNG cho chỗ gọi đổi: `items.is_active` là boolean NOT NULL
     * nên bên kế toán không có ô trống nào để mà điền — với `overwrite = false` thì lượt gọi
     * này im lặng không làm gì cả (xem docblock `OVERWRITABLE_FIELDS`).
     *
     * Ép `deactivate_missing = false`: đây là lô một-vài-dòng, đúng cái mà chốt ở `pushMany()`
     * nói tới. Tắt mã thừa là việc của lượt quét cả danh mục, không phải của một cú bấm Lưu.
     *
     * ⚠️ Mã chưa từng có bên kế toán thì lượt này TẠO MỚI nó ở trạng thái đã tắt (hợp đồng
     * dây không có khoá `create_if_missing`, và bịa thêm khoá là bị `validated()` nuốt im
     * lặng — bẫy #20). Chấp nhận: một dòng chết trong danh mục kế toán đúng bằng cái mà
     * `deactivate_missing` để lại, còn rẻ hơn nhiều so với việc để mã vừa xoá vẫn hiện ra
     * cho kế toán chọn. Ngày nào kế toán khai `create_if_missing` thì chỗ này gửi `false`.
     *
     * @param  Enumerable<int, Product>  $products
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    public function pushDeactivations(Enumerable $products, bool $dryRun = false): array
    {
        return $this->send(
            $this->payloadFrom($products, forceIsActive: false),
            overwrite: true,
            dryRun: $dryRun,
            deactivateMissing: false,
        );
    }

    /**
     * LƯỢT QUÉT MÃ THỪA — một lượt gọi mang TOÀN BỘ danh mục đang bán.
     *
     * Đây là hình dạng DUY NHẤT mà `deactivate_missing = true` có nghĩa, nên nó được đóng
     * thành một hàm riêng thay vì để mỗi chỗ gọi tự nhớ (chốt ở `pushMany()` là lưới thứ hai,
     * không phải lý do để bỏ hàm này).
     *
     * 🚨 `overwrite = true`, VÀ ĐỪNG HẠ XUỐNG `false` CHO "AN TOÀN HƠN".
     * Bản đầu tiên của hàm này gửi `false` với lý lẽ nghe rất xuôi: vòng lặp theo lô ở chỗ gọi
     * vừa đẩy xong phần thay đổi rồi, lượt quét chỉ cần trao danh sách mã còn bán, xin đè thêm
     * lần nữa là thêm một cơ hội ghi sai. Sai ở chỗ nó đặt cược vào một chi tiết KHÔNG có
     * trong hợp đồng dây: rằng bên kế toán xử lý `deactivate_missing` ĐỘC LẬP với `overwrite`.
     * Mà `items.is_active` là boolean NOT NULL, tức không có "ô trống" nào để điền, nên một
     * bản kế toán gác mọi thao tác ghi `is_active` sau câu hỏi "có được đè không" sẽ nhận cờ
     * tắt-mã-thừa rồi KHÔNG TẮT GÌ CẢ — không exception, không dòng lỗi, `deactivated` rỗng và
     * đọc y hệt một danh mục sạch. Hai repo đang được sửa song song, đừng đặt cược kiểu đó.
     *
     * Cái giá của `true` thì đo được và bằng không: hàng gửi ở đây là hàng vừa gửi xong ở
     * vòng lặp theo lô, nên đè lại chính là ghi lại đúng giá trị vừa ghi. Và chỗ gọi CỐ Ý chỉ
     * đọc `deactivated` + `errors` từ kết quả lượt quét, không đọc `overwritten`, nên số ô bị
     * đè không bị đếm hai lần.
     *
     * 🚨 BA CÁCH LƯỢT QUÉT NÀY CÓ THỂ KHÔNG QUÉT GÌ MÀ VẪN TRẢ `status = true`, và cả ba
     * đều đã có thật. Đó là lý do hàm này tự kiểm cả trước lẫn sau, thay vì để chỗ gọi đọc
     * `status` rồi kết luận "đã quét xong":
     *
     *  1. VƯỢT TRẦN DÒNG. Cả danh mục qua một cửa hẹp hơn nó là 422 — trường hợp duy nhất
     *     trong ba cái không im lặng, nhưng nó nổ SAU khi cả danh mục đã bị ghi đè xong.
     *     (Hai bên khai 500 tới 08/09/2026, trong khi có 2.177 sản phẩm đang bán: tính năng
     *     tắt mã thừa chưa chạy được lần nào.) Chặn TRƯỚC khi gửi để khỏi bắn cả danh mục
     *     qua dây rồi vứt, và để câu báo lỗi nói đúng bệnh thay vì dán lại body 422.
     *  2. CỜ BỊ HẠ TẠI CHỖ. Chốt đếm ở `pushMany()` hạ `deactivate_missing` xuống false khi
     *     payload không phủ trọn danh mục (một mã hỏng là đủ) — rồi vẫn gửi, vẫn 200, vẫn
     *     `status = true`, `deactivated` rỗng. Màn admin đọc thành "đã quét, danh mục sạch".
     *  3. KẾ TOÁN NUỐT CỜ. `validated()` loại khoá chưa khai trong `rules()` — bẫy #20, đã
     *     dính thật 05/09/2026 với `/api/partner-sync`.
     *
     * Một phép thử bắt cả ba: kế toán phản chiếu `result.deactivate_missing`, nên đòi nó
     * bằng `true` là đòi bằng chứng lượt quét THẬT SỰ đã chạy. Thiếu bằng chứng thì lượt này
     * là THẤT BẠI, không phải "thành công mà không có gì để tắt" — hai câu đó dẫn tới hai
     * hành động trái ngược của người vận hành.
     *
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    public function sweepMissing(bool $dryRun = false): array
    {
        $onSale = $this->pushableQuery()->count();
        $maxRows = $this->maxRowsPerRequest();

        // Danh sách rỗng KHÔNG BAO GIỜ là bằng chứng "cả danh mục ngừng bán" — kế toán cũng
        // từ chối ở phía họ, nhưng đừng bắt một cú POST đi hỏi câu đã biết trả lời.
        if ($onSale === 0) {
            return $this->result(false, 'Không có sản phẩm nào đang bán — KHÔNG quét mã thừa (danh sách rỗng không phải bằng chứng cả danh mục ngừng bán).');
        }

        if ($onSale > $maxRows) {
            Log::channel('important')->error('[AccountantSync] KHÔNG quét được mã thừa: danh mục vượt trần dòng của kế toán.', [
                'products_on_sale' => $onSale,
                'max_rows_per_request' => $maxRows,
                'dry_run' => $dryRun,
                'reason' => 'deactivate_missing so mã thừa với chính payload nên KHÔNG chia lô được; chia lô là ra lệnh tắt phần còn lại của danh mục.',
            ]);

            return $this->result(false, sprintf(
                'KHÔNG quét được mã thừa: %d sản phẩm đang bán mà kế toán chỉ nhận %d dòng mỗi lượt. Lượt quét KHÔNG chia lô được (kế toán so mã thừa với chính payload), nên phải nới trần bên kế toán rồi đặt ACCOUNTANT_ITEM_MAX_ROWS cho bằng.',
                $onSale,
                $maxRows,
            ));
        }

        $result = $this->pushMany(
            $this->pushableQuery()->get(),
            overwrite: true,
            dryRun: $dryRun,
            deactivateMissing: true,
        );

        if (! $result['status']) {
            return $result;
        }

        if (! $this->confirmedDeactivateMissing($result['data'])) {
            Log::channel('important')->error('[AccountantSync] Lượt quét mã thừa KHÔNG được xác nhận — coi như CHƯA quét.', [
                'products_on_sale' => $onSale,
                // CỐ Ý không đếm `created`/`updated`/`unchanged` ở đây: kế toán trả
                // `"unchanged": ""` thay vì `[]` là `count()` ném TypeError, và ném ngay
                // trong nhánh ghi log của một sự cố — mất luôn cái vết duy nhất còn lại.
                'dry_run' => $dryRun,
                'reason' => 'Cờ bị hạ tại chỗ (payload không phủ trọn danh mục) hoặc kế toán không khai deactivate_missing trong rules().',
            ]);

            return $this->result(
                false,
                'Kế toán KHÔNG xác nhận deactivate_missing — mã thừa CHƯA bị tắt. Hoặc cờ đã bị hạ vì payload không phủ trọn danh mục (xem log kênh important để biết mã nào bị loại), hoặc bản kế toán đang chạy chưa khai cờ này trong rules().',
                $result['data'],
            );
        }

        return $result;
    }

    /**
     * Trần số dòng mỗi lượt POST, đọc từ `.env` để hai repo chỉnh được cho khớp nhau mà
     * không phải deploy code.
     *
     * PUBLIC vì `product:push-accountant` phải hạ `--chunk` xuống theo trần này — một
     * `--chunk=600` gõ tay không được phép biến thành 422 cho từng lô.
     */
    public function maxRowsPerRequest(): int
    {
        return max(1, (int) config('services.accountant_sync.item_max_rows', self::DEFAULT_MAX_ROWS_PER_REQUEST));
    }

    /**
     * NGUỒN CHUẨN DUY NHẤT của câu hỏi "sản phẩm nào được đẩy sang kế toán".
     *
     * Lệnh `product:push-accountant`, lịch chạy mỗi giờ và nút "Đồng bộ kế toán" đều gọi hàm
     * này. Chép câu query ra ba nơi là sớm muộn ba đường đẩy ba tập khác nhau, và không ai
     * đối chiếu được vì sao số liệu ba lượt chạy lệch nhau.
     *
     * CHỈ SẢN PHẨM ĐANG BÁN. Đo 08/09/2026: 2.404 sản phẩm, 2.177 đang bán, 227 đã tắt — 227
     * cái tắt không bao giờ nằm trong payload của đường này. Muốn tắt chúng bên kế toán thì
     * đi bằng `pushDeactivations()` (hook) hoặc `sweepMissing()` (lượt quét), chứ không phải
     * bằng cách nới câu query ở đây.
     *
     * Eager-load `category` vì payload mang `category_code`/`category_name` — thiếu nó là
     * 2.177 truy vấn con cho một lượt đẩy.
     */
    public function pushableQuery(): Builder
    {
        return Product::query()
            ->with('category')
            ->where('is_active', true)
            ->orderBy('id');
    }

    /**
     * Bóc danh sách mã ra khỏi `created` / `updated` / `unchanged` của kế toán.
     *
     * Kế toán trả mảng chuỗi, nhưng chấp nhận cả `['code' => ...]` để khỏi vỡ nếu bên kia đổi
     * khuôn — hai repo do hai người sửa cùng lúc.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, string>
     */
    public function codesFrom(array $rows): array
    {
        $codes = [];

        foreach ($rows as $row) {
            if (is_string($row) || is_int($row)) {
                $codes[] = (string) $row;

                continue;
            }

            if (is_array($row) && isset($row['code'])) {
                $codes[] = (string) $row['code'];
            }
        }

        return $codes;
    }

    /**
     * Bóc danh sách "bị ghi đè" ra khỏi `result` của kế toán.
     *
     * KHUÔN THẬT của hợp đồng dây là `changes` LỒNG, không phải `old`/`new` phẳng:
     *
     *     overwritten: [ ['code' => 'AP60904KMVB', 'changes' => [
     *                        'sale_price' => ['from' => 420000, 'to' => 450000],
     *                        'name'       => ['from' => '60x90 4KM', 'to' => '60x90 4KM Viền Bạc'],
     *                    ]] ]
     *
     * Bản `CustomerPushService` từng đi tìm `old`/`from` ở CẤP DÒNG trong khi khuôn thật là
     * `changes` lồng, nên mọi dòng in "(kế toán không trả tên cũ) → (kế toán không trả tên
     * mới)" — lưới an toàn số 1 hỏng đúng chỗ duy nhất nó có tác dụng. Ở đây khuôn `changes`
     * được thử TRƯỚC, các khuôn cũ chỉ là đường lùi.
     *
     * `old`/`new` giữ lại làm bí danh của ô `name` (hoặc ô đầu tiên nếu tên không đổi) cho
     * những chỗ đọc gọn một dòng tóm tắt.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array{code: string, changes: array<string, array{from: string, to: string}>, fields: array<int, string>, old: string, new: string}>
     */
    public function overwritesFrom(array $data): array
    {
        $rows = null;

        foreach (['overwritten', 'renamed', 'renames', 'name_overwrites'] as $key) {
            if (is_array($data[$key] ?? null) && $data[$key] !== []) {
                $rows = $data[$key];
                break;
            }
        }

        if ($rows === null) {
            return [];
        }

        $out = [];

        foreach ($rows as $row) {
            if (is_string($row) || is_int($row)) {
                $out[] = $this->overwriteRow((string) $row, []);

                continue;
            }

            if (! is_array($row)) {
                continue;
            }

            if (isset($row['code'])) {
                $out[] = $this->overwriteRow((string) $row['code'], $this->changesFrom($row));

                continue;
            }

            // Khuôn vị trí: [mã, giá trị cũ, giá trị mới].
            $values = array_values($row);

            if ($values === []) {
                continue;
            }

            $out[] = $this->overwriteRow(
                (string) $values[0],
                (isset($values[1]) || isset($values[2]))
                    ? ['name' => ['from' => (string) ($values[1] ?? ''), 'to' => (string) ($values[2] ?? '')]]
                    : [],
            );
        }

        return $out;
    }

    /**
     * Bóc MỘT nhóm chi tiết của `result` kế toán ra dạng danh sách dòng, GIỮ NGUYÊN hình dạng
     * từng dòng.
     *
     * Dùng cho ba nhóm mà bảng lệnh và modal admin đọc thẳng, mỗi nhóm một khuôn riêng:
     *
     *   deactivated ['code' => 'AP60904K-VB', 'name' => …, 'reason' => 'không còn trong danh sách đang bán']
     *   restored    ['code' => …, 'name' => …, 'deleted_at' => …]
     *   errors      ['code' => …, 'message' => 'Mã "…": …']
     *
     * CỐ Ý không chuẩn hoá khoá và KHÔNG cắt bớt chuỗi: chuẩn hoá là phải biết trước từng
     * khuôn, nên khoá nào bên kế toán thêm sau này sẽ bị nuốt trong im lặng — mà đây đúng là
     * chỗ người vận hành đọc để biết dòng nào KHÔNG ghi được và vì sao.
     *
     * Việc duy nhất nó làm là chặn rác: `array_merge()` với một chuỗi là TypeError ⇒ HTTP 500
     * cho CẢ lượt bấm nút, chỉ vì kế toán trả `"errors": ""` thay vì `[]`. Dòng vô hướng được
     * bọc thành `['code' => …]` chứ không vứt đi — mã là thứ duy nhất lần ngược được.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    public function detailRowsFrom(array $data, string $key): array
    {
        $rows = $data[$key] ?? null;

        if (! is_array($rows)) {
            return [];
        }

        $out = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $row;

                continue;
            }

            if (is_string($row) || is_int($row)) {
                $out[] = ['code' => (string) $row];
            }
        }

        return $out;
    }

    /**
     * Kế toán có THẬT SỰ hiểu `dry_run` không.
     *
     * Câu hỏi này không thừa: FormRequest bên kế toán dùng `$request->validated()`, nên một
     * khoá chưa khai trong `rules()` bị LOẠI trong im lặng — bản kế toán chưa vá sẽ nhận
     * `dry_run` rồi GHI THẬT mà vẫn trả HTTP 200 "ok". Đã dính đúng lỗi này 05/09/2026 với
     * `overwrite`/`dry_run` của `/api/partner-sync`. Không có xác nhận này thì lệnh chạy thử
     * là lệnh ghi đè, và người vận hành không có cách nào biết.
     *
     * Hợp đồng: kế toán ĐANG chạy chế độ chạy thử phải trả `result.dry_run = true`.
     *
     * @param  array<string, mixed>  $data
     */
    public function confirmedDryRun(array $data): bool
    {
        return filter_var($data['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Kế toán có THẬT SỰ chạy bước tắt mã thừa không.
     *
     * Cùng họ với `confirmedDryRun()` và cùng lý do: cờ gửi đi KHÔNG phải bằng chứng cờ được
     * thi hành. Ở đây còn một nguồn sai nữa mà `dry_run` không có — `pushMany()` tự HẠ cờ
     * xuống false khi payload không phủ trọn danh mục, nên lượt gọi vẫn thành công, vẫn
     * `deactivated: []`, và đọc lên y hệt "danh mục đã sạch".
     *
     * Hợp đồng: kế toán phản chiếu `result.deactivate_missing` bằng GIÁ TRỊ ĐÃ DÙNG.
     *
     * @param  array<string, mixed>  $data
     */
    public function confirmedDeactivateMissing(array $data): bool
    {
        return filter_var($data['deactivate_missing'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Mã mặt hàng — KHOÁ NỐI DUY NHẤT giữa hai danh mục.
     *
     * `trim()` và KHÔNG gì khác. Không `strtoupper()`, không bỏ dấu chấm/gạch: mã là danh
     * tính, biến đổi nó ở đây là đẻ ra một mặt hàng thứ hai bên kế toán cho cùng một sản
     * phẩm, rồi từ đó hai mã khớp chính xác hai thứ khác nhau, im lặng hoàn toàn (đúng họ với
     * bẫy #18/#28 bên kế toán). `ProductController::payload()` đã `strtoupper()` lúc LƯU cho
     * đường store/update; đường `import()` thì không, nên trong 2.177 mã đang bán có đúng 1
     * mã không viết hoa toàn bộ (đo 08/09/2026) — chuẩn hoá ở đây là để mã đó lệch khỏi chính
     * nó trong DB in ảnh.
     *
     * PUBLIC vì bảng xem trước của `product:push-accountant` phải in ĐÚNG mã sẽ đi.
     */
    public function resolveCode(Product $product): string
    {
        return trim((string) $product->code);
    }

    /**
     * Suy ra endpoint danh mục vật tư từ endpoint đồng bộ đơn nếu chưa khai riêng — cùng cách
     * `CreateAccountantInvoiceJob` và `CustomerPushService` làm, để thiếu một dòng .env không
     * làm hỏng lặng.
     */
    public function resolveEndpoint(): ?string
    {
        $explicit = trim((string) config('services.accountant_sync.item_endpoint'));

        if ($explicit !== '') {
            return $explicit;
        }

        $orderEndpoint = trim((string) config('services.accountant_sync.endpoint'));

        if ($orderEndpoint === '') {
            return null;
        }

        return str_contains($orderEndpoint, '/order-sync')
            ? str_replace('/order-sync', '/item-sync', $orderEndpoint)
            : rtrim($orderEndpoint, '/').'/../item-sync';
    }

    /**
     * Dựng payload theo ĐÚNG hợp đồng dây, và chỉ đúng 7 khoá của nó.
     *
     * `$forceIsActive` là cách DUY NHẤT gửi `is_active = false` đi: `null` nghĩa là "lấy theo
     * trạng thái thật của sản phẩm", và khi đó `isPushable()` đã loại sạch hàng đã tắt rồi.
     *
     * @param  Enumerable<int, Product>  $products
     * @return array<int, array<string, mixed>>
     */
    private function payloadFrom(Enumerable $products, ?bool $forceIsActive): array
    {
        $models = $products instanceof EloquentCollection
            ? $products
            : EloquentCollection::make($products->all());

        // Lô đi qua hook không chắc đã eager-load như `pushableQuery()`; `loadMissing` chỉ
        // bắn thêm 1 truy vấn cho cả lô, còn đọc `$product->category` trong vòng lặp là N+1.
        $models->loadMissing('category');

        $rows = [];

        foreach ($models as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            // `$forceIsActive === false` là đường TẮT MÃ, đường duy nhất được phép mang
            // hàng đã ngừng bán — mọi đường còn lại đòi sản phẩm phải đang bán.
            if (! $this->isPushable($product, requireOnSale: $forceIsActive === null)) {
                continue;
            }

            $rows[] = $this->rowFor($product, $forceIsActive);
        }

        return $rows;
    }

    /**
     * @return array{code: string, external_id: int|null, name: string, price: int|null, is_active: bool, category_code: string|null, category_name: string|null}
     */
    private function rowFor(Product $product, ?bool $forceIsActive): array
    {
        $category = $product->category;
        $categoryCode = $category !== null ? trim((string) $category->code) : '';

        // Mã nhóm quá dài thì BỎ CẢ CẶP mã/tên nhóm chứ không cắt: `category_code` là khoá
        // tra nhóm vật tư bên kế toán, cắt nó là gieo sản phẩm vào một nhóm khác. Mất nhóm
        // thì kế toán tự xếp, còn xếp nhầm nhóm thì không ai đi soi lại.
        $hasUsableCategory = $categoryCode !== '' && mb_strlen($categoryCode) <= self::MAX_CATEGORY_CODE_LENGTH;

        return [
            'code' => $this->resolveCode($product),
            'external_id' => $product->id === null ? null : (int) $product->id,
            'name' => mb_substr(trim((string) $product->name), 0, self::MAX_NAME_LENGTH),
            'price' => $product->price === null ? null : (int) $product->price,
            'is_active' => $forceIsActive ?? (bool) $product->is_active,
            'category_code' => $hasUsableCategory ? $categoryCode : null,
            'category_name' => $hasUsableCategory
                ? mb_substr(trim((string) $category->name), 0, self::MAX_CATEGORY_NAME_LENGTH)
                : null,
        ];
    }

    /**
     * Dòng này có gửi đi được không.
     *
     * Loại thẳng chứ không cắt cho vừa: `code` là khoá nối, cắt nó là ghi vào nhầm mặt hàng.
     * Và loại MỘT dòng còn hơn để kế toán trả 422 cho CẢ LÔ vì một mã quá dài.
     *
     * 🚨 `requireOnSale` là chốt giữ lời hứa của `pushMany()`: hàng đã tắt bị loại Ở ĐÂY,
     * nên không call-site nào lỡ tay tắt một mã qua một hàm mà tên gọi không nói rằng nó tắt.
     * Chốt này KHÔNG thừa dù `pushableQuery()` đã lọc `is_active` — `push()` (hook bấm Lưu
     * một sản phẩm) và mọi call-site viết sau này đều đưa thẳng model vào `pushMany()`, không
     * đi qua câu query đó. Bản đầu tiên của lớp này viết đúng lời hứa trong docblock mà quên
     * viết cái chốt, và test `sản phẩm đã tắt KHÔNG lọt vào payload` bắt được ngay.
     */
    private function isPushable(Product $product, bool $requireOnSale = true): bool
    {
        $code = $this->resolveCode($product);

        if ($code === '' || mb_strlen($code) > self::MAX_CODE_LENGTH) {
            Log::warning('[AccountantSync] Bỏ qua sản phẩm có mã không gửi được sang kế toán.', [
                'product_id' => $product->id,
                'code' => mb_substr($code, 0, 80),
                'code_length' => mb_strlen($code),
                'max_length' => self::MAX_CODE_LENGTH,
            ]);

            return false;
        }

        if (trim((string) $product->name) === '') {
            Log::warning('[AccountantSync] Bỏ qua sản phẩm chưa có tên — kế toán khai `name` là bắt buộc.', [
                'product_id' => $product->id,
                'code' => $code,
            ]);

            return false;
        }

        if ($requireOnSale && ! $product->is_active) {
            Log::warning('[AccountantSync] Bỏ qua sản phẩm đã ngừng bán — muốn TẮT nó bên kế toán thì gọi pushDeactivations().', [
                'product_id' => $product->id,
                'code' => $code,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Payload có phủ TRỌN danh mục đang bán không — điều kiện sống còn của
     * `deactivate_missing`. Xem chốt ở `pushMany()`.
     */
    private function coversWholeCatalog(int $rowCount): bool
    {
        return $rowCount > 0 && $rowCount === $this->pushableQuery()->count();
    }

    /**
     * @param  array<int, array<string, mixed>>  $payload
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    private function send(array $payload, bool $overwrite, bool $dryRun, bool $deactivateMissing): array
    {
        $endpoint = $this->resolveEndpoint();
        $token = trim((string) config('services.accountant_sync.token'));

        if ($endpoint === null || $token === '') {
            Log::error('[AccountantSync] Chưa cấu hình ACCOUNTANT_SYNC_ENDPOINT / ACCOUNTANT_SYNC_TOKEN — không đẩy sản phẩm đi đâu được.');

            return $this->result(false, 'Chưa cấu hình đường đồng bộ sang kế toán.');
        }

        if ($payload === []) {
            // Trả kèm `dry_run` để `confirmedDryRun()` không báo động nhầm: không gửi gì đi
            // thì hiển nhiên kế toán chưa ghi gì, chứ không phải "kế toán im lặng".
            return $this->result(true, 'Không có sản phẩm nào thuộc diện đẩy sang kế toán.', ['dry_run' => $dryRun]);
        }

        $maxRows = $this->maxRowsPerRequest();

        // Chặn TRƯỚC khi gửi. Vượt trần là 422 cho CẢ lô — rớt sạch chứ không rớt bớt — và
        // câu trả lời của kế toán ("Mỗi lần đẩy tối đa 500 sản phẩm.") đi ngược lên qua ba
        // tầng rồi hiện ra ở màn admin dưới dạng một lỗi trông như lỗi mạng. Chốt ở đây là
        // chốt CHUNG cho mọi call-site: `send()` là cửa duy nhất ra dây.
        if (count($payload) > $maxRows) {
            Log::channel('important')->error('[AccountantSync] KHÔNG gửi: lô vượt trần dòng của kế toán.', [
                'rows' => count($payload),
                'max_rows_per_request' => $maxRows,
                'dry_run' => $dryRun,
                'deactivate_missing' => $deactivateMissing,
            ]);

            return $this->result(false, sprintf(
                'Lô %d dòng vượt trần %d dòng mỗi lượt của kế toán — KHÔNG gửi đi (gửi là 422 cho cả lô). Chia lô nhỏ hơn, hoặc nới trần hai bên rồi đặt ACCOUNTANT_ITEM_MAX_ROWS.',
                count($payload),
                $maxRows,
            ));
        }

        $header = (string) config('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN');

        try {
            $response = Http::withHeaders([$header => $token])
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                // Ba cờ gửi TƯỜNG MINH kể cả khi bằng false — xem docblock lớp.
                ->post($endpoint, [
                    'products' => $payload,
                    'overwrite' => $overwrite,
                    'dry_run' => $dryRun,
                    'deactivate_missing' => $deactivateMissing,
                ]);
        } catch (Throwable $exception) {
            Log::error('[AccountantSync] Gọi danh mục vật tư thất bại.', [
                'endpoint' => $endpoint,
                'rows' => count($payload),
                'dry_run' => $dryRun,
                'deactivate_missing' => $deactivateMissing,
                'message' => $exception->getMessage(),
            ]);

            return $this->result(false, 'Không gọi được hệ thống kế toán: '.$exception->getMessage());
        }

        if (! $response->successful() || ! $response->json('status')) {
            Log::error('[AccountantSync] Kế toán từ chối danh sách sản phẩm.', [
                'http_status' => $response->status(),
                'rows' => count($payload),
                'codes' => array_slice(array_column($payload, 'code'), 0, 50),
                'dry_run' => $dryRun,
                'deactivate_missing' => $deactivateMissing,
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            return $this->result(false, (string) ($response->json('message') ?: 'Kế toán trả về HTTP '.$response->status()));
        }

        return $this->result(true, (string) $response->json('message'), (array) ($response->json('result') ?? []));
    }

    /**
     * Bóc `changes` của MỘT dòng, chấp nhận vài biến thể để khỏi vỡ nếu bên kia đổi khuôn.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, array{from: string, to: string}>
     */
    private function changesFrom(array $row): array
    {
        $changes = [];

        if (is_array($row['changes'] ?? null)) {
            foreach ($row['changes'] as $field => $change) {
                // Biến thể "chỉ trả giá trị mới": ['name' => '60x90 4KM Viền Bạc'].
                if (is_scalar($change)) {
                    $changes[(string) $field] = ['from' => '', 'to' => $this->text($change)];

                    continue;
                }

                if (! is_array($change)) {
                    continue;
                }

                $changes[(string) $field] = [
                    'from' => $this->text($change['from'] ?? $change['old'] ?? $change['before'] ?? ''),
                    'to' => $this->text($change['to'] ?? $change['new'] ?? $change['after'] ?? ''),
                ];
            }
        }

        if ($changes !== []) {
            return $changes;
        }

        // Khuôn phẳng cũ: ['code' => .., 'old' => .., 'new' => ..] — chỉ nói về tên.
        $old = $this->text($row['old'] ?? $row['old_name'] ?? $row['from'] ?? $row['before'] ?? '');
        $new = $this->text($row['new'] ?? $row['new_name'] ?? $row['to'] ?? $row['after'] ?? '');

        return ($old === '' && $new === '') ? [] : ['name' => ['from' => $old, 'to' => $new]];
    }

    /**
     * Ép một giá trị của kế toán về chuỗi đọc được.
     *
     * `sale_price` về dạng số và `is_active` về dạng boolean, nên `(string) false` ra chuỗi
     * RỖNG và bảng xem trước in ô trắng ở đúng dòng "vừa bị tắt" — dòng đáng đọc nhất.
     */
    private function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Đang bán' : 'Ngừng bán';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param  array<string, array{from: string, to: string}>  $changes
     * @return array{code: string, changes: array<string, array{from: string, to: string}>, fields: array<int, string>, old: string, new: string}
     */
    private function overwriteRow(string $code, array $changes): array
    {
        // Ô đại diện cho `old`/`new`: ưu tiên tên (thứ người ta nhìn đầu tiên), không có thì
        // lấy ô đầu tiên có thật — đừng để bí danh rỗng trong khi giá bán vừa bị thay.
        $primary = $changes['name'] ?? (reset($changes) ?: ['from' => '', 'to' => '']);

        return [
            'code' => $code,
            'changes' => $changes,
            'fields' => array_keys($changes),
            'old' => (string) ($primary['from'] ?? ''),
            'new' => (string) ($primary['to'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: bool, message: string, data: array<string, mixed>}
     */
    private function result(bool $status, string $message, array $data = []): array
    {
        return ['status' => $status, 'message' => $message, 'data' => $data];
    }
}
