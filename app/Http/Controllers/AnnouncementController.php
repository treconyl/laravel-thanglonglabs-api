<?php

namespace App\Http\Controllers;

use App\Http\Resources\Announcement\AnnouncementCollection;
use App\Http\Resources\Announcement\AnnouncementResource;
use App\Models\Announcement;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementController extends Controller
{
    public function index(Request $request)
    {
        $resource = Announcement::where('is_active', Announcement::STATUS_ACTIVE)
            ->orderByDesc('created_at')
            ->get();

        return AnnouncementCollection::collection($resource);
    }

    public function show(string $slug): JsonResponse
    {
        try {
            $resource = Announcement::where('slug', $slug)
                ->where('is_active', Announcement::STATUS_ACTIVE)
                ->firstOrFail();

            $previous = Announcement::where('is_active', Announcement::STATUS_ACTIVE)
                ->where('id', '<', $resource->id)
                ->orderByDesc('id')
                ->first(['id', 'slug', 'title']);

            $next = Announcement::where('is_active', Announcement::STATUS_ACTIVE)
                ->where('id', '>', $resource->id)
                ->orderBy('id')
                ->first(['id', 'slug', 'title']);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', [
                'announcement' => new AnnouncementResource($resource),
                'previous' => $previous,
                'next' => $next,
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', $exception->getMessage());
        }
    }
}
