<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends Model
{
    use HasFactory;

    public const STATUS_CREATED = 'created';

    public const STATUS_PRINTING = 'printing';

    public const STATUS_PRINTED = 'printed';

    public const STATUS_IN_PRODUCTION = 'in_production';

    public const STATUS_PRODUCED = 'produced';

    protected $table = 'order_items';

    protected $fillable = [
        'order_id',
        'product_id',
        'product_code',
        'product_name',
        'width_cm',
        'height_cm',
        'pricing_size_label',
        'face_type_name',
        'frame_group_name',
        'frame_type_name',
        'color_name',
        'base_price',
        'face_price',
        'frame_price',
        'quantity',
        'included_quantity',
        'uploaded_quantity',
        'extra_quantity',
        'extra_image_price',
        'discount_type',
        'discount_value',
        'discount_amount',
        'line_total',
        'status',
        'orientation',
        'crop_ratio',
        'bleed_mm',
        'cnc_note',
        'print_note',
        'notes',
        'images',
        'original_images',
        'client_filenames',
        'has_stand',
        'has_hook',
        'is_custom_size',
        'album_box',
        'album_box_type',
        'album_lining',
        'stand_price',
        'box_price',
        'box_quantity',
        'lining_price',
        'display_size_breakdown',
        'frame_combo_id',
        'frame_combo_code',
        'frame_combo_name',
        'frame_combo_price',
        'print_confirmed_by',
        'print_confirmed_at',
        'cnc_confirmed_by',
        'cnc_confirmed_at',
    ];

    protected $casts = [
        'width_cm' => 'float',
        'height_cm' => 'float',
        'base_price' => 'integer',
        'face_price' => 'integer',
        'frame_price' => 'integer',
        'is_custom_size' => 'boolean',
        'quantity' => 'integer',
        'included_quantity' => 'integer',
        'uploaded_quantity' => 'integer',
        'extra_quantity' => 'integer',
        'extra_image_price' => 'integer',
        'discount_value' => 'integer',
        'discount_amount' => 'integer',
        'line_total' => 'integer',
        'images' => 'array',
        'original_images' => 'array',
        'client_filenames' => 'array',
        'has_stand' => 'boolean',
        'has_hook' => 'boolean',
        'album_box' => 'boolean',
        'album_box_type' => 'string',
        'album_lining' => 'boolean',
        'stand_price' => 'integer',
        'box_price' => 'integer',
        'box_quantity' => 'integer',
        'lining_price' => 'integer',
        'display_size_breakdown' => 'array',
        'frame_combo_id' => 'integer',
        'frame_combo_price' => 'integer',
        'print_confirmed_at' => 'datetime',
        'cnc_confirmed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * Dòng đơn này có phải album không.
     *
     * Nhận theo DANH MỤC sản phẩm chứ không theo `face_type_name`: album in trên
     * chính giấy PP như "ảnh in giấy PP" nên tên giấy không phân biệt được hai loại.
     */
    public function isAlbum(): bool
    {
        return ProductCategory::isAlbumName($this->product?->category?->name);
    }

    /**
     * Số HỘP đã tính tiền cho dòng này.
     *
     * `NULL` = đơn tạo TRƯỚC 09/09/2026, khi mọi phụ kiện đều nhân số bộ — trả `quantity`
     * để hoá đơn của đơn cũ vẫn cộng dọc ra đúng `line_total`. Đừng suy lại theo luật hộp
     * ảnh phóng mới (một hộp mỗi ảnh in ra): đơn cũ chỉ THU một hộp, tính lại sẽ ra số tiền
     * chưa từng thu của khách.
     */
    public function boxQuantity(): int
    {
        return $this->box_quantity ?? max((int) $this->quantity, 1);
    }

    /**
     * Số ẢNH THẬT SỰ IN RA của dòng này — cùng định nghĩa với
     * `OrderCreationService::resolveOrderItemsForPricing()`.
     *
     * Khác `quantity` (số BỘ đặt) và khác `uploaded_quantity` (số ảnh khách phải gửi lên).
     * Đây là số dùng cho cột "S.L" của hoá đơn và cho số HỘP đựng ảnh phóng.
     *
     * Chuyên mục copy-based ("in N bản từ cùng 1 ảnh") cố ý KHÔNG nhân số bộ vào
     * `included_total` vì đó là yêu cầu UPLOAD; tiền và số bản in thì phải nhân. Phần vượt
     * đã là số BẢN nên không nhân thêm lần nữa.
     *
     * ⚠️ Số bộ / số bản chỉ được nhân ĐÚNG MỘT LẦN, mà hai nguồn đọc lại khác đơn vị nhau:
     *   - `display_size_breakdown[*].included_total` — chuyên mục thường đã nhân sẵn số bộ,
     *     copy-based thì CHƯA ⇒ chỉ ở nhánh này copy-based mới phải nhân thêm;
     *   - cột phẳng `included_quantity` (dòng không có breakdown: NULL hoặc rỗng) — là định
     *     mức MỘT bộ ở MỌI chuyên mục ⇒ nhân một lần ngay tại chỗ, KHÔNG nhân tiếp.
     * Trước 13/09/2026 phép nhân copy-based đứng SAU cả hai nhánh nên dòng copy-based mất
     * breakdown bị nhân hai lần: 3 ảnh × 3 bản đếm ra 15 thay vì 9.
     */
    public function printedPhotoCount(): int
    {
        $packageQuantity = max((int) ($this->quantity ?? 1), 1);
        $breakdown = $this->display_size_breakdown;

        if (is_array($breakdown) && $breakdown !== []) {
            $includedTotal = 0;
            $extraQuantity = 0;

            foreach ($breakdown as $sizeInfo) {
                $includedTotal += max((int) ($sizeInfo['included_total'] ?? 0), 0);
                $extraQuantity += max((int) ($sizeInfo['extra_quantity'] ?? 0), 0);
            }

            if (ProductCategory::isCopyBasedName($this->product?->category?->name, $this->product?->category?->code)) {
                $includedTotal *= $packageQuantity;
            }
        } else {
            $includedTotal = max((int) ($this->included_quantity ?? 0), 0) * $packageQuantity;
            $extraQuantity = max((int) ($this->extra_quantity ?? 0), 0);
        }

        return max($includedTotal + $extraQuantity, 1);
    }

    /**
     * Tên dòng "bộ khung tự chọn" dùng trên MỌI chứng từ → "BKTC 2a 20x30 - 3a 15x21".
     *
     * Trả `null` khi dòng này không phải BKTC, hoặc breakdown không đủ để đọc ra số ảnh
     * từng cỡ (đơn cũ) — bên gọi rơi về tên gốc.
     *
     * ⚠️ ĐÂY LÀ BẢN DUY NHẤT. Hoá đơn PDF khách (`downloadInvoice`) và payload đẩy sang
     * phần mềm kế toán (`SyncOrderToAccountantJob`) đều gọi vào đây — hai tờ giấy in cùng
     * một đơn mà tên hàng khác nhau là khách gọi lên hỏi. Trước 10/09/2026 phần mềm kế
     * toán tự DỰNG LẠI tên này bằng cách đọc ngược tên kỹ thuật + các dòng `PHU_THU_ANH`
     * (`SalesInvoicePrintLines::describeFrameSet()`), đoán đúng 15/16 bộ trên sổ thật và
     * **không bao giờ** đoán được dòng ăn combo (combo không phát sinh dòng phụ thu nào,
     * số ảnh từng cỡ chỉ nằm trong `display_size_breakdown`).
     *
     * Dòng đã ăn combo riêng của khách gắn thêm mã combo trong ngoặc ở cuối, và đếm ảnh
     * theo `included_quantity` (số ảnh của MỘT bộ) chứ không theo `included_total` (đã
     * nhân số bộ): cột "S.L" của dòng BKTC là SỐ BỘ và đơn giá là giá MỘT bộ, lấy số đã
     * nhân thì chứng từ đọc thành "2 bộ × 14 ảnh 13x18" trong khi combo chỉ có 7.
     */
    public function frameSetInvoiceName(): ?string
    {
        if (! str_starts_with((string) $this->product_name, 'Bộ khung tự chọn')) {
            return null;
        }

        $breakdown = $this->display_size_breakdown;
        if (! is_array($breakdown) || $breakdown === []) {
            return null;
        }

        $comboCode = trim((string) ($this->frame_combo_code ?? ''));
        $isCombo = $comboCode !== '';

        $parts = [];

        foreach ($breakdown as $sizeInfo) {
            if (! is_array($sizeInfo)) {
                return null;
            }

            $width = (int) ($sizeInfo['width_cm'] ?? 0);
            $height = (int) ($sizeInfo['height_cm'] ?? 0);
            $photos = $isCombo
                ? (int) ($sizeInfo['included_quantity'] ?? 0)
                : (int) ($sizeInfo['included_total'] ?? 0) + max((int) ($sizeInfo['extra_quantity'] ?? 0), 0);

            if ($width < 1 || $height < 1 || $photos < 1) {
                return null;
            }

            $parts[] = $photos.'a '.$width.'x'.$height;
        }

        $name = 'BKTC '.implode(' - ', $parts);

        if (! $isCombo) {
            return $name;
        }

        $cleanComboCode = preg_replace('/\s*\(?thừa\s*ảnh\)?/iu', '', $comboCode);
        $cleanComboCode = trim(preg_replace('/\s*\(?thua\s*anh\)?/iu', '', $cleanComboCode));
        if (strcasecmp($cleanComboCode, 'COMBO') === 0 || mb_stripos($cleanComboCode, 'thừa ảnh') !== false) {
            $cleanComboCode = '';
        }

        return $cleanComboCode !== '' ? $name.' ('.$cleanComboCode.')' : $name;
    }

    /**
     * Tên dòng "Ảnh Cỡ Lẻ" hoặc "Kích thước khác" dùng trên hóa đơn & kế toán.
     * Hiển thị rõ kích thước thực tế khách đặt (thay vì ghi chung chung "Ảnh Cỡ Lẻ").
     */
    public function customSizeInvoiceName(): ?string
    {
        $prodCode = strtoupper(trim((string) $this->product_code));
        $storedName = trim((string) $this->product_name);
        $isAcl = $prodCode === 'ACL' || str_starts_with($storedName, 'Ảnh Cỡ Lẻ');
        $isCustom = (bool) $this->is_custom_size || $isAcl;

        if (! $isCustom || str_starts_with($storedName, 'Bộ khung tự chọn')) {
            return null;
        }

        $w = (float) ($this->width_cm ?? 0);
        $h = (float) ($this->height_cm ?? 0);
        if (($w <= 0 || $h <= 0) && is_array($this->display_size_breakdown) && ! empty($this->display_size_breakdown[0])) {
            $w = (float) ($this->display_size_breakdown[0]['width_cm'] ?? 0);
            $h = (float) ($this->display_size_breakdown[0]['height_cm'] ?? 0);
        }
        if ($w <= 0 || $h <= 0) {
            return null;
        }

        $wClean = (floor($w) == $w) ? (int) $w : $w;
        $hClean = (floor($h) == $h) ? (int) $h : $h;
        $sizeStr = "{$wClean}x{$hClean}";

        $prodName = trim((string) ($this->product?->name ?: ''));

        if (! $isAcl) {
            $baseName = $prodName;
            if ($baseName === '' && $storedName !== '') {
                $sep = mb_strpos($storedName, ' - ');
                $baseName = $sep !== false ? trim(mb_substr($storedName, 0, $sep)) : $storedName;
            }
            if ($baseName !== '') {
                if (preg_match('/\d+(?:\.\d+)?\s*[xX*×]\s*\d+(?:\.\d+)?/u', $baseName)) {
                    return (string) preg_replace('/\d+(?:\.\d+)?\s*[xX*×]\s*\d+(?:\.\d+)?/u', $sizeStr, $baseName, 1);
                }
                if (preg_match('/^(IN)\s*\d{4,6}(.*)$/iu', $baseName, $m)) {
                    return trim(strtoupper($m[1]).' '.$sizeStr.($m[2] !== '' ? ' '.trim($m[2]) : ''));
                }

                return "{$sizeStr} {$baseName}";
            }
        }

        $faceRaw = mb_strtoupper(trim((string) ($this->face_type_name ?: $this->product?->faceType?->name ?: '4K')), 'UTF-8');
        $faceCode = str_contains($faceRaw, '8K')
            ? '8K'
            : ((str_contains($faceRaw, 'SẦN') || str_contains($faceRaw, 'SAN')) ? 'SAN' : '4K');

        $fgCode = mb_strtoupper(trim((string) ($this->product?->frameGroup?->code ?? '')), 'UTF-8');
        $fgName = mb_strtoupper(trim((string) ($this->frame_group_name ?? '')), 'UTF-8');
        $noFrameList = ['', 'KV', 'BV', 'NONE', 'KHÔNG VIỀN', 'KHONG VIEN', 'KHÔNG KHUNG', 'KHONG KHUNG', 'VIỀN', 'VIEN', 'LÒNG TRONG', 'LONG TRONG', 'LòNG TRONG'];
        $isNoFrameGroup = in_array($fgCode, $noFrameList, true) || in_array($fgName, $noFrameList, true);
        $hasCustomFrame = ! $isNoFrameGroup || ((int) ($this->frame_price ?? 0) > 0);

        if ($hasCustomFrame && $prodName !== '' && preg_match('/\d+(?:\.\d+)?\s*[xX*×]\s*\d+(?:\.\d+)?/u', $prodName)) {
            return (string) preg_replace('/\d+(?:\.\d+)?\s*[xX*×]\s*\d+(?:\.\d+)?/u', $sizeStr, $prodName, 1);
        }

        if ($hasCustomFrame) {
            $frameLabel = trim((string) ($this->color_name ?: $this->frame_type_name ?: $this->frame_group_name ?: ''));

            return trim("{$sizeStr} {$faceCode} {$frameLabel}");
        }

        return "{$sizeStr} {$faceCode}";
    }

    public function photos(): HasMany
    {
        return $this->hasMany(OrderItemPhoto::class, 'order_item_id');
    }

    public function printConfirmedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'print_confirmed_by');
    }

    public function cncConfirmedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cnc_confirmed_by');
    }

    public function isAlbumItem(): bool
    {
        $catId = $this->product?->product_category_id;
        if (in_array($catId, [6, 20])) {
            return true;
        }

        if (! empty($this->album_cover_type)) {
            return true;
        }

        $name = (string) $this->product_name;
        $code = (string) $this->product_code;

        if (stripos($name, 'album') !== false || stripos($code, 'ALB') !== false) {
            return true;
        }

        if (preg_match('/^AB[0-9]+-[0-9]+T/i', $code)) {
            return true;
        }

        return false;
    }

    public function isKhungTItem(): bool
    {
        $catId = $this->product?->product_category_id;
        if ($catId === 4 || $catId === 8) {
            return true;
        }

        $code = trim((string) $this->product_code);
        $name = (string) $this->product_name;
        $frame = strtoupper((string) ($this->frame_type_name ?? ''));

        // Mã Khung T bắt đầu bằng T hoặc BK (như T14KNK1, BKTC, BK2030...)
        if (preg_match('/^(T[0-9]|BK)/i', $code)) {
            return true;
        }

        if (stripos($name, 'khung t') !== false || stripos($name, 'bộ khung') !== false) {
            return true;
        }

        // Ảnh bàn mã B (nhưng không phải Album AB) kèm khung NK hoặc AL
        if (preg_match('/^B[0-9]/i', $code)) {
            $hasNkOrAl = str_contains(strtoupper($code), 'NK') || str_contains(strtoupper($code), 'AL') || str_contains($frame, 'NK') || str_contains($frame, 'AL');
            if ($hasNkOrAl) {
                return true;
            }
        }

        return false;
    }

    public function getDepartment(): string
    {
        if ($this->isAlbumItem()) {
            return 'album';
        }
        if ($this->isKhungTItem()) {
            return 'khung_t';
        }

        return 'go';
    }

    public function getDepartmentName(): string
    {
        return match ($this->getDepartment()) {
            'album' => 'Khâu 2: Album',
            'khung_t' => 'Khâu 3: Khung T',
            default => 'Khâu 1: Gỗ / 4K',
        };
    }
}
