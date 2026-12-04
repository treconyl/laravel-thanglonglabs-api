<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CustomerFrameCombo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FrameComboController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $owner = $request->user();

        if (! $owner->can_view_finance) {
            return $this->apiResponse(true, 'Lấy combo khung thành công', []);
        }

        $customer = $owner->parentAccount ?? $owner;

        $combos = CustomerFrameCombo::query()
            ->where('user_id', $customer->id)
            ->where('is_active', true)
            ->has('items')
            ->with('items:id,customer_frame_combo_id,product_id,quantity')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'price', 'match_mode', 'allow_surplus', 'max_surplus', 'allow_shortage', 'max_shortage'])
            ->map(static fn (CustomerFrameCombo $combo): array => [
                'id' => (int) $combo->id,
                'code' => $combo->code,
                'name' => $combo->name,
                'price' => (int) $combo->price,
                'match_mode' => $combo->match_mode ?? CustomerFrameCombo::MATCH_MODE_STRICT,
                'allow_surplus' => (bool) ($combo->allow_surplus ?? true),
                'max_surplus' => $combo->max_surplus !== null ? (int) $combo->max_surplus : null,
                'allow_shortage' => (bool) ($combo->allow_shortage ?? true),
                'max_shortage' => $combo->max_shortage !== null ? (int) $combo->max_shortage : null,
                'items' => $combo->items
                    ->map(static fn ($item): array => [
                        'product_id' => (int) $item->product_id,
                        'quantity' => (int) $item->quantity,
                    ])
                    ->values(),
            ])
            ->values();

        return $this->apiResponse(true, 'Lấy combo khung thành công', $combos);
    }
}
