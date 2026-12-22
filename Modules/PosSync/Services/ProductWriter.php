<?php

namespace Modules\PosSync\Services;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\ProductTax;
use App\Models\ProductTranslation;
use App\Models\Tax;
use App\Models\Unit;
use App\Models\Upload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates or updates store products from POS sync items (PUT /products).
 *
 * Item:
 * {
 *   ref,                      client reference, echoed back
 *   ecom_id?,                 store product id when already linked
 *   name, unit_price, purchase_price?, barcode?, weight?,
 *   category_id, brand_id?, unit_id?,          store ids
 *   tax?: {tax_id, rate}                        percent tax, or null for none
 *   description?, image_url?, published?        used when the product is CREATED only
 *   variation?: null | {kind: attribute|color|combination, name, attribute_id?}
 *   variants: [{sku, price, value?, variant?, initial_qty?}]
 * }
 *
 * Rules:
 * - Only products of the client's owner can be touched (SyncScope).
 * - Variants are matched by SKU and updated in place (never delete-and-recreate).
 * - A SKU used by another product of the store is refused (sku_conflict).
 * - Without ecom_id, an existing product of the owner with one of the SKUs is
 *   linked instead of creating a duplicate.
 * - Stock quantity is only set when a variant row is created (initial_qty);
 *   later stock changes come from the stock sync.
 * - Description, photos and "published" belong to the store after creation.
 * - New products are approved (decision N4: vendor products from POS are auto-approved).
 */
class ProductWriter
{
    private ?array $colorsByName = null;

    public function __construct(private SyncScope $scope, private ProductPayload $payload)
    {
    }

    /** @return array{ref: mixed, ok: bool, ...} */
    public function upsert(array $item): array
    {
        $ref = $item['ref'] ?? null;

        try {
            $error = $this->validate($item);
            if ($error) {
                return ['ref' => $ref, 'ok' => false, 'error' => $error];
            }

            return DB::transaction(function () use ($item, $ref) {
                [$product, $error] = $this->resolveProduct($item);
                if ($error) {
                    return ['ref' => $ref, 'ok' => false, 'error' => $error];
                }

                $conflict = $this->skuConflict($item, $product);
                if ($conflict) {
                    return ['ref' => $ref, 'ok' => false, 'error' => $conflict];
                }

                $created = $product === null;
                $product = $created ? $this->create($item) : $this->update($product, $item);
                $this->writeTaxes($product, $item['tax'] ?? null);
                $variants = $this->writeVariants($product, $item, $created);

                return [
                    'ref' => $ref,
                    'ok' => true,
                    'created' => $created,
                    'ecom_id' => (int) $product->id,
                    'variants' => $variants,
                    'product' => $this->payload->single($product->fresh()),
                ];
            });
        } catch (Throwable $e) {
            report($e);

            return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'write_failed', 'message' => Str::limit($e->getMessage(), 300)]];
        }
    }

    private function validate(array $item): ?array
    {
        $fail = fn (string $code, string $message) => ['code' => $code, 'message' => $message];

        if (trim((string) ($item['name'] ?? '')) === '') {
            return $fail('invalid', 'name is required');
        }
        if (!isset($item['unit_price']) || !is_numeric($item['unit_price']) || $item['unit_price'] < 0) {
            return $fail('invalid', 'unit_price must be a number >= 0');
        }
        if (empty($item['category_id']) || !Category::whereKey($item['category_id'])->exists()) {
            return $fail('unknown_category', 'category_id is not a store category');
        }
        if (!empty($item['brand_id']) && !Brand::whereKey($item['brand_id'])->exists()) {
            return $fail('unknown_brand', 'brand_id is not a store brand');
        }
        if (!empty($item['unit_id']) && !Unit::whereKey($item['unit_id'])->exists()) {
            return $fail('unknown_unit', 'unit_id is not a store unit');
        }
        if (!empty($item['tax']) && (!isset($item['tax']['tax_id']) || !Tax::whereKey($item['tax']['tax_id'])->exists() || !is_numeric($item['tax']['rate'] ?? null))) {
            return $fail('unknown_tax', 'tax.tax_id is not a store tax or tax.rate is missing');
        }

        $variants = $item['variants'] ?? [];
        if (!is_array($variants) || count($variants) === 0) {
            return $fail('invalid', 'at least one variant is required');
        }

        $variation = $item['variation'] ?? null;
        if ($variation === null && count($variants) !== 1) {
            return $fail('invalid', 'a product without variation must have exactly one variant');
        }
        if ($variation !== null && !in_array($variation['kind'] ?? null, ['attribute', 'color', 'combination'], true)) {
            return $fail('invalid', 'variation.kind must be attribute, color or combination');
        }

        $skus = [];
        foreach ($variants as $variant) {
            $sku = trim((string) ($variant['sku'] ?? ''));
            if ($sku === '') {
                return $fail('missing_sku', 'every variant needs a SKU');
            }
            if (isset($skus[$sku])) {
                return $fail('duplicate_sku', "SKU {$sku} appears twice in the item");
            }
            $skus[$sku] = true;
            if (!isset($variant['price']) || !is_numeric($variant['price']) || $variant['price'] < 0) {
                return $fail('invalid', "variant {$sku}: price must be a number >= 0");
            }
            if ($variation !== null && $variation['kind'] !== 'combination' && trim((string) ($variant['value'] ?? '')) === '') {
                return $fail('invalid', "variant {$sku}: value is required");
            }
            if ($variation !== null && $variation['kind'] === 'combination' && trim((string) ($variant['variant'] ?? $variant['value'] ?? '')) === '') {
                return $fail('invalid', "variant {$sku}: variant is required");
            }
        }

        if ($variation !== null && $variation['kind'] === 'color') {
            foreach ($variants as $variant) {
                if (!$this->colorCode((string) $variant['value'])) {
                    return $fail('unknown_color', "color '{$variant['value']}' is not a store color");
                }
            }
        }

        if ($variation !== null && $variation['kind'] === 'attribute' && !$this->scope->isAdmin() && !$this->findAttribute($variation)) {
            return $fail('unknown_attribute', "attribute '" . ($variation['name'] ?? '') . "' does not exist in the store; ask the store admin to create it");
        }

        return null;
    }

    /** @return array{0: ?Product, 1: ?array} */
    private function resolveProduct(array $item): array
    {
        if (!empty($item['ecom_id'])) {
            $product = $this->scope->products()->lockForUpdate()->find($item['ecom_id']);

            return $product
                ? [$product, null]
                : [null, ['code' => 'not_found', 'message' => 'product does not exist or belongs to another owner']];
        }

        // Not linked yet: re-use an existing product of the owner that has one of the SKUs.
        $skus = collect($item['variants'])->pluck('sku')->map(fn ($s) => trim((string) $s))->all();
        $ids = ProductStock::whereIn('sku', $skus)->pluck('product_id')->unique();
        $owned = $this->scope->products()->whereIn('products.id', $ids)->lockForUpdate()->get();

        if ($owned->count() > 1) {
            return [null, ['code' => 'sku_conflict', 'message' => 'the SKUs belong to more than one store product']];
        }

        return [$owned->first(), null];
    }

    private function skuConflict(array $item, ?Product $product): ?array
    {
        $skus = collect($item['variants'])->pluck('sku')->map(fn ($s) => trim((string) $s))->all();
        $query = ProductStock::whereIn('sku', $skus);
        if ($product) {
            $query->where('product_id', '!=', $product->id);
        }

        $taken = $query->first(['sku', 'product_id']);

        return $taken
            ? ['code' => 'sku_conflict', 'message' => "SKU {$taken->sku} is already used by store product #{$taken->product_id}"]
            : null;
    }

    private function create(array $item): Product
    {
        $owner = $this->scope->owner();
        $name = trim((string) $item['name']);
        $variable = !empty($item['variation']);

        $product = new Product();
        $product->forceFill([
            'name' => Str::limit($name, 200, ''),
            'added_by' => $this->scope->isAdmin() ? 'admin' : 'seller',
            'user_id' => $owner->id,
            'category_id' => (int) $item['category_id'],
            'brand_id' => $item['brand_id'] ?? null,
            'unit' => $item['unit_id'] ?? null,
            'unit_price' => $this->minPrice($item),
            'purchase_price' => $item['purchase_price'] ?? null,
            'barcode' => $item['barcode'] ?? null,
            'weight' => (float) ($item['weight'] ?? 0),
            'description' => $item['description'] ?? null,
            'slug' => $this->uniqueSlug($name),
            'published' => array_key_exists('published', $item) ? (int) (bool) $item['published'] : 1,
            'approved' => 1,
            'draft' => 0,
            'variant_product' => $variable ? 1 : 0,
            'attributes' => '[]',
            'choice_options' => '[]',
            'colors' => '[]',
            'current_stock' => 0,
            'min_qty' => 1,
            'discount' => 0,
            'discount_type' => 'amount',
            'shipping_type' => 'flat_rate',
            'shipping_cost' => 0,
            'tags' => '',
            'meta_title' => Str::limit($name, 200, ''),
            'meta_description' => !empty($item['description']) ? Str::limit(strip_tags((string) $item['description']), 500) : null,
        ]);

        if (!empty($item['image_url'])) {
            $uploadId = $this->imageUpload((string) $item['image_url'], (int) $owner->id);
            if ($uploadId) {
                $product->thumbnail_img = $uploadId;
                $product->photos = (string) $uploadId;
                $product->meta_img = $uploadId;
            }
        }

        $product->save();
        $product->categories()->sync([(int) $item['category_id']]);

        ProductTranslation::create([
            'product_id' => $product->id,
            'lang' => env('DEFAULT_LANGUAGE', 'en'),
            'name' => $product->name,
            'unit' => optional(Unit::find($item['unit_id'] ?? null))->name,
            'description' => $product->description,
        ]);

        return $product;
    }

    private function update(Product $product, array $item): Product
    {
        $name = Str::limit(trim((string) $item['name']), 200, '');

        $product->forceFill([
            'name' => $name,
            'category_id' => (int) $item['category_id'],
            'brand_id' => $item['brand_id'] ?? null,
            'unit' => $item['unit_id'] ?? null,
            'unit_price' => $this->minPrice($item),
            'purchase_price' => $item['purchase_price'] ?? $product->purchase_price,
            'weight' => (float) ($item['weight'] ?? $product->weight),
            'variant_product' => !empty($item['variation']) ? 1 : 0,
        ]);
        if (array_key_exists('barcode', $item)) {
            $product->barcode = $item['barcode'];
        }
        $product->save();

        // Keep extra store categories, make sure the main one is attached.
        $product->categories()->syncWithoutDetaching([(int) $item['category_id']]);

        $translation = ProductTranslation::firstOrNew(['product_id' => $product->id, 'lang' => env('DEFAULT_LANGUAGE', 'en')]);
        $translation->name = $name;
        $translation->unit = optional(Unit::find($item['unit_id'] ?? null))->name;
        if (!$translation->exists) {
            $translation->description = $product->description;
        }
        $translation->save();

        return $product;
    }

    private function writeTaxes(Product $product, ?array $tax): void
    {
        $current = $product->taxes()->get(['tax_id', 'tax', 'tax_type'])
            ->map(fn ($t) => [(int) $t->tax_id, number_format((float) $t->tax, 2, '.', ''), $t->tax_type])->values()->all();
        $wanted = $tax ? [[(int) $tax['tax_id'], number_format((float) $tax['rate'], 2, '.', ''), 'percent']] : [];

        if ($current == $wanted) {
            return;
        }

        $product->taxes()->delete();
        foreach ($wanted as [$taxId, $rate, $type]) {
            $row = new ProductTax();
            $row->product_id = $product->id;
            $row->tax_id = $taxId;
            $row->tax = $rate;
            $row->tax_type = $type;
            $row->save();
        }
    }

    /** @return array<int, array{sku: string, stock_id: int, variant: string}> */
    private function writeVariants(Product $product, array $item, bool $created): array
    {
        $variation = $item['variation'] ?? null;
        $existing = $product->stocks()->get();
        $kept = [];
        $out = [];
        $values = [];

        foreach ($item['variants'] as $variant) {
            $sku = trim((string) $variant['sku']);
            $label = $this->variantString($variation, $variant);

            $stock = $existing->firstWhere('sku', $sku)
                ?? ($label !== '' ? $existing->first(fn ($s) => $s->variant === $label && !in_array($s->id, $kept, true)) : null)
                ?? ($variation === null ? $existing->first(fn ($s) => !in_array($s->id, $kept, true)) : null);

            if (!$stock) {
                $stock = new ProductStock();
                $stock->product_id = $product->id;
                $stock->qty = max(0, (int) ($variant['initial_qty'] ?? 0));
            }

            $stock->variant = $label;
            $stock->sku = $sku;
            $stock->price = (float) $variant['price'];
            $stock->save();

            $kept[] = $stock->id;
            $values[] = $variant['value'] ?? $label;
            $out[] = ['sku' => $sku, 'stock_id' => (int) $stock->id, 'variant' => $label];
        }

        // Variants removed in the POS: drop their rows (their SKUs are no longer sold here).
        $product->stocks()->whereNotIn('id', $kept)->delete();

        $this->writeVariationDefinition($product, $variation, $values);

        if ($created) {
            $product->current_stock = (int) $product->stocks()->sum('qty');
            $product->save();
        }

        return $out;
    }

    /** choice_options / attributes / colors for single-dimension variations. */
    private function writeVariationDefinition(Product $product, ?array $variation, array $values): void
    {
        if ($variation === null) {
            $product->forceFill(['attributes' => '[]', 'choice_options' => '[]', 'colors' => '[]'])->save();

            return;
        }

        if ($variation['kind'] === 'combination') {
            return; // multi-dimension store product: its option definition stays as the store has it
        }

        if ($variation['kind'] === 'color') {
            $codes = array_values(array_unique(array_map(fn ($name) => $this->colorCode((string) $name), $values)));
            $product->forceFill(['attributes' => '[]', 'choice_options' => '[]', 'colors' => json_encode($codes)])->save();

            return;
        }

        $attribute = $this->findAttribute($variation);
        if (!$attribute) {
            // Only reached for the admin (sellers are refused in validate()).
            $attribute = new Attribute();
            $attribute->name = (string) $variation['name'];
            $attribute->save();
        }

        foreach ($values as $value) {
            if (!AttributeValue::where('attribute_id', $attribute->id)->where('value', $value)->exists()) {
                $row = new AttributeValue();
                $row->attribute_id = $attribute->id;
                $row->value = $value;
                $row->save();
            }
        }

        $product->forceFill([
            'attributes' => json_encode([(string) $attribute->id]),
            'choice_options' => json_encode([['attribute_id' => (string) $attribute->id, 'values' => array_values($values)]], JSON_UNESCAPED_UNICODE),
            'colors' => '[]',
        ])->save();
    }

    /** Store variant string, built like ProductUtility::get_combination_string. */
    private function variantString(?array $variation, array $variant): string
    {
        if ($variation === null) {
            return '';
        }
        if ($variation['kind'] === 'combination') {
            return str_replace(' ', '', (string) ($variant['variant'] ?? $variant['value']));
        }
        if ($variation['kind'] === 'color') {
            $code = $this->colorCode((string) $variant['value']);

            return (string) (Color::where('code', $code)->value('name') ?? $variant['value']);
        }

        return str_replace(' ', '', (string) $variant['value']);
    }

    private function findAttribute(array $variation): ?Attribute
    {
        if (!empty($variation['attribute_id'])) {
            $attribute = Attribute::find($variation['attribute_id']);
            if ($attribute) {
                return $attribute;
            }
        }

        return Attribute::whereRaw('LOWER(name) = ?', [Str::lower(trim((string) ($variation['name'] ?? '')))])->first();
    }

    private function colorCode(string $name): ?string
    {
        if ($this->colorsByName === null) {
            $this->colorsByName = Color::get(['name', 'code'])
                ->mapWithKeys(fn ($c) => [Str::lower(trim((string) $c->name)) => $c->code])->all();
        }

        return $this->colorsByName[Str::lower(trim($name))] ?? null;
    }

    private function minPrice(array $item): float
    {
        return (float) collect($item['variants'])->min(fn ($v) => (float) $v['price']);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'product';
        $slug = $base;
        $i = 1;
        while (Product::where('slug', $slug)->exists()) {
            $slug = $base . '-' . (++$i);
        }

        return $slug;
    }

    /** Register a POS image URL as a store upload (served from the POS, not copied). */
    private function imageUpload(string $url, int $userId): ?int
    {
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $extension = Str::lower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            return null;
        }

        $upload = new Upload();
        $upload->file_original_name = Str::limit(pathinfo($path, PATHINFO_FILENAME), 200, '');
        $upload->file_name = null;
        $upload->extension = $extension;
        $upload->type = 'image';
        $upload->user_id = $userId;
        $upload->external_link = Str::limit($url, 500, '');
        $upload->save();

        return (int) $upload->id;
    }
}
