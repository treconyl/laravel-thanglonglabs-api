<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Builder\BuilderBlockResource;
use App\Models\Builder;
use App\Models\BuilderBlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Http\Requests\BuilderItem\BuilderItemStoreRequest;
use Modules\Admin\Http\Requests\BuilderItem\BuilderItemUpdateRequest;

class BuilderItemController extends Controller
{
    public function index(Builder $builder): JsonResponse
    {
        $builder->load('blocks');

        return $this->apiResponse(
            true,
            'Lấy danh sách khối trang thành công',
            BuilderBlockResource::collection($builder->blocks)
        );
    }

    public function store(BuilderItemStoreRequest $request, Builder $builder): JsonResponse
    {
        $data = $request->validated();

        $block = BuilderBlock::create([
            ...$data,
            'builder_id' => $builder->id,
            'sort_order' => (int) (BuilderBlock::where('builder_id', $builder->id)->max('sort_order') ?? -1) + 1,
        ]);

        $block->load('childrenRecursive');

        return $this->apiResponse(true, 'Tạo khối trang thành công', new BuilderBlockResource($block));
    }

    public function show(Builder $builder, BuilderBlock $item): JsonResponse
    {
        $item->load('childrenRecursive');

        return $this->apiResponse(true, 'Lấy khối trang thành công', new BuilderBlockResource($item));
    }

    public function update(BuilderItemUpdateRequest $request, Builder $builder, BuilderBlock $item): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($item, $data) {
            $item->update($data);
        });

        return $this->apiResponse(
            true,
            'Cập nhật khối trang thành công',
            new BuilderBlockResource($item->fresh('childrenRecursive'))
        );
    }

    public function destroy(Builder $builder, BuilderBlock $item): JsonResponse
    {
        $item->delete();

        return $this->apiResponse(true, 'Xóa khối trang thành công');
    }
}
