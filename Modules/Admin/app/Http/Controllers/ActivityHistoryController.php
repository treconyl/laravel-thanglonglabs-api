<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityHistory\ActivityHistoryCollection;
use App\Http\Resources\ActivityHistory\ActivityHistoryResource;
use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class ActivityHistoryController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->ids) {
            return $this->action($request->all(), ActivityLog::class);
        }

        $per_page = min((int) ($request->per_page ?? 20), 100);
        $page = $request->page ?? 1;

        $data = ActivityLog::with('user')
            ->when($request->user_id, fn ($query, $userId) => $query->where('user_id', $userId))
            ->keywords(urldecode($request->keywords))
            ->status($request->status)
            ->dateRange($request->start_date, $request->end_date)
            ->orderBy('performed_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->paginate(
                $per_page,
                ['*'],
                'page',
                $page
            );

        return ActivityHistoryCollection::collection($data);
    }

    /**
     * Display the specified resource.
     */
    public function show($id): JsonResponse
    {
        try {
            $log = ActivityLog::with('user')
                ->findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new ActivityHistoryResource($log));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }
}
