<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserAddressResource;
use App\Models\Address;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\User\Http\Requests\Address\UserAddressStoreRequest;
use Modules\User\Http\Requests\Address\UserAddressUpdateRequest;
use Throwable;

class UserAddressController extends Controller
{
    public function index(): JsonResponse
    {
        $addresses = Address::query()
            ->where('user_id', $this->resolveOwnerId())
            ->where(function ($q) {
                $q->whereNull('address_type')->orWhere('address_type', '!=', 'carrier');
            })
            ->orderByDesc('is_default')
            ->latest('updated_at')
            ->get();

        return $this->apiResponse(true, 'Lấy dữ liệu thành công', UserAddressResource::collection($addresses));
    }

    public function store(UserAddressStoreRequest $request): JsonResponse
    {
        DB::beginTransaction();

        try {
            $userId = $this->resolveOwnerId();
            $isDefault = (bool) $request->boolean('is_default');

            if ($isDefault) {
                $this->clearDefaultAddress($userId);
            }

            $address = Address::create([
                'user_id' => $userId,
                'name' => $request->input('name'),
                'phone' => $request->input('phone'),
                'address_type' => $request->input('address_type', 'other'),
                'address_line' => $request->input('address_line'),
                'province' => $request->input('province'),
                'postal_code' => $request->input('postal_code'),
                'is_default' => $isDefault,
            ]);

            DB::commit();

            return $this->apiResponse(true, 'Tạo thành công', new UserAddressResource($address));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    public function update(UserAddressUpdateRequest $request, $id): JsonResponse
    {
        DB::beginTransaction();

        try {
            $userId = $this->resolveOwnerId();
            $address = Address::query()
                ->where('user_id', $userId)
                ->findOrFail($id);

            $isDefault = $request->has('is_default')
                ? (bool) $request->boolean('is_default')
                : (bool) $address->is_default;

            if ($isDefault) {
                $this->clearDefaultAddress($userId, $address->id);
            }

            $address->fill([
                'name' => $request->input('name'),
                'phone' => $request->input('phone'),
                'address_type' => $request->input('address_type', $address->address_type ?? 'other'),
                'address_line' => $request->input('address_line'),
                'province' => $request->input('province'),
                'postal_code' => $request->input('postal_code'),
                'is_default' => $isDefault,
            ]);
            $address->save();

            DB::commit();

            return $this->apiResponse(true, 'Cập nhật thành công', new UserAddressResource($address));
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
        DB::beginTransaction();

        try {
            $address = Address::query()
                ->where('user_id', $this->resolveOwnerId())
                ->findOrFail($id);

            $address->delete();

            DB::commit();

            return $this->apiResponse(true, 'Xóa thành công');
        } catch (ModelNotFoundException $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Xóa thất bại: '.$exception->getMessage());
        }
    }

    /**
     * ID tài khoản sở hữu danh bạ địa chỉ.
     *
     * Nhân viên (sub-account) dùng chung địa chỉ với tài khoản chủ (parent_user_id),
     * nên mọi thao tác địa chỉ đều quy về owner; tài khoản chủ thì là chính nó.
     */
    private function resolveOwnerId(): int|string|null
    {
        $user = Auth::user();

        return $user?->parent_user_id ?? $user?->getKey();
    }

    private function clearDefaultAddress(int|string|null $userId, int|string|null $exceptId = null): void
    {
        if (! $userId) {
            return;
        }

        Address::query()
            ->where('user_id', $userId)
            ->where(function ($q) {
                $q->whereNull('address_type')->orWhere('address_type', '!=', 'carrier');
            })
            ->when($exceptId, function ($query) use ($exceptId) {
                $query->whereKeyNot($exceptId);
            })
            ->update(['is_default' => false]);
    }
}
