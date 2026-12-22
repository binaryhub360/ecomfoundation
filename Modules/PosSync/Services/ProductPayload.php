<?php

namespace Modules\PosSync\Services;

use App\Models\Attribute;
use App\Models\Color;
use App\Models\Product;
use App\Models\Upload;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Turns a store product into the sync payload the POS reads:
 *
 * {
 *   id, name, updated_at, owner: {type, id},
 *   category_id, category_ids[], brand_id, unit_id, unit_name,
 *   unit_price, purchase_price, barcode, weight,
 *   published, approved, description,
 *   taxes: [{tax_id, tax, tax_type}],
 *   variant_product, variation: null | {kind: attribute|color|combination, attribute_id, name, values[]},
 *   variants: [{id, variant, sku, price, qty}],
 *   thumbnail_url, photo_urls[]
 * }
 *
 * Money is a string with 2 decimals; times are ISO-8601 UTC.
 */
class ProductPayload
{
    /** @param Collection<int, Product> $products */
    public function many(Collection $products): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $products = new EloquentCollection($products->all());
        $products->loadMissing(['stocks', 'taxes', 'categories:id', 'unit']);

        $attributeNames = Attribute::pluck('name', 'id');
        $colors = Color::pluck('name', 'code');
        $uploads = $this->uploadUrls($products);

        return $products->map(fn (Product $product) => $this->one($product, $attributeNames, $colors, $uploads))->values()->all();
    }

    public function single(Product $product): array
    {
        return $this->many(new EloquentCollection([$product]))[0];
    }

    private function one(Product $product, $attributeNames, $colors, array $uploads): array
    {
        $choiceOptions = json_decode((string) $product->choice_options, true) ?: [];
        $productColors = json_decode((string) $product->colors, true) ?: [];

        $variation = null;
        if ((int) $product->variant_product === 1) {
            $dimensions = count($choiceOptions) + (count($productColors) > 0 ? 1 : 0);

            if ($dimensions === 1 && count($productColors) > 0) {
                $variation = [
                    'kind' => 'color',
                    'attribute_id' => null,
                    'name' => 'Color',
                    'values' => array_values(array_map(fn ($code) => $colors[$code] ?? $code, $productColors)),
                ];
            } elseif ($dimensions === 1) {
                $option = $choiceOptions[0];
                $variation = [
                    'kind' => 'attribute',
                    'attribute_id' => (int) $option['attribute_id'],
                    'name' => (string) ($attributeNames[(int) $option['attribute_id']] ?? 'Variant'),
                    'values' => array_values((array) $option['values']),
                ];
            } else {
                $names = [];
                if (count($productColors) > 0) {
                    $names[] = 'Color';
                }
                foreach ($choiceOptions as $option) {
                    $names[] = (string) ($attributeNames[(int) $option['attribute_id']] ?? 'Variant');
                }
                $variation = [
                    'kind' => 'combination',
                    'attribute_id' => null,
                    'name' => implode(' / ', $names),
                    'values' => $product->stocks->pluck('variant')->values()->all(),
                ];
            }
        }

        $photoIds = array_filter(explode(',', (string) $product->getRawOriginal('photos')));
        $thumbnailId = $product->getRawOriginal('thumbnail_img') ?: ($photoIds[0] ?? null);
        $owner = $product->added_by === 'admin' ? 'admin' : 'seller';

        return [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'updated_at' => $this->time($product->updated_at ?? $product->created_at),
            'owner' => ['type' => $owner, 'id' => (int) $product->user_id],
            'category_id' => $product->category_id ? (int) $product->category_id : null,
            'category_ids' => $product->categories->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'brand_id' => $product->brand_id ? (int) $product->brand_id : null,
            'unit_id' => $product->getRawOriginal('unit') ? (int) $product->getRawOriginal('unit') : null,
            'unit_name' => optional($product->getRelation('unit'))->name,
            'unit_price' => $this->money($product->unit_price),
            'purchase_price' => $product->purchase_price === null ? null : $this->money($product->purchase_price),
            'barcode' => $product->barcode,
            'weight' => $this->money($product->weight),
            'published' => (bool) $product->published,
            'approved' => (bool) $product->approved,
            'description' => $product->description,
            'taxes' => $product->taxes->map(fn ($tax) => [
                'tax_id' => (int) $tax->tax_id,
                'tax' => $this->money($tax->tax),
                'tax_type' => (string) $tax->tax_type,
            ])->values()->all(),
            'variant_product' => (int) $product->variant_product === 1,
            'variation' => $variation,
            'variants' => $product->stocks->sortBy('id')->map(fn ($stock) => [
                'id' => (int) $stock->id,
                'variant' => (string) $stock->variant,
                'sku' => $stock->sku !== null && trim($stock->sku) !== '' ? (string) $stock->sku : null,
                'price' => $this->money($stock->price),
                'qty' => (int) $stock->qty,
            ])->values()->all(),
            'thumbnail_url' => $thumbnailId ? ($uploads[(int) $thumbnailId] ?? null) : null,
            'photo_urls' => array_values(array_filter(array_map(fn ($id) => $uploads[(int) $id] ?? null, $photoIds))),
        ];
    }

    /** Public URLs of every image the products reference, in one query. */
    private function uploadUrls(Collection $products): array
    {
        $ids = [];
        foreach ($products as $product) {
            foreach (array_filter(explode(',', (string) $product->getRawOriginal('photos'))) as $id) {
                $ids[] = (int) $id;
            }
            if ($product->getRawOriginal('thumbnail_img')) {
                $ids[] = (int) $product->getRawOriginal('thumbnail_img');
            }
        }

        if ($ids === []) {
            return [];
        }

        return Upload::whereIn('id', array_unique($ids))->get()
            ->mapWithKeys(fn ($upload) => [(int) $upload->id => $upload->external_link ?: my_asset($upload->file_name)])
            ->all();
    }

    public function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    public function time($value): ?string
    {
        return $value ? $value->copy()->utc()->toIso8601ZuluString() : null;
    }
}
