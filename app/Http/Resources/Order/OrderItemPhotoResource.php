<?php

namespace App\Http\Resources\Order;

use Illuminate\Http\Resources\Json\JsonResource;

class OrderItemPhotoResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'photo_qr_payload' => $this->code,
            'group_qr_payload' => $this->group_qr_payload,
            'sequence' => $this->sequence,
            'filename' => $this->filename,
            'recognition_ready' => ! empty($this->image_fingerprint) || ! empty($this->image_embedding),
            'scanned_at' => $this->scanned_at?->format('Y-m-d H:i:s'),
        ];
    }
}
