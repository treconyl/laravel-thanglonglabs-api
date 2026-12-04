<?php

namespace App\Services\Material;

use App\Models\FrameCutRule;
use App\Models\FrameProfile;
use App\Models\FrameScrap;
use App\Models\Material;
use App\Models\OrderItem;
use App\Models\PrecutFrame;
use Illuminate\Support\Collection;

class FrameCuttingService
{
    /**
     * Nhận diện mã khung từ OrderItem
     */
    public function resolveFrameProfile(OrderItem $item): ?FrameProfile
    {
        // 1. Dò qua FrameType của Product nếu có
        if ($item->product && $item->product->frame_type_id) {
            $profile = FrameProfile::where('frame_type_id', $item->product->frame_type_id)->where('is_active', true)->first();
            if ($profile) {
                return $profile;
            }
        }

        // 2. Dò qua FrameType từ frame_type_name hoặc frame_group_name
        if (!empty($item->frame_type_name)) {
            $ft = \App\Models\FrameType::where('name', $item->frame_type_name)
                ->orWhere('code', $item->frame_type_name)
                ->first();
            if ($ft) {
                $profile = FrameProfile::where('frame_type_id', $ft->id)
                    ->orWhere('code', $ft->code)
                    ->where('is_active', true)
                    ->first();
                if ($profile) {
                    return $profile;
                }
            }
        }

        // 3. Dò theo frame_type_name hoặc frame_group_name trực tiếp
        $searchTerms = array_filter([$item->frame_type_name, $item->frame_group_name]);
        foreach ($searchTerms as $term) {
            $profile = FrameProfile::where('code', $term)
                ->orWhere('name', $term)
                ->where('is_active', true)
                ->first();
            if ($profile) {
                return $profile;
            }
        }

        return null;
    }

    /**
     * Tính toán phương án cắt tối ưu cho danh sách khung của một mã khung
     * Ưu tiên:
     * 1. Khung thành phẩm đã cắt sẵn trong kho (PrecutFrame) (Yêu cầu 6, 7)
     * 2. Mẩu thừa tái sử dụng (FrameScrap)
     * 3. Quy cách cắt đã cấu hình (FrameCutRule) do nhân viên thiết lập (Yêu cầu 5)
     */
    public function optimizeCuts(FrameProfile $profile, array $requestedFrames): array
    {
        $standardBarLength = (float) ($profile->standard_bar_length_cm ?? 320.0);
        $cornerWaste = \App\Services\Material\MaterialService::getFrameCornerWasteCm($profile->code, $profile->name);
        $cutLoss = (str_starts_with(strtoupper($profile->code ?? ''), 'AL')) ? 0.0 : ($cornerWaste > 0 ? $cornerWaste : (float) ($profile->blade_cut_loss_cm ?? 0.5));

        // Bung phẳng danh sách khung cần cắt thành từng cái riêng lẻ
        $flatItems = [];
        $itemIndex = 0;
        foreach ($requestedFrames as $frame) {
            $w = (float) $frame['width'];
            $h = (float) $frame['height'];
            $qty = (int) $frame['quantity'];
            $linearNeed = 2 * ($w + $h) + (4 * $cutLoss);

            for ($i = 0; $i < $qty; $i++) {
                $flatItems[] = [
                    'id' => ++$itemIndex,
                    'width' => $w,
                    'height' => $h,
                    'size_key' => sprintf('%dx%d', (int) $w, (int) $h),
                    'linear_need' => $linearNeed,
                    'assigned' => false,
                    'source' => null,
                ];
            }
        }

        $precutReused = [];
        $scrapsReused = [];
        $cuttingPlan = [];
        $scrapsGenerated = [];

        // ── Bước 0: Ưu tiên sử dụng khung thành phẩm cắt sẵn trong kho (Yêu cầu 6, 7) ──
        $availablePrecuts = PrecutFrame::where('material_id', $profile->material_id)
            ->where('current_stock', '>', 0)
            ->get();

        foreach ($flatItems as &$it) {
            if ($it['assigned']) continue;
            foreach ($availablePrecuts as $pf) {
                if ((int) $pf->width_cm === (int) $it['width'] && (int) $pf->height_cm === (int) $it['height'] && $pf->current_stock > 0) {
                    $it['assigned'] = true;
                    $it['source'] = 'precut_stock';
                    $it['precut_frame_id'] = $pf->id;
                    $pf->current_stock -= 1; // tạm trừ trong memory vòng lặp

                    $precutReused[] = [
                        'precut_frame_id' => $pf->id,
                        'size_key' => $it['size_key'],
                        'width_cm' => $it['width'],
                        'height_cm' => $it['height'],
                    ];
                    break;
                }
            }
        }
        unset($it);

        // ── Bước 1: Kiểm tra tận dụng mẩu thừa sẵn có trong kho (FrameScrap) ──
        $availableScraps = FrameScrap::where('frame_profile_id', $profile->id)
            ->where('status', FrameScrap::STATUS_AVAILABLE)
            ->orderBy('length_cm', 'asc')
            ->get();

        foreach ($flatItems as &$item) {
            if ($item['assigned']) continue;
            foreach ($availableScraps as $scrap) {
                if ($scrap->status === FrameScrap::STATUS_AVAILABLE && (float) $scrap->length_cm >= $item['linear_need']) {
                    $leftover = (float) $scrap->length_cm - $item['linear_need'];
                    $item['assigned'] = true;
                    $item['source'] = 'reused_scrap';
                    $item['scrap_id'] = $scrap->id;

                    $scrapsReused[] = [
                        'scrap_id' => $scrap->id,
                        'original_length_cm' => (float) $scrap->length_cm,
                        'used_for' => $item['size_key'],
                        'remaining_length_cm' => max(0, $leftover),
                    ];

                    $cuttingPlan[] = [
                        'bar_type' => 'reused_scrap',
                        'scrap_id' => $scrap->id,
                        'bar_length_cm' => (float) $scrap->length_cm,
                        'frames' => [$item['size_key']],
                        'consumed_cm' => $item['linear_need'],
                        'scrap_cm' => max(0, $leftover),
                    ];

                    $scrap->status = FrameScrap::STATUS_USED;
                    break;
                }
            }
        }
        unset($item);

        // ── Bước 2: Ghép theo các Quy cách cắt đã cấu hình (Yêu cầu 5) ──
        $rules = FrameCutRule::where('frame_profile_id', $profile->id)
            ->where('is_active', true)
            ->with('outputs')
            ->orderByDesc('priority')
            ->get();

        $remainingItems = array_filter($flatItems, fn ($it) => ! $it['assigned']);

        $unassignedCounts = [];
        foreach ($remainingItems as $it) {
            $k = $it['size_key'];
            $unassignedCounts[$k] = ($unassignedCounts[$k] ?? 0) + 1;
        }

        foreach ($rules as $rule) {
            $ruleOutputs = $rule->outputs;
            if ($ruleOutputs->isEmpty()) {
                continue;
            }

            while (true) {
                $canApply = true;
                foreach ($ruleOutputs as $out) {
                    $key = sprintf('%dx%d', (int) $out->width_cm, (int) $out->height_cm);
                    $needed = (int) $out->quantity;
                    if (($unassignedCounts[$key] ?? 0) < $needed) {
                        $canApply = false;
                        break;
                    }
                }

                if (! $canApply) {
                    break;
                }

                $barFrames = [];
                foreach ($ruleOutputs as $out) {
                    $key = sprintf('%dx%d', (int) $out->width_cm, (int) $out->height_cm);
                    $needed = (int) $out->quantity;
                    $unassignedCounts[$key] -= $needed;

                    $marked = 0;
                    foreach ($flatItems as &$it) {
                        if (! $it['assigned'] && $it['size_key'] === $key && $marked < $needed) {
                            $it['assigned'] = true;
                            $it['source'] = 'rule:' . $rule->rule_name;
                            $barFrames[] = $key;
                            $marked++;
                        }
                    }
                    unset($it);
                }

                $consumed = (float) ($rule->consumed_length_cm > 0 ? $rule->consumed_length_cm : ($standardBarLength - (float) $rule->scrap_length_cm));
                $scrap = max(0, $standardBarLength - $consumed);

                $cuttingPlan[] = [
                    'bar_type' => 'new_standard_bar',
                    'rule_name' => $rule->rule_name,
                    'bar_length_cm' => $standardBarLength,
                    'frames' => $barFrames,
                    'consumed_cm' => $consumed,
                    'scrap_cm' => $scrap,
                ];

                if ($scrap >= 10.0) {
                    $scrapsGenerated[] = [
                        'length_cm' => $scrap,
                        'source' => $rule->rule_name,
                    ];
                }
            }
        }

        // ── Bước 3: Với các khung chưa gán, tính theo chu vi thực tế của thanh tiêu chuẩn ──
        $stillUnassigned = array_values(array_filter($flatItems, fn ($it) => ! $it['assigned']));
        usort($stillUnassigned, fn ($a, $b) => $b['linear_need'] <=> $a['linear_need']);

        $openBars = [];
        foreach ($stillUnassigned as $it) {
            $placed = false;
            foreach ($openBars as &$bar) {
                if ($bar['capacity_left'] >= $it['linear_need']) {
                    $bar['capacity_left'] -= $it['linear_need'];
                    $bar['consumed'] += $it['linear_need'];
                    $bar['frames'][] = $it['size_key'];
                    $placed = true;
                    break;
                }
            }
            unset($bar);

            if (! $placed) {
                $capacityLeft = max(0, $standardBarLength - $it['linear_need']);
                $openBars[] = [
                    'capacity_left' => $capacityLeft,
                    'consumed' => $it['linear_need'],
                    'frames' => [$it['size_key']],
                ];
            }
        }

        foreach ($openBars as $bar) {
            $scrap = max(0, $bar['capacity_left']);
            $cuttingPlan[] = [
                'bar_type' => 'new_standard_bar',
                'rule_name' => 'Quy cách thanh tiêu chuẩn',
                'bar_length_cm' => $standardBarLength,
                'frames' => $bar['frames'],
                'consumed_cm' => $bar['consumed'],
                'scrap_cm' => $scrap,
            ];

            if ($scrap >= 10.0) {
                $scrapsGenerated[] = [
                    'length_cm' => $scrap,
                    'source' => 'Cắt thanh mới (' . implode(' + ', $bar['frames']) . ')',
                ];
            }
        }

        $newBarsCount = count(array_filter($cuttingPlan, fn ($b) => $b['bar_type'] === 'new_standard_bar'));

        // Mét dài thực tế của các khung cần cắt mới (không bao gồm khung thành phẩm cất sẵn)
        $netMetersNeeded = 0.0;
        foreach ($flatItems as $it) {
            if ($it['source'] !== 'precut_stock') {
                $netMetersNeeded += (2 * ($it['width'] + $it['height'])) / 100.0;
            }
        }

        return [
            'total_bars' => $newBarsCount,
            'total_meters' => round($netMetersNeeded, 2),
            'raw_bar_meters' => round($newBarsCount * ($standardBarLength / 100.0), 2),
            'cutting_plan' => $cuttingPlan,
            'precut_reused' => $precutReused,
            'scraps_generated' => $scrapsGenerated,
            'scraps_reused' => $scrapsReused,
        ];
    }
}
