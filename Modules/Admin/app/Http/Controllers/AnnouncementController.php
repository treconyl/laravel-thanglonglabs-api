<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Announcement\AnnouncementCollection;
use App\Http\Resources\Announcement\AnnouncementResource;
use App\Models\Announcement;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Http\Requests\Announcement\AnnouncementStoreRequest;
use Modules\Admin\Http\Requests\Announcement\AnnouncementUpdateRequest;
use Throwable;

class AnnouncementController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->ids) {
            return $this->action($request->all(), Announcement::class);
        }

        $per_page = $request->per_page ?? 20;
        $page = $request->page ?? 1;

        $data = Announcement::keywords(urldecode($request->keywords))
            ->status($request->status)
            ->date($request->start_date, $request->end_date)
            ->when($request->filled('show_popup'), function ($q) use ($request) {
                $q->where('show_popup', filter_var($request->show_popup, FILTER_VALIDATE_BOOLEAN));
            })
            ->orderByDesc('is_pinned')
            ->orderByRaw('published_at IS NULL')->orderByDesc('published_at')
            ->orderBy('id', 'DESC')
            ->paginate(
                $per_page,
                ['*'],
                'page',
                $page
            );

        return AnnouncementCollection::collection($data);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(AnnouncementStoreRequest $request): JsonResponse
    {
        DB::beginTransaction();
        $auth = Auth::user();

        try {
            if ($request->boolean('show_popup')) {
                Announcement::query()->where('show_popup', true)->update(['show_popup' => false]);
            }

            $data = Announcement::create([
                'title' => $request->title,
                'slug' => Str::slug($request->title, '-'),
                'content' => $request->input('content'),
                'image' => $request->image,
                'is_active' => $request->boolean('is_active', true),
                'is_pinned' => $request->boolean('is_pinned', false),
                'show_popup' => $request->boolean('show_popup', false),
                'published_at' => $request->published_at ?? now(),
                'created_by' => $auth?->id,
                'updated_by' => $auth?->id,
            ]);

            DB::commit();

            return $this->apiResponse(true, 'Tạo thành công', new AnnouncementResource($data));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Show the specified resource.
     */
    public function show($id): JsonResponse
    {
        try {
            $data = Announcement::findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new AnnouncementResource($data));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(AnnouncementUpdateRequest $request, $id): JsonResponse
    {
        DB::beginTransaction();

        try {
            $data = Announcement::findOrFail($id);
            $auth = Auth::user();

            if ($request->has('show_popup') && $request->boolean('show_popup')) {
                Announcement::query()
                    ->where('id', '!=', $data->id)
                    ->where('show_popup', true)
                    ->update(['show_popup' => false]);
            }

            $slug = $request->filled('slug')
                ? Str::slug($request->slug, '-')
                : ($request->filled('title') ? Str::slug($request->title, '-') : $data->slug);

            $data->update([
                'title' => $request->title ?? $data->title,
                'slug' => $slug,
                'type' => $request->input('type', $data->type ?? 'general'),
                'content' => $request->input('content') ?? $data->content,
                'image' => $request->image ?? $data->image,
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : $data->is_active,
                'is_pinned' => $request->has('is_pinned') ? $request->boolean('is_pinned') : $data->is_pinned,
                'show_popup' => $request->has('show_popup') ? $request->boolean('show_popup') : $data->show_popup,
                'published_at' => $request->published_at ?? ($data->published_at ?? now()),
                'updated_by' => $auth?->id,
            ]);

            DB::commit();

            return $this->apiResponse(true, 'Cập nhật thành công', new AnnouncementResource($data));
        } catch (ModelNotFoundException $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id): JsonResponse
    {
        $data = Announcement::findOrFail($id);

        $data->delete();

        return $this->apiResponse(true, 'Xóa thành công');
    }
}
