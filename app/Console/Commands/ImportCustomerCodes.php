<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Accountant\CustomerPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Nạp `users.customer_code` từ file CSV do kế toán chốt.
 *
 * File chỉ cần 2 cột: `ID` (users.id) và `MÃ CHỐT`. Dòng để trống mã thì BỎ QUA,
 * không phải xoá — khách chưa được cấp mã vẫn chạy đường cũ `KH-{id}`.
 *
 * Mặc định CHẠY THỬ, phải `--apply` mới ghi. Mã đã cấp là khoá sổ cái bên kế toán:
 * ghi nhầm rồi sửa lại = chứng từ nằm rải ở hai đối tượng, nên thà bắt gõ thêm 1 cờ.
 */
class ImportCustomerCodes extends Command
{
    protected $signature = 'customer:import-codes
        {file : Đường dẫn file CSV (cột ID + MÃ CHỐT)}
        {--apply : Ghi thật vào DB; bỏ cờ này thì chỉ chạy thử}
        {--force : Cho phép ĐÈ mã cũ của khách đã có mã}';

    protected $description = 'Nạp mã khách hàng (khớp partners.code bên kế toán) từ file CSV';

    public function handle(): int
    {
        $path = (string) $this->argument('file');

        if (! is_readable($path)) {
            $this->error("Không đọc được file: {$path}");

            return self::FAILURE;
        }

        $rows = $this->readCsv($path);

        if ($rows === []) {
            $this->error('File không có dòng nào dùng được. Cần 2 cột "ID" và "MÃ CHỐT".');

            return self::FAILURE;
        }

        [$ok, $skip, $errors] = $this->resolve($rows);

        foreach ($errors as $line) {
            $this->line('  <fg=red>✗</> '.$line);
        }

        $this->newLine();
        $this->line('Đọc được: '.count($rows).' dòng');
        $this->line('  sẽ ghi: <fg=green>'.count($ok).'</>');
        $this->line('  bỏ qua (trống mã / mã không đổi): '.$skip);
        $this->line('  lỗi: '.(count($errors) > 0 ? '<fg=red>'.count($errors).'</>' : '0'));

        if ($errors !== []) {
            $this->newLine();
            $this->error('Có dòng lỗi — sửa file rồi chạy lại. Chưa ghi gì cả.');

            return self::FAILURE;
        }

        if ($ok === []) {
            $this->info('Không có gì để ghi.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->newLine();
            foreach (array_slice($ok, 0, 15) as $row) {
                $this->line(sprintf('  #%-5d %-32s %s → %s', $row['id'], mb_substr($row['ten'], 0, 30), $row['cu'] ?? '(trống)', $row['moi']));
            }
            if (count($ok) > 15) {
                $this->line('  … và '.(count($ok) - 15).' dòng nữa');
            }
            $this->newLine();
            $this->warn('CHẠY THỬ — chưa ghi gì. Thêm --apply để ghi thật.');

            return self::SUCCESS;
        }

        $accountant = app(CustomerPushService::class);
        $syncing = (bool) config('services.accountant_sync.enabled');
        $failed = [];

        // One transaction per row: the accountant renames row by row, so the file cannot be all-or-nothing.
        foreach ($ok as $row) {
            try {
                DB::transaction(function () use ($row, $accountant, $syncing) {
                    $user = User::findOrFail($row['id']);
                    $previousCode = $accountant->resolveCode($user);
                    $user->update(['customer_code' => $row['moi']]);

                    if ($syncing && ($error = $accountant->renameCode($user, $previousCode)) !== null) {
                        throw new RuntimeException($error);
                    }
                });
            } catch (RuntimeException $exception) {
                $failed[] = "#{$row['id']} → {$row['moi']}: {$exception->getMessage()}";
            }
        }

        $this->info('Đã ghi '.(count($ok) - count($failed)).' mã khách hàng.');

        if (! $syncing) {
            $this->warn('Đồng bộ kế toán đang tắt: mã bên kế toán CHƯA đổi.');
        }

        foreach ($failed as $line) {
            $this->error('KHÔNG ghi '.$line);
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<int, array{id: int, code: string, line: int}>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = null;
        $idCol = null;
        $codeCol = null;
        $rows = [];
        $line = 0;

        while (($cells = fgetcsv($handle)) !== false) {
            $line++;

            if ($header === null) {
                // Excel ghi kèm BOM; không cắt thì cột đầu tên là "\xEF\xBB\xBFID" và tìm không ra.
                $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cells[0]);
                $header = array_map(fn ($c) => mb_strtoupper(trim((string) $c)), $cells);
                $idCol = array_search('ID', $header, true);
                $codeCol = array_search('MÃ CHỐT', $header, true);

                if ($idCol === false || $codeCol === false) {
                    fclose($handle);

                    return [];
                }

                continue;
            }

            $id = (int) trim((string) ($cells[$idCol] ?? ''));
            $code = trim((string) ($cells[$codeCol] ?? ''));

            if ($id > 0) {
                $rows[] = ['id' => $id, 'code' => $code, 'line' => $line];
            }
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @param  array<int, array{id: int, code: string, line: int}>  $rows
     * @return array{0: array<int, array{id: int, ten: string, cu: ?string, moi: string}>, 1: int, 2: array<int, string>}
     */
    private function resolve(array $rows): array
    {
        $users = User::whereIn('id', array_column($rows, 'id'))->get()->keyBy('id');
        $ok = [];
        $errors = [];
        $skip = 0;
        $seen = [];

        foreach ($rows as $row) {
            $id = $row['id'];
            $code = $row['code'];
            $at = 'dòng '.$row['line'].' (#'.$id.')';

            if ($code === '') {
                $skip++;

                continue;
            }

            if (! preg_match('/^[A-Za-z0-9._-]+$/', $code) || mb_strlen($code) > 50) {
                $errors[] = "{$at}: mã \"{$code}\" sai định dạng (chỉ chữ/số/. _ -, tối đa 50 ký tự).";

                continue;
            }

            /** @var User|null $user */
            $user = $users->get($id);

            if (! $user) {
                $errors[] = "{$at}: không có user này.";

                continue;
            }

            if ($user->is_staff !== User::IS_USER) {
                $errors[] = "{$at}: {$user->name} là tài khoản nội bộ, không phải khách hàng.";

                continue;
            }

            // Nhân viên (sub-account) dùng chung pháp nhân với chủ shop; sync luôn resolve
            // về chủ nên mã đặt ở đây không bao giờ được dùng tới.
            if ($user->parent_user_id !== null) {
                $errors[] = "{$at}: {$user->name} là nhân viên của #{$user->parent_user_id}, mã phải đặt ở tài khoản chủ.";

                continue;
            }

            if (isset($seen[$code])) {
                $errors[] = "{$at}: mã \"{$code}\" trùng với dòng {$seen[$code]} trong cùng file.";

                continue;
            }

            $clash = User::where('customer_code', $code)->where('id', '!=', $id)->first();
            if ($clash) {
                $errors[] = "{$at}: mã \"{$code}\" đang thuộc về #{$clash->id} {$clash->name}.";

                continue;
            }

            if ($user->customer_code === $code) {
                $skip++;

                continue;
            }

            if ($user->customer_code !== null && $user->customer_code !== $user->defaultCustomerCode() && ! $this->option('force')) {
                $errors[] = "{$at}: {$user->name} đã có mã \"{$user->customer_code}\", muốn đè phải thêm --force.";

                continue;
            }

            $seen[$code] = $row['line'];
            $ok[] = ['id' => $id, 'ten' => $user->shop_name ?: $user->name, 'cu' => $user->customer_code, 'moi' => $code];
        }

        return [$ok, $skip, $errors];
    }
}
