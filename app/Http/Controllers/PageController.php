<?php

namespace App\Http\Controllers;

use App\Http\Resources\Page\PageCollection;
use App\Http\Resources\Page\PageResource;
use App\Models\Page;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PageController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $pages = Page::query()
            ->with('user')
            ->where('status', Page::PUBLISHED)
            ->orderByRaw('published_at IS NULL')->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get();

        return PageCollection::collection($pages);
    }

    public function show(string $slug): JsonResponse
    {
        try {
            $page = Page::query()
                ->with('user')
                ->where('slug', $slug)
                ->where('status', Page::PUBLISHED)
                ->firstOrFail();

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', [
                'page' => new PageResource($page),
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', $exception->getMessage());
        }
    }
}
