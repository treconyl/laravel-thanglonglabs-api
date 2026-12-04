<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CustomerConvention;
use App\Models\Product;
use App\Models\User;
use App\Services\Order\PriorityCustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class CustomerConventionController extends Controller
{
    public function show($userId): JsonResponse
    {
        $user = User::query()->where('is_staff', User::IS_USER)->findOrFail($userId);
        $owner = $user->isSubaccount() ? ($user->parentAccount ?? $user) : $user;
        $convention = $owner->convention;

        return $this->apiResponse(true, 'OK', $this->payload($user, $convention));
    }

    public function update(Request $request, $userId): JsonResponse
    {
        $user = User::query()->where('is_staff', User::IS_USER)->findOrFail($userId);

        if ($user->isSubaccount()) {
            $owner = $user->parentAccount ?? $user;

            return $this->apiResponse(
                false,
                'Đây là tài khoản nhân viên của cửa hàng '.($owner->shop_name ?: $owner->name).' — quy ước áp theo tài khoản chủ, hãy chỉnh ở tài khoản chủ.',
                $this->payload($user, $owner->convention)
            );
        }

        $validated = $request->validate([
            'recognition_mode' => 'nullable|string|in:folder_only,file_only,folder_and_file',
            'frame_stand_mode' => 'nullable|string|in:auto,always_stand,always_stand_free,never_stand',
            'auto_border_8k' => 'nullable|boolean',
            'print_lab_machine' => 'nullable|boolean',
            'auto_crop_lab_nk' => 'nullable|boolean',
            'large_photo_box_4k' => 'nullable|boolean',
            'large_photo_box_4km' => 'nullable|boolean',
            'is_priority_customer' => 'nullable|boolean',
            'product_aliases' => 'nullable|array',
            'product_aliases.*.alias' => 'required|string|max:191',
            'product_aliases.*.product_id' => 'required|integer|exists:products,id',
            'product_aliases.*.note' => 'nullable|string|max:255',
            'product_aliases.*.is_bktc_combo' => 'nullable|boolean',
            'product_aliases.*.frame_combo_id' => 'nullable|integer',
            'product_aliases.*.combo_code' => 'nullable|string|max:100',
            'product_aliases.*.combo_name' => 'nullable|string|max:191',
            'product_aliases.*.bktc_items' => 'nullable|array',
            'suffix_mappings' => 'nullable|array',
            'suffix_mappings.*.customer_suffix' => 'required|string|max:50',
            'suffix_mappings.*.web_suffix' => 'required|string|max:50',
            'folder_naming_profile' => ['nullable', 'string', Rule::in(CustomerConvention::FOLDER_NAMING_PROFILES)],
        ]);

        $printLabMachine = $request->has('print_lab_machine')
            ? (bool) ($validated['print_lab_machine'] ?? false)
            : (bool) ($user->convention?->print_lab_machine ?? false);
        $autoCropLabNk = $request->has('auto_crop_lab_nk')
            ? ($printLabMachine ? (bool) ($validated['auto_crop_lab_nk'] ?? false) : false)
            : ($printLabMachine && (bool) ($user->convention?->auto_crop_lab_nk ?? false));

        $data = [
            'recognition_mode' => $validated['recognition_mode'] ?? CustomerConvention::RECOGNITION_FOLDER_ONLY,
            'frame_stand_mode' => $validated['frame_stand_mode'] ?? CustomerConvention::STAND_AUTO,
            'auto_border_8k' => (bool) ($validated['auto_border_8k'] ?? false),
            'print_lab_machine' => $printLabMachine,
            'auto_crop_lab_nk' => $autoCropLabNk,
            'large_photo_box_4k' => (bool) ($validated['large_photo_box_4k'] ?? false),
            'large_photo_box_4km' => (bool) ($validated['large_photo_box_4km'] ?? false),
            'product_aliases' => array_values($validated['product_aliases'] ?? []),
            'suffix_mappings' => array_values($validated['suffix_mappings'] ?? []),
            // Kept when the key is absent, so a form that does not know the field never wipes it.
            'folder_naming_profile' => $request->has('folder_naming_profile')
                ? ($validated['folder_naming_profile'] ?? null)
                : $user->convention?->folder_naming_profile,
        ];

        $convention = CustomerConvention::updateOrCreate(
            ['user_id' => $user->id],
            $data
        );

        if ($request->has('is_priority_customer') && $request->user()?->isSuperAdmin()) {
            $nextPriority = $request->boolean('is_priority_customer');
            if ((bool) $user->is_priority_customer !== $nextPriority) {
                $user->forceFill(['is_priority_customer' => $nextPriority])->save();
                User::where('parent_user_id', $user->id)->update(['is_priority_customer' => $nextPriority]);
                PriorityCustomerService::clearCacheAndSyncAi();
            }
        }

        Log::info('[CustomerConvention] Cập nhật quy ước nhận diện khách hàng', [
            'customer_id' => $user->id,
            'staff_id' => $request->user()?->id,
            'data' => $data,
        ]);

        return $this->apiResponse(
            true,
            'Đã lưu quy ước nhận diện khách hàng.',
            $this->payload($user, $convention)
        );
    }

    private function payload(User $user, ?CustomerConvention $convention): array
    {
        $owner = $user->isSubaccount() ? ($user->parentAccount ?? $user) : $user;

        $aliases = $convention?->product_aliases ?? [];
        if (! empty($aliases)) {
            $productIds = array_filter(array_column($aliases, 'product_id'));
            if (! empty($productIds)) {
                $products = Product::whereIn('id', $productIds)
                    ->select('id', 'name', 'code', 'product_category_id')
                    ->with('category:id,name')
                    ->get()
                    ->keyBy('id');

                foreach ($aliases as &$item) {
                    $pid = $item['product_id'] ?? null;
                    if ($pid && isset($products[$pid])) {
                        $item['product_name'] = $products[$pid]->name;
                        $item['product_code'] = $products[$pid]->code;
                        $item['category_name'] = $products[$pid]->category?->name;
                    }
                }
                unset($item);
            }
        }

        $printLab = (bool) ($convention?->print_lab_machine ?? false);

        return [
            'user_id' => $user->id,
            'inherited' => $user->isSubaccount(),
            'owner' => [
                'id' => $owner->id,
                'name' => $owner->name,
                'shop_name' => $owner->shop_name,
            ],
            'recognition_mode' => $convention?->recognition_mode ?? CustomerConvention::RECOGNITION_FOLDER_ONLY,
            'frame_stand_mode' => $convention?->frame_stand_mode ?? CustomerConvention::STAND_AUTO,
            'auto_border_8k' => (bool) ($convention?->auto_border_8k ?? false),
            'print_lab_machine' => $printLab,
            'auto_crop_lab_nk' => $printLab && (bool) ($convention?->auto_crop_lab_nk ?? false),
            'large_photo_box_4k' => (bool) ($convention?->large_photo_box_4k ?? false),
            'large_photo_box_4km' => (bool) ($convention?->large_photo_box_4km ?? false),
            'is_priority_customer' => (bool) $owner->is_priority_customer,
            'product_aliases' => $aliases,
            'suffix_mappings' => $convention?->suffix_mappings ?? [],
            'folder_naming_profile' => $convention?->folder_naming_profile,
        ];
    }
}
