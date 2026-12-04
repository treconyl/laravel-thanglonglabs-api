<?php

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Support\Facades\Auth;

class ActivityService
{
    /**
     * Ghi activity đơn giản, truyền data thô cần lưu.
     * data yêu cầu tối thiểu: user_id, action
     */
    public function log(array $data): ActivityLog
    {
        $actorId = $data['performed_by_id'] ?? $data['user_id'] ?? Auth::id();
        $userId = $data['user_id'] ?? $actorId;

        $payload = [
            'user_id' => $userId,
            'performed_by_id' => $actorId,
            'action' => $data['action'] ?? '',
            'action_type' => $data['action_type'] ?? ActivityLog::ACTION_NOTE,
            'status' => $data['status'] ?? ActivityLog::STATUS_COMPLETED,
            'description' => $data['description'] ?? null,
            'metadata' => $data['metadata'] ?? [],
            'ip' => $data['ip'] ?? request()?->ip(),
            'performed_at' => $data['performed_at'] ?? now(),
        ];

        return ActivityLog::create($payload);
    }
}
