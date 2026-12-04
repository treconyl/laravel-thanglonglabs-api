<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityHistory\ActivityHistoryCollection;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ActivityHistoryController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->ids) {
            return $this->action($request->all(), ActivityLog::class, (int) Auth::id());
        }

        $per_page = $request->per_page ?? 20;
        $page = $request->page ?? 1;

        $data = ActivityLog::where('user_id', Auth::id())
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
}
