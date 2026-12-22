<?php

namespace Modules\PosSync\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Color;
use App\Models\Tax;
use App\Models\Unit;
use Modules\PosSync\Services\SyncResponse;

/**
 * GET /api/sync/v1/reference
 *
 * The store is the master of categories, brands, units, taxes, attributes
 * and colors: every POS business pulls them from here. They are global (not
 * owned by a seller), so every client gets the same lists.
 */
class ReferenceController extends Controller
{
    public function __invoke()
    {
        $time = fn ($value) => $value ? $value->copy()->utc()->toIso8601ZuluString() : null;

        $values = AttributeValue::orderBy('id')->get(['id', 'attribute_id', 'value'])->groupBy('attribute_id');

        return SyncResponse::ok([
            'categories' => Category::orderBy('level')->orderBy('id')->get(['id', 'parent_id', 'level', 'name', 'slug', 'updated_at'])
                ->map(fn ($c) => [
                    'id' => (int) $c->id,
                    'parent_id' => (int) $c->parent_id ?: null,
                    'level' => (int) $c->level,
                    'name' => (string) $c->name,
                    'slug' => $c->slug,
                    'updated_at' => $time($c->updated_at),
                ])->values(),
            'brands' => Brand::orderBy('id')->get(['id', 'name', 'updated_at'])
                ->map(fn ($b) => ['id' => (int) $b->id, 'name' => (string) $b->name, 'updated_at' => $time($b->updated_at)])->values(),
            'units' => Unit::orderBy('id')->get(['id', 'name'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->name])->values(),
            'taxes' => Tax::orderBy('id')->get(['id', 'name', 'tax_status'])
                ->map(fn ($t) => ['id' => (int) $t->id, 'name' => (string) $t->name, 'active' => (bool) $t->tax_status])->values(),
            'attributes' => Attribute::orderBy('id')->get(['id', 'name'])
                ->map(fn ($a) => [
                    'id' => (int) $a->id,
                    'name' => (string) $a->name,
                    'values' => ($values[$a->id] ?? collect())->pluck('value')->values(),
                ])->values(),
            'colors' => Color::orderBy('id')->get(['id', 'name', 'code'])
                ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name, 'code' => (string) $c->code])->values(),
        ]);
    }
}
