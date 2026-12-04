<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * Rào chắn thứ hai: cấm test bắn HTTP thật ra ngoài.
     *
     * Sự cố 11/08/2026: chạy test ở repo này đã tạo 8 chứng từ rác trong DB kế toán
     * PRODUCTION. Cơ chế: test tạo đơn → OrderObserver bắn `OrderStatusChanged` →
     * `SyncOrderToAccountantJob` chạy ngay (QUEUE_CONNECTION=sync) → POST lên
     * `the production accountant /api/order-sync` kèm token THẬT trong `.env`,
     * vì test đó không `Http::fake()`. Rào chắn DB ở trên vô dụng với loại lỗi này —
     * DB của repo này an toàn, nhưng hệ thống KHÁC bị ghi bẩn.
     *
     * `preventStrayRequests()` khiến mọi request không được fake nổ ngay trong test.
     * Kết hợp với `ACCOUNTANT_SYNC_ENABLED=false force="true"` trong phpunit.xml.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * Boot the testing application.
     *
     * Rào chắn an toàn: createApplication() được gọi TRƯỚC khi các trait test
     * (như RefreshDatabase) chạy. Nếu kết nối DB không phải sqlite :memory:
     * thì DỪNG NGAY, tránh migrate:fresh vô tình xoá sạch database thật.
     *
     * Sự cố từng xảy ra khi config bị cache (bootstrap/cache/config.php) trỏ
     * tới MariaDB production khiến phpunit.xml (sqlite) bị bỏ qua.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $default = (string) $app['config']['database.default'];
        $config = $app['config']["database.connections.{$default}"] ?? [];
        $database = (string) ($config['database'] ?? '');

        $isMemorySqlite = $default === 'sqlite' && $database === ':memory:';
        // Opt-in Postgres lane (phpunit.pgsql.xml): only a throw-away database named `*_test`.
        $isThrowAwayPgsql = ($config['driver'] ?? null) === 'pgsql' && str_ends_with($database, '_test') && empty($config['url']);

        if (! $isMemorySqlite && ! $isThrowAwayPgsql) {
            fwrite(STDERR, PHP_EOL.str_repeat('=', 72).PHP_EOL);
            fwrite(STDERR, '  ⛔ ĐÃ CHẶN TEST ĐỂ BẢO VỆ DỮ LIỆU THẬT'.PHP_EOL);
            fwrite(STDERR, "  Test đang trỏ tới DB: connection=\"{$default}\", database=\"{$database}\"".PHP_EOL);
            fwrite(STDERR, '  Test CHỈ được chạy trên sqlite :memory: (hoặc DB Postgres tên *_test qua phpunit.pgsql.xml).'.PHP_EOL);
            fwrite(STDERR, '  Nguyên nhân thường gặp: config đang bị cache.'.PHP_EOL);
            fwrite(STDERR, '  Khắc phục: chạy `php artisan config:clear` rồi test lại.'.PHP_EOL);
            fwrite(STDERR, str_repeat('=', 72).PHP_EOL.PHP_EOL);
            exit(1);
        }

        return $app;
    }
}
