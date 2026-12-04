<?php

namespace App\Http\Resources\FrameCombo;

use Illuminate\Http\Resources\Json\JsonResource;

class CustomerFrameComboResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'code' => $this->code,
            'name' => $this->name,
            'price' => (int) $this->price,
            'match_mode' => $this->match_mode ?? 'strict',
            'allow_surplus' => (bool) ($this->allow_surplus ?? true),
            'max_surplus' => $this->max_surplus !== null ? (int) $this->max_surplus : null,
            'allow_shortage' => (bool) ($this->allow_shortage ?? true),
            'max_shortage' => $this->max_shortage !== null ? (int) $this->max_shortage : null,
            'is_active' => (bool) $this->is_active,
            'note' => $this->note,
            'total_photo_count' => $this->whenLoaded('items', fn (): int => $this->totalPhotoCount()),
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'phone' => $this->user->phone,
                'shop_name' => $this->user->shop_name,
            ]),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'quantity' => (int) $item->quantity,
                'product' => $item->relationLoaded('product') && $item->product ? [
                    'id' => $item->product->id,
                    'code' => $item->product->code,
                    'name' => $item->product->name,
                    'width_cm' => $item->product->width_cm,
                    'height_cm' => $item->product->height_cm,
                    'price' => (int) $item->product->price,
                ] : null,
            ])->values()),
            'created_at' => $this->created_at?->format('d-m-Y H:i:s'),
            'updated_at' => $this->updated_at?->format('d-m-Y H:i:s'),
        ];
    }
}