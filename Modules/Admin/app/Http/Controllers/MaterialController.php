<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\FrameCutOutput;
use App\Models\FrameCutRule;
use App\Models\FrameProfile;
use App\Models\FrameScrap;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\MaterialConsumption;
use App\Models\MaterialTransaction;
use App\Models\PrecutFrame;
use App\Models\ProductMaterialRule;
use App\Services\Material\MaterialConsumptionService;
use App\Services\Material\MaterialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class MaterialController extends Controller
{
    public function __construct(
        protected MaterialService $materialService
    ) {
        $this->middleware(function ($request, $next) {
            $user = $request->user();
            if (! $user || ! in_array($user->role, ['super-admin', 'admin'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Bạn không có quyền truy cập module Vật tư.',
                ], 403);
            }

            return $next($request);
        });
    }

    /**
     * Bảng Tồn Kho Tổng Quan & 5 KPI Cards (Yêu cầu 1, 7, 13, 15)
     */
    public function overview(Request $request): JsonResponse
    {
        try {
            $data = $this->materialService->getOverview($request->all());

            return $this->apiResponse(true, 'Tải bảng tồn kho thành công', $data);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi tải tồn kho: '.$e->getMessage());
        }
    }

    /**
     * Danh mục vật tư (Yêu cầu 1)
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $query = Material::query()
                ->leftJoin('material_categories', 'materials.category', '=', 'material_categories.code')
                ->select('materials.*')
                ->with('frameProfile');

            if ($request->has('category') && $request->category !== 'all') {
                $query->where('materials.category', $request->category);
            }

            if ($request->has('status')) {
                if ($request->status !== 'all') {
                    $query->where('materials.status', $request->status);
                }
            } else {
                $query->where('materials.status', 'active');
            }

            if ($request->filled('search')) {
                $s = $request->search;
                $query->where(function ($q) use ($s) {
                    $q->where('materials.code', 'like', "%{$s}%")->orWhere('materials.name', 'like', "%{$s}%");
                });
            }

            $perPage = $request->integer('per_page', 500);
            $items = $query
                ->orderBy('material_categories.sort_order', 'asc')
                ->orderBy('materials.sort_order', 'asc')
                ->orderBy('materials.code', 'asc')
                ->paginate($perPage);

            $matIds = $items->pluck('id')->toArray();
            $groupedTxs = MaterialTransaction::whereIn('material_id', $matIds)
                ->orderBy('created_at', 'asc')
                ->get()
                ->groupBy('material_id');

            $items->getCollection()->transform(function ($m) use ($groupedTxs) {
                $mTxList = $groupedTxs->get($m->id, collect());
                $cycle = MaterialService::calculateCycleStats($m, $mTxList);
                $m->total_imported = $cycle['cycle_total_imported'];
                $m->total_exported = $cycle['cycle_total_exported'];
                $m->imported = $cycle['cycle_total_imported'];
                $m->consumed = $cycle['cycle_total_exported'];
                $m->adjusted = $cycle['cycle_adjusted'];
                $m->beginning_stock = $cycle['cycle_prev_stock'];
                $m->cycle_batch_number = $cycle['batch_number'];
                $m->cycle_import_qty = $cycle['cycle_import_qty'];
                $m->cycle_prev_stock = $cycle['cycle_prev_stock'];
                $m->cycle_total_imported = $cycle['cycle_total_imported'];
                $m->cycle_import_date = $cycle['cycle_import_date'];
                $m->cycle_import_explanation = $cycle['cycle_import_explanation'];
                $m->cycle_order_export = $cycle['cycle_order_export'];
                $m->cycle_manual_export = 0.0;
                $m->cycle_total_exported = $cycle['cycle_total_exported'];
                $m->cycle_adjusted = $cycle['cycle_adjusted'];
                $m->cycles_history = collect($cycle['cycles_history'] ?? [])->map(function ($c) {
                    $cCopy = $c;
                    unset($cCopy['order_export_items']);

                    return $cCopy;
                })->toArray();

                return $m;
            });

            return $this->apiResponse(true, 'Tải danh mục vật tư thành công', $items);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi: '.$e->getMessage());
        }
    }

    /**
     * Thêm vật tư mới (Yêu cầu 1, 13)
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:80|unique:materials,code',
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:50',
            'unit' => 'required|string|max:50',
            'min_stock' => 'nullable|numeric|min:0',
            'alert_threshold' => 'nullable|numeric|min:0',
            'current_stock' => 'nullable|numeric|min:0',
            'bars_per_bundle' => 'nullable|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'import_notes' => 'nullable|string',
            'auto_consume_from_orders' => 'nullable|boolean',
            'standard_bar_length_cm' => 'nullable|numeric|min:10',
            'frame_type_id' => 'nullable|integer',
        ]);

        try {
            $user = $request->user();
            $material = DB::transaction(function () use ($validated, $user) {
                $initStock = (float) ($validated['current_stock'] ?? 0);
                $mat = Material::create([
                    'code' => strtoupper(trim($validated['code'])),
                    'name' => trim($validated['name']),
                    'category' => $validated['category'],
                    'unit' => trim($validated['unit']),
                    'min_stock' => (float) ($validated['min_stock'] ?? 0),
                    'alert_threshold' => (float) ($validated['alert_threshold'] ?? 0),
                    'current_stock' => $initStock,
                    'bars_per_bundle' => isset($validated['bars_per_bundle']) && (float) $validated['bars_per_bundle'] > 0 ? (float) $validated['bars_per_bundle'] : null,
                    'cost_price' => isset($validated['cost_price']) ? (float) $validated['cost_price'] : null,
                    'status' => 'active',
                    'notes' => $validated['notes'] ?? null,
                    'auto_consume_from_orders' => $validated['auto_consume_from_orders'] ?? true,
                ]);

                if ($initStock > 0) {
                    $initNote = ! empty($validated['import_notes']) ? trim($validated['import_notes']) : (! empty($validated['notes']) ? trim($validated['notes']) : 'Nhập tồn kho ban đầu khi tạo vật tư');
                    MaterialTransaction::create([
                        'material_id' => $mat->id,
                        'type' => MaterialTransaction::TYPE_IMPORT,
                        'quantity' => $initStock,
                        'before_stock' => 0,
                        'after_stock' => $initStock,
                        'unit' => $mat->unit,
                        'transaction_date' => now(),
                        'source_type' => 'initial_stock',
                        'source_id' => 'INIT-'.date('YmdHis'),
                        'unit_price' => $mat->cost_price,
                        'total_price' => $mat->cost_price ? ($mat->cost_price * $initStock) : null,
                        'created_by' => $user?->id,
                        'creator_name' => $user?->name ?? 'Admin',
                        'notes' => $initNote,
                    ]);
                }

                if (str_starts_with($mat->category, 'khung_') || in_array($mat->category, [Material::CATEGORY_ALUMINUM_FRAME, Material::CATEGORY_PLASTIC_FRAME, 'aluminum_frame'], true)) {
                    FrameProfile::create([
                        'material_id' => $mat->id,
                        'frame_type_id' => $validated['frame_type_id'] ?? null,
                        'code' => $mat->code,
                        'name' => $mat->name,
                        'standard_bar_length_cm' => (float) ($validated['standard_bar_length_cm'] ?? 320.0),
                        'blade_cut_loss_cm' => 0.5,
                        'is_active' => true,
                    ]);
                }

                return $mat;
            });

            return $this->apiResponse(true, 'Thêm vật tư thành công', $material->load('frameProfile'));
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi thêm vật tư: '.$e->getMessage());
        }
    }

    /**
     * Chi tiết 1 vật tư
     */
    public function show($id = null): JsonResponse
    {
        $id = $id ?? request()->route('material') ?? request()->route('id');
        try {
            $material = Material::with(['frameProfile.cutRules.outputs', 'precutFrames', 'transactions' => function ($q) {
                $q->latest('id')->take(20);
            }])->findOrFail($id);

            $importTxs = MaterialTransaction::where('material_id', $material->id)
                ->where('type', MaterialTransaction::TYPE_IMPORT)
                ->orderByRaw('transaction_date IS NULL')->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->limit(100)
                ->get();

            $exportTxs = MaterialTransaction::where('material_id', $material->id)
                ->whereIn('type', [
                    MaterialTransaction::TYPE_CONSUMPTION,
                    MaterialTransaction::TYPE_MANUAL_EXPORT,
                    MaterialTransaction::TYPE_PRECUT_USE,
                    MaterialTransaction::TYPE_RETURN,
                ])
                ->orderByRaw('transaction_date IS NULL')->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->limit(100)
                ->get();

            $auditTxs = MaterialTransaction::where('material_id', $material->id)
                ->whereIn('type', [
                    MaterialTransaction::TYPE_ADJUST_INCREASE,
                    MaterialTransaction::TYPE_ADJUST_DECREASE,
                ])
                ->orderByRaw('transaction_date IS NULL')->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->limit(100)
                ->get();

            $cycleStats = MaterialService::calculateCycleStats($material);

            $material->setAttribute('import_transactions', $importTxs);
            $material->setAttribute('export_transactions', $exportTxs);
            $material->setAttribute('audit_transactions', $auditTxs);
            $material->setAttribute('cycle_stats', $cycleStats);
            $material->setAttribute('cycle_order_export_items', $cycleStats['order_export_items']);
            $material->setAttribute('cycle_manual_export_items', collect());
            $material->setAttribute('cycle_audit_items', $cycleStats['audit_items']);
            $material->setAttribute('all_imports', $cycleStats['all_imports']);
            $material->setAttribute('cycles_history', $cycleStats['cycles_history'] ?? []);

            $material->setAttribute('summary', [
                'total_imported' => $cycleStats['cycle_total_imported'],
                'total_exported' => $cycleStats['cycle_total_exported'],
                'total_adjusted' => $cycleStats['cycle_adjusted'],
                'cycle_batch_number' => $cycleStats['batch_number'],
                'cycle_import_qty' => $cycleStats['cycle_import_qty'],
                'cycle_prev_stock' => $cycleStats['cycle_prev_stock'],
                'cycle_total_imported' => $cycleStats['cycle_total_imported'],
                'cycle_import_date' => $cycleStats['cycle_import_date'],
                'cycle_import_explanation' => $cycleStats['cycle_import_explanation'],
                'cycle_order_export' => $cycleStats['cycle_order_export'],
                'cycle_manual_export' => 0.0,
                'cycle_total_exported' => $cycleStats['cycle_total_exported'],
                'cycle_adjusted' => $cycleStats['cycle_adjusted'],
                'import_count' => $cycleStats['import_batch_count'],
                'order_export_count' => count($cycleStats['order_export_items']),
                'manual_export_count' => 0,
                'audit_count' => count($cycleStats['audit_items']),
                'cycles_history' => $cycleStats['cycles_history'] ?? [],
            ]);

            return $this->apiResponse(true, 'Tải chi tiết vật tư thành công', $material);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Không tìm thấy vật tư: '.$e->getMessage());
        }
    }

    /**
     * Cập nhật thông tin vật tư (Yêu cầu 13)
     */
    public function update(Request $request, $id = null): JsonResponse
    {
        $id = $id ?? $request->route('material') ?? $request->route('id');
        $material = Material::findOrFail($id);

        $validated = $request->validate([
            'code' => 'nullable|string|max:100',
            'name' => 'sometimes|required|string|max:255',
            'category' => 'sometimes|required|string|max:50',
            'unit' => 'sometimes|required|string|max:50',
            'current_stock' => 'nullable|numeric|min:0',
            'bars_per_bundle' => 'nullable|numeric|min:0',
            'min_stock' => 'nullable|numeric|min:0',
            'alert_threshold' => 'nullable|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|in:active,inactive',
            'notes' => 'nullable|string',
            'import_notes' => 'nullable|string',
            'auto_consume_from_orders' => 'nullable|boolean',
            'standard_bar_length_cm' => 'nullable|numeric|min:10',
        ]);

        try {
            $user = $request->user();
            DB::transaction(function () use ($material, $validated, $user) {
                // Re-read under lock: a consumption committed since findOrFail() would otherwise be booked against a stale stock.
                $material = Material::lockForUpdate()->findOrFail($material->id);
                $beforeStock = (float) $material->current_stock;

                $updateData = [
                    'name' => isset($validated['name']) ? trim($validated['name']) : $material->name,
                    'category' => $validated['category'] ?? $material->category,
                    'unit' => isset($validated['unit']) ? trim($validated['unit']) : $material->unit,
                    'min_stock' => (float) ($validated['min_stock'] ?? $material->min_stock),
                    'alert_threshold' => (float) ($validated['alert_threshold'] ?? $material->alert_threshold),
                    'cost_price' => isset($validated['cost_price']) ? (float) $validated['cost_price'] : $material->cost_price,
                    'status' => $validated['status'] ?? $material->status,
                    'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $material->notes,
                    'auto_consume_from_orders' => array_key_exists('auto_consume_from_orders', $validated) ? $validated['auto_consume_from_orders'] : $material->auto_consume_from_orders,
                    'bars_per_bundle' => array_key_exists('bars_per_bundle', $validated)
                        ? ($validated['bars_per_bundle'] !== null && (float) $validated['bars_per_bundle'] > 0 ? (float) $validated['bars_per_bundle'] : null)
                        : $material->bars_per_bundle,
                ];

                if (isset($validated['current_stock'])) {
                    $newStock = (float) $validated['current_stock'];
                    $updateData['current_stock'] = $newStock;
                    $diff = round($newStock - $beforeStock, 3);
                    if (abs($diff) > 0.0001) {
                        $txType = $diff > 0 ? MaterialTransaction::TYPE_IMPORT : MaterialTransaction::TYPE_ADJUST_DECREASE;
                        $customNote = ! empty($validated['import_notes']) ? trim($validated['import_notes']) : (! empty($validated['notes']) ? trim($validated['notes']) : null);
                        $defaultNote = $diff > 0
                            ? "Nhập thêm vật tư (+{$diff} {$updateData['unit']})"
                            : "Điều chỉnh giảm tồn kho ({$diff} {$updateData['unit']})";
                        MaterialTransaction::create([
                            'material_id' => $material->id,
                            'type' => $txType,
                            'quantity' => $diff,
                            'before_stock' => $beforeStock,
                            'after_stock' => $newStock,
                            'unit' => $updateData['unit'],
                            'transaction_date' => now(),
                            'source_type' => $diff > 0 ? 'import_receipt' : 'inventory_audit',
                            'source_id' => ($diff > 0 ? 'PN-' : 'AUDIT-').date('YmdHis'),
                            'created_by' => $user?->id,
                            'creator_name' => $user?->name ?? 'Admin',
                            'notes' => $customNote ?: $defaultNote,
                        ]);
                    }
                }

                if (! empty($validated['code'])) {
                    $newCode = strtoupper(trim($validated['code']));
                    if ($newCode !== $material->code) {
                        $dup = Material::where('code', $newCode)->where('id', '!=', $material->id)->exists();
                        if ($dup) {
                            throw new \Exception("Mã vật tư '{$newCode}' đã được sử dụng bởi vật tư khác.");
                        }
                        $updateData['code'] = $newCode;
                    }
                }

                $material->update($updateData);

                if ($material->frameProfile) {
                    $profileUpdate = [
                        'name' => $updateData['name'],
                    ];
                    if (! empty($updateData['code'])) {
                        $profileUpdate['code'] = $updateData['code'];
                    }
                    if (isset($validated['standard_bar_length_cm'])) {
                        $profileUpdate['standard_bar_length_cm'] = (float) $validated['standard_bar_length_cm'];
                    }
                    $material->frameProfile->update($profileUpdate);
                }
            });

            return $this->apiResponse(true, 'Cập nhật thông tin vật tư thành công', $material->fresh(['frameProfile']));
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi cập nhật: '.$e->getMessage());
        }
    }

    /**
     * Xóa / ngừng hoạt động vật tư an toàn
     */
    public function destroy($id = null): JsonResponse
    {
        $id = $id ?? request()->route('material') ?? request()->route('id');
        try {
            $material = Material::findOrFail($id);

            $hasTx = MaterialTransaction::where('material_id', $id)->exists();
            $hasConsump = MaterialConsumption::where('material_id', $id)->exists();

            DB::transaction(function () use ($material) {
                if ($material->frameProfile) {
                    $material->frameProfile->cutRules()->delete();
                    $material->frameProfile->delete();
                }
                FrameScrap::where('material_id', $material->id)->delete();
                ProductMaterialRule::where('material_id', $material->id)->delete();
                PrecutFrame::where('material_id', $material->id)->delete();
                MaterialTransaction::where('material_id', $material->id)->delete();
                MaterialConsumption::where('material_id', $material->id)->delete();
                $material->delete();
            });

            return $this->apiResponse(true, 'Đã xóa hoàn toàn vật tư khỏi hệ thống.');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi xóa vật tư: '.$e->getMessage());
        }
    }

    /**
     * Nhập kho vật tư thủ công (Yêu cầu 2)
     */
    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'material_id' => 'required|integer|exists:materials,id',
            'quantity' => 'required|numeric|gt:0',
            'unit' => 'nullable|string|max:50',
            'supplier' => 'nullable|string|max:255',
            'reference_code' => 'nullable|string|max:100',
            'unit_price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'creator_name' => 'nullable|string|max:255',
            'transaction_date' => 'nullable|date',
        ]);

        try {
            $transaction = $this->materialService->importStock($validated, $request->user());

            return $this->apiResponse(true, 'Nhập kho vật tư thành công', $transaction);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi nhập kho: '.$e->getMessage());
        }
    }

    /**
     * Xuất kho thủ công (Yêu cầu 3B)
     */
    public function exportManual(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'material_id' => 'required|integer|exists:materials,id',
            'quantity' => 'required|numeric|gt:0',
            'unit' => 'nullable|string|max:50',
            'reason' => 'required|string|min:2|max:255',
            'notes' => 'nullable|string',
            'creator_name' => 'nullable|string|max:255',
            'transaction_date' => 'nullable|date',
        ]);

        try {
            $transaction = $this->materialService->exportManual($validated, $request->user());

            return $this->apiResponse(true, 'Xuất kho thủ công thành công', $transaction);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi xuất kho: '.$e->getMessage());
        }
    }

    /**
     * Đối soát kiểm kê thực tế & Điều chỉnh chênh lệch (Yêu cầu 12)
     */
    public function adjust(Request $request): JsonResponse
    {
        $actualStock = $request->input('actual_stock', $request->input('actual_quantity'));
        $reason = $request->input('reason', $request->input('notes', 'Kiểm kê thực tế'));

        $request->merge([
            'actual_stock' => $actualStock,
            'reason' => $reason,
        ]);

        $validated = $request->validate([
            'material_id' => 'required|integer|exists:materials,id',
            'actual_stock' => 'required|numeric|min:0',
            'reason' => 'required|string|min:2',
            'notes' => 'nullable|string',
        ]);

        try {
            $transaction = $this->materialService->adjustStock(
                (int) $validated['material_id'],
                (float) $validated['actual_stock'],
                $validated['reason'],
                $validated['notes'] ?? null,
                $request->user()
            );

            return $this->apiResponse(true, 'Đối soát và điều chỉnh tồn kho thành công', $transaction);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi điều chỉnh: '.$e->getMessage());
        }
    }

    /**
     * Danh sách khung thành phẩm đã cắt sẵn (Yêu cầu 7)
     */
    public function precutFrames(Request $request): JsonResponse
    {
        try {
            $precuts = PrecutFrame::with(['material:id,code,name,category', 'frameProfile:id,code,name'])
                ->orderBy('current_stock', 'desc')
                ->get();

            return $this->apiResponse(true, 'Tải danh sách khung cắt sẵn thành công', $precuts);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi: '.$e->getMessage());
        }
    }

    /**
     * Thêm / sửa trực tiếp tồn khung cắt sẵn (Yêu cầu 7, 12)
     */
    public function savePrecutFrame(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|integer|exists:precut_frames,id',
            'material_id' => 'required|integer|exists:materials,id',
            'width_cm' => 'required|numeric|gt:0',
            'height_cm' => 'required|numeric|gt:0',
            'current_stock' => 'required|integer|min:0',
            'notes' => 'nullable|string',
        ]);

        try {
            $mat = Material::findOrFail($validated['material_id']);
            $pf = PrecutFrame::updateOrCreate(
                [
                    'material_id' => $mat->id,
                    'width_cm' => $validated['width_cm'],
                    'height_cm' => $validated['height_cm'],
                ],
                [
                    'current_stock' => $validated['current_stock'],
                    'frame_profile_id' => $mat->frameProfile?->id,
                    'notes' => $validated['notes'] ?? null,
                ]
            );

            return $this->apiResponse(true, 'Lưu khung cắt sẵn thành công', $pf->load('material'));
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi lưu khung cắt sẵn: '.$e->getMessage());
        }
    }

    /**
     * Xóa 1 bản ghi khung cắt sẵn
     */
    public function deletePrecutFrame(int $id): JsonResponse
    {
        try {
            $pf = PrecutFrame::findOrFail($id);
            $pf->delete();

            return $this->apiResponse(true, 'Đã xóa khung cắt sẵn thành công.');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi xóa khung cắt sẵn: '.$e->getMessage());
        }
    }

    /**
     * Ghi nhận kết quả cắt thanh nguyên liệu & Xử lý phần dư (Yêu cầu 5, 6)
     */
    public function logCut(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'material_id' => 'required|integer|exists:materials,id',
            'bars_used' => 'required|numeric|gt:0',
            'outputs' => 'required|array|min:1',
            'outputs.*.width_cm' => 'required|numeric|gt:0',
            'outputs.*.height_cm' => 'required|numeric|gt:0',
            'outputs.*.quantity' => 'required|integer|gt:0',
            'scrap_action' => 'required|string|in:discard,store_precut,cut_further',
            'scrap_frame' => 'nullable|array',
            'scrap_frame.width_cm' => 'nullable|numeric|gt:0',
            'scrap_frame.height_cm' => 'nullable|numeric|gt:0',
            'scrap_frame.quantity' => 'nullable|integer|gt:0',
            'creator_name' => 'nullable|string',
        ]);

        try {
            $res = $this->materialService->logCutResult($validated, $request->user());

            return $this->apiResponse(true, 'Ghi nhận kết quả cắt thành công', $res);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi ghi nhận cắt khung: '.$e->getMessage());
        }
    }

    /**
     * Lịch sử giao dịch kho (Yêu cầu 10)
     */
    public function transactions(Request $request): JsonResponse
    {
        try {
            $perPage = $request->integer('per_page', 20);
            $transactions = $this->materialService->getTransactions($request->all(), $perPage);

            return $this->apiResponse(true, 'Tải lịch sử giao dịch thành công', $transactions);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi: '.$e->getMessage());
        }
    }

    /**
     * Thống kê tiêu thụ & Chi tiết tiêu thụ khung KHÔNG có giá (Yêu cầu 8, 9)
     */
    public function stats(Request $request): JsonResponse
    {
        try {
            $range = (string) $request->input('range', '7days');
            $startDate = $request->input('start_date');
            $endDate = $request->input('end_date');

            $stats = $this->materialService->getConsumptionStats($range, $startDate, $endDate);

            return $this->apiResponse(true, 'Tải thống kê tiêu thụ khung thành công', $stats);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi: '.$e->getMessage());
        }
    }

    /**
     * Cấu hình quy cách cắt khung (Yêu cầu 5)
     */
    public function frameRules(Request $request): JsonResponse
    {
        try {
            $profiles = FrameProfile::with(['cutRules.outputs', 'material'])->get();

            return $this->apiResponse(true, 'Tải quy cách cắt khung thành công', $profiles);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi: '.$e->getMessage());
        }
    }

    /**
     * Lưu / cập nhật quy cách cắt khung (Yêu cầu 5, có lựa chọn bỏ đi / cất kho phần thừa)
     */
    public function saveFrameRule(Request $request): JsonResponse
    {
        if ($request->has('name') && ! $request->has('rule_name')) {
            $request->merge(['rule_name' => $request->input('name')]);
        }

        $validated = $request->validate([
            'id' => 'nullable|integer|exists:frame_cut_rules,id',
            'frame_profile_id' => 'required|integer|exists:frame_profiles,id',
            'rule_name' => 'required|string|max:255',
            'bar_length_cm' => 'nullable|numeric|min:10',
            'consumed_length_cm' => 'nullable|numeric|min:0',
            'scrap_length_cm' => 'nullable|numeric|min:0',
            'scrap_action' => 'nullable|string|in:discard,store_precut',
            'priority' => 'nullable|integer',
            'outputs' => 'required|array|min:1',
            'outputs.*.width_cm' => 'required|numeric|gt:0',
            'outputs.*.height_cm' => 'required|numeric|gt:0',
            'outputs.*.quantity' => 'required|integer|gt:0',
        ]);

        try {
            $rule = DB::transaction(function () use ($validated) {
                $barLength = (float) ($validated['bar_length_cm'] ?? 320.0);
                $consumed = (float) ($validated['consumed_length_cm'] ?? 0);
                $scrap = (float) ($validated['scrap_length_cm'] ?? 0);

                if ($consumed <= 0) {
                    $totalNeed = 0;
                    foreach ($validated['outputs'] as $out) {
                        $totalNeed += (2 * ($out['width_cm'] + $out['height_cm']) + 2.0) * $out['quantity'];
                    }
                    $consumed = min($barLength, $totalNeed);
                    $scrap = max(0, $barLength - $consumed);
                }

                $rule = FrameCutRule::updateOrCreate(
                    ['id' => $validated['id'] ?? null],
                    [
                        'frame_profile_id' => $validated['frame_profile_id'],
                        'rule_name' => trim($validated['rule_name']),
                        'bar_length_cm' => $barLength,
                        'consumed_length_cm' => $consumed,
                        'scrap_length_cm' => $scrap,
                        'scrap_action' => $validated['scrap_action'] ?? 'discard',
                        'priority' => (int) ($validated['priority'] ?? 0),
                        'is_active' => true,
                    ]
                );

                $rule->outputs()->delete();
                foreach ($validated['outputs'] as $out) {
                    FrameCutOutput::create([
                        'frame_cut_rule_id' => $rule->id,
                        'width_cm' => (float) $out['width_cm'],
                        'height_cm' => (float) $out['height_cm'],
                        'quantity' => (int) $out['quantity'],
                    ]);
                }

                return $rule->load('outputs');
            });

            return $this->apiResponse(true, 'Lưu quy cách cắt thành công', $rule);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi lưu quy cách: '.$e->getMessage());
        }
    }

    /**
     * Xóa 1 quy cách cắt
     */
    public function deleteFrameRule(int $id): JsonResponse
    {
        try {
            $rule = FrameCutRule::findOrFail($id);
            $rule->outputs()->delete();
            $rule->delete();

            return $this->apiResponse(true, 'Xóa quy cách cắt thành công');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi xóa quy cách: '.$e->getMessage());
        }
    }

    /**
     * Sao chép quy cách cắt khung sang các mã khung khác
     */
    public function copyFrameRules(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_profile_id' => 'required|integer|exists:frame_profiles,id',
            'rule_id' => 'nullable|integer|exists:frame_cut_rules,id',
            'target_profile_ids' => 'required|array|min:1',
            'target_profile_ids.*' => 'required|integer|exists:frame_profiles,id',
        ]);

        try {
            $res = $this->materialService->copyFrameRules($validated, $request->user());

            return $this->apiResponse(true, "Sao chép thành công {$res['copied_count']} quy cách cắt sang {$res['target_profiles_count']} mã khung.", $res);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi sao chép quy cách: '.$e->getMessage());
        }
    }

    /**
     * Danh sách mẩu khung thừa
     */
    public function frameScraps(Request $request): JsonResponse
    {
        try {
            $query = FrameScrap::with(['material', 'order:id,code']);

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('material_id')) {
                $query->where('material_id', $request->material_id);
            }

            $scraps = $query->latest('id')->paginate($request->integer('per_page', 20));

            return $this->apiResponse(true, 'Tải danh sách mẩu thừa thành công', $scraps);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi: '.$e->getMessage());
        }
    }

    /**
     * Cập nhật trạng thái mẩu thừa
     */
    public function updateFrameScrap(Request $request, int $id): JsonResponse
    {
        $scrap = FrameScrap::findOrFail($id);

        $validated = $request->validate([
            'status' => 'required|string|in:available,used,discarded',
            'notes' => 'nullable|string',
        ]);

        $scrap->update($validated);

        return $this->apiResponse(true, 'Cập nhật mẩu thừa thành công', $scrap);
    }

    /**
     * Định mức vật tư sản phẩm (BoM)
     */
    public function productRules(Request $request): JsonResponse
    {
        try {
            $rules = ProductMaterialRule::with(['product:id,code,name', 'material:id,code,name,unit'])->paginate(30);

            return $this->apiResponse(true, 'Tải định mức sản phẩm thành công', $rules);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi: '.$e->getMessage());
        }
    }

    /**
     * Lưu định mức vật tư cho sản phẩm
     */
    public function saveProductRule(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|integer|exists:product_material_rules,id',
            'product_id' => 'required|integer|exists:products,id',
            'material_id' => 'required|integer|exists:materials,id',
            'formula_type' => 'required|string|in:fixed_per_item,area_based,perimeter_based,custom',
            'norm_quantity' => 'required|numeric|gt:0',
            'notes' => 'nullable|string',
        ]);

        try {
            $rule = ProductMaterialRule::updateOrCreate(
                ['id' => $validated['id'] ?? null],
                $validated
            );

            return $this->apiResponse(true, 'Lưu định mức thành công', $rule->load(['product', 'material']));
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi lưu định mức: '.$e->getMessage());
        }
    }

    /**
     * Bắt đầu kỳ tính mới (Reset tiêu thụ)
     */
    /**
     * Bu tru tieu thu Hop T hoi to tu ngay 15-9-2026
     */
    public function syncBoxTConsumption(Request $request): JsonResponse
    {
        try {
            $startDate = (string) $request->input('start_date', '2026-09-15 00:00:00');
            $dryRun = $request->boolean('dry_run', false);
            $service = app(MaterialConsumptionService::class);
            $result = $service->retroactivelyDeductBoxT($startDate, $dryRun);

            return $this->apiResponse(true, 'Bù trừ tiêu thụ Hộp T thành công', $result);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi bù trừ Hộp T: '.$e->getMessage());
        }
    }

    public function resetConsumptionCycle(Request $request): JsonResponse
    {
        try {
            DB::table('material_consumption_cycles')->insert([
                'start_date' => now(),
                'created_by_name' => $request->user()?->name ?? 'Admin',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->apiResponse(true, 'Đã thiết lập mốc thời gian bắt đầu kỳ tính tiêu thụ mới.');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi thiết lập kỳ mới: '.$e->getMessage());
        }
    }

    /**
     * Danh sách nhóm vật tư
     */
    public function categories(Request $request): JsonResponse
    {
        try {
            $categories = MaterialCategory::orderBy('sort_order')->get();

            return $this->apiResponse(true, 'Tải danh mục nhóm vật tư thành công', $categories);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi tải nhóm vật tư: '.$e->getMessage());
        }
    }

    /**
     * Thêm mới / cập nhật nhóm vật tư
     */
    public function saveCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|integer|exists:material_categories,id',
            'code' => 'nullable|string|max:50',
            'name' => 'required|string|max:255',
            'sort_order' => 'nullable|integer',
        ]);

        try {
            $name = trim($validated['name']);
            $code = ! empty($validated['code'])
                ? strtolower(trim($validated['code']))
                : Str::slug($name, '_');

            $cat = MaterialCategory::updateOrCreate(
                ['id' => $validated['id'] ?? null],
                [
                    'code' => $code,
                    'name' => $name,
                    'sort_order' => (int) ($validated['sort_order'] ?? (MaterialCategory::max('sort_order') + 1)),
                ]
            );

            return $this->apiResponse(true, 'Lưu nhóm vật tư thành công', $cat);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi lưu nhóm vật tư: '.$e->getMessage());
        }
    }

    /**
     * Sửa tên nhóm vật tư bằng tay
     */
    public function renameCategory(Request $request, $id = null): JsonResponse
    {
        $id = $id ?? $request->route('id') ?? $request->input('id');

        $validated = $request->validate([
            'id' => 'nullable|integer',
            'code' => 'nullable|string|max:50',
            'old_category' => 'nullable|string|max:50',
            'name' => 'nullable|string|max:255',
            'new_name' => 'nullable|string|max:255',
            'new_category' => 'nullable|string|max:50',
        ]);

        try {
            $cat = null;
            if (! empty($id)) {
                $cat = MaterialCategory::find($id);
            } elseif (! empty($validated['code'])) {
                $cat = MaterialCategory::where('code', $validated['code'])->first();
            } elseif (! empty($validated['old_category'])) {
                $cat = MaterialCategory::where('code', $validated['old_category'])->first();
            }

            $newName = trim($validated['name'] ?? $validated['new_name'] ?? '');
            if (empty($newName) && ! empty($validated['new_category'])) {
                $newName = trim($validated['new_category']);
            }

            if (empty($newName)) {
                return $this->apiResponse(false, 'Tên nhóm vật tư không được để trống');
            }

            $newCode = ! empty($validated['new_category']) ? strtolower(trim($validated['new_category'])) : null;

            if ($cat) {
                $oldCode = $cat->code;
                $updateData = ['name' => $newName];
                if ($newCode && $newCode !== $oldCode) {
                    $updateData['code'] = $newCode;
                    Material::where('category', $oldCode)->update(['category' => $newCode]);
                }
                $cat->update($updateData);
            } else {
                $code = $newCode ?: (! empty($validated['code']) ? $validated['code'] : (! empty($validated['old_category']) ? $validated['old_category'] : Str::slug($newName, '_')));
                $cat = MaterialCategory::create([
                    'code' => $code,
                    'name' => $newName,
                    'sort_order' => (int) (MaterialCategory::max('sort_order') + 1),
                ]);
            }

            return $this->apiResponse(true, 'Cập nhật nhóm vật tư thành công', $cat);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi cập nhật nhóm: '.$e->getMessage());
        }
    }

    /**
     * Thay đổi thứ tự sắp xếp vật tư trong nhóm
     */
    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:materials,id',
        ]);

        try {
            $order = 1;
            foreach ($validated['ids'] as $id) {
                Material::where('id', $id)->update(['sort_order' => $order++]);
            }

            return $this->apiResponse(true, 'Cập nhật thứ tự vật tư thành công');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi cập nhật thứ tự vật tư: '.$e->getMessage());
        }
    }

    /**
     * Thay đổi thứ tự sắp xếp danh mục nhóm vật tư
     */
    public function reorderCategories(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:material_categories,id',
        ]);

        try {
            $order = 1;
            foreach ($validated['ids'] as $id) {
                MaterialCategory::where('id', $id)->update(['sort_order' => $order++]);
            }

            return $this->apiResponse(true, 'Cập nhật thứ tự nhóm vật tư thành công');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi cập nhật thứ tự nhóm: '.$e->getMessage());
        }
    }
}
