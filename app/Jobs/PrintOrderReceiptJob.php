<?php

namespace App\Jobs;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;
use Mike42\Escpos\Printer;
use Throwable;

class PrintOrderReceiptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $orderId,
        public string $scanType = 'photo',
    ) {}

    /**
     * Đích SMB của máy in phiếu, dạng `smb://{host}/{share}`.
     *
     * Tách khỏi handle() để test được: WindowsPrintConnector gọi thẳng `smbclient` qua
     * shell nên không fake được ở tầng Laravel (Http::preventStrayRequests() bó tay).
     * Muốn kiểm chuỗi đích thì phải kiểm ở đây, không được gọi cả job.
     *
     * Trả chuỗi rỗng khi thiếu host/share, và cố ý KHÔNG rơi về localhost: truyền tên
     * trần "POS-80" cho connector khiến thư viện lấy `gethostname()` của chính VPS
     * ("workshop" → 127.0.0.1 trong /etc/hosts) làm host SMB, tức là gọi SMB vào chính
     * mình — đúng nguyên nhân 697 lỗi NT_STATUS_CONNECTION_REFUSED mỗi ngày suốt
     * 22/08→05/09 mà không in nổi một phiếu nào.
     */
    public static function resolveSmbTarget(): string
    {
        $host = trim((string) config('services.workshop.printer.host'));
        $share = trim((string) config('services.workshop.printer.share'));

        if ($host === '' || $share === '') {
            return '';
        }

        return "smb://{$host}/{$share}";
    }

    public function handle(): void
    {
        // Giải sẵn để thông điệp lỗi cuối hàm nói rõ đang nhắm vào đâu — không có nó thì
        // mất 15 ngày mới phát hiện job đang gọi SMB vào chính con VPS này.
        $smbTarget = '';

        try {
            // Cờ tắt phải chặn TRƯỚC khi chạm tới WindowsPrintConnector: connector đi qua
            // shell nên rào chắn HTTP của bộ test không thấy gì. Đây là chỗ duy nhất tắt
            // được máy in mà không phải sửa code (WORKSHOP_PRINTER_ENABLED=false).
            // Default `true` là CỐ Ý fail-open: mất khoá (config cache cũ) thì vẫn in, vì cả
            // xưởng đứng in trong im lặng còn tệ hơn in lỗi có log.
            if (! config('services.workshop.printer.enabled', true)) {
                Log::info('Bỏ qua in phiếu: máy in đang tắt bằng WORKSHOP_PRINTER_ENABLED.', [
                    'order_id' => $this->orderId,
                    'scan_type' => $this->scanType,
                ]);

                return;
            }

            // Soát cấu hình TRƯỚC khi nạp đơn: đơn đã bị xoá thì nhánh `! $order` return im
            // lặng, và sai cấu hình host/share sẽ không để lại một dấu vết nào trong log.
            $smbTarget = self::resolveSmbTarget();

            if ($smbTarget === '') {
                Log::error('Bỏ qua in phiếu: chưa cấu hình máy in — cần WORKSHOP_PRINTER_HOST (hoặc WORKSHOP_IP) và WORKSHOP_PRINTER_SHARE.', [
                    'order_id' => $this->orderId,
                    'scan_type' => $this->scanType,
                ]);

                return;
            }

            // Load order and its items
            $order = Order::with(['user', 'items.product'])->find($this->orderId);
            if (! $order) {
                return;
            }

            // DÒNG CHÍNH của cả bản sửa: phải là $smbTarget đã giải ra, KHÔNG BAO GIỜ là tên
            // trần "POS-80" — tên trần khiến thư viện lấy gethostname() làm host SMB.
            $connector = new WindowsPrintConnector($smbTarget);
            $printer = new Printer($connector);

            // In tiêu đề (Tên khách hàng / Tên người nhận)
            $customerName = $order->delivery_name ?: (optional($order->user)->name ?: 'KHACH HANG');
            $headerName = mb_strtoupper($this->removeVietnameseAccents($customerName));

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setTextSize(2, 2);
            $printer->setEmphasis(true);
            $printer->text($headerName."\n");
            $printer->setEmphasis(false);

            $printer->setTextSize(1, 1);
            $printer->feed(1);

            // In Date và LSX
            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->text('Date '.now()->format('d/m/Y').' LSX: '.$order->code."\n");

            // Header bảng
            $printer->setEmphasis(true);
            $printer->text($this->formatLine('Mat hang', 'SL', 'Ghi chu'));
            $printer->setEmphasis(false);

            // Lặp các item để in
            foreach ($order->items as $item) {
                $productName = optional($item->product)->name ?? 'San pham';
                $quantity = (string) ($item->quantity ?? 1);

                $w = (int) $item->width_cm;
                $h = (int) $item->height_cm;
                $size = ($w > 0 && $h > 0) ? "{$w}x{$h}" : '';

                // Ưu tiên print_note, nếu không có lấy frame_type_name (vd: KINH) hoặc notes
                $note = $item->print_note ?: ($item->frame_type_name ?: $item->notes);
                $note = mb_strimwidth((string) $note, 0, 15, '');

                // Dòng 1: Tên sp + SL
                $printer->text($this->formatLine($productName, $quantity, ''));

                // Dòng 2: Kích thước + Ghi chú
                if ($size !== '' || $note !== '') {
                    $printer->text($this->formatLine($size, '', $note));
                }
            }

            $printer->feed(4);
            $printer->cut();
            $printer->close();

            Log::info("Đã in hóa đơn thành công cho đơn hàng: {$order->code} qua {$smbTarget}");

        } catch (Throwable $e) {
            // Nuốt exception là CỐ Ý và đã cân nhắc: job chạy ~700 lần/ngày, ném lại sẽ đổ
            // ~700 bản ghi rác vào `failed_jobs` mỗi ngày. Bù lại, thông điệp BẮT BUỘC kèm
            // đích SMB đã giải ra để đọc log là biết ngay đang nhắm vào máy nào.
            $where = $smbTarget !== '' ? $smbTarget : 'đích SMB chưa cấu hình';

            Log::error("Lỗi in hóa đơn cho đơn hàng {$this->orderId} qua {$where}: ".$e->getMessage());
        }
    }

    /**
     * Hàm hỗ trợ căn lề 3 cột cho máy in hóa đơn 80mm (thường là 48 ký tự / dòng)
     */
    private function formatLine(string $left, string $center, string $right): string
    {
        $left = $this->removeVietnameseAccents($left);
        $center = $this->removeVietnameseAccents($center);
        $right = $this->removeVietnameseAccents($right);

        $leftColWidth = 28;
        $centerColWidth = 6;
        $rightColWidth = 14;

        $lStr = mb_strimwidth($left, 0, $leftColWidth, '');
        $cStr = mb_strimwidth($center, 0, $centerColWidth, '');
        $rStr = mb_strimwidth($right, 0, $rightColWidth, '');

        $lPad = str_repeat(' ', max(0, $leftColWidth - mb_strlen($lStr)));
        $cPad = str_repeat(' ', max(0, $centerColWidth - mb_strlen($cStr)));
        $rPad = str_repeat(' ', max(0, $rightColWidth - mb_strlen($rStr)));

        return $lStr.$lPad.$cStr.$cPad.$rPad.$rStr."\n";
    }

    private function removeVietnameseAccents(string $str): string
    {
        if ($str === '') {
            return $str;
        }
        $unicode = [
            'a' => 'á|à|ả|ã|ạ|ă|ắ|ặ|ằ|ẳ|ẵ|â|ấ|ầ|ẩ|ẫ|ậ',
            'd' => 'đ',
            'e' => 'é|è|ẻ|ẽ|ẹ|ê|ế|ề|ể|ễ|ệ',
            'i' => 'í|ì|ỉ|ĩ|ị',
            'o' => 'ó|ò|ỏ|õ|ọ|ô|ố|ồ|ổ|ỗ|ộ|ơ|ớ|ờ|ở|ỡ|ợ',
            'u' => 'ú|ù|ủ|ũ|ụ|ư|ứ|ừ|ử|ữ|ự',
            'y' => 'ý|ỳ|ỷ|ỹ|ỵ',
            'A' => 'Á|À|Ả|Ã|Ạ|Ă|Ắ|Ặ|Ằ|Ẳ|Ẵ|Â|Ấ|Ầ|Ẩ|Ẫ|Ậ',
            'D' => 'Đ',
            'E' => 'É|È|Ẻ|Ẽ|Ẹ|Ê|Ế|Ề|Ể|Ễ|Ệ',
            'I' => 'Í|Ì|Ỉ|Ĩ|Ị',
            'O' => 'Ó|Ò|Ỏ|Õ|Ọ|Ô|Ố|Ồ|Ổ|Ỗ|Ộ|Ơ|Ớ|Ờ|Ở|Ỡ|Ợ',
            'U' => 'Ú|Ù|Ủ|Ũ|Ụ|Ư|Ứ|Ừ|Ử|Ữ|Ự',
            'Y' => 'Ý|Ỳ|Ỷ|Ỹ|Ỵ',
        ];
        foreach ($unicode as $nonUnicode => $uni) {
            $str = (string) preg_replace("/($uni)/i", $nonUnicode, $str);
        }

        return $str;
    }
}
