<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Ticket\TicketCollection;
use App\Http\Resources\Ticket\TicketResource;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Http\Requests\Ticket\TicketStoreRequest;
use Modules\Admin\Http\Requests\Ticket\TicketUpdateRequest;
use Throwable;

class TicketController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->ids) {
            return $this->action($request->all(), Ticket::class);
        }

        $per_page = min((int) ($request->per_page ?? 20), 100);
        $page = $request->page ?? 1;

        $data = Ticket::with('user')
            ->keywords(urldecode($request->keywords))
            ->status($request->status)
            ->date($request->start_date, $request->end_date)
            ->orderBy('id', 'DESC')
            ->paginate(
                $per_page,
                ['*'],
                'page',
                $page
            );

        return TicketCollection::collection($data);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(TicketStoreRequest $request): JsonResponse
    {
        DB::beginTransaction();
        $auth = Auth::user();

        try {
            $data = Ticket::create([
                'user_id' => $request->input('user_id'),
                'subject' => $request->subject,
                'title' => $request->title,
                'description' => $request->description,
                'status' => $request->input('status', Ticket::STATUS_OPEN),
                'priority' => $request->input('priority', 'normal'),
                'attachments' => $request->attachments,
            ]);

            DB::commit();

            return $this->apiResponse(true, 'Tạo thành công', new TicketResource($data));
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
            $resource = Ticket::with('user')->findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new TicketResource($resource));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(TicketUpdateRequest $request, $id): JsonResponse
    {
        DB::beginTransaction();

        try {
            $data = Ticket::findOrFail($id);

            $data->update([
                'user_id' => $request->input('user_id', $data->user_id),
                'subject' => $request->subject ?? $data->subject,
                'title' => $request->title ?? $data->title,
                'description' => $request->description ?? $data->description,
                'status' => $request->status ?? $data->status,
                'priority' => $request->input('priority', $data->priority),
                'attachments' => $request->attachments ?? $data->attachments,
            ]);

            DB::commit();

            return $this->apiResponse(true, 'Cập nhật thành công', new TicketResource($data));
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
        $data = Ticket::findOrFail($id);

        $data->delete();

        return $this->apiResponse(true, 'Xóa thành công');
    }
}
