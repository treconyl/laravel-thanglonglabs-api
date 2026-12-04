<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductMaterialRule extends Model
{
    use HasFactory;

    protected $table = 'product_material_rules';

    protected $fillable = [
        'product_id',
        'material_id',
        'formula_type',
        'norm_quantity',
        'notes',
    ];

    protected $casts = [
        'norm_quantity' => 'decimal:4',
    ];

    public const FORMULA_FIXED = 'fixed_per_item';
    public const FORMULA_AREA = 'area_based';
    public const FORMULA_PERIMETER = 'perimeter_based';
    public const FORMULA_CUSTOM = 'custom';

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }
}
