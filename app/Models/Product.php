<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_category_id',
        'face_type_id',
        'frame_group_id',
        'frame_type_id',
        'code',
        'name',
        'width_cm',
        'height_cm',
        'price',
        'quantity',
        'display_sizes',
        'extra_image_price',
        'color_name',
        'orientation',
        'description',
        'size_summary',
        'image',
        'is_active',
    ];

    protected $casts = [
        'width_cm' => 'integer',
        'height_cm' => 'integer',
        'price' => 'integer',
        'quantity' => 'integer',
        'display_sizes' => 'array',
        'extra_image_price' => 'integer',
        'is_active' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function faceType(): BelongsTo
    {
        return $this->belongsTo(FaceType::class, 'face_type_id');
    }

    public function frameGroup(): BelongsTo
    {
        return $this->belongsTo(FrameGroup::class, 'frame_group_id');
    }

    public function frameType(): BelongsTo
    {
        return $this->belongsTo(FrameType::class, 'frame_type_id');
    }

    public function resolveDisplaySizes(): array
    {
        $sizes = collect($this->display_sizes)
            ->map(function ($size) {
                if (! is_array($size)) {
                    return null;
                }

                $width = (int) ($size['width_cm'] ?? 0);
                $height = (int) ($size['height_cm'] ?? 0);
                $quantity = (int) ($size['quantity'] ?? 0);
                $extraImagePrice = isset($size['extra_image_price']) && $size['extra_image_price'] !== ''
                    ? (int) $size['extra_image_price']
                    : null;

                if ($width < 1 || $height < 1 || $quantity < 1) {
                    return null;
                }

                return [
                    'width_cm' => $width,
                    'height_cm' => $height,
                    'quantity' => $quantity,
                    'extra_image_price' => $extraImagePrice,
                ];
            })
            ->filter()
            ->values();

        if ($sizes->isEmpty() && $this->width_cm && $this->height_cm && $this->quantity) {
            $sizes = collect([[
                'width_cm' => (int) $this->width_cm,
                'height_cm' => (int) $this->height_cm,
                'quantity' => (int) $this->quantity,
                'extra_image_price' => $this->extra_image_price,
            ]]);
        }

        return $sizes->all();
    }

    public function totalIncludedQuantity(): int
    {
        return collect($this->resolveDisplaySizes())
            ->sum(fn (array $size) => (int) ($size['quantity'] ?? 0));
    }

    public function buildSizeSummary(): string
    {
        if ($this->size_summary) {
            return $this->size_summary;
        }

        return collect($this->resolveDisplaySizes())
            ->map(function (array $size) {
                if ($this->product_category_id === 6 && (int) ($size['quantity'] ?? 1) > 1) {
                    return "{$size['width_cm']}x{$size['height_cm']} {$size['quantity']} TỜ";
                }

                if ($size['quantity'] === 1) {
                    return "{$size['width_cm']}x{$size['height_cm']}";
                }

                return "{$size['quantity']} ảnh {$size['width_cm']}x{$size['height_cm']}";
            })
            ->implode(', ');
    }

    public function scopeKeywords($query, ?string $keywords): mixed
    {
        if (! empty($keywords)) {
            return $query->where(function ($builder) use ($keywords) {
                $builder->where('code', 'LIKE', "%{$keywords}%")
                    ->orWhere('name', 'LIKE', "%{$keywords}%");
            });
        }

        return $query;
    }

    public function scopeActive($query, ?bool $isActive): mixed
    {
        if ($isActive === null) {
            return $query;
        }

        return $query->where('is_active', $isActive);
    }
    public function materialRules(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductMaterialRule::class, 'product_id');
    }

    /**
     * "Ảnh gỗ lụa 13x18" + "13×18" → "Ảnh gỗ lụa 13x18": append " - <size>" only when the
     * name does not already carry that size (x / X / * / × and spaces count as equal).
     */
    public function nameWithSize(?string $sizeText): string
    {
        $name = trim((string) $this->name);
        $sizeText = trim((string) $sizeText);
        if ($sizeText === '') {
            return trim($name, ' -');
        }
        $norm = fn (string $v): string => mb_strtolower((string) preg_replace(['/\s+/u', '/[xX*×]/u'], ['', 'x'], $v));
        if ($name !== '' && str_contains($norm($name), $norm($sizeText))) {
            return trim($name, ' -');
        }

        return trim($name.' - '.$sizeText, ' -');
    }
}
