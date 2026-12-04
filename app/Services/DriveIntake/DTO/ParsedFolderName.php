<?php

namespace App\Services\DriveIntake\DTO;

/**
 * Kết quả tách MỘT tên thư mục. Thuần chuỗi — chưa đụng DB, chưa biết sản phẩm nào.
 *
 * `raw` phải giữ NGUYÊN VĂN tên thư mục khách đặt: nó đi thẳng vào
 * `order_items.notes` (khớp cách web ghi — `CreateOrderPageClient.tsx:1781`).
 *
 * ⚠️ `description` CHỈ để hiển thị. Bước khớp sản phẩm vẫn chấm điểm
 * trên `raw` nguyên văn, giống hệt web — đổi sang chấm trên `description` là lệch
 * kết quả với màn tạo đơn.
 */
final readonly class ParsedFolderName
{
    /** Số lượng vượt `FolderNameParser::MAX_QUANTITY`, đã ép về 1. */
    public const NOTE_QUANTITY_OUT_OF_RANGE = 'quantity_out_of_range';

    /**
     * @param  string  $raw  tên thư mục NGUYÊN VĂN → `order_items.notes`
     * @param  int  $quantity  luôn >= 1, mặc định 1
     * @param  bool  $quantityExplicit  true khi đã ăn một token số ở CUỐI tên
     * @param  int|null  $sheets  số tờ album ('15to')
     * @param  int|null  $colorNumber  màu da album ('da10')
     * @param  string  $description  phần còn lại sau khi bỏ size + token số lượng
     * @param  array<int,string>  $notes  cảnh báo lúc tách, hằng `NOTE_*`
     * @param  string|null  $material  mã chất liệu chuẩn hoá ('4K', '4K MO', '8K', 'SAN')
     * @param  string|null  $materialName  tên hiển thị chất liệu ('4K', '4K mờ', '8K', 'Sần')
     * @param  string|null  $frameCode  mã khung ('NK1', 'NK3C', 'AL5V'...)
     * @param  bool  $isEdgeWrapping  có từ khóa bọc viền nhựa
     * @param  string|null  $edgeColor  màu viền ('MT' - Trắng, 'MB' - Bạc)
     * @param  bool  $missingEdgeColor  có bọc viền nhưng chưa ghi màu
     * @param  string|null  $tFrameSet  mã bộ khung T ('T1'..'T8')
     * @param  bool  $isTablePhotoKeyword  có từ khóa ảnh bàn
     * @param  bool  $isBKTCParentKeyword  có từ khóa thư mục cha BKTC ('khung', 'khung treo')
     * @param  array<int,string>  $conflicts  danh sách xung đột (nhiều chất liệu, nhiều mã khung)
     * @param  array<int,string>  $missingComponents  các thành phần bắt buộc bị thiếu
     */
    public function __construct(
        public string $raw,
        public ?int $widthCm,
        public ?int $heightCm,
        public int $quantity,
        public bool $quantityExplicit,
        public ?int $sheets,
        public ?int $colorNumber,
        public string $description,
        public bool $isCoverFolder,
        public array $notes = [],
        public ?string $material = null,
        public ?string $materialName = null,
        public ?string $frameCode = null,
        public bool $isEdgeWrapping = false,
        public bool $isNoEdge = false,
        public ?string $edgeColor = null,
        public bool $missingEdgeColor = false,
        public ?string $tFrameSet = null,
        public bool $isTablePhotoKeyword = false,
        public bool $isBKTCParentKeyword = false,
        public array $conflicts = [],
        public array $missingComponents = [],
        public bool $hasStand = false,
        public bool $isPrintPhoto = false,
        public ?string $printFinish = null,
        public bool $isGlassPhoto = false,
        public bool $isLedPhoto = false,
        public bool $hasPhotoBox = false,
    ) {}

    public function isGlassPhoto(): bool
    {
        return $this->isGlassPhoto && $this->hasSize();
    }

    public function isLedPhoto(): bool
    {
        return $this->isLedPhoto && $this->hasSize();
    }

    public function hasSize(): bool
    {
        return $this->widthCm !== null && $this->heightCm !== null;
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'raw' => $this->raw,
            'width_cm' => $this->widthCm,
            'height_cm' => $this->heightCm,
            'quantity' => $this->quantity,
            'quantity_explicit' => $this->quantityExplicit,
            'sheets' => $this->sheets,
            'color_number' => $this->colorNumber,
            'description' => $this->description,
            'is_cover_folder' => $this->isCoverFolder,
            'notes' => $this->notes,
            'material' => $this->material,
            'material_name' => $this->materialName,
            'frame_code' => $this->frameCode,
            'is_edge_wrapping' => $this->isEdgeWrapping,
            'is_no_edge' => $this->isNoEdge,
            'edge_color' => $this->edgeColor,
            'missing_edge_color' => $this->missingEdgeColor,
            't_frame_set' => $this->tFrameSet,
            'is_table_photo_keyword' => $this->isTablePhotoKeyword,
            'is_bktc_parent_keyword' => $this->isBKTCParentKeyword,
            'conflicts' => $this->conflicts,
            'missing_components' => $this->missingComponents,
            'has_stand' => $this->hasStand,
            'is_print_photo' => $this->isPrintPhoto,
            'print_finish' => $this->printFinish,
            'is_glass_photo' => $this->isGlassPhoto,
            'is_led_photo' => $this->isLedPhoto,
            'has_photo_box' => $this->hasPhotoBox,
        ];
    }
}
