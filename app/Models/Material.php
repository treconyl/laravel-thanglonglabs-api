<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Material extends Model
{
    use HasFactory;

    public const CATEGORY_ALUMINUM_FRAME = 'khung_al';

    public const CATEGORY_PLASTIC_FRAME = 'plastic_frame';

    protected $table = 'materials';

    protected $fillable = [
        'code',
        'name',
        'category',
        'unit',
        'min_stock',
        'alert_threshold',
        'current_stock',
        'bars_per_bundle',
        'cost_price',
        'status',
        'sort_order',
        'auto_consume_from_orders',
        'track_inventory',
        'notes',
    ];

    protected $casts = [
        'min_stock' => 'float',
        'alert_threshold' => 'float',
        'current_stock' => 'float',
        'bars_per_bundle' => 'float',
        'cost_price' => 'float',
        'sort_order' => 'integer',
        'auto_consume_from_orders' => 'boolean',
        'track_inventory' => 'boolean',
    ];

    public static function categories(): array
    {
        try {
            $cats = MaterialCategory::orderBy('sort_order')->get();
            if ($cats->isNotEmpty()) {
                $result = [];
                foreach ($cats as $cat) {
                    $result[$cat->code] = $cat->name;
                }

                return $result;
            }
        } catch (\Throwable $e) {
            // fallback
        }

        return [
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

    public function transactions(): HasMany
    {
        return $this->hasMany(MaterialTransaction::class, 'material_id')->latest();
    }

    public function precutFrames(): HasMany
    {
        return $this->hasMany(PrecutFrame::class, 'material_id');
    }

    public function frameProfile(): HasOne
    {
        return $this->hasOne(FrameProfile::class, 'material_id');
    }

    public function productRules(): HasMany
    {
        return $this->hasMany(ProductMaterialRule::class, 'material_id');
    }

    public function getStockStatusAttribute(): string
    {
        $current = (float) $this->current_stock;
        $min = (float) $this->min_stock;
        $alert = (float) ($this->alert_threshold > 0 ? $this->alert_threshold : $min);

        if ($current <= 0) {
            return 'out_of_stock';
        }

        if ($alert > 0 && $current <= $alert) {
            return 'low_stock';
        }

        return 'in_stock';
    }

    public function getStockStatusLabelAttribute(): string
    {
        return match ($this->stock_status) {
            'out_of_stock' => 'Hết hàng',
            'low_stock' => 'Sắp hết',
            default => 'Đủ tồn',
        };
    }
}
