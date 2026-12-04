<?php

namespace App\Http\Controllers;

use App\Http\Resources\Post\PostCollection;
use App\Http\Resources\Post\PostResource;
use App\Models\Post;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PostController extends Controller
{
    public function index(Request $request)
    {
        $query = Post::with('user')
            ->where('status', Post::PUBLISHED)
            ->orderByRaw('published_at IS NULL')->orderByDesc('published_at');

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }

        if ($request->filled('keywords')) {
            $query->keywords($request->input('keywords'));
        }

        $perPage = (int) $request->input('per_page', 10);
        $posts = $query->paginate($perPage);

        return PostCollection::collection($posts);
    }

    public function show(string $slug): JsonResponse
    {
        try {
            $post = Post::with(['user', 'category'])
                ->where('slug', $slug)
                ->where('status', Post::PUBLISHED)
                ->firstOrFail();

            return $this->apiResponse(true, 'Lấy bài viết thành công', new PostResource($post));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy bài viết', $exception->getMessage());
        }
    }
}
