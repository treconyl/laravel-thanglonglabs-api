<?php

namespace App\Http\Controllers;

use App\Http\Resources\Builder\BuilderResource;
use App\Models\Builder;
use Illuminate\Http\JsonResponse;

class PublicBuilderController extends Controller
{
    public function showBySlug(string $slug): JsonResponse
    {
        $builder = Builder::query()
            ->where('slug', $slug)
            ->first();

        if (! $builder) {
            return $this->apiResponse(false, 'Không tìm thấy trang', []);
        }

        $builder->load('blocks');

        return $this->apiResponse(true, 'Lấy trang thành công', new BuilderResource($builder));
    }
}
