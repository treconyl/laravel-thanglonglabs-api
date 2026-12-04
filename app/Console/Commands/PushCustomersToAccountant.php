<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Accountant\CustomerPushService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Đẩy khách đã có `customer_code` sang danh mục đối tượng bên kế toán.
 *
 * Chạy theo LỊCH mỗi giờ (xem `routes/console.php`) để hai danh mục bám nhau, và chạy
 * tay được sau khi nạp mã hàng loạt — thay vì chờ `SyncOrderToAccountantJob` tự tạo đối
 * tượng lúc đơn đầu tiên đạt `checked`.
 *
 * ⚠️ TỪ 05/09/2026 KHÔNG CÒN "chạy lại nhiều lần vô hại".
 * Lệnh này gửi `overwrite = true`, tức cho phép bên kế toán GHI ĐÈ 4 ô: tên cửa hàng,
 * người liên hệ, SĐT, email. Vì vậy chế độ mặc định là CHẠY THỬ, phải gõ `--apply` mới
 * gửi thật.
 *
 * 🚨 CHẠY THỬ LÀ HỎI KẾ TOÁN, KHÔNG PHẢI ĐOÁN Ở NHÀ.
 * Bản trước in bảng "tên sẽ ghi sang" lấy từ chính DB bán hàng — toàn dữ liệu phía GỬI,
 * không một chữ nào về cái SẮP BỊ ĐÈ, lại còn cắt ở 15 dòng. Người vận hành nhìn bảng đó
 * rồi yên tâm gõ `--apply` là mất 103 tên và 99 số điện thoại, không hoàn tác được. Nay
 * chạy thử gửi `dry_run = true`; kế toán tính hết, KHÔNG ghi, trả `overwritten` — và lệnh
 * in đúng bảng "kế toán đang có → sẽ thành".
 */
class PushCustomersToAccountant extends Command
{
    protected $signature = 'customer:push-accountant
        {--chunk=100 : Số khách mỗi lần gọi}
        {--apply : Gửi thật; bỏ cờ này thì hỏi kế toán xem sẽ đè lên cái gì}
        {--all : In hết danh sách sẽ gửi (mặc định cắt ở 15 dòng)}
        {--include-unassigned : Đẩy cả khách CHƯA có mã (gửi bằng mã tự sinh KH-{id})}';

    protected $description = 'Đẩy khách hàng đã có mã sang danh mục đối tượng bên kế toán';

    /**
     * Số dòng của bảng phụ "SẼ GỬI" khi không có `--all`.
     *
     * CHỈ áp cho bảng phụ đó. Bảng GHI ĐÈ không bao giờ bị cắt — nó chính là lưới an toàn,
     * cắt bớt nó là quay lại đúng cái lỗi vừa sửa.
     */
    private const PREVIEW_ROWS = 15;

    /**
     * Tên tiếng Việt của 4 ô bị ghi đè, để bảng đọc được mà không phải tra cột DB.
     * Khoá bám `CustomerPushService::OVERWRITABLE_FIELDS`.
     */
    private const FIELD_LABELS = [
        'name' => 'Tên cửa hàng',
        'representative' => 'Người liên hệ',
        'phone' => 'SĐT',
        'email' => 'Email',
        'address' => 'Địa chỉ',
    ];

    public function handle(CustomerPushService $service): int
    {
        $endpoint = $service->resolveEndpoint();

        if ($endpoint === null) {
            $this->error('Chưa cấu hình ACCOUNTANT_SYNC_ENDPOINT — không biết đẩy đi đâu.');

            return self::FAILURE;
        }

        $token = (string) config('services.accountant_sync.token');

        if ($token === '') {
            $this->error('Chưa cấu hình ACCOUNTANT_SYNC_TOKEN.');

            return self::FAILURE;
        }

        $query = $service->pushableQuery((bool) $this->option('include-unassigned'));
        $total = (clone $query)->count();

        if ($total === 0) {
            $this->warn('Chưa khách nào có mã — chạy `customer:import-codes` trước.');

            return self::SUCCESS;
        }

        $this->line("Có {$total} khách thuộc diện đẩy.");

        if (! $this->option('apply')) {
            return $this->dryRun($service, $query, $total, $endpoint);
        }

        return $this->apply($service, $query, $total, $endpoint);
    }

    /**
     * CHẠY THỬ — hỏi kế toán "gõ --apply thì đè lên cái gì"; kế toán không ghi gì.
     */
    private function dryRun(CustomerPushService $service, Builder $query, int $total, string $endpoint): int
    {
        $this->newLine();
        $this->line('Hỏi kế toán xem chạy thật thì đè lên cái gì (dry_run = true, kế toán KHÔNG ghi)…');

        // Lô THĂM DÒ đúng MỘT khách. Bản kế toán chưa vá sẽ nuốt cờ `dry_run` trong im
        // lặng rồi ghi thật mà vẫn trả HTTP 200 (`PartnerSyncRequest` dùng `validated()`,
        // khoá không khai trong `rules()` bị loại) — thăm dò bằng 1 dòng để nếu dính thì
        // chỉ 1 đối tượng phải khôi phục, thay vì cả lô 100.
        $probe = (clone $query)->limit(1)->get();
        $first = $probe->first();
        $probeCode = $first !== null ? $service->resolveCode($first) : '?';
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
        $unchanged = 0;
        $errors = [];
        $asked = 0;

        foreach ($query->lazyById((int) $this->option('chunk'))->chunk((int) $this->option('chunk')) as $batch) {
            $result = $service->pushMany($batch, overwrite: true, dryRun: true);

            if (! $result['status']) {
                $this->error('  Lô lỗi: '.$result['message']);

                return self::FAILURE;
            }

            // Kiểm lại TỪNG lô chứ không chỉ lô thăm dò: kế toán có thể được deploy đè
            // ngay giữa lượt chạy, và một lô ghi thật là một lô không lấy lại được.
            if (! $service->confirmedDryRun($result['data'])) {
                $this->reportDryRunNotHonoured('lô đang gửi (đã hỏi '.$asked.'/'.$total.')', $total);

                return self::FAILURE;
            }

            $created = array_merge($created, $service->codesFrom($result['data']['created'] ?? []));
            $updated = array_merge($updated, $service->codesFrom($result['data']['updated'] ?? []));
            $overwrites = array_merge($overwrites, $service->overwritesFrom($result['data']));
            $unchanged += count($result['data']['unchanged'] ?? []);
            $errors = array_merge($errors, $result['data']['errors'] ?? []);
            $asked += $batch->count();
        }

        $this->newLine();

        if ($overwrites !== []) {
            $this->warn('SẼ GHI ĐÈ '.count($overwrites).' đối tượng, '.$this->countChanges($overwrites).' ô — đây là phần KHÔNG hoàn tác được:');
            $this->renderOverwriteTable($overwrites, 'KẾ TOÁN ĐANG CÓ', 'SẼ THÀNH');
        } else {
            $this->info('Không đối tượng nào bị ghi đè: 4 ô nguồn-chuẩn bên kế toán đang trống hoặc đã trùng.');
        }

        if ($created !== []) {
            $this->newLine();
            $this->info('SẼ TẠO MỚI '.count($created).' đối tượng: '.implode(', ', $created));
        }

        if ($errors !== []) {
            $this->newLine();
            $this->error('Kế toán báo '.count($errors).' dòng lỗi:');
            foreach ($errors as $error) {
                $this->error('  '.($error['code'] ?? '?').': '.($error['message'] ?? ''));
            }
        }

        $this->newLine();
        $this->line(sprintf(
            'Tổng kết chạy thử: hỏi %d khách — sẽ tạo mới %d, cập nhật %d (ghi đè %d), giữ nguyên %d, lỗi %d.',
            $asked, count($created), count($updated), count($overwrites), $unchanged, count($errors),
        ));

        $this->renderOutgoingTable($service, $query, $total);

        $this->newLine();
        $this->warn("CHẠY THỬ — kế toán ĐÃ XÁC NHẬN không ghi gì. Đích: {$endpoint}. Thêm --apply để gửi thật.");

        return self::SUCCESS;
    }

    /**
     * Bảng phụ: đúng những gì SẼ ĐI qua dây, để đối chiếu khi kế toán hỏi "số này ở đâu ra".
     */
    private function renderOutgoingTable(CustomerPushService $service, Builder $query, int $total): void
    {
        $limit = $this->option('all') ? $total : self::PREVIEW_ROWS;

        $this->newLine();
        $this->line($total > $limit
            ? 'Danh sách SẼ GỬI ('.$limit.'/'.$total.' dòng đầu — thêm --all để xem hết '.$total.' dòng):'
            : 'Danh sách SẼ GỬI ('.$total.' dòng):');

        // `$this->table()` chứ không phải `sprintf('%-32s')`: `%-Ns` đệm theo BYTE, mà
        // tên tiếng Việt có dấu là 2-3 byte/ký tự — cột sẽ xô lệch đúng ở những dòng
        // cần đọc nhất. Symfony Console đo theo bề rộng hiển thị.
        $rows = [];

        foreach ((clone $query)->limit($limit)->get() as $user) {
            $rows[] = [
                $service->resolveCode($user),
                mb_substr((string) ($user->shop_name ?: $user->name), 0, 40),
                $user->phone ?: '—',
                $this->previewEmail($service, $user),
            ];
        }

        if ($total > $limit) {
            $rows[] = ['…', '… và '.($total - $limit).' khách nữa (--all để xem hết)', '…', '…'];
        }

        $this->table(['MÃ', 'TÊN SẼ GHI SANG KẾ TOÁN', 'SĐT', 'EMAIL'], $rows);
    }

    /**
     * Kế toán nhận `dry_run` mà không xác nhận ⇒ phải coi như nó vừa GHI THẬT.
     *
     * Nói thẳng ra và DỪNG. Im lặng chạy tiếp là biến lệnh xem trước thành lệnh ghi đè
     * hàng trăm dòng sổ kế toán — đúng thứ cờ này sinh ra để chặn.
     */
    private function reportDryRunNotHonoured(string $probeCode, int $total): void
    {
        $this->newLine();
        $this->error('🚨 KẾ TOÁN KHÔNG XÁC NHẬN dry_run — bản kế toán đang chạy CHƯA hiểu cờ này.');
        $this->error('   Nó trả "ok" mà không kèm result.dry_run = true, nghĩa là RẤT CÓ THỂ nó vừa GHI THẬT.');
        $this->error("   Lô thăm dò: {$probeCode}. DỪNG tại đây — ".max(0, $total - 1).' khách còn lại KHÔNG được gửi.');
        $this->newLine();
        $this->line('   Việc phải làm:');
        $this->line("     1. Mở đối tượng {$probeCode} bên kế toán, đối chiếu tên / người liên hệ / SĐT / email;");
        $this->line('     2. Vá bên kế toán: khai `dry_run` trong PartnerSyncRequest::rules(), bỏ mọi thao tác');
        $this->line('        ghi khi cờ bật, và trả về result.dry_run = true;');
        $this->line('     3. Chạy lại lệnh này (không --apply) để đọc bảng ghi đè cho đúng.');

        Log::channel('important')->warning('[AccountantSync] Chạy thử bị chặn: kế toán không xác nhận dry_run.', [
            'probe' => $probeCode,
            'total' => $total,
        ]);
    }

    private function apply(CustomerPushService $service, Builder $query, int $total, string $endpoint): int
    {
        $created = [];
        $updated = [];
        $overwrites = [];
        $unchanged = 0;
        $failed = 0;
        $sent = 0;

        foreach ($query->lazyById((int) $this->option('chunk'))->chunk((int) $this->option('chunk')) as $batch) {
            $result = $service->pushMany($batch, overwrite: true);

            if (! $result['status']) {
                $failed += $batch->count();
                $this->error('  Lô lỗi: '.$result['message']);

                continue;
            }

            $created = array_merge($created, $service->codesFrom($result['data']['created'] ?? []));
            $updated = array_merge($updated, $service->codesFrom($result['data']['updated'] ?? []));
            $overwrites = array_merge($overwrites, $service->overwritesFrom($result['data']));
            $unchanged += count($result['data']['unchanged'] ?? []);
            $failed += count($result['data']['errors'] ?? []);
            $sent += $batch->count();

            foreach ($result['data']['errors'] ?? [] as $error) {
                $this->error('  '.($error['code'] ?? '?').': '.($error['message'] ?? ''));
            }

            $this->line("  đã gửi {$sent}/{$total} khách…");
        }

        $this->report($created, $updated, $overwrites, $unchanged, $failed, $endpoint);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $created
     * @param  array<int, string>  $updated
     * @param  array<int, array{code: string, changes: array<string, array{from: string, to: string}>, fields: array<int, string>, old: string, new: string}>  $overwrites
     */
    private function report(array $created, array $updated, array $overwrites, int $unchanged, int $failed, string $endpoint): void
    {
        $this->newLine();

        if ($created !== []) {
            $this->info('TẠO MỚI '.count($created).' đối tượng:');
            foreach ($created as $code) {
                $this->line('  + '.$code);
            }
            $this->newLine();
        }

        if ($overwrites !== []) {
            // "Ghi đè TÊN N đối tượng" là cách nói sai: cờ `overwrite` phủ 4 ô, và đo
            // thật 05/09 thì số dòng bị thay SĐT (99) gần bằng số dòng đổi tên (103).
            // Đếm ĐỐI TƯỢNG bị đè bất kỳ ô nào, rồi nói thêm tổng số Ô.
            $this->warn('GHI ĐÈ '.count($overwrites).' đối tượng, '.$this->countChanges($overwrites).' ô (tên cửa hàng / người liên hệ / SĐT / email):');
            $this->renderOverwriteTable($overwrites, 'KẾ TOÁN CŨ', 'ĐÃ THÀNH');
            $this->newLine();
        } elseif ($updated !== []) {
            // Kế toán có báo "đã cập nhật" nhưng không kèm chi tiết ô bị đè. Nói thẳng
            // ra, đừng để người đọc tưởng là không có gì bị ghi đè.
            $this->warn('Kế toán báo cập nhật '.count($updated).' đối tượng nhưng KHÔNG trả chi tiết ô bị đè:');
            $this->line('  '.implode(', ', array_slice($updated, 0, 40)).(count($updated) > 40 ? ' …' : ''));
            $this->newLine();
        }

        $this->info(sprintf(
            'Xong. Tạo mới %d, cập nhật %d, giữ nguyên %d, lỗi %d. Đích: %s',
            count($created), count($updated), $unchanged, $failed, $endpoint,
        ));

        // Vết để lần ngược khi kế toán kêu "tên tự đổi": lệnh chạy theo lịch mỗi giờ nên
        // không ai ngồi nhìn màn hình lúc nó chạy.
        //
        // 🚨 Kênh `important` (giữ 60 NGÀY) chứ không phải kênh mặc định (`daily`, 14
        // ngày): đây là dấu vết SỬA SỔ KẾ TOÁN, cùng loại với `SyncOrderToAccountantJob`
        // (`app/Jobs/SyncOrderToAccountantJob.php:109`). Kế toán thường phát hiện "tên tự
        // đổi" vào kỳ đối chiếu cuối tháng — quá 14 ngày thì log đã xoay mất đúng lúc
        // cần nhất, còn 60 ngày thì vẫn lần ra được ai/lượt nào đã đè.
        //
        // Vẫn giữ mức `warning`: kênh `important` nhận từ `info` trở lên nên `info` cũng
        // vào được, nhưng đây là thay đổi sổ chứ không phải ghi chú vận hành.
        $context = [
            'created' => $created,
            'updated' => $updated,
            'overwritten' => $overwrites,
            'unchanged' => $unchanged,
            'failed' => $failed,
        ];

        if ($created !== [] || $overwrites !== [] || $failed > 0) {
            Log::channel('important')->warning('[AccountantSync] Đẩy danh mục khách sang kế toán — CÓ thay đổi sổ.', $context);

            return;
        }

        // Lượt KHÔNG đổi gì thì để kênh mặc định ở mức `info`, tức prod vứt đi: 24
        // lượt/ngày báo "không có gì" chỉ làm loãng đúng cái kênh 60 ngày ở trên.
        Log::info('[AccountantSync] Đẩy danh mục khách sang kế toán, không có gì đổi.', $context);
    }

    /**
     * Bảng "ô nào, từ gì, thành gì" — MỖI Ô MỘT DÒNG và KHÔNG BAO GIỜ CẮT BỚT.
     *
     * Lặp lại mã ở mọi dòng (thay vì gộp ô) là cố ý: người vận hành hay `grep` một mã
     * trong output đã dán vào chat, gộp ô là dòng SĐT mất mã và tìm không ra.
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
     * Email tự sinh bị `CustomerPushService::resolveEmail()` loại khỏi payload — bảng xem
     * trước phải nói đúng thứ SẼ ĐI, không phải thứ đang nằm trong `users.email`.
     *
     * Hỏi thẳng service chứ KHÔNG chép lại danh sách tên miền: hai bản sao lệch nhau là
     * bảng xem trước hứa một đằng còn payload gửi một nẻo.
     */
    private function previewEmail(CustomerPushService $service, User $user): string
    {
        $email = $service->resolveEmail($user);

        if ($email !== null) {
            return $email;
        }

        return trim((string) $user->email) === '' ? '—' : '(tự sinh — không gửi)';
    }
}
