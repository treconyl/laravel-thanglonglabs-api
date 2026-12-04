<?php

namespace App\Services\ProductCatalog;

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\Xlsx\SimpleXlsxWorkbook;
use Illuminate\Database\Eloquent\Collection;

class ExportProductWorkbookService
{
    public function __construct(
        private readonly SimpleXlsxWorkbook $xlsxWorkbook
    ) {}

    public function createTemplateFile(): string
    {
        $path = $this->makeTemporaryPath('products-import-template');

        $this->xlsxWorkbook->write([
            ['name' => 'products', 'rows' => $this->productRows(new Collection)],
            ['name' => 'product_categories', 'rows' => $this->categoryRows(ProductCategory::query()->orderBy('code')->get())],
            ['name' => 'lookup', 'rows' => $this->lookupRows(
                FaceType::query()->orderBy('code')->get(),
                FrameGroup::query()->orderBy('code')->get(),
                FrameType::query()->orderBy('code')->get(),
            )],
        ], $path);

        return $path;
    }

    public function createExportFile(Collection $products): string
    {
        $path = $this->makeTemporaryPath('products-export');

        $this->xlsxWorkbook->write([
            ['name' => 'products', 'rows' => $this->productRows($products)],
            ['name' => 'product_categories', 'rows' => $this->categoryRows(ProductCategory::query()->orderBy('code')->get())],
            ['name' => 'lookup', 'rows' => $this->lookupRows(
                FaceType::query()->orderBy('code')->get(),
                FrameGroup::query()->orderBy('code')->get(),
                FrameType::query()->orderBy('code')->get(),
            )],
        ], $path);

        return $path;
    }

    /**
     * @return array<int, array<int, bool|float|int|string|null>>
     */
    private function productRows(Collection $products): array
    {
        $rows = [[
            'code',
            'name',
            'category_code',
            'width_cm',
            'height_cm',
            'face_type_code',
            'frame_group_code',
            'frame_type_code',
            'price',
            'quantity',
            'display_sizes',
            'extra_image_price',
            'color_name',
            'size_summary',
            'orientation',
            'description',
            'is_active',
        ]];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $rows[] = [
                $product->code,
                $product->name,
                $product->category?->code,
                $product->width_cm,
                $product->height_cm,
                $product->faceType?->code,
                $product->frameGroup?->code,
                $product->frameType?->code,
                $product->price,
                $product->quantity,
                $this->stringifyDisplaySizes($product->display_sizes, $product->width_cm, $product->height_cm, $product->quantity),
                $product->extra_image_price,
                $product->color_name,
                $product->size_summary,
                $product->orientation,
                $product->description,
                $product->is_active ? 1 : 0,
            ];
        }

        return $rows;
    }

    private function stringifyDisplaySizes(mixed $displaySizes, mixed $width, mixed $height, mixed $quantity): ?string
    {
        $sizes = collect(is_array($displaySizes) ? $displaySizes : [])
            ->filter(fn ($size) => is_array($size))
            ->map(function (array $size) {
                $w = (int) ($size['width_cm'] ?? 0);
                $h = (int) ($size['height_cm'] ?? 0);
                $q = (int) ($size['quantity'] ?? 0);

                if ($w < 1 || $h < 1 || $q < 1) {
                    return null;
                }

                return "{$q}@{$w}x{$h}";
            })
            ->filter()
            ->values();

        if ($sizes->isEmpty() && $width && $height && $quantity) {
            $sizes = collect(["{$quantity}@{$width}x{$height}"]);
        }

        return $sizes->implode('; ');
    }

    /**
     * @return array<int, array<int, bool|float|int|string|null>>
     */
    private function categoryRows(Collection $categories): array
    {
        $rows = [['code', 'name']];

        foreach ($categories as $category) {
            if (! $category instanceof ProductCategory) {
                continue;
            }

            $rows[] = [$category->code, $category->name];
        }

        return $rows;
    }

    /**
     * @return array<int, array<int, bool|float|int|string|null>>
     */
    private function lookupRows(Collection $faceTypes, Collection $frameGroups, Collection $frameTypes): array
    {
        $rows = [[
            'face_type_code',
            'face_type_name',
            null,
            'frame_group_code',
            'frame_group_name',
            null,
            'frame_type_code',
            'frame_type_name',
        ]];

        $max = max($faceTypes->count(), $frameGroups->count(), $frameTypes->count());
        for ($index = 0; $index < $max; $index++) {
            /** @var FaceType|null $faceType */
            $faceType = $faceTypes->get($index);
            /** @var FrameGroup|null $frameGroup */
            $frameGroup = $frameGroups->get($index);
            /** @var FrameType|null $frameType */
            $frameType = $frameTypes->get($index);

            $rows[] = [
                $faceType?->code,
                $faceType?->name,
                null,
                $frameGroup?->code,
                $frameGroup?->name,
                null,
                $frameType?->code,
                $frameType?->name,
            ];
        }

        return $rows;
    }

    private function makeTemporaryPath(string $prefix): string
    {
        $basePath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);

        return $basePath.'/'.$prefix.'-'.uniqid('', true).'.xlsx';
    }
}
