<?php

namespace App\Http\Resources\Order;

use App\Http\Resources\Product\ProductResource;
use App\Support\FinanceVisibility;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class OrderItemResource extends JsonResource
{
    public function toArray($request): array
    {
        // Nhân viên của cửa hàng (sub-account) KHÔNG được xem tiền của đơn — khách chốt
        // 2026-09-05. Giấu Ở ĐÂY chứ không chỉ ẩn nút, vì gõ thẳng URL API vẫn đọc được.
        $money = FinanceVisibility::allowed($request->user());

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_code' => $this->product_code,
            'product_name' => $this->product_name,
            'width_cm' => $this->width_cm,
            'height_cm' => $this->height_cm,
            'pricing_size_label' => $this->pricing_size_label,
            'face_type_name' => $this->face_type_name,
            'frame_group_name' => $this->frame_group_name,
            'frame_type_name' => $this->frame_type_name,
            'color_name' => $this->color_name,
            'is_custom_size' => (bool) $this->is_custom_size,
            // Tuỳ chọn album/khung (form tạo đơn user) — trước đây KHÔNG expose nên
            // admin không hiển thị được (chân đế, hộp album, lót, kiểu bìa...).
            'album_cover_type' => $this->album_cover_type,
            'album_box' => $this->album_box,
            'album_box_type' => $this->album_box_type,
            'album_lining' => $this->album_lining,
            'has_stand' => $this->has_stand,
            'has_hook' => (bool) $this->has_hook,
            'face_price' => $money ? $this->face_price : null,
            'frame_price' => $money ? $this->frame_price : null,
            'stand_price' => $money ? $this->stand_price : null,
            'box_price' => $money ? $this->box_price : null,
            'lining_price' => $money ? $this->lining_price : null,
            'discount_type' => $money ? $this->discount_type : null,
            'discount_value' => $money ? $this->discount_value : null,
            'discount_amount' => $money ? $this->discount_amount : null,
            'base_price' => $money ? $this->base_price : null,
            'quantity' => $this->quantity,
            'included_quantity' => $this->included_quantity,
            'uploaded_quantity' => $this->uploaded_quantity,
            'extra_quantity' => $this->extra_quantity,
            'extra_image_price' => $money ? $this->extra_image_price : null,
            'line_total' => $money ? $this->line_total : null,
            // Combo BKTC riêng của khách — admin phải đọc được NGAY trên dòng đơn tại sao
            // giá lại ra con số đó. Snapshot chứ không tra lại `customer_frame_combos`: sửa
            // combo hôm nay không được làm đơn cũ hiển thị mức giá khác mức đã thu.
            // Nằm sau `$money` vì `frame_combo_price` là tiền.
            'frame_combo' => $this->frame_combo_id === null ? null : [
                'id' => $this->frame_combo_id,
                'code' => $this->frame_combo_code,
                'name' => $this->frame_combo_name,
                'price' => $money ? (int) $this->frame_combo_price : null,
            ],
            'status' => $this->status,
            'orientation' => $this->orientation,
            'crop_ratio' => $this->crop_ratio,
            'bleed_mm' => $this->bleed_mm,
            'cnc_note' => $this->cnc_note,
            'print_note' => $this->print_note,
            'notes' => $this->notes,
            'images' => $this->images ?? [],
            'client_filenames' => $this->client_filenames ?? [],
            'print_confirmed_by' => $this->print_confirmed_by,
            'print_confirmed_by_name' => $this->printConfirmedByUser?->name,
            'print_confirmed_at' => $this->print_confirmed_at ? Carbon::parse($this->print_confirmed_at)->format('Y-m-d H:i:s') : null,
            'cnc_confirmed_by' => $this->cnc_confirmed_by,
            'cnc_confirmed_by_name' => $this->cncConfirmedByUser?->name,
            'cnc_confirmed_at' => $this->cnc_confirmed_at ? Carbon::parse($this->cnc_confirmed_at)->format('Y-m-d H:i:s') : null,
            'display_size_breakdown' => $money
                ? $this->display_size_breakdown
                // Mảng này chở `extra_price_total`/`extra_image_price` — giấu `line_total`
                // mà quên nó thì nhân viên vẫn cộng ra tiền.
                : FinanceVisibility::stripMoneyFromBreakdown($this->display_size_breakdown),
            'photos' => OrderItemPhotoResource::collection($this->whenLoaded('photos')),
            'product' => new ProductResource($this->whenLoaded('product')),
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->format('Y-m-d H:i:s') : null,
            'updated_at' => $this->updated_at ? Carbon::parse($this->updated_at)->format('Y-m-d H:i:s') : null,
        ];
    }
}
