<?php

use App\Jobs\PrintOrderReceiptJob;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;

uses(RefreshDatabase::class);

/**
 * Đơn tối thiểu để job có cái mà nạp — nội dung phiếu không phải thứ đang kiểm ở đây.
 */
function printReceiptOrder(): Order
{
    $owner = User::query()->create([
        'name' => 'Khách in phiếu',
        'username' => 'print-receipt-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0917000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    return Order::query()->create([
        'code' => 'OD'.fake()->unique()->numerify('######'),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'unpaid',
        'total_amount' => 1560000,
    ]);
}

it('tắt cờ máy in thì job dừng trước cả khi chạm tới máy in', function () {
    Config::set('services.workshop.printer.enabled', false);
    Log::spy();

    /**
     * Cố ý truyền id KHÔNG tồn tại: cờ tắt phải chặn ngay dòng đầu, trước cả truy vấn đơn,
     * nên job vẫn phải im lặng đi ra chứ không được ném gì.
     */
    (new PrintOrderReceiptJob(987654, 'photo'))->handle();

    Log::shouldHaveReceived('info')
        ->withArgs(function (string $message, array $context) {
            return str_contains($message, 'máy in đang tắt')
                && ($context['order_id'] ?? null) === 987654;
        })
        ->once();

    // Không có dòng lỗi nào nghĩa là job chưa hề dựng connector: mọi lần chạm smbclient
    // hỏng trên con VPS này đều rơi vào catch và ghi "Lỗi in hóa đơn".
    Log::shouldNotHaveReceived('error');
});

it('giữ WORKSHOP_PRINTER_ENABLED=false trong phpunit.xml để bộ test không gọi smbclient thật', function () {
    /**
     * Rào chắn hồi quy cho sự cố 03/09: bộ test đã bắn 156 lệnh smbclient ra hạ tầng
     * xưởng vì WindowsPrintConnector đi qua shell — Http::preventStrayRequests() không
     * chặn được. Ai gỡ dòng env trong phpunit.xml thì test này đỏ ngay.
     */
    expect(config('services.workshop.printer.enabled'))->toBeFalse();
});

it('dựng chuỗi đích SMB dạng smb://host/share mà thư viện chấp nhận', function () {
    Config::set('services.workshop.printer.host', '192.0.2.10');
    Config::set('services.workshop.printer.share', 'POS-80');

    $target = PrintOrderReceiptJob::resolveSmbTarget();

    expect($target)->toBe('smb://192.0.2.10/POS-80')
        // Khớp REGEX_SMB nghĩa là connector đi vào nhánh "samba share" với host ta chỉ định.
        ->and(preg_match(WindowsPrintConnector::REGEX_SMB, $target))->toBe(1);

    /**
     * Đây là gốc của 697 lỗi/ngày: tên trần "POS-80" KHÔNG khớp REGEX_SMB mà khớp
     * REGEX_PRINTERNAME, và nhánh đó lấy `gethostname()` của chính VPS làm host SMB.
     */
    expect(preg_match(WindowsPrintConnector::REGEX_SMB, 'POS-80'))->toBe(0)
        ->and(preg_match(WindowsPrintConnector::REGEX_PRINTERNAME, 'POS-80'))->toBe(1);
});

it('thiếu host thì không dựng đích và ghi rõ biến env cần khai', function () {
    $order = printReceiptOrder();

    Config::set('services.workshop.printer.enabled', true);
    Config::set('services.workshop.printer.host', '');
    Config::set('services.workshop.printer.share', 'POS-80');

    expect(PrintOrderReceiptJob::resolveSmbTarget())->toBe('');

    Log::spy();

    (new PrintOrderReceiptJob($order->id, 'order_created'))->handle();

    Log::shouldHaveReceived('error')
        ->withArgs(function (string $message, array $context) use ($order) {
            return str_contains($message, 'WORKSHOP_PRINTER_HOST')
                && str_contains($message, 'WORKSHOP_PRINTER_SHARE')
                && ($context['order_id'] ?? null) === $order->id;
        })
        ->once();
});

it('đơn đã bị xoá vẫn phải lộ lỗi cấu hình máy in', function () {
    /**
     * Ghim THỨ TỰ trong handle(): soát cấu hình phải đứng TRƯỚC `find()`. Đẩy nó xuống sau
     * thì đơn không còn (job in chạy trễ, đơn bị xoá) sẽ return im lặng ở nhánh `! $order`
     * và sai cấu hình host/share không để lại dấu vết nào để mà đọc.
     */
    Config::set('services.workshop.printer.enabled', true);
    Config::set('services.workshop.printer.host', '');
    Config::set('services.workshop.printer.share', 'POS-80');

    Log::spy();

    (new PrintOrderReceiptJob(987654, 'photo'))->handle();

    Log::shouldHaveReceived('error')
        ->withArgs(function (string $message, array $context) {
            return str_contains($message, 'WORKSHOP_PRINTER_HOST')
                && ($context['order_id'] ?? null) === 987654;
        })
        ->once();
});

it('ghi kèm đích SMB vào log lỗi để đọc log là biết đang nhắm vào đâu', function () {
    $order = printReceiptOrder();

    /**
     * Host CỐ Ý sai định dạng (có dấu cách): WindowsPrintConnector ném ngay trong
     * constructor — kiểm regex xong là ném, chưa hề gọi shell. Đây là cách duy nhất
     * chạy được nhánh catch mà KHÔNG bắn smbclient ra hạ tầng thật.
     * TUYỆT ĐỐI không thay bằng host thật ở đây.
     */
    Config::set('services.workshop.printer.enabled', true);
    Config::set('services.workshop.printer.host', 'may in xuong');
    Config::set('services.workshop.printer.share', 'POS-80');

    Log::spy();

    (new PrintOrderReceiptJob($order->id, 'item'))->handle();

    Log::shouldHaveReceived('error')
        ->withArgs(function (string $message) use ($order) {
            /**
             * Assert THEN CHỐT của cả lane, đừng gỡ: chuỗi "Printer '...' is not a valid" là
             * thông điệp của CHÍNH WindowsPrintConnector, nó nhét nguyên `$dest` nhận được
             * vào đó. Nó chứng minh `new WindowsPrintConnector($smbTarget)` thật sự nhận đích
             * đã giải ra.
             *
             * Hai assert còn lại KHÔNG ghim được điều đó: "smb://may in xuong/POS-80" trong
             * thông điệp của ta được ghép từ biến $smbTarget, nên đổi dòng dựng connector về
             * tên trần 'POS-80' thì chúng vẫn xanh — mà đó đúng là lỗi cũ: 'POS-80' khớp
             * REGEX_PRINTERNAME nên constructor không ném, job chạy tiếp tới close() và bắn
             * `smbclient //workshop/POS-80` THẬT ra hạ tầng (VẤN ĐỀ 1 + VẤN ĐỀ 2 quay lại).
             */
            return str_contains($message, "Printer 'smb://may in xuong/POS-80' is not a valid")
                // Ném ngay trong constructor (chỉ kiểm regex) nghĩa là chưa hề đụng shell:
                // chạm tới smbclient thì thông điệp sẽ là "Failed to print".
                && ! str_contains($message, 'Failed to print')
                && str_contains($message, 'smb://may in xuong/POS-80')
                && str_contains($message, (string) $order->id);
        })
        ->once();
});

it('chuỗi rỗng phải hiểu là TẮT, vì phpunit.xml giao value="false" xuống thành chuỗi rỗng', function () {
    /**
     * Ghim một cái bẫy: `<env name="WORKSHOP_PRINTER_ENABLED" value="false">` KHÔNG tới được
     * config dưới dạng "false". PHPUnit đọc XML ra bool false rồi `putenv("$name=$value")`
     * (PhpHandler.php:141), nội suy bool false thành chuỗi RỖNG — nên env() ở đây nhận ''.
     *
     * Hệ quả: ai "sửa" config cho chuỗi rỗng thành BẬT (lý do nghe rất hợp lý: rỗng = gõ nhầm,
     * không nên âm thầm tắt in cả xưởng) là bật lại máy in cho toàn bộ test — đúng sự cố
     * 03/09 với 156 lệnh smbclient thật. Test này đỏ ngay nếu có ai làm vậy.
     *
     * Nạp lại chính file config là cách duy nhất kiểm được biểu thức đó: config chỉ đọc env
     * một lần lúc boot, `Config::set()` không đi qua nó.
     */
    expect(env('WORKSHOP_PRINTER_ENABLED'))->toBe('');

    $keep = [
        'env' => array_key_exists('WORKSHOP_PRINTER_ENABLED', $_ENV) ? $_ENV['WORKSHOP_PRINTER_ENABLED'] : null,
        'server' => array_key_exists('WORKSHOP_PRINTER_ENABLED', $_SERVER) ? $_SERVER['WORKSHOP_PRINTER_ENABLED'] : null,
    ];

    $applyEnv = function (string $value): array {
        $_ENV['WORKSHOP_PRINTER_ENABLED'] = $value;
        $_SERVER['WORKSHOP_PRINTER_ENABLED'] = $value;
        putenv('WORKSHOP_PRINTER_ENABLED='.$value);

        return require base_path('config/services.php');
    };

    try {
        expect($applyEnv('')['workshop']['printer']['enabled'])->toBeFalse()
            ->and($applyEnv('0')['workshop']['printer']['enabled'])->toBeFalse()
            // Và không phải cứ trả false cho mọi thứ: khai đúng vẫn bật được cho production.
            ->and($applyEnv('true')['workshop']['printer']['enabled'])->toBeTrue()
            ->and($applyEnv('1')['workshop']['printer']['enabled'])->toBeTrue();
    } finally {
        // Trả nguyên trạng, nếu không thì các test sau (và cả rào chắn phpunit.xml) đọc phải
        // giá trị của test này.
        if ($keep['env'] === null) {
            unset($_ENV['WORKSHOP_PRINTER_ENABLED']);
            putenv('WORKSHOP_PRINTER_ENABLED');
        } else {
            $_ENV['WORKSHOP_PRINTER_ENABLED'] = $keep['env'];
            putenv('WORKSHOP_PRINTER_ENABLED='.$keep['env']);
        }

        if ($keep['server'] === null) {
            unset($_SERVER['WORKSHOP_PRINTER_ENABLED']);
        } else {
            $_SERVER['WORKSHOP_PRINTER_ENABLED'] = $keep['server'];
        }
    }
});
