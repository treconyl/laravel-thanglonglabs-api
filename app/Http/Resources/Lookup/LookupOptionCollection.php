<?php

namespace App\Http\Resources\Lookup;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class LookupOptionCollection extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            // Chỉ frame_types có cột image; các lookup khác trả null.
            'image' => $this->image ?? null,
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->format('Y-m-d H:i:s') : null,
            'updated_at' => $this->updated_at ? Carbon::parse($this->updated_at)->format('Y-m-d H:i:s') : null,
        ];
    }
}
