<?php

namespace App\Http\Resources\Product;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class ProductCollection extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'product_category_id' => $this->product_category_id,
            'category_code' => $this->category?->code,
            'category_name' => $this->category?->name,
            'face_type_id' => $this->face_type_id,
            'face_type_code' => $this->faceType?->code,
            'face_type_name' => $this->faceType?->name,
            'frame_group_id' => $this->frame_group_id,
            'frame_group_code' => $this->frameGroup?->code,
            'frame_group_name' => $this->frameGroup?->name,
            'frame_type_id' => $this->frame_type_id,
            'frame_type_code' => $this->frameType?->code,
            'frame_type_name' => $this->frameType?->name,
            'frame_type_image' => $this->frameType?->image,
            'width_cm' => $this->width_cm,
            'height_cm' => $this->height_cm,
            'price' => $this->price,
            'quantity' => $this->quantity,
            'display_sizes' => $this->resolveDisplaySizes(),
            'size_summary' => $this->buildSizeSummary(),
            'image' => $this->image,
            'extra_image_price' => $this->extra_image_price,
            'color_name' => $this->color_name,
            'orientation' => $this->orientation,
            'description' => $this->description,
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->format('Y-m-d H:i:s') : null,
            'updated_at' => $this->updated_at ? Carbon::parse($this->updated_at)->format('Y-m-d H:i:s') : null,
        ];
    }

    /**
     * @return array<int, array{width_cm: int, height_cm: int, quantity: int}>
     */
    private function resolveDisplaySizes(): array
    {
        $sizes = collect($this->display_sizes)
            ->map(function ($size) {
                if (! is_array($size)) {
                    return null;
                }

                $width = (int) ($size['width_cm'] ?? 0);
                $height = (int) ($size['height_cm'] ?? 0);
                $quantity = (int) ($size['quantity'] ?? 0);
                $extraImagePrice = isset($size['extra_image_price']) && $size['extra_image_price'] !== ''
                    ? (int) $size['extra_image_price']
                    : null;

                if ($width < 1 || $height < 1 || $quantity < 1) {
                    return null;
                }

                return [
                    'width_cm' => $width,
                    'height_cm' => $height,
                    'quantity' => $quantity,
                    'extra_image_price' => $extraImagePrice,
                ];
            })
            ->filter()
            ->values();

        if ($sizes->isEmpty() && $this->width_cm && $this->height_cm && $this->quantity) {
            $sizes = collect([[
                'width_cm' => (int) $this->width_cm,
                'height_cm' => (int) $this->height_cm,
                'quantity' => (int) $this->quantity,
                'extra_image_price' => (int) $this->extra_image_price,
            ]]);
        }

        return $sizes->all();
    }

    private function buildSizeSummary(): string
    {
        if ($this->size_summary) {
            return $this->size_summary;
        }

        return collect($this->resolveDisplaySizes())
            ->map(function (array $size) {
                if ($size['quantity'] === 1) {
                    return "{$size['width_cm']}x{$size['height_cm']}";
                }

                return "{$size['quantity']} ảnh {$size['width_cm']}x{$size['height_cm']}";
            })
            ->implode(', ');
    }
}
