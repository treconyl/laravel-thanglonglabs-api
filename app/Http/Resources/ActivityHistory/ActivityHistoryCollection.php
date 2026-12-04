<?php

namespace App\Http\Resources\ActivityHistory;

use App\Http\Resources\User\UserResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class ActivityHistoryCollection extends JsonResource
{
    /**
     * Transform the resource collection into an array.
     *
     * @return array<int|string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'performed_by_id' => $this->performed_by_id,
            'action' => $this->action,
            'action_type' => $this->action_type,
            'status' => $this->status,
            'description' => $this->description,
            'metadata' => $this->metadata,
            'ip' => $this->ip,
            'performed_at' => $this->performed_at ? Carbon::parse($this->performed_at)->format('Y-m-d H:i:s') : null,
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->format('Y-m-d H:i:s') : null,
            'updated_at' => $this->updated_at ? Carbon::parse($this->updated_at)->format('Y-m-d H:i:s') : null,
            'user' => new UserResource($this->whenLoaded('user')),
        ];
    }
}
