<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Accountant\ProductPushService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Đẩy danh mục sản phẩm đang bán sang danh mục vật tư hàng hoá bên kế toán.
 *
 * Chạy theo LỊCH mỗi giờ (xem `routes/console.php`) để hai danh mục bám nhau, và chạy tay
 * được sau một đợt nhập bảng giá — thay vì chờ kế toán bấm `accountant:sync-products` để KÉO
 * về (cơ chế cũ, và cơ chế cũ ghi cứng `uom = 'Chiếc'` đè lên đơn vị tính kế toán tự khai).
 *
 * ⚠️ ĐÂY LÀ LỆNH SỬA SỔ KẾ TOÁN, KHÔNG PHẢI LỆNH ĐỌC.
 * Nó gửi `overwrite = true` (cho kế toán thay tên / giá bán / nhóm vật tư / trạng thái bán)
 * và, trừ khi có `--no-deactivate`, gửi thêm một lượt quét TẮT mọi mã kế toán đang có mà bên
 * in ảnh không còn bán. Vì vậy chế độ mặc định là CHẠY THỬ, phải gõ `--apply` mới gửi thật.
 *
 * 🚨 CHẠY THỬ LÀ HỎI KẾ TOÁN, KHÔNG PHẢI ĐOÁN Ở NHÀ.
 * Bảng in ra lấy từ CÂU TRẢ LỜI của kế toán (`dry_run = true`, họ tính hết rồi không ghi gì),
 * chứ không phải in lại dữ liệu phía gửi. In dữ liệu phía gửi thì không một chữ nào nói về
 * cái SẮP BỊ ĐÈ và cái SẮP BỊ TẮT — đúng cái lỗi `customer:push-accountant` đã phải sửa.
 *
 * 🚨 BẢNG "SẼ BỊ TẮT" KHÔNG BAO GIỜ ĐƯỢC CẮT BỚT DÒNG. Đo trên sổ thật 08/09/2026: 144 mã
 * thừa, trong đó 42 mã ĐANG DÙNG THẬT — 29 mã trên 542 dòng hoá đơn, 13 mã trong bảng giá,
 * riêng `AP60904K-VB` có 247 dòng với dòng gần nhất là hôm nay. Cắt bảng đó ở 15 dòng là
 * giấu đi đúng phần người vận hành phải đọc trước khi gõ `--apply`.
 */
class PushProductsToAccountant extends Command
{
    protected $signature = 'product:push-accountant
        {--chunk=200 : Số sản phẩm mỗi lần gọi}
        {--apply : Gửi thật; bỏ cờ này thì hỏi kế toán xem sẽ đổi cái gì}
        {--all : In hết danh sách sẽ gửi (mặc định cắt ở 15 dòng)}
        {--no-deactivate : KHÔNG tắt mã thừa bên kế toán (bỏ hẳn lượt quét)}';

    protected $description = 'Đẩy sản phẩm đang bán sang danh mục vật tư hàng hoá bên kế toán';

    /**
     * Số dòng của bảng phụ "SẼ GỬI" khi không có `--all`.
     *
     * CHỈ áp cho bảng phụ đó. Bảng GHI ĐÈ và bảng SẼ BỊ TẮT không bao giờ bị cắt — chúng là
     * lưới an toàn, cắt bớt chúng là quay lại đúng cái lỗi đã phải sửa ở lệnh khách hàng.
     */
    private const PREVIEW_ROWS = 15;

    /**
     * Tên tiếng Việt của 4 ô bị ghi đè, để bảng đọc được mà không phải tra cột DB.
     * Khoá bám `ProductPushService::OVERWRITABLE_FIELDS`, tức tên CỘT bên `items`.
     */
    private const FIELD_LABELS = [
        'name' => 'Tên mặt hàng',
        'sale_price' => 'Giá bán',
        'product_group_id' => 'Nhóm vật tư',
        'is_active' => 'Trạng thái bán',
    ];

    public function handle(ProductPushService $service): int
    {
        $endpoint = $service->resolveEndpoint();

        if ($endpoint === null) {
            $this->error('Chưa cấu hình ACCOUNTANT_ITEM_ENDPOINT / ACCOUNTANT_SYNC_ENDPOINT — không biết đẩy đi đâu.');

            return self::FAILURE;
        }

        if ((string) config('services.accountant_sync.token') === '') {
            $this->error('Chưa cấu hình ACCOUNTANT_SYNC_TOKEN.');

            return self::FAILURE;
        }

        $query = $service->pushableQuery();
        $total = (clone $query)->count();

        if ($total === 0) {
            $this->warn('Không có sản phẩm nào đang bán — không gửi gì cả.');

            return self::SUCCESS;
        }

        $this->line("Có {$total} sản phẩm đang bán thuộc diện đẩy.");

        if ($this->deactivatesMissing()) {
            $this->line('Sau khi đẩy sẽ QUÉT mã thừa bên kế toán và TẮT chúng (--no-deactivate để bỏ bước này).');
        } else {
            $this->line('KHÔNG quét mã thừa (--no-deactivate) — mã kế toán đang có mà bên in ảnh đã bỏ bán sẽ vẫn hiện trong ô chọn.');
        }

        if (! $this->option('apply')) {
            return $this->dryRun($service, $query, $total, $endpoint);
        }

        return $this->apply($service, $query, $total, $endpoint);
    }

    /**
     * CHẠY THỬ — hỏi kế toán "gõ --apply thì đổi cái gì"; kế toán không ghi gì.
     */
    private function dryRun(ProductPushService $service, Builder $query, int $total, string $endpoint): int
    {
        $this->newLine();
        $this->line('Hỏi kế toán xem chạy thật thì đổi cái gì (dry_run = true, kế toán KHÔNG ghi)…');

        // Lô THĂM DÒ đúng MỘT sản phẩm. Bản kế toán chưa vá sẽ nuốt cờ `dry_run` trong im
        // lặng rồi ghi thật mà vẫn trả HTTP 200 (FormRequest dùng `validated()`, khoá không
        // khai trong `rules()` bị loại — bẫy #20) — thăm dò bằng 1 dòng để nếu dính thì chỉ 1
        // mặt hàng phải khôi phục, thay vì cả lô 200.
        $probe = (clone $query)->limit(1)->get();
        $first = $probe->first();
        $probeCode = $first instanceof Product ? $service->resolveCode($first) : '?';
        $probeResult = $service->pushMany($probe, overwrite: true, dryRun: true);

        if (! $probeResult['status']) {
            $this->error('  Kế toán không trả lời được: '.$probeResult['message']);
            $this->newLine();
            $this->warn('KHÔNG xem trước được — và cũng chưa gửi được gì. Sửa đường truyền rồi chạy lại.');

            return self::FAILURE;
        }

        if (! $service->confirmedDryRun($probeResult['data'])) {
            $this->reportDryRunNotHonoured($probeCode, $total);

            return self::FAILURE;
        }

        $created = [];
        $updated = [];
        $overwrites = [];
        $restored = [];
        $unchanged = 0;
        $errors = [];
        $asked = 0;

        $chunkSize = $this->chunkSize($service);

        foreach ($query->lazyById($chunkSize)->chunk($chunkSize) as $batch) {
            $result = $service->pushMany($batch, overwrite: true, dryRun: true);

            if (! $result['status']) {
                $this->error('  Lô lỗi: '.$result['message']);

                return self::FAILURE;
            }

            // Kiểm lại TỪNG lô chứ không chỉ lô thăm dò: kế toán có thể được deploy đè ngay
            // giữa lượt chạy, và một lô ghi thật là một lô không lấy lại được.
            if (! $service->confirmedDryRun($result['data'])) {
                $this->reportDryRunNotHonoured('lô đang gửi (đã hỏi '.$asked.'/'.$total.')', $total);

                return self::FAILURE;
            }

            $created = array_merge($created, $service->codesFrom($result['data']['created'] ?? []));
            $updated = array_merge($updated, $service->codesFrom($result['data']['updated'] ?? []));
            $overwrites = array_merge($overwrites, $service->overwritesFrom($result['data']));
            $restored = array_merge($restored, $service->detailRowsFrom($result['data'], 'restored'));
            $unchanged += count($result['data']['unchanged'] ?? []);
            $errors = array_merge($errors, $service->detailRowsFrom($result['data'], 'errors'));
            $asked += $batch->count();
        }

        $deactivated = [];

        // 🚨 LƯỢT QUÉT HỎNG KHÔNG ĐƯỢC NUỐT MẤT BẢNG XEM TRƯỚC.
        // Bản đầu `return self::FAILURE` ngay tại đây, tức TRƯỚC cả bảng "SẼ GHI ĐÈ" lẫn
        // bảng "SẼ BỊ TẮT" ở dưới — mà lượt quét thì hỏng 100% số lần (trần dòng hai bên
        // lệch nhau, xem `ProductPushService::sweepMissing()`). Người vận hành gõ lệnh xem
        // trước chỉ nhận được đúng một dòng "Lượt quét mã thừa lỗi" và KHÔNG BAO GIỜ đọc
        // được bảng ghi đè — trong khi `config/services.php` lại bắt đọc hết bảng đó làm
        // điều kiện tiên quyết để bật lịch. Quy trình an toàn thành bất khả thi.
        //
        // Vòng lặp theo lô ở trên đã chạy XONG và đã được xác nhận `dry_run` từng lô, nên
        // bảng ghi đè là ĐẦY ĐỦ và phải được in. Ghi lại sự cố rồi in tiếp, và nói to ở
        // CUỐI (chỗ mắt người dừng lại) trước khi trả FAILURE.
        //
        // Khác hẳn nhánh "lô gửi hỏng" ở trên: lô hỏng thì bảng ghi đè THIẾU dòng, in ra là
        // hứa sai về cái `--apply` sẽ làm — nhánh đó vẫn thoát sớm, và đó là chủ ý.
        $sweepFailure = null;
        $sweepWroteForReal = false;

        if ($this->deactivatesMissing()) {
            $sweep = $service->sweepMissing(dryRun: true);

            if (! $sweep['status']) {
                $sweepFailure = $sweep['message'];
            } elseif (! $service->confirmedDryRun($sweep['data'])) {
                $sweepWroteForReal = true;
            } else {
                $deactivated = $service->detailRowsFrom($sweep['data'], 'deactivated');
                $errors = array_merge($errors, $service->detailRowsFrom($sweep['data'], 'errors'));
            }
        }

        $this->newLine();

        if ($overwrites !== []) {
            $this->warn('SẼ GHI ĐÈ '.count($overwrites).' mặt hàng, '.$this->countChanges($overwrites).' ô — đây là phần KHÔNG hoàn tác được:');
            $this->renderOverwriteTable($overwrites, 'KẾ TOÁN ĐANG CÓ', 'SẼ THÀNH');
        } else {
            $this->info('Không mặt hàng nào bị ghi đè: 4 ô nguồn-chuẩn bên kế toán đang trống hoặc đã trùng.');
        }

        $this->renderDeactivateTable($deactivated, 'SẼ BỊ TẮT');

        if ($created !== []) {
            $this->newLine();
            $this->info('SẼ TẠO MỚI '.count($created).' mặt hàng: '.implode(', ', $created));
        }

        if ($restored !== []) {
            $this->newLine();
            $this->warn('SẼ KHÔI PHỤC '.count($restored).' mặt hàng kế toán đã xoá mềm — mã cũ sống lại chứ không đẻ mã mới.');
        }

        $this->renderErrors($errors);

        $this->newLine();
        $this->line(sprintf(
            'Tổng kết chạy thử: hỏi %d sản phẩm — sẽ tạo mới %d, cập nhật %d (ghi đè %d), giữ nguyên %d, TẮT %d, lỗi %d.',
            $asked, count($created), count($updated), count($overwrites), $unchanged, count($deactivated), count($errors),
        ));

        $this->renderOutgoingTable($service, $query, $total);

        if ($sweepWroteForReal) {
            $this->reportDryRunNotHonoured('lượt QUÉT MÃ THỪA', $total);

            return self::FAILURE;
        }

        if ($sweepFailure !== null) {
            $this->newLine();
            $this->error('🚨 KHÔNG xem trước được phần MÃ THỪA: '.$sweepFailure);
            $this->error('   Bảng ở trên vẫn ĐÚNG cho phần ghi đè / tạo mới, nhưng nó KHÔNG nói gì về mã sẽ bị TẮT.');
            $this->error('   Gõ --apply lúc này là chạy một lượt mà phần tắt mã chưa ai xem trước — sửa đường quét rồi chạy lại,');
            $this->error('   hoặc chạy --apply kèm --no-deactivate để chỉ đẩy phần đã xem trước ở trên.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->warn("CHẠY THỬ — kế toán ĐÃ XÁC NHẬN không ghi gì. Đích: {$endpoint}. Thêm --apply để gửi thật.");

        return self::SUCCESS;
    }

    private function apply(ProductPushService $service, Builder $query, int $total, string $endpoint): int
    {
        $created = [];
        $updated = [];
        $overwrites = [];
        $restored = [];
        $deactivated = [];
        $unchanged = 0;
        $failed = 0;
        $failedBatch = false;
        $sent = 0;

        $chunkSize = $this->chunkSize($service);

        foreach ($query->lazyById($chunkSize)->chunk($chunkSize) as $batch) {
            $result = $service->pushMany($batch, overwrite: true);

            if (! $result['status']) {
                $failed += $batch->count();
                $failedBatch = true;
                $this->error('  Lô lỗi: '.$result['message']);

                continue;
            }

            $created = array_merge($created, $service->codesFrom($result['data']['created'] ?? []));
            $updated = array_merge($updated, $service->codesFrom($result['data']['updated'] ?? []));
            $overwrites = array_merge($overwrites, $service->overwritesFrom($result['data']));
            $restored = array_merge($restored, $service->detailRowsFrom($result['data'], 'restored'));
            $unchanged += count($result['data']['unchanged'] ?? []);
            $failed += count($result['data']['errors'] ?? []);
            $sent += $batch->count();

            foreach ($service->detailRowsFrom($result['data'], 'errors') as $error) {
                $this->error('  '.($error['code'] ?? '?').': '.($error['message'] ?? ''));
            }

            $this->line("  đã gửi {$sent}/{$total} sản phẩm…");
        }

        if ($this->deactivatesMissing()) {
            if ($failedBatch) {
                // Danh sách mã còn bán vẫn đầy đủ (lượt quét đọc lại từ DB), nhưng đường
                // truyền đang chập chờn thì TẮT HÀNG LOẠT là việc cuối cùng nên làm lúc này.
                // Fail-safe về phía không làm gì.
                $this->warn('BỎ lượt quét mã thừa vì có lô gửi hỏng — chạy lại lệnh khi đường truyền ổn.');
            } else {
                $sweep = $service->sweepMissing();

                if ($sweep['status']) {
                    $deactivated = $service->detailRowsFrom($sweep['data'], 'deactivated');

                    foreach ($service->detailRowsFrom($sweep['data'], 'errors') as $error) {
                        $failed++;
                        $this->error('  '.($error['code'] ?? '?').': '.($error['message'] ?? ''));
                    }
                } else {
                    $failed++;
                    $this->error('  Lượt quét mã thừa lỗi: '.$sweep['message']);
                }
            }
        }

        $this->report($created, $updated, $overwrites, $restored, $deactivated, $unchanged, $failed, $endpoint);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $created
     * @param  array<int, string>  $updated
     * @param  array<int, array{code: string, changes: array<string, array{from: string, to: string}>, fields: array<int, string>, old: string, new: string}>  $overwrites
     * @param  array<int, array<string, mixed>>  $restored
     * @param  array<int, array<string, mixed>>  $deactivated
     */
    private function report(
        array $created,
        array $updated,
        array $overwrites,
        array $restored,
        array $deactivated,
        int $unchanged,
        int $failed,
        string $endpoint,
    ): void {
        $this->newLine();

        if ($created !== []) {
            $this->info('TẠO MỚI '.count($created).' mặt hàng:');
            foreach ($created as $code) {
                $this->line('  + '.$code);
            }
            $this->newLine();
        }

        if ($overwrites !== []) {
            $this->warn('GHI ĐÈ '.count($overwrites).' mặt hàng, '.$this->countChanges($overwrites).' ô (tên / giá bán / nhóm vật tư / trạng thái bán):');
            $this->renderOverwriteTable($overwrites, 'KẾ TOÁN CŨ', 'ĐÃ THÀNH');
            $this->newLine();
        } elseif ($updated !== []) {
            // Kế toán có báo "đã cập nhật" nhưng không kèm chi tiết ô bị đè. Nói thẳng ra,
            // đừng để người đọc tưởng là không có gì bị ghi đè.
            $this->warn('Kế toán báo cập nhật '.count($updated).' mặt hàng nhưng KHÔNG trả chi tiết ô bị đè:');
            $this->line('  '.implode(', ', array_slice($updated, 0, 40)).(count($updated) > 40 ? ' …' : ''));
            $this->newLine();
        }

        $this->renderDeactivateTable($deactivated, 'ĐÃ TẮT');

        if ($restored !== []) {
            $this->newLine();
            $this->warn('KHÔI PHỤC '.count($restored).' mặt hàng kế toán đã xoá mềm.');
        }

        $this->info(sprintf(
            'Xong. Tạo mới %d, cập nhật %d, giữ nguyên %d, TẮT %d, lỗi %d. Đích: %s',
            count($created), count($updated), $unchanged, count($deactivated), $failed, $endpoint,
        ));

        // Vết để lần ngược khi kế toán kêu "mã hàng tự biến mất khỏi ô chọn": lệnh chạy theo
        // lịch mỗi giờ nên không ai ngồi nhìn màn hình lúc nó chạy.
        //
        // 🚨 Kênh `important` (giữ 60 NGÀY) chứ không phải kênh mặc định (`daily`, 14 ngày):
        // kế toán thường phát hiện vào kỳ đối chiếu cuối tháng — quá 14 ngày là log đã xoay
        // mất đúng lúc cần nhất.
        $context = [
            'created' => $created,
            'updated' => $updated,
            'overwritten' => $overwrites,
            'restored' => $restored,
            'deactivated' => $deactivated,
            'unchanged' => $unchanged,
            'failed' => $failed,
            'deactivate_missing' => $this->deactivatesMissing(),
        ];

        if ($created !== [] || $overwrites !== [] || $deactivated !== [] || $failed > 0) {
            Log::channel('important')->warning('[AccountantSync] Đẩy danh mục sản phẩm sang kế toán — CÓ thay đổi sổ.', $context);

            return;
        }

        // Lượt KHÔNG đổi gì thì để kênh mặc định ở mức `info`, tức prod vứt đi: 24 lượt/ngày
        // báo "không có gì" chỉ làm loãng đúng cái kênh 60 ngày ở trên.
        Log::info('[AccountantSync] Đẩy danh mục sản phẩm sang kế toán, không có gì đổi.', $context);
    }

    /**
     * Bảng phụ: đúng những gì SẼ ĐI qua dây, để đối chiếu khi kế toán hỏi "số này ở đâu ra".
     */
    private function renderOutgoingTable(ProductPushService $service, Builder $query, int $total): void
    {
        $limit = $this->option('all') ? $total : self::PREVIEW_ROWS;

        $this->newLine();
        $this->line($total > $limit
            ? 'Danh sách SẼ GỬI ('.$limit.'/'.$total.' dòng đầu — thêm --all để xem hết '.$total.' dòng):'
            : 'Danh sách SẼ GỬI ('.$total.' dòng):');

        // `$this->table()` chứ không phải `sprintf('%-32s')`: `%-Ns` đệm theo BYTE, mà tên
        // tiếng Việt có dấu là 2-3 byte/ký tự — cột sẽ xô lệch đúng ở những dòng cần đọc
        // nhất. Symfony Console đo theo bề rộng hiển thị.
        $rows = [];

        foreach ((clone $query)->limit($limit)->get() as $product) {
            $rows[] = [
                $service->resolveCode($product),
                mb_substr((string) $product->name, 0, 40),
                $product->price === null ? '—' : number_format((int) $product->price, 0, ',', '.'),
                $product->category?->code ?: '—',
            ];
        }

        if ($total > $limit) {
            $rows[] = ['…', '… và '.($total - $limit).' sản phẩm nữa (--all để xem hết)', '…', '…'];
        }

        $this->table(['MÃ', 'TÊN SẼ GHI SANG KẾ TOÁN', 'GIÁ BÁN', 'NHÓM'], $rows);
    }

    /**
     * Kế toán nhận `dry_run` mà không xác nhận ⇒ phải coi như nó vừa GHI THẬT.
     *
     * Nói thẳng ra và DỪNG. Im lặng chạy tiếp là biến lệnh xem trước thành lệnh ghi đè hàng
     * nghìn dòng danh mục kế toán — đúng thứ cờ này sinh ra để chặn.
     */
    private function reportDryRunNotHonoured(string $probeCode, int $total): void
    {
        $this->newLine();
        $this->error('🚨 KẾ TOÁN KHÔNG XÁC NHẬN dry_run — bản kế toán đang chạy CHƯA hiểu cờ này.');
        $this->error('   Nó trả "ok" mà không kèm result.dry_run = true, nghĩa là RẤT CÓ THỂ nó vừa GHI THẬT.');
        $this->error("   Lô thăm dò: {$probeCode}. DỪNG tại đây — ".max(0, $total - 1).' sản phẩm còn lại KHÔNG được gửi.');
        $this->newLine();
        $this->line('   Việc phải làm:');
        $this->line("     1. Mở mặt hàng {$probeCode} bên kế toán, đối chiếu tên / giá bán / nhóm vật tư / trạng thái bán;");
        $this->line('     2. Vá bên kế toán: khai `dry_run` (và `overwrite`, `deactivate_missing`) trong rules() của');
        $this->line('        FormRequest, bỏ mọi thao tác ghi khi cờ bật, và trả về result.dry_run = true;');
        $this->line('     3. Chạy lại lệnh này (không --apply) để đọc bảng ghi đè cho đúng.');

        Log::channel('important')->warning('[AccountantSync] Chạy thử bị chặn: kế toán không xác nhận dry_run.', [
            'probe' => $probeCode,
            'total' => $total,
            'command' => 'product:push-accountant',
        ]);
    }

    /**
     * Bảng "ô nào, từ gì, thành gì" — MỖI Ô MỘT DÒNG và KHÔNG BAO GIỜ CẮT BỚT.
     *
     * Lặp lại mã ở mọi dòng (thay vì gộp ô) là cố ý: người vận hành hay `grep` một mã trong
     * output đã dán vào chat, gộp ô là dòng giá bán mất mã và tìm không ra.
     *
     * @param  array<int, array{code: string, changes: array<string, array{from: string, to: string}>, fields: array<int, string>, old: string, new: string}>  $overwrites
     */
    private function renderOverwriteTable(array $overwrites, string $beforeHeader, string $afterHeader): void
    {
        $rows = [];

        foreach ($overwrites as $row) {
            if ($row['changes'] === []) {
                // Kế toán trả mã trần, không kèm chi tiết. Nói ra chứ đừng in dòng trống.
                $rows[] = [$row['code'], '(kế toán không trả chi tiết)', '—', '—'];

                continue;
            }

            foreach ($row['changes'] as $field => $change) {
                $rows[] = [
                    $row['code'],
                    self::FIELD_LABELS[$field] ?? $field,
                    $this->cell((string) ($change['from'] ?? '')),
                    $this->cell((string) ($change['to'] ?? '')),
                ];
            }
        }

        $this->table(['MÃ', 'Ô', $beforeHeader, $afterHeader], $rows);
    }

    /**
     * Bảng mã bị TẮT — KHÔNG BAO GIỜ cắt bớt dòng, kể cả khi không có `--all`.
     *
     * Đây là danh sách những mã mà lượt chạy này lấy ra khỏi ô chọn của kế toán. 42/144 mã
     * thừa đo được hôm 08/09/2026 đang nằm trên chứng từ thật; người vận hành phải đọc HẾT
     * danh sách này trước khi gõ `--apply`, nên `--all` không được phép có ý nghĩa ở đây.
     *
     * @param  array<int, array<string, mixed>>  $deactivated
     */
    private function renderDeactivateTable(array $deactivated, string $heading): void
    {
        if ($deactivated === []) {
            return;
        }

        $this->newLine();
        $this->warn($heading.' '.count($deactivated).' mã không còn bán (mặt hàng KHÔNG bị xoá, chứng từ cũ giữ nguyên):');

        $rows = [];

        foreach ($deactivated as $row) {
            $rows[] = [
                (string) ($row['code'] ?? '?'),
                $this->cell((string) ($row['name'] ?? '')),
                $this->cell((string) ($row['reason'] ?? '')),
            ];
        }

        $this->table(['MÃ', 'TÊN BÊN KẾ TOÁN', 'LÝ DO'], $rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $errors
     */
    private function renderErrors(array $errors): void
    {
        if ($errors === []) {
            return;
        }

        $this->newLine();
        $this->error('Kế toán báo '.count($errors).' dòng lỗi:');

        foreach ($errors as $error) {
            // KHÔNG cắt `message`: dòng bị từ chối thường nêu cả hai mã đụng nhau lẫn số
            // chứng từ mỗi bên, và đó đúng là phần cần đọc.
            $this->error('  '.($error['code'] ?? '?').': '.($error['message'] ?? ''));
        }
    }

    /**
     * @param  array<int, array{changes: array<string, array{from: string, to: string}>}>  $overwrites
     */
    private function countChanges(array $overwrites): int
    {
        return array_sum(array_map(static fn (array $row): int => count($row['changes']), $overwrites));
    }

    private function cell(string $value): string
    {
        $value = trim($value);

        return $value === '' ? '(trống)' : mb_substr($value, 0, 60);
    }

    /**
     * Lượt chạy này có quét & tắt mã thừa không.
     *
     * Đọc bằng `filter_var` chứ không `(bool)`: cờ dòng lệnh của Symfony trả `true`/`false`
     * nhưng cùng một câu hỏi ở chỗ khác đọc từ payload/env có thể là chuỗi `"false"` — mà
     * `(bool) "false"` là `true`, tức bật đúng cái nguy hiểm nhất trong tính năng này.
     */
    private function deactivatesMissing(): bool
    {
        return ! filter_var($this->option('no-deactivate'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * `--chunk=0` (hoặc âm) làm `lazyById()` chia lô rỗng và vòng lặp không bao giờ tiến —
     * lệnh treo im lặng thay vì báo lỗi. Chốt sàn ở 1.
     *
     * Và chốt TRẦN theo `ProductPushService::maxRowsPerRequest()`: một `--chunk=6000` gõ tay
     * biến MỌI lô thành 422 ("Mỗi lần đẩy tối đa N sản phẩm.") — cả lô rớt sạch chứ không
     * rớt bớt dòng, nên người gõ thấy lệnh chạy hết mà không dòng nào sang tới sổ. Hạ xuống
     * cho vừa cửa là việc đúng; báo lỗi rồi bắt gõ lại thì chỉ tổ mất một lượt chạy.
     */
    private function chunkSize(ProductPushService $service): int
    {
        return min(max(1, (int) $this->option('chunk')), $service->maxRowsPerRequest());
    }
}
