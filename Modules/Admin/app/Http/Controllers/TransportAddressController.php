<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\TransportAddress\TransportAddressCollection;
use App\Models\Address;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Http\Requests\TransportAddress\TransportAddressStoreRequest;
use Modules\Admin\Http\Requests\TransportAddress\TransportAddressUpdateRequest;
use Throwable;

class TransportAddressController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = $request->per_page ?? 20;
        $page = $request->page ?? 1;

        $data = Address::keywords(urldecode($request->keywords))
            ->date($request->start_date, $request->end_date)
            ->orderBy('id', 'DESC')
            ->paginate($perPage, ['*'], 'page', $page);

        return TransportAddressCollection::collection($data);
    }

    public function store(TransportAddressStoreRequest $request): JsonResponse
    {
        DB::beginTransaction();

        try {
            $userId = $request->input('user_id');
            if (! $userId) {
                $userId = User::query()->value('id');
            }

            if (! $userId) {
                DB::rollBack();

                return $this->apiResponse(false, 'Không có người dùng nào để gán địa chỉ này.');
            }

            $address = Address::create([
                'user_id' => $userId,
                'name' => $request->input('name'),
                'phone' => $request->input('phone'),
                'address_line' => $request->input('address_line'),
                'province' => $request->input('province'),
                'postal_code' => $request->input('postal_code'),
            ]);

            DB::commit();

            return $this->apiResponse(true, 'Tạo thành công', $this->formatAddress($address));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $address = Address::select([
                'id',
                'user_id',
                'name',
                'phone',
                'address_line',
                'province',
                'postal_code',
                'created_at',
                'updated_at',
            ])->findOrFail($id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', $address);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lấy dữ liệu thất bại: '.$exception->getMessage());
        }
    }

    public function update(TransportAddressUpdateRequest $request, $id): JsonResponse
    {
        DB::beginTransaction();

        try {
            $address = Address::findOrFail($id);
            $userId = $request->input('user_id');
            if (! $userId) {
                $userId = $address->user_id;
            }
            $address->fill([
                'user_id' => $userId,
                'name' => $request->input('name'),
                'phone' => $request->input('phone'),
                'address_line' => $request->input('address_line'),
                'province' => $request->input('province'),
                'postal_code' => $request->input('postal_code'),
            ]);
            $address->save();

            DB::commit();

            return $this->apiResponse(true, 'Cập nhật thành công', $this->formatAddress($address));
        } catch (ModelNotFoundException $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $address = Address::findOrFail($id);
            $address->delete();

            return $this->apiResponse(true, 'Xóa thành công');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xóa thất bại: '.$exception->getMessage());
        }
    }

    private function formatAddress(Address $address): array
    {
        return [
            'id' => $address->id,
            'user_id' => $address->user_id,
            'name' => $address->name,
            'phone' => $address->phone,
            'address_line' => $address->address_line,
            'province' => $address->province,
            'postal_code' => $address->postal_code,
            'created_at' => $address->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $address->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
