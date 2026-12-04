<?php

namespace App\Services\Material;

use App\Models\FrameCutOutput;
use App\Models\FrameCutRule;
use App\Models\FrameProfile;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\MaterialConsumption;
use App\Models\MaterialTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrecutFrame;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MaterialService
{
    /**
     * Bß║úng Tß╗ôn Kho Tß╗òng Quan & 5 KPI Cards (Y├¬u cß║ºu 1, 7, 13, 15)
     */
    /**
     * Tính toán số liệu theo Chu kỳ Lần nhập kho (Import Cycle)
     */
    public static function calculateCycleStats(Material $m, $transactions = null): array
    {
        $allTxs = $transactions instanceof Collection
            ? $transactions
            : MaterialTransaction::where('material_id', $m->id)->orderBy('created_at', 'asc')->get();

        $importTxs = $allTxs->where('type', MaterialTransaction::TYPE_IMPORT)->values();
        $importBatchCount = $importTxs->count();
        $latestImport = $importTxs->last();

        $currentStockVal = (float) $m->current_stock;

        $sortTxDesc = function ($t) {
            $d = $t->transaction_date ?? $t->created_at;
            $ts = 0;
            if ($d instanceof \DateTimeInterface) {
                $ts = $d->getTimestamp();
            } elseif (! empty($d)) {
                $ts = strtotime((string) $d) ?: 0;
            }

            return $ts * 1000000 + (int) ($t->id ?? 0);
        };

        $cyclesHistory = [];
        if ($importBatchCount > 0) {
            for ($i = 0; $i < $importBatchCount; $i++) {
                $bNum = $i + 1;
                $curImport = $importTxs[$i];
                $bImportQty = (float) $curImport->quantity;
                $bPrevStock = (float) $curImport->before_stock;
                $bTotalImport = round($bImportQty + $bPrevStock, 3);
                $bStartTime = $curImport->created_at;
                $bDateFormatted = Carbon::parse($curImport->transaction_date ?? $curImport->created_at)->format('d/m/Y H:i');

                if ($bNum > 1) {
                    $bExplanation = "nhập lần {$bNum}: ".(round($bImportQty, 2)).' + tồn lần '.($bNum - 1).': '.(round($bPrevStock, 2)).' = '.(round($bTotalImport, 2)).' ngày '.$bDateFormatted;
                } else {
                    if ($bPrevStock > 0) {
                        $bExplanation = 'nhập lần 1: '.(round($bImportQty, 2)).' + tồn ban đầu: '.(round($bPrevStock, 2)).' = '.(round($bTotalImport, 2)).' ngày '.$bDateFormatted;
                    } else {
                        $bExplanation = 'nhập lần 1: '.(round($bImportQty, 2)).' ngày '.$bDateFormatted;
                    }
                }

                $nextImport = ($i + 1 < $importBatchCount) ? $importTxs[$i + 1] : null;

                $bCycleTxs = $allTxs->filter(function ($t) use ($curImport, $nextImport, $bStartTime) {
                    if ($t->id == $curImport->id || $t->type === MaterialTransaction::TYPE_IMPORT) {
                        return false;
                    }
                    if ($nextImport && ($t->created_at > $nextImport->created_at || ($t->created_at == $nextImport->created_at && $t->id >= $nextImport->id))) {
                        return false;
                    }

                    return $t->created_at > $bStartTime || ($t->created_at == $bStartTime && $t->id > $curImport->id);
                });

                $bOrderExportItems = $bCycleTxs->where('type', MaterialTransaction::TYPE_CONSUMPTION)->values();
                $bOrderExportRaw = abs((float) $bOrderExportItems->sum('quantity'));
                $bReturnRaw = abs((float) $bCycleTxs->where('type', MaterialTransaction::TYPE_RETURN)->sum('quantity'));
                $bOrderExportNet = max(0.0, round($bOrderExportRaw - $bReturnRaw, 3));

                $cyclesHistory[] = [
                    'batch_number' => $bNum,
                    'import_tx_id' => $curImport->id,
                    'import_qty' => $bImportQty,
                    'prev_stock' => $bPrevStock,
                    'total_imported' => $bTotalImport,
                    'import_date' => $bDateFormatted,
                    'explanation' => $bExplanation,
                    'order_export_net' => $bOrderExportNet,
                    'order_export_raw' => $bOrderExportRaw,
                    'order_return_raw' => $bReturnRaw,
                    'order_export_count' => $bOrderExportItems->count(),
                    'order_export_items' => $bOrderExportItems->sortByDesc($sortTxDesc)->values(),
                    'is_current' => ($i === $importBatchCount - 1),
                ];
            }
        }

        if ($latestImport) {
            $latestCycle = end($cyclesHistory);
            $batchNumber = $latestCycle['batch_number'];
            $cycleImportQty = $latestCycle['import_qty'];
            $cyclePrevStock = $latestCycle['prev_stock'];
            $cycleTotalImport = $latestCycle['total_imported'];
            $cycleStartTime = $latestImport->created_at;
            $importDateFormatted = $latestCycle['import_date'];
            $explanation = $latestCycle['explanation'];
            $orderExportNet = $latestCycle['order_export_net'];
            $orderExportRaw = $latestCycle['order_export_raw'];
            $returnRaw = $latestCycle['order_return_raw'];
            $orderExportItems = $latestCycle['order_export_items'];
            $manualExportRaw = 0.0;
            $cycleTotalExport = $orderExportNet;

            $cycleAdjusted = (float) $allTxs->filter(function ($t) use ($cycleStartTime, $latestImport) {
                return $t->id != $latestImport->id && $t->created_at >= $cycleStartTime;
            })->whereIn('type', [
                MaterialTransaction::TYPE_ADJUST_INCREASE,
                MaterialTransaction::TYPE_ADJUST_DECREASE,
            ])->sum('quantity');

            $manualExportItems = collect();
            $auditItems = $allTxs->filter(function ($t) use ($cycleStartTime, $latestImport) {
                return $t->id != $latestImport->id && $t->created_at >= $cycleStartTime;
            })->whereIn('type', [
                MaterialTransaction::TYPE_ADJUST_INCREASE,
                MaterialTransaction::TYPE_ADJUST_DECREASE,
            ])->values();
        } else {
            $batchNumber = 0;
            $cycleImportQty = 0.0;
            $orderExportRaw = abs((float) $allTxs->where('type', MaterialTransaction::TYPE_CONSUMPTION)->sum('quantity'));
            $returnRaw = abs((float) $allTxs->where('type', MaterialTransaction::TYPE_RETURN)->sum('quantity'));
            $orderExportNet = max(0.0, round($orderExportRaw - $returnRaw, 3));
            $manualExportRaw = 0.0;
            $cycleTotalExport = $orderExportNet;

            $cycleAdjusted = (float) $allTxs->whereIn('type', [
                MaterialTransaction::TYPE_ADJUST_INCREASE,
                MaterialTransaction::TYPE_ADJUST_DECREASE,
            ])->sum('quantity');

            $firstTx = $allTxs->first();
            $initialStockVal = $firstTx !== null
                ? round((float) $firstTx->before_stock, 3)
                : round($currentStockVal + $cycleTotalExport - $cycleAdjusted, 3);

            $cyclePrevStock = $initialStockVal;
            $cycleTotalImport = $initialStockVal;
            $cycleStartTime = null;
            $importDateFormatted = null;
            $explanation = 'Tồn đầu kỳ: '.round($initialStockVal, 2).' (Tồn hiện tại: '.round($currentStockVal, 2).')';

            $orderExportItems = $allTxs->where('type', MaterialTransaction::TYPE_CONSUMPTION)->sortByDesc($sortTxDesc)->values();
            $manualExportItems = collect();
            $auditItems = $allTxs->whereIn('type', [
                MaterialTransaction::TYPE_ADJUST_INCREASE,
                MaterialTransaction::TYPE_ADJUST_DECREASE,
            ])->values();

            $cyclesHistory = [[
                'batch_number' => 1,
                'import_tx_id' => null,
                'import_qty' => 0.0,
                'prev_stock' => $initialStockVal,
                'total_imported' => $initialStockVal,
                'import_date' => null,
                'explanation' => $explanation,
                'order_export_net' => $orderExportNet,
                'order_export_raw' => $orderExportRaw,
                'order_return_raw' => $returnRaw,
                'order_export_count' => $orderExportItems->count(),
                'order_export_items' => $orderExportItems,
                'is_current' => true,
            ]];
        }

        return [
            'batch_number' => $batchNumber,
            'import_batch_count' => $importBatchCount,
            'cycle_import_qty' => $cycleImportQty,
            'cycle_prev_stock' => $cyclePrevStock,
            'cycle_total_imported' => $cycleTotalImport,
            'cycle_import_date' => $importDateFormatted,
            'cycle_import_explanation' => $explanation,
            'cycle_order_export' => $orderExportNet,
            'cycle_order_export_gross' => $orderExportRaw,
            'cycle_order_return' => $returnRaw,
            'cycle_manual_export' => $manualExportRaw,
            'cycle_total_exported' => $cycleTotalExport,
            'cycle_adjusted' => round($cycleAdjusted, 3),
            'order_export_items' => $orderExportItems,
            'manual_export_items' => $manualExportItems,
            'audit_items' => $auditItems,
            'all_imports' => $importTxs,
            'cycles_history' => $cyclesHistory,
        ];
    }

    public function getOverview(array $filters = []): array
    {
        // 1. T├¡nh 5 KPI Cards (Y├¬u cß║ºu 15)
        $totalMaterials = Material::where('status', 'active')->count();

        // Tồn khung nguyên liệu (Thanh & Mét)
        $frameMaterials = Material::where(function ($q) {
            $q->where('category', 'like', 'khung_%')
                ->orWhereIn('category', [Material::CATEGORY_ALUMINUM_FRAME, Material::CATEGORY_PLASTIC_FRAME, 'aluminum_frame']);
        })
            ->where('status', 'active')
            ->get();

        $frameTotalMeters = 0.0;
        $frameTotalBars = 0.0;
        foreach ($frameMaterials as $fm) {
            $stock = (float) $fm->current_stock;
            $barLenM = 3.2; // ti├¬u chuß║⌐n 3.2m
            if ($fm->frameProfile && $fm->frameProfile->standard_bar_length_cm > 0) {
                $barLenM = (float) $fm->frameProfile->standard_bar_length_cm / 100.0;
            }
            if (mb_stripos($fm->unit, 'thanh') !== false || mb_stripos($fm->unit, 'c├óy') !== false) {
                $frameTotalBars += $stock;
                $frameTotalMeters += $stock * $barLenM;
            } else {
                $frameTotalMeters += $stock;
                $frameTotalBars += $barLenM > 0 ? ($stock / $barLenM) : 0;
            }
        }

        // Tß╗ôn khung th├ánh phß║⌐m ─æ├ú cß║»t sß║╡n (C├íi) (Y├¬u cß║ºu 7)
        $precutTotalQty = (int) PrecutFrame::sum('current_stock');

        // Khung ti├¬u thß╗Ñ trong 7 ng├áy gß║ºn nhß║Ñt
        $sevenDaysAgo = Carbon::now('Asia/Ho_Chi_Minh')->subDays(7)->startOfDay();
        $consumedFrames7d = (int) MaterialConsumption::where('type', MaterialConsumption::TYPE_ACTUAL)
            ->where('status', MaterialConsumption::STATUS_CONFIRMED)
            ->where('confirmed_at', '>=', $sevenDaysAgo)
            ->whereHas('material', function ($q) {
                $q->where('category', 'like', 'khung_%')
                    ->orWhereIn('category', [Material::CATEGORY_ALUMINUM_FRAME, Material::CATEGORY_PLASTIC_FRAME, 'aluminum_frame']);
            })
            ->count();

        // Vß║¡t t╞░ ─æang cß║únh b├ío sß║»p hß║┐t (current_stock <= alert_threshold hoß║╖c min_stock)
        $allMaterials = Material::where('status', 'active')->get();
        $lowStockCount = 0;
        $alertItems = [];

        foreach ($allMaterials as $m) {
            $curr = (float) $m->current_stock;
            $alert = (float) ($m->alert_threshold > 0 ? $m->alert_threshold : $m->min_stock);
            if ($curr <= $alert) {
                $lowStockCount++;
                $alertItems[] = [
                    'material_id' => $m->id,
                    'code' => $m->code,
                    'name' => $m->name,
                    'category' => $m->category,
                    'category_label' => Material::categories()[$m->category] ?? $m->category,
                    'current_stock' => $curr,
                    'alert_threshold' => $alert,
                    'min_stock' => (float) $m->min_stock,
                    'unit' => $m->unit,
                    'status' => $curr <= 0 ? 'out_of_stock' : 'low_stock',
                ];
            }
        }

        // 2. Danh s├ích vß║¡t t╞░ (c├│ t├¡nh tß╗òng Nhß║¡p, Xuß║Ñt, Tß╗ôn theo Y├¬u cß║ºu 1)
        $categoryFilter = $filters['category'] ?? 'all';
        $search = $filters['search'] ?? null;

        $matQuery = Material::query()
            ->leftJoin('material_categories', 'materials.category', '=', 'material_categories.code')
            ->select('materials.*')
            ->with('frameProfile');

        $statusFilter = $filters['status'] ?? 'active';
        if ($statusFilter !== 'all' && ! empty($statusFilter)) {
            $matQuery->where('materials.status', $statusFilter);
        }

        if ($categoryFilter !== 'all' && ! empty($categoryFilter)) {
            $matQuery->where('materials.category', $categoryFilter);
        }

        if (! empty($search)) {
            $matQuery->where(function ($q) use ($search) {
                $q->where('materials.code', 'like', "%{$search}%")
                    ->orWhere('materials.name', 'like', "%{$search}%");
            });
        }

        $rawItems = $matQuery
            ->orderBy('material_categories.sort_order', 'asc')
            ->orderBy('materials.sort_order', 'asc')
            ->orderBy('materials.code', 'asc')
            ->get();

        $matIds = $rawItems->pluck('id')->toArray();
        $groupedTxs = MaterialTransaction::whereIn('material_id', $matIds)
            ->orderBy('created_at', 'asc')
            ->get()
            ->groupBy('material_id');

        $items = $rawItems->map(function ($m) use ($groupedTxs) {
            $mTxList = $groupedTxs->get($m->id, collect());
            $cycle = self::calculateCycleStats($m, $mTxList);
            $currentStockVal = (float) $m->current_stock;

            return [
                'id' => $m->id,
                'code' => $m->code,
                'name' => $m->name,
                'category' => $m->category,
                'category_label' => Material::categories()[$m->category] ?? $m->category,
                'sort_order' => (int) ($m->sort_order ?? 0),
                'unit' => $m->unit,
                'min_stock' => (float) $m->min_stock,
                'alert_threshold' => (float) $m->alert_threshold,
                'current_stock' => $currentStockVal,
                'bars_per_bundle' => $m->bars_per_bundle !== null ? (float) $m->bars_per_bundle : null,
                'beginning_stock' => $cycle['cycle_prev_stock'],
                'imported' => $cycle['cycle_total_imported'],
                'consumed' => $cycle['cycle_total_exported'],
                'adjusted' => $cycle['cycle_adjusted'],
                'total_imported' => $cycle['cycle_total_imported'],
                'total_exported' => $cycle['cycle_total_exported'],
                // Bổ sung các trường chi tiết theo chu kỳ nhập
                'cycle_batch_number' => $cycle['batch_number'],
                'cycle_import_qty' => $cycle['cycle_import_qty'],
                'cycle_prev_stock' => $cycle['cycle_prev_stock'],
                'cycle_total_imported' => $cycle['cycle_total_imported'],
                'cycle_import_date' => $cycle['cycle_import_date'],
                'cycle_import_explanation' => $cycle['cycle_import_explanation'],
                'cycle_order_export' => $cycle['cycle_order_export'],
                'cycle_manual_export' => $cycle['cycle_manual_export'],
                'cycle_total_exported' => $cycle['cycle_total_exported'],
                'cycle_adjusted' => $cycle['cycle_adjusted'],
                'stock_status' => $m->stock_status,
                'stock_status_label' => $m->stock_status_label,
                'notes' => $m->notes,
                'frame_profile' => $m->frameProfile,
            ];
        });

        // 3. Danh s├ích khung th├ánh phß║⌐m ─æ├ú cß║»t sß║╡n (Y├¬u cß║ºu 7)
        $precutFrames = PrecutFrame::with(['material:id,code,name,category', 'frameProfile:id,code,name'])
            ->orderBy('current_stock', 'desc')
            ->get()
            ->map(function ($pf) {
                return [
                    'id' => $pf->id,
                    'material_id' => $pf->material_id,
                    'material_code' => $pf->material?->code ?? '',
                    'material_name' => $pf->material?->name ?? '',
                    'width_cm' => (float) $pf->width_cm,
                    'height_cm' => (float) $pf->height_cm,
                    'size_label' => sprintf('%dx%d', (int) $pf->width_cm, (int) $pf->height_cm),
                    'current_stock' => (int) $pf->current_stock,
                    'notes' => $pf->notes,
                    'updated_at' => $pf->updated_at?->format('d/m/Y H:i'),
                ];
            });

        $dbCategories = \DB::table('materials')->select('category')->distinct()->pluck('category')->toArray();
        $baseCategories = Material::categories();
        foreach ($dbCategories as $cat) {
            if (! isset($baseCategories[$cat])) {
                $baseCategories[$cat] = $cat;
            }
        }
        $ret = [
            'kpis' => [
                'total_materials' => $totalMaterials,
                'raw_frame_bars' => round($frameTotalBars, 1),
                'raw_frame_meters' => round($frameTotalMeters, 2),
                'precut_frames_stock' => $precutTotalQty,
                'consumed_frames_7d' => $consumedFrames7d,
                'low_stock_count' => $lowStockCount,
            ],
            'alerts' => $alertItems,
            'items' => $items,
            'precut_frames' => $precutFrames,
            'categories' => $baseCategories,
        ];

        return $ret;
    }

    /**
     * Nhập kho thủ công (Y├¬u cß║ºu 2)
     * Th├┤ng tin gß╗ôm: Ng├áy nhß║¡p, M├ú vß║¡t t╞░, T├¬n, Sß╗æ l╞░ß╗úng, ─É╞ín vß╗ï, Nh├á cung cß║Ñp, Ghi ch├║, Ng╞░ß╗¥i nhß║¡p
     */
    public function importStock(array $data, ?User $user = null): MaterialTransaction
    {
        return DB::transaction(function () use ($data, $user) {
            $materialId = $data['material_id'] ?? null;
            if (! $materialId && ! empty($data['material_code'])) {
                $m = Material::where('code', $data['material_code'])->first();
                $materialId = $m?->id;
            }

            /** @var Material $material */
            $material = Material::lockForUpdate()->findOrFail($materialId);
            if (! $material->track_inventory) {
                throw new \Exception('Vật tư này không theo dõi lịch sử nhập/xuất kho.');
            }

            $quantity = (float) $data['quantity'];
            if ($quantity <= 0) {
                throw new \InvalidArgumentException('Số lượng nhập kho phải lớn hơn 0.');
            }

            $beforeStock = (float) $material->current_stock;
            $afterStock = $beforeStock + $quantity;

            $unit = ! empty($data['unit']) ? trim($data['unit']) : $material->unit;
            $supplier = $data['supplier'] ?? null;
            $notes = $data['notes'] ?? null;
            $creatorName = ! empty($data['creator_name']) ? trim($data['creator_name']) : ($user?->name ?? 'Admin');
            $txDate = ! empty($data['transaction_date']) ? Carbon::parse($data['transaction_date']) : now();
            $unitPrice = isset($data['unit_price']) && $data['unit_price'] !== null ? (float) $data['unit_price'] : null;

            $refCode = ! empty($data['reference_code']) ? trim((string) $data['reference_code']) : null;
            $cleanNotes = ! empty(trim((string) ($notes ?? ''))) ? trim((string) $notes) : 'Nhập kho thủ công';

            $transaction = MaterialTransaction::create([
                'material_id' => $material->id,
                'type' => MaterialTransaction::TYPE_IMPORT,
                'quantity' => $quantity,
                'before_stock' => $beforeStock,
                'after_stock' => $afterStock,
                'unit' => $unit,
                'supplier' => $supplier,
                'transaction_date' => $txDate,
                'source_type' => 'import_receipt',
                'source_id' => 'PN-'.date('YmdHis'),
                'reference_code' => $refCode,
                'unit_price' => $unitPrice,
                'total_price' => $unitPrice ? ($unitPrice * $quantity) : null,
                'created_by' => $user?->id,
                'creator_name' => $creatorName,
                'notes' => $cleanNotes,
            ]);

            $material->update([
                'current_stock' => $afterStock,
                'cost_price' => $unitPrice ?? $material->cost_price,
            ]);

            return $transaction;
        });
    }

    /**
     * Xuß║Ñt kho thß╗º c├┤ng (Y├¬u cß║ºu 3B)
     * Th├┤ng tin gß╗ôm: Ng├áy xuß║Ñt, M├ú vß║¡t t╞░, Sß╗æ l╞░ß╗úng, ─É╞ín vß╗ï, L├╜ do xuß║Ñt, Ghi ch├║, Ng╞░ß╗¥i thß╗▒c hiß╗çn
     */
    public function exportManual(array $data, ?User $user = null): MaterialTransaction
    {
        return DB::transaction(function () use ($data, $user) {
            $materialId = $data['material_id'] ?? null;
            if (! $materialId && ! empty($data['material_code'])) {
                $m = Material::where('code', $data['material_code'])->first();
                $materialId = $m?->id;
            }

            /** @var Material $material */
            $material = Material::lockForUpdate()->findOrFail($materialId);
            if (! $material->track_inventory) {
                throw new \Exception('Vật tư này không theo dõi lịch sử nhập/xuất kho.');
            }

            $quantity = (float) $data['quantity'];
            if ($quantity <= 0) {
                throw new \InvalidArgumentException('Số lượng xuất kho phải lớn hơn 0.');
            }

            $beforeStock = (float) $material->current_stock;
            $afterStock = $beforeStock - $quantity;

            $unit = ! empty($data['unit']) ? trim($data['unit']) : $material->unit;
            $reason = trim($data['reason'] ?? 'Xuất sử dụng nội bộ');
            $notes = $data['notes'] ?? null;
            $creatorName = ! empty($data['creator_name']) ? trim($data['creator_name']) : ($user?->name ?? 'Admin');
            $txDate = ! empty($data['transaction_date']) ? Carbon::parse($data['transaction_date']) : now();

            $fullNotes = "Lý do: {$reason}".($notes ? " | {$notes}" : '');

            $transaction = MaterialTransaction::create([
                'material_id' => $material->id,
                'type' => MaterialTransaction::TYPE_MANUAL_EXPORT,
                'quantity' => -$quantity,
                'before_stock' => $beforeStock,
                'after_stock' => $afterStock,
                'unit' => $unit,
                'transaction_date' => $txDate,
                'source_type' => 'manual_export',
                'source_id' => 'PX-'.date('YmdHis'),
                'created_by' => $user?->id,
                'creator_name' => $creatorName,
                'notes' => $fullNotes,
            ]);

            $material->update([
                'current_stock' => $afterStock,
            ]);

            return $transaction;
        });
    }

    /**
     * ─Éß╗æi so├ít kho thß╗▒c tß║┐ & ─Éiß╗üu chß╗ënh ch├¬nh lß╗çch (Y├¬u cß║ºu 12)
     * Lý do: Hß╗Ång, Cß║»t sai, Thß║Ñt tho├ít, Nhß║¡p thiß║┐u, Ghi nhß║¡n thiß║┐u, L├╜ do kh├íc
     */
    public function adjustStock(
        int $materialId,
        float $actualStock,
        string $reason,
        ?string $notes = null,
        ?User $user = null
    ): MaterialTransaction {
        return DB::transaction(function () use ($materialId, $actualStock, $reason, $notes, $user) {
            /** @var Material $material */
            $material = Material::lockForUpdate()->findOrFail($materialId);
            if (! $material->track_inventory) {
                throw new \Exception('Vật tư này không theo dõi lịch sử nhập/xuất kho.');
            }

            $beforeStock = (float) $material->current_stock;
            $diff = round($actualStock - $beforeStock, 3);

            if ($diff == 0) {
                throw new \InvalidArgumentException('Số lượng kiểm kê thực tế bằng với tồn kho hiện tại, không có chênh lệch cần điều chỉnh.');
            }

            $type = $diff > 0 ? MaterialTransaction::TYPE_ADJUST_INCREASE : MaterialTransaction::TYPE_ADJUST_DECREASE;

            $diffSign = $diff > 0 ? "+{$diff}" : "{$diff}";
            $fullNotes = "Kiểm kê điều chỉnh kho: Tồn HT {$beforeStock} -> Tồn TT {$actualStock} (Chênh lệch: {$diffSign} {$material->unit}). Lý do: {$reason}".($notes && $notes !== $reason ? " | Ghi chú: {$notes}" : '');

            $transaction = MaterialTransaction::create([
                'material_id' => $material->id,
                'type' => $type,
                'quantity' => $diff,
                'before_stock' => $beforeStock,
                'after_stock' => $actualStock,
                'unit' => $material->unit,
                'transaction_date' => now(),
                'source_type' => 'inventory_audit',
                'source_id' => 'AUDIT-'.date('YmdHis'),
                'created_by' => $user?->id,
                'creator_name' => $user?->name ?? 'Admin',
                'notes' => $fullNotes,
            ]);

            $material->update(['current_stock' => $actualStock]);

            return $transaction;
        });
    }

    /**
     * Ghi nhß║¡n kß║┐t quß║ú cß║»t thanh nguy├¬n liß╗çu & Xß╗¡ l├╜ phß║ºn d╞░ (Y├¬u cß║ºu 5, 6, 7)
     * Lß╗▒a chß╗ìn phß║ºn d╞░: Bß╗Å ─æi / Cß║Ñt kho (+1 khung k├¡ch th╞░ß╗¢c t╞░╞íng ß╗⌐ng v├áo precut_frames) / Cß║»t tiß║┐p th├ánh khung kh├íc
     */
    public function logCutResult(array $data, ?User $user = null): array
    {
        return DB::transaction(function () use ($data, $user) {
            $materialId = (int) $data['material_id'];
            /** @var Material $material */
            $material = Material::lockForUpdate()->findOrFail($materialId);
            if (! $material->track_inventory) {
                throw new \Exception('Vật tư này không theo dõi lịch sử nhập/xuất kho.');
            }

            $barsUsed = (float) ($data['bars_used'] ?? 1);
            if ($barsUsed <= 0) {
                throw new \InvalidArgumentException('Số thanh nguyên liệu sử dụng phải lớn hơn 0.');
            }

            $beforeStock = (float) $material->current_stock;
            $afterStock = $beforeStock - $barsUsed;

            $creatorName = ! empty($data['creator_name']) ? trim($data['creator_name']) : ($user?->name ?? 'Admin');

            // 1. Trß╗½ sß╗æ thanh nguy├¬n liß╗çu
            $rawTx = MaterialTransaction::create([
                'material_id' => $material->id,
                'type' => MaterialTransaction::TYPE_CONSUMPTION,
                'quantity' => -$barsUsed,
                'before_stock' => $beforeStock,
                'after_stock' => $afterStock,
                'unit' => $material->unit,
                'transaction_date' => now(),
                'source_type' => 'cut_production',
                'source_id' => 'CUT-'.date('YmdHis'),
                'created_by' => $user?->id,
                'creator_name' => $creatorName,
                'notes' => "Lấy {$barsUsed} {$material->unit} cắt khung tại xưởng",
            ]);
            $material->update(['current_stock' => $afterStock]);

            // 2. Ghi nhß║¡n c├íc khung th├ánh phß║⌐m tß║ío ra ch├¡nh
            $mainOutputs = $data['outputs'] ?? [];
            foreach ($mainOutputs as $out) {
                $w = (float) $out['width_cm'];
                $h = (float) $out['height_cm'];
                $qty = (int) ($out['quantity'] ?? 1);

                $precut = PrecutFrame::firstOrCreate(
                    ['material_id' => $material->id, 'width_cm' => $w, 'height_cm' => $h],
                    ['current_stock' => 0, 'frame_profile_id' => $material->frameProfile?->id]
                );
                $precut->increment('current_stock', $qty);

                MaterialTransaction::create([
                    'material_id' => $material->id,
                    'precut_frame_id' => $precut->id,
                    'type' => MaterialTransaction::TYPE_PRECUT_STORE,
                    'quantity' => $qty,
                    'before_stock' => $precut->current_stock - $qty,
                    'after_stock' => $precut->current_stock,
                    'unit' => 'Cái',
                    'transaction_date' => now(),
                    'source_type' => 'cut_output',
                    'source_id' => $rawTx->source_id,
                    'created_by' => $user?->id,
                    'creator_name' => $creatorName,
                    'notes' => "Thành phẩm cắt từ {$barsUsed} thanh: +{$qty} khung {$w}x{$h}",
                ]);
            }

            // 3. Xß╗¡ l├╜ phß║ºn d╞░ (Y├¬u cß║ºu 6)
            // Lß╗▒a chß╗ìn: 'discard' (Bß╗Å ─æi), 'store_precut' (Cß║Ñt kho), 'cut_further' (Cß║»t tiß║┐p)
            $scrapAction = $data['scrap_action'] ?? 'discard';
            $scrapResult = null;

            if ($scrapAction === 'store_precut' && ! empty($data['scrap_frame'])) {
                $sw = (float) $data['scrap_frame']['width_cm'];
                $sh = (float) $data['scrap_frame']['height_cm'];
                $sqty = (int) ($data['scrap_frame']['quantity'] ?? 1);

                $scrapPrecut = PrecutFrame::firstOrCreate(
                    ['material_id' => $material->id, 'width_cm' => $sw, 'height_cm' => $sh],
                    ['current_stock' => 0, 'frame_profile_id' => $material->frameProfile?->id]
                );
                $scrapPrecut->increment('current_stock', $sqty);

                MaterialTransaction::create([
                    'material_id' => $material->id,
                    'precut_frame_id' => $scrapPrecut->id,
                    'type' => MaterialTransaction::TYPE_PRECUT_STORE,
                    'quantity' => $sqty,
                    'before_stock' => $scrapPrecut->current_stock - $sqty,
                    'after_stock' => $scrapPrecut->current_stock,
                    'unit' => 'Cái',
                    'transaction_date' => now(),
                    'source_type' => 'cut_scrap_store',
                    'source_id' => $rawTx->source_id,
                    'created_by' => $user?->id,
                    'creator_name' => $creatorName,
                    'notes' => "Cất kho phần dư: +{$sqty} khung {$sw}x{$sh}",
                ]);

                $scrapResult = "Đã cất kho +{$sqty} khung {$sw}x{$sh}";
            } elseif ($scrapAction === 'discard') {
                $scrapResult = 'Đã hủy bỏ phần mẩu thừa';
            }

            return [
                'raw_transaction' => $rawTx,
                'scrap_action' => $scrapAction,
                'scrap_message' => $scrapResult,
            ];
        });
    }

    /**
     * Tß╗òng hß╗úp sß╗æ l╞░ß╗úng khung ti├¬u thß╗Ñ & Ph├ón t├¡ch chi tiß║┐t k├¡ch th╞░ß╗¢c (Y├¬u cß║ºu 8, 9)
     * CHß╗ê lß║Ñy tß╗½ ─æ╞ín h├áng ß╗ƒ trß║íng th├íi "─ÉANG IN" (printing) hoß║╖c ─æ├ú ghi nhß║¡n ti├¬u thß╗Ñ
     * TUYß╗åT ─Éß╗ÉI KH├öNG HIß╗éN THß╗è GI├ü TIß╗ÇN
     */
    /**
     * Quy tắc cộng mặc định số cm bỏ đi khi cắt hoàn thành 1 khung (tính theo từng góc cắt):
     * - Khung NK: mỗi góc +0.5 cm (+2.0 cm / khung)
     * - Khung Q1: mỗi góc +4.0 cm (+16.0 cm / khung)
     * - Khung Q2: mỗi góc +4.5 cm (+18.0 cm / khung)
     * - Khung Q3: mỗi góc +5.0 cm (+20.0 cm / khung)
     * - Khung Q4 (A, B, C, D...): mỗi góc +9.5 cm (+38.0 cm / khung)
     * - Khung AL: 0 cm (để nguyên)
     * - Các mã LT: mỗi góc +2.5 cm (+10.0 cm / khung)
     * - 4K Trắng và Bạc (hoặc viền trắng, viền bạc): mỗi góc +2.0 cm (+8.0 cm / khung)
     */
    public static function getFrameCornerWasteCm(?string $frameCode, ?string $groupName = null, ?string $productName = null): float
    {
        $code = mb_strtoupper(trim((string) $frameCode));
        $group = mb_strtoupper(trim((string) $groupName));
        $prod = mb_strtoupper(trim((string) $productName));
        $combined = "{$code} {$group} {$prod}";

        // 1. Khung AL: không cộng thêm gì. để nguyên. (0 cm)
        if (
            str_starts_with($code, 'AL') ||
            str_starts_with($group, 'AL') ||
            str_contains($combined, 'KHUNG NHÔM') ||
            preg_match('/^AL\d/i', $code)
        ) {
            if (! str_contains($code, 'VIỀN') && ! str_contains($group, 'VIỀN')) {
                return 0.0;
            }
        }

        // 2. Khung Q4 các mã a,b,c: mỗi góc +9.5 cm
        if (str_starts_with($code, 'Q4') || str_starts_with($group, 'Q4') || preg_match('/\bQ4[A-Z]?\b/i', $combined)) {
            return 9.5;
        }

        // 3. Khung Q3: mỗi góc +5 cm
        if (str_starts_with($code, 'Q3') || str_starts_with($group, 'Q3') || preg_match('/\bQ3\b/i', $combined)) {
            return 5.0;
        }

        // 4. Khung Q2: mỗi góc +4.5 cm
        if (str_starts_with($code, 'Q2') || str_starts_with($group, 'Q2') || preg_match('/\bQ2\b/i', $combined)) {
            return 4.5;
        }

        // 5. Khung Q1: mỗi góc +4 cm
        if (str_starts_with($code, 'Q1') || str_starts_with($group, 'Q1') || preg_match('/\bQ1\b/i', $combined)) {
            return 4.0;
        }

        // 6. Các mã LT: mỗi góc +2.5 cm
        if (str_starts_with($code, 'LT') || str_starts_with($group, 'LT') || preg_match('/\bLT\d?[A-Z]?\b/i', $combined)) {
            return 2.5;
        }

        // 7. 4k trắng và bạc: mỗi góc +2 cm
        $hasWhiteOrSilver = (
            str_contains($code, 'TRẮNG') || str_contains($code, 'BẠC') ||
            str_contains($group, 'TRẮNG') || str_contains($group, 'BẠC') ||
            str_contains($code, 'VT') || str_contains($code, 'VB') ||
            str_contains($prod, '4KVT') || str_contains($prod, '4KVB') ||
            str_contains($prod, 'KMVT') || str_contains($prod, 'KMVB') ||
            str_contains($prod, 'SANVB') || str_contains($prod, 'SANVT')
        );
        $is4kOrVien = (
            str_contains($combined, '4K') ||
            str_contains($group, 'BỌC VIỀN') ||
            str_contains($group, 'VIỀN') ||
            str_contains($code, 'VIỀN')
        );
        if ($hasWhiteOrSilver && $is4kOrVien) {
            return 2.0;
        }

        // 8. Các loại khung NK: tính chung mỗi góc cắt +0.5 cm
        if (str_starts_with($code, 'NK') || str_starts_with($group, 'NK') || preg_match('/\bNK\d?[A-Z]?\b/i', $combined)) {
            return 0.5;
        }

        return 0.0;
    }

    public function getConsumptionStats(string $range = '7days', ?string $startDate = null, ?string $endDate = null): array
    {
        [$start, $end] = $this->resolveDateRange($range, $startDate, $endDate);

        // Kiểm tra mốc reset kỳ tính
        $latestCycle = DB::table('material_consumption_cycles')->latest('id')->first();
        $cycleStartDate = $latestCycle ? Carbon::parse($latestCycle->start_date) : null;

        if ($range !== 'custom' && $cycleStartDate && $cycleStartDate->gt($start)) {
            $start = $cycleStartDate;
        }

        // Lấy tất cả đơn hàng ở trạng thái Đang in trong kỳ
        $printingOrderIds = DB::table('orders')
            ->whereBetween('created_at', [$start, $end])
            ->whereIn('status', ['printing', 'printed', 'in_production', 'produced', 'delivering', 'delivered', 'created'])
            ->pluck('id');

        $items = OrderItem::with(['order.user.convention', 'order.user.parentAccount.convention', 'product'])
            ->whereIn('order_id', $printingOrderIds)
            ->get();

        // ═══════════════════════════════════════════════════════════════════
        // BẢNG 1: TỔNG HỢP TIÊU THỤ THEO NHÓM VẬT TƯ (Pet, Kính, Led, Hộp, Khung)
        // ═══════════════════════════════════════════════════════════════════
        $box60x90Materials = Material::where('category', 'hop_60x90')->get();
        $boxMaterials = [
            'hop_lt' => $box60x90Materials->first(fn ($m) => Str::contains(Str::upper($m->code), 'LT') || Str::contains(Str::upper($m->name), 'LT')),
            'hop_al' => $box60x90Materials->first(fn ($m) => Str::contains(Str::upper($m->code), 'AL') || Str::contains(Str::upper($m->name), 'AL')),
            'hop_q' => $box60x90Materials->first(fn ($m) => Str::contains(Str::upper($m->code), 'Q') || Str::contains(Str::upper($m->name), 'Q')),
            'hop_4k' => $box60x90Materials->first(fn ($m) => Str::contains(Str::upper($m->code), '4K') || Str::contains(Str::upper($m->name), '4K')),
        ];

        $kinhMaterials = Material::where('category', 'kinh')->get();
        $ledMaterials = Material::where('category', 'led')->get();
        $stdMaterials = Material::where('category', 'std')->get();
        $pet8kMaterials = Material::where('category', 'pet_8k')->get();
        $pet4kMaterials = Material::where('category', 'pet_4k')->get();
        $frameMaterials = Material::whereIn('category', ['khung_al', 'khung_t', 'khung_lt', 'khung_q', 'khung_vien', 'khung_4k'])
            ->get()
            ->keyBy(fn ($m) => Str::upper($m->code));

        $consumedItems = [];

        $addConsumed = function ($material, float $qty, ?string $code = null, ?string $name = null, ?string $category = null, ?string $unit = null) use (&$consumedItems) {
            $matId = $material ? $material->id : ($code ?: 'temp_'.uniqid());
            if (! isset($consumedItems[$matId])) {
                $consumedItems[$matId] = [
                    'material_id' => $material?->id ?? null,
                    'material_code' => $material?->code ?? $code,
                    'material_name' => $material?->name ?? $name,
                    'category' => $material?->category ?? $category,
                    'unit' => $material?->unit ?? $unit ?? 'Cái',
                    'current_stock' => (float) ($material?->current_stock ?? 0),
                    'sort_order' => (int) ($material?->sort_order ?? 999),
                    'total_consumed' => 0.0,
                ];
            }
            $consumedItems[$matId]['total_consumed'] = round($consumedItems[$matId]['total_consumed'] + $qty, 2);
        };

        // Khởi tạo các loại hộp 60x90 vào danh sách tiêu thụ để luôn hiển thị đủ 4 loại
        foreach ($box60x90Materials as $bMat) {
            $addConsumed($bMat, 0.0);
        }

        // Khởi tạo các loại Pet 4k vào danh sách tiêu thụ để luôn hiển thị đủ (4K, 4K Mờ, 4K Sần)
        foreach ($pet4kMaterials as $p4m) {
            $addConsumed($p4m, 0.0);
        }

        // Kh?i t?o c?c lo?i LED v?o danh s?ch ti?u th? ?? lu?n hi?n th? ??
        foreach ($ledMaterials as $lMat) {
            $addConsumed($lMat, 0.0);
        }

        // Kh?i t?o c?c lo?i K?nh v?o danh s?ch ti?u th? ?? lu?n hi?n th? ??
        foreach ($kinhMaterials as $kMat) {
            $addConsumed($kMat, 0.0);
        }

        // Kh?i t?o c?c lo?i Standee v?o danh s?ch ti?u th? ?? lu?n hi?n th? ?? 2 c? (60x160 v? 80x180)
        foreach ($stdMaterials as $sMat) {
            $addConsumed($sMat, 0.0);
        }

        // Bảng 2: Thống kê chi tiết kích thước khung tiêu thụ
        $sizeFrameBreakdown = [];
        $frameMetersSummary = [];

        $blacklistCodes = ['IN', 'LUAMIN', 'PLAS', 'KHONG KHUNG', 'KHONG BOC VIEN'];
        $blacklistPattern = '/(lụa|plastic|bìa da|thiết kế|tạp chí|tràn meka|không bọc viền|không khung)/i';

        foreach ($items as $item) {
            $prodUpper = Str::upper((string) $item->product_name);
            $faceUpper = Str::upper((string) $item->face_type_name);
            $qty = MaterialConsumptionService::calculateActualPhotoCount($item);

            // 1. HỘP ĐỰNG ẢNH
            // Quy tắc:
            // - Khung LT, AL, Q cỡ 60x90: MẶC ĐỊNH tiêu thụ 1 hộp tương ứng
            // - Khung 4K Viền Trắng / Bạc cỡ 60x90: CHỈ tiêu thụ Hộp 4K khi khách có tích ô mua hộp
            $w = (int) ($item->width_cm ?? 0);
            $h = (int) ($item->height_cm ?? 0);
            $is60x90 = ($w === 60 && $h === 90) || ($w === 90 && $h === 60) || Str::contains($prodUpper, '60X90') || Str::contains($prodUpper, '90X60');

            if ($is60x90) {
                $fType = trim((string) ($item->frame_type_name ?? ''));
                $fGroup = trim((string) ($item->frame_group_name ?? ''));
                $frameCode = $fType ?: $fGroup;
                $groupInfo = $this->resolveFrameGroup($frameCode, $fGroup, $item->product_name);
                $frameCategory = $groupInfo['category'] ?? null;

                $boxCat = null;
                $boxQty = MaterialConsumptionService::calculateActualPhotoCount($item);

                $normFrame = MaterialConsumptionService::normalizeFrameCode($fType, $fGroup, $item->product_name, $item->product_code ?? null);
                $asciiCheckStr = Str::upper(Str::ascii("{$fType} {$fGroup} {$prodUpper} {$faceUpper} ".($item->product_code ?? '')));

                if (MaterialConsumptionService::isAL5($normFrame) || preg_match('/\bAL\s*0?5[VXBD]?\b/i', $asciiCheckStr)) {
                    // Khung AL5 (4 màu: AL5V, AL5X, AL5B, AL5D) cỡ 60x90: tính tiêu thụ cho Hộp 4K
                    $boxCat = 'hop_4k';
                } elseif (MaterialConsumptionService::isAL12($normFrame) || preg_match('/\bAL\s*0?[12][VXB]?\b/i', $asciiCheckStr)) {
                    // Khung AL1 (2 màu: AL1V, AL1X) và AL2 (2 màu: AL2V, AL2B) cỡ 60x90: CHỈ tính riêng cho Hộp AL
                    $boxCat = 'hop_al';
                } elseif ($frameCategory === 'khung_lt') {
                    // Tất cả khung LT cỡ 60x90 mặc định tiêu thụ Hộp LT
                    $boxCat = 'hop_lt';
                } elseif ($frameCategory === 'khung_q') {
                    // Tất cả khung Q cỡ 60x90 mặc định tiêu thụ Hộp Q
                    $boxCat = 'hop_q';
                } else {
                    // Khung 60x90 4K bọc viền trắng và bạc: tính tiêu thụ Hộp 4K khi có chọn hộp
                    $hasBox = ((int) ($item->album_box ?? 0) === 1 || trim((string) ($item->album_box_type ?? '')) === 'photo' || (int) ($item->box_price ?? 0) > 0);
                    $is4k = str_contains($asciiCheckStr, '4K');
                    $isKhongVien = str_contains($asciiCheckStr, 'KHONG VIEN') || str_contains($asciiCheckStr, 'KHONG BOC VIEN');
                    $isVien = ! $isKhongVien && (str_contains($asciiCheckStr, 'VIEN') || str_contains($asciiCheckStr, 'BOC VIEN') || $frameCategory === 'khung_vien');
                    $isBacTrang = str_contains($asciiCheckStr, 'BAC') || str_contains($asciiCheckStr, 'TRANG') || preg_match('/\b(VB|VT)\b/i', $asciiCheckStr);
                    if ($hasBox && $is4k && $isVien && $isBacTrang) {
                        $boxCat = 'hop_4k';
                    }
                }

                if ($boxCat && isset($boxMaterials[$boxCat]) && $boxMaterials[$boxCat]) {
                    $addConsumed($boxMaterials[$boxCat], $boxQty);
                }
            }

            $codeUpper = Str::upper((string) ($item->product_code ?? ''));

            // 2. KÍNH CƯỜNG LỰC
            $asciiItem = Str::upper(Str::ascii("{$prodUpper} {$codeUpper} {$faceUpper}"));
            if (Str::contains($asciiItem, ['KCL', 'KINH'])) {
                if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                    foreach ($item->display_size_breakdown as $sub) {
                        $w = (int) ($sub['width_cm'] ?? 0);
                        $h = (int) ($sub['height_cm'] ?? 0);
                        $subQty = MaterialConsumptionService::calculateSubItemActualPhotoCount($sub, $item);
                        $kinhMat = $this->resolveKinhMaterialFromCollection($kinhMaterials, $w, $h, $prodUpper, $codeUpper);
                        if ($kinhMat) {
                            $addConsumed($kinhMat, $subQty);
                        } else {
                            $addConsumed(null, $subQty, "KINH_{$w}X{$h}", "Kính {$w}x{$h}", 'kinh', 'Tấm');
                        }
                    }
                } else {
                    $w = (int) ($item->width_cm ?? 0);
                    $h = (int) ($item->height_cm ?? 0);
                    $kinhMat = $this->resolveKinhMaterialFromCollection($kinhMaterials, $w, $h, $prodUpper, $codeUpper);
                    if ($kinhMat) {
                        $addConsumed($kinhMat, $qty);
                    } else {
                        $addConsumed(null, $qty, "KINH_{$w}X{$h}", "Kính {$w}x{$h}", 'kinh', 'Tấm');
                    }
                }
            }

            // 3. LED
            if (Str::contains($prodUpper, 'LED') || Str::contains($codeUpper, 'LED') || Str::contains($faceUpper, 'LED')) {
                if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                    foreach ($item->display_size_breakdown as $sub) {
                        $w = (int) ($sub['width_cm'] ?? 0);
                        $h = (int) ($sub['height_cm'] ?? 0);
                        $subQty = MaterialConsumptionService::calculateSubItemActualPhotoCount($sub, $item);
                        $ledMat = $this->resolveLedMaterialFromCollection($ledMaterials, $w, $h, $prodUpper, $codeUpper);
                        if ($ledMat) {
                            $addConsumed($ledMat, $subQty);
                        } else {
                            $addConsumed(null, $subQty, "LED_{$w}X{$h}", "Led {$w}x{$h}", 'led', 'Tấm');
                        }
                    }
                } else {
                    $w = (int) ($item->width_cm ?? 0);
                    $h = (int) ($item->height_cm ?? 0);
                    $ledMat = $this->resolveLedMaterialFromCollection($ledMaterials, $w, $h, $prodUpper, $codeUpper);
                    if ($ledMat) {
                        $addConsumed($ledMat, $qty);
                    } else {
                        $addConsumed(null, $qty, "LED_{$w}X{$h}", "Led {$w}x{$h}", 'led', 'Tấm');
                    }
                }
            }

            // 4. PET 8K
            if (Str::contains($prodUpper, '8K') || Str::contains($faceUpper, '8K')) {
                if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                    foreach ($item->display_size_breakdown as $sub) {
                        $w = (int) ($sub['width_cm'] ?? 0);
                        $h = (int) ($sub['height_cm'] ?? 0);
                        $subQty = MaterialConsumptionService::calculateSubItemActualPhotoCount($sub, $item);
                        $petMat = $pet8kMaterials->first(function ($pm) use ($w, $h) {
                            return (Str::contains($pm->name, "{$w}X{$h}") || Str::contains($pm->name, "{$h}X{$w}")) ||
                                   (Str::contains($pm->code, "{$w}X{$h}") || Str::contains($pm->code, "{$h}X{$w}"));
                        });
                        if ($petMat) {
                            $addConsumed($petMat, $subQty);
                        } else {
                            $addConsumed(null, $subQty, "PET_8K_{$w}X{$h}", "Pet 8k {$w}x{$h}", 'pet_8k', 'Tấm');
                        }
                    }
                } else {
                    $w = (int) ($item->width_cm ?? 0);
                    $h = (int) ($item->height_cm ?? 0);
                    $petMat = $pet8kMaterials->first(function ($pm) use ($w, $h) {
                        return (Str::contains($pm->name, "{$w}X{$h}") || Str::contains($pm->name, "{$h}X{$w}")) ||
                               (Str::contains($pm->code, "{$w}X{$h}") || Str::contains($pm->code, "{$h}X{$w}"));
                    });
                    if ($petMat) {
                        $addConsumed($petMat, $qty);
                    } else {
                        $addConsumed(null, $qty, "PET_8K_{$w}X{$h}", "Pet 8k {$w}x{$h}", 'pet_8k', 'Tấm');
                    }
                }
            }

            // 4b. PET 4K, 4K PP, 4K MỜ, MỜ, 3D SẦN, SẦN PP
            // Tiêu hao theo mét vuông (m2).
            // Quy tắc từ 00:00 ngày 28/11/2026:
            // - 3D SẦN: Chỉ tính cho sản phẩm Standee PP
            // - SẦN PP: Các ảnh sần khác (ngoài Standee PP)
            // - 4K MỜ: Các sản phẩm 4K Mờ / Mờ
            // - 4K PP: Các sản phẩm 4K nhỏ (< 40x60cm) in máy LAB
            // - 4K: Các sản phẩm 4K to (>= 40x60cm) và 4K nhỏ thường
            $prodUpper = Str::upper((string) $item->product_name);
            $codeUpper = Str::upper(trim((string) ($item->product_code ?? '')));
            $faceUpper = Str::upper((string) $item->face_type_name);
            $noteUpper = Str::upper((string) ($item->notes ?? ''));
            $printNoteUpper = Str::upper((string) ($item->print_note ?? ''));
            $allText = "{$prodUpper} {$codeUpper} {$faceUpper} {$noteUpper} {$printNoteUpper}";

            $is8k = Str::contains($prodUpper, '8K') || Str::contains($faceUpper, '8K');

            if (! $is8k) {
                $consumptionSvc = app(MaterialConsumptionService::class);
                $isStandeeAnyItem = $consumptionSvc->isStandeeAnyItem($item);

                $isSan = (
                    Str::contains($allText, 'SẦN') ||
                    Str::contains($allText, '3D SẦN') ||
                    Str::contains($allText, '3D SAN') ||
                    preg_match('/\bSAN\b/u', $allText) ||
                    Str::contains($allText, 'SAN ') ||
                    preg_match('/SAN[A-Z0-9]/', $allText)
                );

                $isMo = (
                    Str::contains($faceUpper, 'MỜ') ||
                    Str::contains($faceUpper, 'MO') ||
                    Str::contains($prodUpper, '4KM') ||
                    Str::contains($codeUpper, '4KM') ||
                    Str::contains($prodUpper, 'MỜ') ||
                    Str::contains($prodUpper, 'MO') ||
                    Str::contains($noteUpper, '4K MỜ') ||
                    Str::contains($noteUpper, '4KM') ||
                    Str::contains($noteUpper, 'MỜ') ||
                    Str::contains($printNoteUpper, '4K MỜ') ||
                    Str::contains($printNoteUpper, '4KM') ||
                    Str::contains($printNoteUpper, 'MỜ')
                );

                $isStandeePp = $isStandeeAnyItem && ! $isMo && (
                    Str::contains($prodUpper, 'PP') ||
                    Str::contains($codeUpper, 'PP') ||
                    Str::contains($faceUpper, 'PP')
                );

                $is4k = (
                    Str::contains($prodUpper, '4K') ||
                    Str::contains($codeUpper, '4K') ||
                    Str::contains($faceUpper, '4K') ||
                    preg_match('/\b4k\b/i', (string) $item->product_name) ||
                    preg_match('/\b4k\b/i', (string) $item->face_type_name)
                );

                $itemDate = $item->created_at ? Carbon::parse($item->created_at, 'Asia/Ho_Chi_Minh') : null;
                $orderDate = $item->order?->created_at ? Carbon::parse($item->order->created_at, 'Asia/Ho_Chi_Minh') : $itemDate;
                $useNewPet4kRule = ($orderDate && $orderDate->gte('2026-11-28 00:00:00')) || ($itemDate && $itemDate->gte('2026-11-28 00:00:00'));
                $isItemLab = ($item->order && $consumptionSvc->isOrderLabMachine($item->order)) || $consumptionSvc->isItemExplicitLab($item);

                $resolveCodeForSize = function (int $wCm, int $hCm) use ($useNewPet4kRule, $isStandeePp, $isSan, $isMo, $is4k, $isItemLab, $codeUpper): ?string {
                    if ($useNewPet4kRule) {
                        if ($isStandeePp) {
                            return '3D SẦN';
                        }
                        if ($isSan) {
                            return 'SẦN PP';
                        }
                        if ($isMo) {
                            return '4K MỜ';
                        }
                        if ($is4k) {
                            $isSmall4k = ! MaterialConsumptionService::isLarge4kSize($wCm, $hCm, $codeUpper);

                            return ($isSmall4k && $isItemLab) ? '4K PP' : '4K';
                        }

                        return null;
                    }

                    if ($isSan) {
                        return '3D SẦN';
                    }
                    if ($isMo) {
                        return '4K MỜ';
                    }
                    if ($is4k) {
                        return '4K';
                    }

                    return null;
                };

                if ($isStandeePp || $isSan || $isMo || $is4k) {
                    if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                        foreach ($item->display_size_breakdown as $sub) {
                            $subW = (int) ($sub['width_cm'] ?? 0);
                            $subH = (int) ($sub['height_cm'] ?? 0);
                            $subQty = MaterialConsumptionService::calculateSubItemActualPhotoCount($sub, $item);
                            $area = $this->calculatePet4kAreaM2($subW, $subH, $subQty);
                            $targetCode = $resolveCodeForSize($subW, $subH);
                            if ($area > 0 && $targetCode !== null) {
                                $targetMat = $consumptionSvc->resolvePet4kMaterial($targetCode);
                                if ($targetMat) {
                                    $addConsumed($targetMat, $area);
                                } else {
                                    $addConsumed(null, $area, $targetCode, $targetCode, 'pet_4k', 'Mét vuông');
                                }
                            }
                        }
                    } else {
                        $w = (int) ($item->width_cm ?? 0);
                        $h = (int) ($item->height_cm ?? 0);
                        if (($w <= 0 || $h <= 0) && preg_match('/(\d{2,3})\s*[xX*×]\s*(\d{2,3})/u', (string) $item->product_name, $mSize)) {
                            $w = (int) $mSize[1];
                            $h = (int) $mSize[2];
                        }
                        $area = $this->calculatePet4kAreaM2($w, $h, $qty);
                        $targetCode = $resolveCodeForSize($w, $h);
                        if ($area > 0 && $targetCode !== null) {
                            $targetMat = $consumptionSvc->resolvePet4kMaterial($targetCode);
                            if ($targetMat) {
                                $addConsumed($targetMat, $area);
                            } else {
                                $addConsumed(null, $area, $targetCode, $targetCode, 'pet_4k', 'Mét vuông');
                            }
                        }
                    }
                }
            }

            // 5. KHUNG TRANH (Bảng 1 + Bảng 2)
            // 4c. STANDEE (t?nh ti?u hao v?t t? t? ng?y 17-10-2026 cho 2 c? 60x160 v? 80x180)
            $fType = trim((string) ($item->frame_type_name ?? ''));
            $fGroup = trim((string) ($item->frame_group_name ?? ''));
            $codeUpper = Str::upper(trim((string) ($item->product_code ?? '')));
            $asciiStdCheck = Str::upper(Str::ascii("{$prodUpper} {$codeUpper} {$fGroup} {$fType}"));
            $isStandeeAny = (
                str_starts_with($codeUpper, 'STD') ||
                str_starts_with($prodUpper, 'STD') ||
                str_starts_with($codeUpper, 'RUOTSTD') ||
                str_starts_with($prodUpper, 'RUOTSTD') ||
                preg_match('/\b(STD|STANDEE)\b/i', $asciiStdCheck) === 1 ||
                Str::contains($asciiStdCheck, 'STANDEE') ||
                Str::contains($asciiStdCheck, 'KHUNG NHOM TINH DIEN')
            );

            if ($isStandeeAny) {
                $isRuotStd = Str::contains($asciiStdCheck, 'RUOT');
                $stdItemDate = $item->created_at ? Carbon::parse($item->created_at) : null;
                $isFromOct17 = (! $stdItemDate || $stdItemDate->gte('2026-10-17 00:00:00'));

                if (! $isRuotStd && $isFromOct17) {
                    if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown) && count($item->display_size_breakdown) > 1) {
                        $itemQty = max(1, (int) ($item->quantity ?? 1));
                        foreach ($item->display_size_breakdown as $sub) {
                            $w = (int) ($sub['width_cm'] ?? 0);
                            $h = (int) ($sub['height_cm'] ?? 0);
                            $subUploaded = (int) ($sub['uploaded_quantity'] ?? 0);
                            if ($subUploaded <= 0 && ! empty($sub['uploaded_images']) && is_array($sub['uploaded_images'])) {
                                $subUploaded = count($sub['uploaded_images']);
                            }
                            $subIncluded = (int) ($sub['included_total'] ?? $sub['included_quantity'] ?? $sub['quantity'] ?? 1);
                            $subExtra = (int) ($sub['extra_quantity'] ?? 0);
                            $subQty = max(
                                $subUploaded * $itemQty,
                                ($subIncluded * $itemQty) + $subExtra,
                                $subUploaded,
                                $subIncluded
                            );
                            $stdMat = $this->resolveStandeeMaterialFromCollection($stdMaterials, $w, $h, $prodUpper, $codeUpper);
                            if ($stdMat) {
                                $addConsumed($stdMat, $subQty);
                            } elseif ($w > 0 && $h > 0) {
                                $addConsumed(null, $subQty, "STD {$w}", "STD {$w}x{$h}", 'std', 'Cái');
                            }
                        }
                    } else {
                        $w = (int) ($item->width_cm ?? 0);
                        $h = (int) ($item->height_cm ?? 0);
                        if (($w <= 0 || $h <= 0) && ! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                            $firstSub = reset($item->display_size_breakdown);
                            $w = (int) ($firstSub['width_cm'] ?? 0);
                            $h = (int) ($firstSub['height_cm'] ?? 0);
                        }
                        $stdQty = MaterialConsumptionService::calculateActualPhotoCount($item);
                        $stdMat = $this->resolveStandeeMaterialFromCollection($stdMaterials, $w, $h, $prodUpper, $codeUpper);
                        if ($stdMat) {
                            $addConsumed($stdMat, $stdQty);
                        } elseif ($w > 0 && $h > 0) {
                            $addConsumed(null, $stdQty, "STD {$w}", "STD {$w}x{$h}", 'std', 'Cái');
                        }
                    }
                }

                // Standee kh?ng ph?i khung tranh c?t m?t d?i, b? qua b??c 5
                continue;
            }

            // 5. KHUNG TRANH (B?ng 1 + B?ng 2)
            $combinedCheck = "{$fType} {$fGroup} {$item->product_name}";

            if (in_array(strtoupper($fType), $blacklistCodes, true) ||
                in_array(strtoupper($fGroup), $blacklistCodes, true) ||
                preg_match($blacklistPattern, $combinedCheck) ||
                strtoupper($fType) === 'IN' ||
                strtoupper($fGroup) === 'IN'
            ) {
                continue;
            }

            $frameCode = $fType ?: $fGroup;
            if (empty($frameCode)) {
                continue;
            }

            $groupInfo = $this->resolveFrameGroup($frameCode, $fGroup, $item->product_name);

            // Tìm vật tư khung tương ứng
            $codeUpper = Str::upper(trim($frameCode));
            $mat = $frameMaterials->get($codeUpper);
            if (! $mat) {
                foreach ($frameMaterials as $cCode => $fMat) {
                    $matNameUpper = Str::upper(trim($fMat->name));
                    if (
                        str_starts_with($codeUpper, $cCode) || str_starts_with($cCode, $codeUpper) ||
                        Str::contains($cCode, $codeUpper) || Str::contains($codeUpper, $cCode) ||
                        Str::contains($matNameUpper, $codeUpper) || Str::contains($codeUpper, $matNameUpper)
                    ) {
                        $mat = $fMat;
                        break;
                    }
                }
            }

            // Tính số cm bỏ đi khi hoàn thành 1 khung (tính từ hôm nay ngày 19-9-2026)
            $itemDate = $item->created_at ? Carbon::parse($item->created_at) : null;
            $isFromSept19 = (! $itemDate || $itemDate->gte('2026-09-19 00:00:00'));
            $cornerWaste = $isFromSept19 ? self::getFrameCornerWasteCm($frameCode, $fGroup, $item->product_name) : 0.0;

            // Xử lý bộ khung tự chọn BKTC hoặc kích thước đơn
            if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                foreach ($item->display_size_breakdown as $sub) {
                    $w = (int) ($sub['width_cm'] ?? 0);
                    $h = (int) ($sub['height_cm'] ?? 0);
                    $subQty = MaterialConsumptionService::calculateSubItemActualPhotoCount($sub, $item);
                    if ($w > 0 && $h > 0 && $subQty > 0) {
                        // Bảng 2
                        $this->aggregateFrameSizeRow($sizeFrameBreakdown, $frameMetersSummary, $w, $h, $frameCode, $subQty, $groupInfo, $cornerWaste);

                        // Bảng 1
                        $totalFrameCm = 2 * ($w + $h) + (4 * $cornerWaste);
                        $subMeters = ($totalFrameCm / 100.0) * $subQty;
                        if ($mat) {
                            $addConsumed($mat, $subMeters);
                        } else {
                            $addConsumed(null, $subMeters, $frameCode, $frameCode, $groupInfo['category'], 'Mét dài');
                        }
                    }
                }
            } else {
                $w = (int) ($item->width_cm ?? 0);
                $h = (int) ($item->height_cm ?? 0);
                if ($w > 0 && $h > 0 && $qty > 0) {
                    // Bảng 2
                    $this->aggregateFrameSizeRow($sizeFrameBreakdown, $frameMetersSummary, $w, $h, $frameCode, $qty, $groupInfo, $cornerWaste);

                    // Bảng 1
                    $totalFrameCm = 2 * ($w + $h) + (4 * $cornerWaste);
                    $meters = ($totalFrameCm / 100.0) * $qty;
                    if ($mat) {
                        $addConsumed($mat, $meters);
                    } else {
                        $addConsumed(null, $meters, $frameCode, $frameCode, $groupInfo['category'], 'Mét dài');
                    }
                }
            }
        }

        // 6. Giao dịch tiêu thụ / xuất kho thủ công từ material_transactions
        $manualTxs = DB::table('material_transactions')
            ->join('materials', 'material_transactions.material_id', '=', 'materials.id')
            ->whereBetween('material_transactions.transaction_date', [$start, $end])
            ->where(function ($q) use ($printingOrderIds) {
                $q->where('material_transactions.type', MaterialTransaction::TYPE_MANUAL_EXPORT)
                    ->orWhere(function ($q2) use ($printingOrderIds) {
                        $q2->where('material_transactions.type', MaterialTransaction::TYPE_CONSUMPTION)
                            ->whereNotIn('material_transactions.source_id', $printingOrderIds);
                    });
            })
            ->select('materials.id', DB::raw('SUM(ABS(material_transactions.quantity)) as total_consumed'))
            ->groupBy('materials.id')
            ->get();

        foreach ($manualTxs as $mtx) {
            $mat = Material::find($mtx->id);
            if ($mat) {
                $addConsumed($mat, (float) $mtx->total_consumed);
            }
        }

        // Gom nhóm cho Bảng 1
        // Ti?u th? H?p T (H?p T nh? v? H?p T v?a)
        $consumptionService = app(MaterialConsumptionService::class);
        $boxTOrders = Order::whereIn('id', $printingOrderIds)->with(['items.product.frameType'])->get();
        foreach ($boxTOrders as $bOrder) {
            $boxTDemands = $consumptionService->calculateBoxTDemand($bOrder);
            if (! empty($boxTDemands['hop_t_nho']['quantity']) && $boxTDemands['hop_t_nho']['material']) {
                $addConsumed($boxTDemands['hop_t_nho']['material'], (float) $boxTDemands['hop_t_nho']['quantity']);
            }
            if (! empty($boxTDemands['hop_t_vua']['quantity']) && $boxTDemands['hop_t_vua']['material']) {
                $addConsumed($boxTDemands['hop_t_vua']['material'], (float) $boxTDemands['hop_t_vua']['quantity']);
            }
        }

        $categoriesConfig = [];
        try {
            $dbCats = MaterialCategory::orderBy('sort_order', 'asc')->get();
            foreach ($dbCats as $cat) {
                $categoriesConfig[$cat->code] = $cat->name;
            }
        } catch (\Throwable $e) {
            // fallback
        }

        if (empty($categoriesConfig)) {
            $categoriesConfig = [
                'khung_al' => 'Khung AL',
                'khung_t' => 'Khung T',
                'khung_lt' => 'Khung LT',
                'khung_q' => 'Khung Q',
                'khung_vien' => 'Khung Viền / 4K',
                'pet_8k' => 'Pet 8k',
                'pet_4k' => 'Pet 4k',
                'kinh' => 'Kính',
                'led' => 'Led',
                'hop_60x90' => 'Hộp 60x90',
            ];
        }

        $grouped = [];
        $order = 1;
        foreach ($categoriesConfig as $catCode => $catName) {
            $grouped[$catCode] = [
                'category' => $catCode,
                'category_code' => $catCode,
                'category_name' => $catName,
                'category_label' => $catName,
                'total_consumed' => 0.0,
                'materials_count' => 0,
                'sort_order' => $order++,
                'items' => [],
            ];
        }

        foreach ($consumedItems as $item) {
            $cat = $item['category'];
            if ($cat === 'accessory') {
                $cat = 'khung_vien';
            }
            if (! $cat || ! isset($grouped[$cat])) {
                if ($cat === 'khung_vien' && isset($grouped['khung_vien'])) {
                    $cat = 'khung_vien';
                } else {
                    $cat = 'khung_t';
                }
            }
            if (isset($grouped[$cat])) {
                $grouped[$cat]['items'][] = $item;
                $grouped[$cat]['total_consumed'] = round($grouped[$cat]['total_consumed'] + $item['total_consumed'], 2);
                $grouped[$cat]['materials_count']++;
            }
        }

        // Sắp xếp các vật tư trong nhóm Bảng 1: theo kích thước từ nhỏ đến lớn (hoặc sort_order)
        foreach ($grouped as &$g) {
            usort($g['items'], function ($a, $b) {
                $sizeA = $this->extractSizeDimensions(($a['material_code'] ?? '').' '.($a['material_name'] ?? ''));
                $sizeB = $this->extractSizeDimensions(($b['material_code'] ?? '').' '.($b['material_name'] ?? ''));

                if ($sizeA && $sizeB) {
                    $areaA = $sizeA['w'] * $sizeA['h'];
                    $areaB = $sizeB['w'] * $sizeB['h'];
                    if ($areaA !== $areaB) {
                        return $areaA <=> $areaB;
                    }
                    $minA = min($sizeA['w'], $sizeA['h']);
                    $minB = min($sizeB['w'], $sizeB['h']);
                    if ($minA !== $minB) {
                        return $minA <=> $minB;
                    }
                } elseif ($sizeA && ! $sizeB) {
                    return -1;
                } elseif (! $sizeA && $sizeB) {
                    return 1;
                }

                $orderA = (int) ($a['sort_order'] ?? 999);
                $orderB = (int) ($b['sort_order'] ?? 999);
                if ($orderA !== $orderB) {
                    return $orderA <=> $orderB;
                }

                return strcmp($a['material_code'] ?? '', $b['material_code'] ?? '');
            });
        }
        unset($g);

        // Bảng 2: Phân nhóm theo 5 nhóm khung
        $frameGroupsConfig = [
            'khung_al' => ['name' => 'Khung AL', 'sort_order' => 1],
            'khung_t' => ['name' => 'Khung T', 'sort_order' => 2],
            'khung_lt' => ['name' => 'Khung LT', 'sort_order' => 3],
            'khung_q' => ['name' => 'Khung Q', 'sort_order' => 4],
            'khung_vien' => ['name' => 'Khung Viền / 4K', 'sort_order' => 5],
        ];

        $frameGroups = [];
        foreach ($frameGroupsConfig as $fKey => $fCfg) {
            $frameGroups[$fKey] = [
                'category' => $fKey,
                'category_code' => $fKey,
                'group_code' => $fKey,
                'category_name' => $fCfg['name'],
                'group_name' => $fCfg['name'],
                'sort_order' => $fCfg['sort_order'],
                'total_frames' => 0,
                'total_meters' => 0.0,
                'items' => [],
            ];
        }

        foreach ($sizeFrameBreakdown as $row) {
            $cat = $row['category'];
            if (! isset($frameGroups[$cat])) {
                $cat = 'khung_t';
            }
            $frameGroups[$cat]['items'][] = $row;
            $frameGroups[$cat]['total_frames'] += (int) ($row['quantity'] ?? 1);
            $frameGroups[$cat]['total_meters'] = round($frameGroups[$cat]['total_meters'] + $row['total_meters'], 2);
        }

        // Sắp xếp quy cách cỡ trong từng nhóm khung từ nhỏ đến lớn
        foreach ($frameGroups as &$grp) {
            usort($grp['items'], function ($a, $b) {
                $areaA = $a['width_cm'] * $a['height_cm'];
                $areaB = $b['width_cm'] * $b['height_cm'];
                if ($areaA === $areaB) {
                    $minA = min($a['width_cm'], $a['height_cm']);
                    $minB = min($b['width_cm'], $b['height_cm']);
                    if ($minA === $minB) {
                        return strcmp($a['frame_code'], $b['frame_code']);
                    }

                    return $minA <=> $minB;
                }

                return $areaA <=> $areaB;
            });
        }
        unset($grp);

        usort($frameGroups, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        // Sắp xếp danh sách tổng hợp quy cách khung từ nhỏ đến lớn
        usort($sizeFrameBreakdown, function ($a, $b) {
            $areaA = $a['width_cm'] * $a['height_cm'];
            $areaB = $b['width_cm'] * $b['height_cm'];
            if ($areaA === $areaB) {
                $minA = min($a['width_cm'], $a['height_cm']);
                $minB = min($b['width_cm'], $b['height_cm']);
                if ($minA === $minB) {
                    return strcmp($a['frame_code'], $b['frame_code']);
                }

                return $minA <=> $minB;
            }

            return $areaA <=> $areaB;
        });

        return [
            'range' => [
                'type' => $range,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ],
            'consumption_by_category' => array_values($grouped),
            'frame_consumption_by_group' => array_values($frameGroups),
            'frame_consumption_summary' => array_values($sizeFrameBreakdown),
        ];
    }

    public function copyFrameRules(array $data, ?User $user = null): array
    {
        $sourceProfileId = (int) ($data['source_profile_id'] ?? 0);
        $ruleId = ! empty($data['rule_id']) ? (int) $data['rule_id'] : null;
        $targetProfileIds = (array) ($data['target_profile_ids'] ?? []);

        $targetProfiles = FrameProfile::whereIn('id', $targetProfileIds)->get();
        if ($targetProfiles->isEmpty()) {
            throw new \InvalidArgumentException('Vui lòng chọn ít nhất một mã khung đích để sao chép quy cách.');
        }

        if ($ruleId) {
            $sourceRules = FrameCutRule::with('outputs')->where('id', $ruleId)->get();
        } else {
            $sourceRules = FrameCutRule::with('outputs')->where('frame_profile_id', $sourceProfileId)->get();
        }

        if ($sourceRules->isEmpty()) {
            throw new \InvalidArgumentException('Không tìm thấy quy cách cắt nào từ mã khung nguồn để sao chép.');
        }

        $copiedCount = 0;
        DB::transaction(function () use ($sourceRules, $targetProfiles, &$copiedCount) {
            foreach ($targetProfiles as $tp) {
                foreach ($sourceRules as $sr) {
                    $newRule = FrameCutRule::create([
                        'frame_profile_id' => $tp->id,
                        'rule_name' => $sr->rule_name,
                        'bar_length_cm' => $tp->standard_bar_length_cm > 0 ? $tp->standard_bar_length_cm : $sr->bar_length_cm,
                        'consumed_length_cm' => $sr->consumed_length_cm,
                        'scrap_length_cm' => $sr->scrap_length_cm,
                        'scrap_action' => $sr->scrap_action ?? 'discard',
                        'priority' => (int) $sr->priority,
                        'is_active' => true,
                    ]);

                    foreach ($sr->outputs as $out) {
                        FrameCutOutput::create([
                            'frame_cut_rule_id' => $newRule->id,
                            'width_cm' => (float) $out->width_cm,
                            'height_cm' => (float) $out->height_cm,
                            'quantity' => (int) $out->quantity,
                        ]);
                    }
                    $copiedCount++;
                }
            }
        });

        return [
            'copied_count' => $copiedCount,
            'target_profiles_count' => $targetProfiles->count(),
        ];
    }

    /**
     * Phân loại mã khung vào nhóm vật tư tương ứng:
     * - khung_al: Khung AL
     * - khung_t: Khung T (bao gồm các mã khung nhựa NK*, khung trúc LT*, T*)
     * - khung_q: Khung Q
     * - khung_vien: Khung Viền / 4K (Bạc, Trắng, Đen, Viền Nhôm, 4K...)
     * - other_frame: Khung khác
     */
    public function resolveFrameGroup(string $frameCode, string $frameGroup = '', string $productName = ''): array
    {
        $codeAscii = Str::lower(Str::ascii($frameCode));
        $groupAscii = Str::lower(Str::ascii($frameGroup));
        $prodAscii = Str::lower(Str::ascii($productName));

        // 1. Nhóm Khung AL: AL*, KHUNG NHÔM
        if (
            Str::startsWith($codeAscii, 'al') ||
            Str::startsWith($groupAscii, 'al') ||
            Str::contains($codeAscii, 'khung nhom') ||
            Str::contains($groupAscii, 'khung nhom')
        ) {
            if (! Str::contains($codeAscii, 'vien') && ! Str::contains($groupAscii, 'vien')) {
                return [
                    'category' => 'khung_al',
                    'category_name' => 'Khung AL',
                    'sort_order' => 1,
                ];
            }
        }

        // 2. Nhóm Khung LT: LT*, Lòng Trong
        if (
            preg_match('/^lt/i', $codeAscii) ||
            preg_match('/^lt/i', $groupAscii) ||
            Str::contains($codeAscii, 'long trong') ||
            Str::contains($groupAscii, 'long trong') ||
            Str::contains($prodAscii, 'long trong')
        ) {
            return [
                'category' => 'khung_lt',
                'category_name' => 'Khung LT',
                'sort_order' => 3,
            ];
        }

        // 3. Nhóm Khung T: NK*, T* (khung nhựa và các mã T*)
        if (preg_match('/^(nk|t\d)/i', $codeAscii) || preg_match('/^(nk|t\d)/i', $groupAscii)) {
            return [
                'category' => 'khung_t',
                'category_name' => 'Khung T',
                'sort_order' => 2,
            ];
        }

        // 4. Nhóm Khung Q: Q1, Q2, Q3, Q4*
        if (preg_match('/^q\d/i', $codeAscii) || preg_match('/^q\d/i', $groupAscii)) {
            return [
                'category' => 'khung_q',
                'category_name' => 'Khung Q',
                'sort_order' => 4,
            ];
        }

        // 5. Nhóm Khung Viền / 4K: Bạc, Trắng, Đen, Viền Nhôm, 4K, Hợp kim, Bọc viền
        if (
            Str::contains($codeAscii, ['bac', 'trang', 'den', 'vien', '4k', 'hop kim']) ||
            Str::contains($groupAscii, ['boc vien', 'vien', 'hop kim']) ||
            Str::contains($prodAscii, ['4kv', 'vien'])
        ) {
            return [
                'category' => 'khung_vien',
                'category_name' => 'Khung Viền / 4K',
                'sort_order' => 5,
            ];
        }

        // 6. Kiểm tra trong danh mục materials
        $mat = DB::table('materials')->where('code', $frameCode)->first();
        if ($mat && ! empty($mat->category)) {
            $catLabel = DB::table('material_categories')->where('code', $mat->category)->value('name') ?: $mat->category;

            return [
                'category' => $mat->category,
                'category_name' => $catLabel,
                'sort_order' => 6,
            ];
        }

        return [
            'category' => 'other_frame',
            'category_name' => 'Khung khác',
            'sort_order' => 7,
        ];
    }

    private function aggregateFrameSizeRow(
        array &$breakdown,
        array &$summary,
        int $w,
        int $h,
        string $frameCode,
        int $qty,
        array $groupInfo,
        float $cornerWasteCm = 0.0
    ): void {
        $sizeKey = sprintf('%dx%d', $w, $h);
        $compositeKey = "{$groupInfo['category']}___{$sizeKey}___{$frameCode}";

        // Chu vi cơ sở = 2 * (w + h) cm
        // Số cm bỏ đi khi hoàn thành 1 khung = 4 * $cornerWasteCm
        // Tổng chiều dài cho 1 khung hoàn chỉnh = 2 * (w + h) + (4 * $cornerWasteCm) cm
        $basePerimeterCm = 2 * ($w + $h);
        $totalFrameCm = $basePerimeterCm + (4 * $cornerWasteCm);
        $perimeterM = $totalFrameCm / 100.0;
        $totalM = $perimeterM * $qty;

        if (! isset($breakdown[$compositeKey])) {
            $breakdown[$compositeKey] = [
                'category' => $groupInfo['category'],
                'category_name' => $groupInfo['category_name'],
                'sort_order' => $groupInfo['sort_order'],
                'size' => $sizeKey,
                'width_cm' => $w,
                'height_cm' => $h,
                'frame_code' => $frameCode,
                'frame_name' => $frameCode,
                'corner_waste_cm' => $cornerWasteCm,
                'waste_per_frame_cm' => $cornerWasteCm * 4,
                'base_perimeter_cm' => $basePerimeterCm,
                'total_frame_perimeter_cm' => $totalFrameCm,
                'quantity' => 0,
                'total_meters' => 0.0,
            ];
        }

        $breakdown[$compositeKey]['quantity'] += $qty;
        $breakdown[$compositeKey]['total_meters'] = round($breakdown[$compositeKey]['total_meters'] + $totalM, 2);

        $summary[$sizeKey] = round(($summary[$sizeKey] ?? 0.0) + $totalM, 2);
    }

    private function resolveDateRange(string $range, ?string $startDate, ?string $endDate): array
    {
        $now = Carbon::now('Asia/Ho_Chi_Minh');

        if ($range === 'today' || $range === 'daily') {
            return [$now->copy()->startOfDay(), $now->copy()->endOfDay()];
        }

        if ($range === 'yesterday') {
            $yesterday = $now->copy()->subDay();

            return [$yesterday->copy()->startOfDay(), $yesterday->copy()->endOfDay()];
        }

        if ($range === 'weekly') {
            return [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()];
        }

        if ($range === '7days') {
            return [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()];
        }

        if ($range === 'monthly') {
            return [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()];
        }

        if ($range === 'year') {
            return [$now->copy()->startOfYear(), $now->copy()->endOfYear()];
        }

        if ($range === 'all') {
            return [Carbon::parse('2020-01-01')->startOfDay(), $now->copy()->endOfDay()];
        }

        if ($range === 'custom' && $startDate && $endDate) {
            return [Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay()];
        }

        return [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()];
    }

    /**
     * Trích xuất kích thước W x H từ chuỗi tên hoặc mã vật tư
     */
    public function extractSizeDimensions(?string $str): ?array
    {
        if (empty($str)) {
            return null;
        }

        if (preg_match('/(\d{2,3})\s*[xX*]\s*(\d{2,3})/', $str, $matches)) {
            return [
                'w' => (int) $matches[1],
                'h' => (int) $matches[2],
            ];
        }

        return null;
    }

    /**
     * Tính diện tích tiêu hao (m2) cho Pet 4k / 4k mờ / mờ / 3d sần / sần
     */
    public function calculatePet4kAreaM2(int $w, int $h, int $qty): float
    {
        if ($w <= 0 || $h <= 0 || $qty <= 0) {
            return 0.0;
        }

        return round(($w * $h / 10000.0) * $qty, 2);
    }

    /**
     * T?m v?t t? LED t? collection theo k?ch th??c v? t?n/m? s?n ph?m
     */
    private function resolveLedMaterialFromCollection($ledMaterials, int $w, int $h, string $pn = '', string $pc = ''): ?Material
    {
        if ($w <= 0 || $h <= 0) {
            $text = "{$pn} {$pc}";
            if (preg_match('/(\\d+)\\s*[xX*]\\s*(\\d+)/', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            } elseif (preg_match('/LED(\\d{2,3})(\\d{2,3})/i', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            }
        }
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        $dim1 = min($w, $h);
        $dim2 = max($w, $h);

        return $ledMaterials->first(function ($lm) use ($dim1, $dim2) {
            $clean = strtoupper(preg_replace('/[^0-9X]/i', '', $lm->code.' '.$lm->name));

            return str_contains($clean, "{$dim1}X{$dim2}") || str_contains($clean, "{$dim2}X{$dim1}");
        });
    }

    /**
     * Tìm vật tư Kính từ collection theo kích thước và tên/mã sản phẩm
     */
    private function resolveKinhMaterialFromCollection($kinhMaterials, int $w, int $h, string $pn = '', string $pc = ''): ?Material
    {
        if ($w <= 0 || $h <= 0) {
            $text = "{$pn} {$pc}";
            if (preg_match('/(\d+)\s*[xX*]\s*(\d+)/', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            } elseif (preg_match('/(?:KINH|KCL|LED)(\d{2,3})(\d{2,3})/i', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            }
        }
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        $dim1 = min($w, $h);
        $dim2 = max($w, $h);

        return $kinhMaterials->first(function ($km) use ($dim1, $dim2) {
            $clean = strtoupper(preg_replace('/[^0-9X]/i', '', $km->code.' '.$km->name));

            return str_contains($clean, "{$dim1}X{$dim2}") || str_contains($clean, "{$dim2}X{$dim1}");
        });
    }

    /**
     * T?m v?t t? Standee t? collection theo k?ch th??c (60x160 ho?c 80x180) v? t?n/m? s?n ph?m
     */
    private function resolveStandeeMaterialFromCollection($stdMaterials, int $w, int $h, string $pn = '', string $pc = ''): ?Material
    {
        if ($w <= 0 || $h <= 0) {
            $text = "{$pn} {$pc}";
            if (preg_match('/(\d{2,3})\s*[xX*]\s*(\d{2,3})/', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            } elseif (preg_match('/(?:STD|STANDEE)\s*(\d{2})(\d{3})/i', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            }
        }
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        $dim1 = min($w, $h);
        $dim2 = max($w, $h);

        $found = $stdMaterials->first(function ($sm) use ($dim1, $dim2) {
            $clean = strtoupper(preg_replace('/[^0-9X]/i', '', $sm->code.' '.$sm->name));

            return str_contains($clean, "{$dim1}X{$dim2}") || str_contains($clean, "{$dim2}X{$dim1}");
        });
        if ($found) {
            return $found;
        }

        return $stdMaterials->first(function ($sm) use ($dim1) {
            $str = strtoupper($sm->code.' '.$sm->name);

            return preg_match("/\b{$dim1}\b/", $str) === 1;
        });
    }

    /**
     * Lịch sử giao dịch kho vật tư (hỗ trợ lọc theo material_id, type, search, ngày)
     */
    public function getTransactions(array $filters = [], int $perPage = 20)
    {
        $query = MaterialTransaction::with(['material:id,code,name,category,unit', 'precutFrame:id,width_cm,height_cm'])
            ->orderByRaw('transaction_date IS NULL')->orderByDesc('transaction_date')
            ->orderByDesc('id');

        if (! empty($filters['material_id']) && $filters['material_id'] !== 'all') {
            $query->where('material_id', (int) $filters['material_id']);
        }

        if (! empty($filters['type']) && $filters['type'] !== 'all') {
            if ($filters['type'] === 'export') {
                $query->whereIn('type', [MaterialTransaction::TYPE_CONSUMPTION, MaterialTransaction::TYPE_MANUAL_EXPORT, MaterialTransaction::TYPE_PRECUT_USE]);
            } elseif ($filters['type'] === 'audit') {
                $query->whereIn('type', [MaterialTransaction::TYPE_ADJUST_INCREASE, MaterialTransaction::TYPE_ADJUST_DECREASE]);
            } else {
                $query->where('type', $filters['type']);
            }
        }

        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function ($q) use ($s) {
                $q->whereLike('notes', "%{$s}%")
                    ->orWhereLike('reference_code', "%{$s}%")
                    ->orWhereLike('supplier', "%{$s}%")
                    ->orWhereLike('creator_name', "%{$s}%")
                    ->orWhereHas('material', function ($mq) use ($s) {
                        $mq->where('code', 'like', "%{$s}%")->orWhere('name', 'like', "%{$s}%");
                    });
            });
        }

        if (! empty($filters['start_date'])) {
            $query->where('transaction_date', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }

        if (! empty($filters['end_date'])) {
            $query->where('transaction_date', '<=', Carbon::parse($filters['end_date'])->endOfDay());
        }

        return $query->paginate($perPage);
    }
}
