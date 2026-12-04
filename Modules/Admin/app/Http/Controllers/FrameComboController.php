<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\FrameCombo\CustomerFrameComboResource;
use App\Models\CustomerFrameCombo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Http\Requests\FrameCombo\FrameComboStoreRequest;
use Modules\Admin\Http\Requests\FrameCombo\FrameComboUpdateRequest;
use Throwable;

/**
 * Quản lý Combo khách hàng — combo "Bộ khung tự chọn" có giá trọn gói riêng cho một khách.
 *
 * Xem `App\Models\CustomerFrameCombo` để biết luật nghiệp vụ; ở đây chỉ có CRUD.
 */
class FrameComboController extends Controller
{
    /** Quan hệ luôn nạp kèm để resource dựng đủ payload cho màn quản trị. */
    private const WITH = ['user:id,name,phone,shop_name', 'items.product:id,code,name,width_cm,height_cm,price'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);

        $query = CustomerFrameCombo::query()
            ->with(self::WITH)
            ->keywords(trim(urldecode((string) $request->input('keywords'))))
            ->orderByDesc('id');

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        return CustomerFrameComboResource::collection(
            $query->paginate($perPage, ['*'], 'page', $page)
        );
    }

    public function show($comboId): JsonResponse
    {
        $combo = CustomerFrameCombo::with(self::WITH)->findOrFail($comboId);

        return $this->apiResponse(true, 'Lấy combo thành công', new CustomerFrameComboResource($combo));
    }

    public function store(FrameComboStoreRequest $request): JsonResponse
    {
        try {
            DB::beginTransaction();

            $combo = CustomerFrameCombo::create([
                'user_id' => $request->integer('user_id'),
                'code' => $request->input('code'),
                'name' => $request->input('name'),
                'price' => $request->integer('price'),
                'match_mode' => $request->input('match_mode', CustomerFrameCombo::MATCH_MODE_STRICT),
                'allow_surplus' => $request->boolean('allow_surplus', true),
                'max_surplus' => $request->filled('max_surplus') ? $request->integer('max_surplus') : null,
                'allow_shortage' => $request->boolean('allow_shortage', true),
                'max_shortage' => $request->filled('max_shortage') ? $request->integer('max_shortage') : null,
                'is_active' => $request->boolean('is_active', true),
                'note' => $request->input('note'),
            ]);

            $this->syncItems($combo, $request->input('items', []));

            DB::commit();

            return $this->apiResponse(
                true,
                'Tạo combo thành công',
                new CustomerFrameComboResource($combo->load(self::WITH))
            );
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo combo thất bại: '.$exception->getMessage());
        }
    }

    public function update(FrameComboUpdateRequest $request, $comboId): JsonResponse
    {
        $combo = CustomerFrameCombo::findOrFail($comboId);

        try {
            DB::beginTransaction();

            $combo->update([
                'user_id' => $request->integer('user_id'),
                'code' => $request->input('code'),
                'name' => $request->input('name'),
                'price' => $request->integer('price'),
                'match_mode' => $request->input('match_mode', CustomerFrameCombo::MATCH_MODE_STRICT),
                'allow_surplus' => $request->boolean('allow_surplus', true),
                'max_surplus' => $request->filled('max_surplus') ? $request->integer('max_surplus') : null,
                'allow_shortage' => $request->boolean('allow_shortage', true),
                'max_shortage' => $request->filled('max_shortage') ? $request->integer('max_shortage') : null,
                'is_active' => $request->boolean('is_active', true),
                'note' => $request->input('note'),
            ]);

            $this->syncItems($combo, $request->input('items', []));

            DB::commit();

            return $this->apiResponse(
                true,
                'Cập nhật combo thành công',
                new CustomerFrameComboResource($combo->load(self::WITH))
            );
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật combo thất bại: '.$exception->getMessage());
        }
    }

    public function destroy($comboId): JsonResponse
    {
        $combo = CustomerFrameCombo::findOrFail($comboId);

        $combo->delete();

        return $this->apiResponse(true, 'Xoá combo thành công');
    }

    private function syncItems(CustomerFrameCombo $combo, array $items): void
    {
        $combo->items()->delete();

        foreach ($items as $item) {
            $combo->items()->create([
                'product_id' => (int) $item['product_id'],
                'quantity' => (int) $item['quantity'],
            ]);
        }

        $combo->load('items');
    }
}