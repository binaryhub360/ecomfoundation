<?php

namespace App\Console\Commands;

use App\Models\Attribute;
use App\Models\AttributeCategory;
use App\Models\AttributeTranslation;
use App\Models\AttributeValue;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\CategoryTranslation;
use App\Models\Color;
use App\Models\Currency;
use App\Models\FlashDeal;
use App\Models\FlashDealProduct;
use App\Models\FlashDealTranslation;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\ProductTranslation;
use App\Models\Shop;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Seeds (or removes) clearly marked demo marketplace data: categories,
 * attributes, vendor shops, products with variants, a flash deal, generated
 * images and, on request, homepage content.
 *
 * It only ever adds records. Existing categories and attributes are reused by
 * name, nothing real is updated or deleted, and running it twice changes nothing.
 * Demo records are recognisable by:
 *   - vendor emails  *@demo-marketplace.example.com
 *   - stock SKUs     DEMO-...
 *   - upload files   public/uploads/demo-marketplace/...
 */
class MarketplaceDemo extends Command
{
    protected $signature = 'marketplace:demo
        {--dry-run : Show what would be created without writing anything}
        {--homepage : Also fill homepage sliders, banners and category sections (previous values are backed up)}
        {--set-bdt-currency : Make BDT the system default currency (refused when non-demo products exist)}
        {--hide-sample-categories : Un-feature the installer\'s empty "Demo category N" rows}
        {--photos : Replace the generated demo images with the CC0 photos listed in database/demo/marketplace_images.php}
        {--photos-only : Only redraw images whose photo changed in that list; seed nothing}
        {--password= : Password for the demo vendor logins (random if omitted)}
        {--remove : Remove the demo data this command created}';

    protected $description = 'Seed or remove marked demo data for a general multi-vendor marketplace';

    private array $data;
    private bool $dry = false;
    private array $created = [];
    private array $categoryIds = [];      // name => id (main + sub)
    private array $categoryMain = [];     // sub name => main name
    private array $categoryColor = [];    // name => hex
    private array $categoryGlyph = [];    // name => glyph
    private array $attributeIds = [];     // name => id
    private array $vendorUsers = [];      // key => User
    private ?User $admin = null;
    private string $fontText;
    private string $fontGlyph;

    public function handle(): int
    {
        $this->data = require database_path('demo/marketplace_demo.php');
        $this->dry = (bool) $this->option('dry-run');
        $this->fontText = public_path('assets/fonts/Roboto-Regular.ttf');
        $this->fontGlyph = public_path('assets/fonts/la-solid-900.ttf');

        $this->admin = User::where('user_type', 'admin')->orderBy('id')->first();
        if (!$this->admin) {
            $this->error('No admin user found.');
            return self::FAILURE;
        }

        if ($this->option('remove')) {
            return $this->remove();
        }

        if (!$this->dry && (!function_exists('imagettftext') || !is_file($this->fontText) || !is_file($this->fontGlyph))) {
            $this->error('PHP GD with FreeType and the theme fonts are required to draw the demo images.');
            return self::FAILURE;
        }

        if ($this->option('photos-only')) {
            if ($this->dry) {
                $this->error('--photos-only cannot be combined with --dry-run.');
                return self::FAILURE;
            }
            $this->line('Applying photos...');
            $this->applyPhotos();
            Artisan::call('cache:clear');
            $this->newLine();
            $this->table(['Record', 'Created'], collect($this->created)->map(fn ($n, $k) => [$k, $n])->values()->all());
            return self::SUCCESS;
        }

        if (!$this->checkCurrency()) {
            return self::FAILURE;
        }

        $this->line($this->dry ? '<comment>Dry run: nothing will be written.</comment>' : 'Seeding demo marketplace data...');

        try {
            DB::beginTransaction();
            $this->seedCategories();
            $this->seedAttributes();
            $password = $this->seedVendors();
            $this->seedProducts();
            $this->seedFlashDeal();
            if ($this->option('homepage')) {
                $this->seedHomepage();
            }
            if ($this->option('hide-sample-categories')) {
                $this->hideSampleCategories();
            }
            $this->dry ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Aborted, database changes rolled back: ' . $e->getMessage());
            $this->line($e->getFile() . ':' . $e->getLine());
            return self::FAILURE;
        }

        if ($this->option('photos') && !$this->dry) {
            $this->line('Applying photos...');
            $this->applyPhotos();
        }

        if (!$this->dry) {
            Artisan::call('cache:clear');
            Artisan::call('view:clear');
        }

        $this->newLine();
        $this->table(['Record', 'Created'], collect($this->created)->map(fn ($n, $k) => [$k, $n])->values()->all());
        if ($password) {
            $this->warn("Demo vendor password: {$password}");
            $this->line('Logins: <vendor-key>@' . $this->data['marker']['email_domain'] . ' (e.g. bengal-naturals@' . $this->data['marker']['email_domain'] . ')');
        }
        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ guards

    private function checkCurrency(): bool
    {
        $bdt = Currency::where('code', 'BDT')->first();
        if (!$bdt) {
            $this->error('BDT currency row not found.');
            return false;
        }
        $default = Currency::find(get_setting('system_default_currency'));
        if ($default && $default->code === 'BDT') {
            return true;
        }
        if (!$this->option('set-bdt-currency')) {
            $this->error('Demo prices are in BDT but the system default currency is ' . ($default->code ?? '?') . '.');
            $this->line('Re-run with --set-bdt-currency, or set BDT as default under Setup > Currency.');
            return false;
        }
        $realProducts = Product::whereNotIn('id', $this->demoProductIds())->count();
        if ($realProducts > 0) {
            $this->error("Refusing to change the default currency: {$realProducts} existing products are priced in {$default->code}.");
            return false;
        }
        if (!$this->dry) {
            foreach (['system_default_currency', 'home_default_currency'] as $type) {
                $this->setSetting($type, (string) $bdt->id, null);
            }
            if ($bdt->status != 1) {
                $bdt->status = 1;
                $bdt->save();
            }
            \Cache::forget('system_default_currency');
        }
        $this->info($this->dry ? 'Would set the system default currency to BDT.' : 'System default currency set to BDT.');
        return true;
    }

    // -------------------------------------------------------------- categories

    private function seedCategories(): void
    {
        $order = 100;
        foreach ($this->data['categories'] as $main) {
            $this->categoryColor[$main['name']] = $main['color'];
            $this->categoryGlyph[$main['name']] = $main['g'];
            $mainId = $this->ensureCategory($main['name'], 0, 0, $order--, $main['color'], $main['g'], true, (int) $main['top']);
            foreach ($main['children'] as $i => [$subName, $glyph]) {
                $this->categoryMain[$subName] = $main['name'];
                $this->categoryColor[$subName] = $main['color'];
                $this->categoryGlyph[$subName] = $glyph;
                $this->ensureCategory($subName, $mainId, 1, 50 - $i, $main['color'], $glyph, false, 0);
            }
        }
    }

    private function ensureCategory(string $name, int $parentId, int $level, int $order, string $color, string $glyph, bool $isMain, int $top): int
    {
        $existing = Category::where('parent_id', $parentId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($existing) {
            return $this->categoryIds[$name] = $existing->id;
        }
        if ($this->dry) {
            $this->count('categories');
            return $this->categoryIds[$name] = 0;
        }

        $slugBase = Str::slug($name);
        $slug = Category::where('slug', $slugBase)->exists() ? $slugBase . '-' . Str::lower(Str::random(4)) : $slugBase;
        $file = 'category-' . $slugBase;

        $cat = new Category;
        $cat->parent_id = $parentId;
        $cat->level = $level;
        $cat->name = $name;
        $cat->order_level = $order;
        $cat->commision_rate = 0;
        $cat->digital = 0;
        $cat->slug = $slug;
        $cat->meta_title = $name;
        $cat->meta_description = "Shop {$name} online from verified sellers.";
        $cat->featured = $isMain ? 1 : 0;
        $cat->top = $top;
        $cat->hot_category = $isMain ? '1' : '0';
        $cat->icon = $this->image("{$file}-icon.png", $this->admin->id, fn () => $this->drawIcon($color, $glyph, 200));
        $cat->banner = $this->image("{$file}-banner.jpg", $this->admin->id, fn () => $this->drawTile($color, $glyph, 600, 600, $isMain ? $name : null));
        if ($isMain) {
            $cat->cover_image = $this->image("{$file}-cover.jpg", $this->admin->id, fn () => $this->drawCover($color, $glyph, 600, 800));
        }
        $cat->save();

        $tr = CategoryTranslation::firstOrNew(['lang' => $this->lang(), 'category_id' => $cat->id]);
        $tr->name = $name;
        $tr->save();

        $this->count('categories');
        return $this->categoryIds[$name] = $cat->id;
    }

    private function hideSampleCategories(): void
    {
        $rows = Category::where('name', 'like', 'Demo category %')->get();
        foreach ($rows as $cat) {
            if ($cat->products()->exists() || Category::where('parent_id', $cat->id)->exists()) {
                $this->warn("Kept \"{$cat->name}\" visible: it has products or children.");
                continue;
            }
            $cat->featured = 0;
            $cat->top = 0;
            $cat->hot_category = '0';
            if (!$this->dry) {
                $cat->save();
            }
            $this->count('sample categories un-featured');
        }
    }

    // -------------------------------------------------------------- attributes

    private function seedAttributes(): void
    {
        foreach ($this->data['attributes'] as $name => $values) {
            $attr = Attribute::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
            if (!$attr && !$this->dry) {
                $attr = new Attribute;
                $attr->name = $name;
                $attr->save();
                AttributeTranslation::firstOrCreate(['lang' => $this->lang(), 'attribute_id' => $attr->id], ['name' => $name]);
            }
            if (!$attr) {
                $this->count('attributes');
                $this->attributeIds[$name] = 0;
                continue;
            }
            if ($attr->wasRecentlyCreated) {
                $this->count('attributes');
            }
            $this->attributeIds[$name] = $attr->id;

            foreach ($values as $value) {
                if (!AttributeValue::where('attribute_id', $attr->id)->where('value', $value)->exists()) {
                    if (!$this->dry) {
                        $v = new AttributeValue;
                        $v->attribute_id = $attr->id;
                        $v->value = $value;
                        $v->save();
                    }
                    $this->count('attribute values');
                }
            }

            foreach ($this->data['attribute_categories'][$name] ?? [] as $catName) {
                $catId = $this->categoryIds[$catName] ?? 0;
                if ($catId && !AttributeCategory::where('category_id', $catId)->where('attribute_id', $attr->id)->exists()) {
                    if (!$this->dry) {
                        $link = new AttributeCategory;
                        $link->category_id = $catId;
                        $link->attribute_id = $attr->id;
                        $link->save();
                    }
                    $this->count('attribute-category links');
                }
            }
        }
    }

    // ----------------------------------------------------------------- vendors

    private function seedVendors(): ?string
    {
        $domain = $this->data['marker']['email_domain'];
        $password = $this->option('password') ?: null;
        $generated = null;
        $n = 0;

        foreach ($this->data['vendors'] as $key => $v) {
            $n++;
            $email = "{$key}@{$domain}";
            $user = User::where('email', $email)->first();

            if (!$user) {
                if ($this->dry) {
                    $this->count('vendor accounts');
                    $this->count('shops');
                    continue;
                }
                if (!$password) {
                    $password = $generated = Str::password(14, true, true, false);
                }
                $user = new User;
                $user->name = $v['owner'];
                $user->email = $email;
                $user->user_type = 'seller';
                $user->password = Hash::make($password);
                $user->email_verified_at = now();
                $user->phone = sprintf('+8801000000%03d', $n); // 010 is not an allocated BD mobile prefix
                $user->save();
                $this->count('vendor accounts');
            } elseif ($user->user_type !== 'seller') {
                throw new RuntimeException("{$email} exists but is not a seller; not touching it.");
            }
            $this->vendorUsers[$key] = $user;

            if ($this->dry) {
                continue;
            }
            // image() is idempotent: it only redraws a file that is missing.
            $logo = $this->image("shop-{$key}-logo.png", $user->id, fn () => $this->drawLogo($v['color'], $v['g'], $v['shop']));
            $topBanner = $this->image("shop-{$key}-top-banner.jpg", $user->id,
                fn () => $this->drawBanner(1920, 360, $v['color'], $v['shop'], $v['tagline'], [$v['g']]));
            $slider = $this->image("shop-{$key}-slider.jpg", $user->id,
                fn () => $this->drawBanner(1500, 450, $v['color'], $v['shop'], $v['about'], [$v['g']]));

            if (!$user->shop) {
                $slug = Str::slug($v['shop']);
                if (Shop::where('slug', $slug)->exists()) {
                    $slug .= '-demo';
                }
                $shop = new Shop;
                $shop->user_id = $user->id;
                $shop->name = $v['shop'];
                $shop->slug = $slug;
                $shop->phone = $user->phone;
                $shop->address = 'Demo address, Dhaka, Bangladesh';
                $shop->meta_title = "{$v['shop']}: {$v['tagline']}";
                $shop->meta_description = $v['about'];
                // Same state the admin "approve seller" action leaves a shop in.
                $shop->registration_approval = 1;
                $shop->verification_status = 1;
                $shop->cash_on_delivery_status = 1;
                $shop->logo = $logo;
                $shop->top_banner_image = $topBanner;
                $shop->slider_images = json_encode([(string) $slider]);
                $shop->save();
                $this->count('shops');
            }
        }

        return $generated;
    }

    // ---------------------------------------------------------------- products

    private function seedProducts(): void
    {
        $prefix = $this->data['marker']['sku_prefix'];
        $colorRows = Color::whereIn('name', collect($this->data['products'])->pluck('colors')->filter()->flatten()->unique())
            ->get()->keyBy('name');

        foreach ($this->data['products'] as $i => $p) {
            $catName = $p['c'];
            $catId = $this->categoryIds[$catName] ?? null;
            if ($catId === null) {
                throw new RuntimeException("Unknown category \"{$catName}\" for {$p['n']}.");
            }
            $vendorKey = $p['v'];
            $vendorCode = $vendorKey === 'admin' ? 'IH' : $this->data['vendors'][$vendorKey]['code'];
            $skuBase = sprintf('%s%s-%03d', $prefix, $vendorCode, $i + 1);

            // Listing filters match product_categories exactly, so a product is linked to
            // its subcategory and its main category, as ticking both in the admin tree does.
            $pivotIds = array_values(array_filter([$catId, $this->categoryIds[$this->categoryMain[$catName]] ?? 0]));

            // Idempotency: the product's base SKU marks it as already seeded.
            if (ProductStock::where('sku', 'like', $skuBase . '%')->exists()) {
                if (!$this->dry && ($existing = $this->demoProductFor($i, $p))) {
                    $existing->categories()->syncWithoutDetaching($pivotIds);
                }
                continue;
            }
            if ($this->dry) {
                $this->count('products');
                $this->countVariants($p);
                continue;
            }

            $owner = $vendorKey === 'admin' ? $this->admin : ($this->vendorUsers[$vendorKey] ?? null);
            if (!$owner) {
                throw new RuntimeException("Vendor {$vendorKey} missing for {$p['n']}.");
            }
            $mainName = $this->categoryMain[$catName];
            $color = $this->categoryColor[$catName];
            $glyph = $p['g'] ?? $this->categoryGlyph[$catName];
            $shopName = $vendorKey === 'admin' ? 'In-house' : $this->data['vendors'][$vendorKey]['shop'];

            $img = $this->image('product-' . Str::slug($p['n']) . '.jpg', $owner->id,
                fn () => $this->drawProduct($p['n'], $shopName, $color, $glyph));

            // ----- variants (same JSON shapes ProductService::store() writes)
            $colorCodes = [];
            $colorNames = [];
            foreach ($p['colors'] ?? [] as $cn) {
                if (!isset($colorRows[$cn])) {
                    throw new RuntimeException("Colour {$cn} not in colors table.");
                }
                $colorCodes[] = $colorRows[$cn]->code;
                $colorNames[] = $cn;
            }
            $choiceOptions = [];
            $attrIds = [];
            $axes = [];
            if ($colorNames) {
                $axes[] = array_fill_keys($colorNames, 0);
            }
            foreach ($p['var'] ?? [] as $attrName => $values) {
                $id = (string) $this->attributeIds[$attrName];
                $attrIds[] = $id;
                $choiceOptions[] = ['attribute_id' => $id, 'values' => array_map('strval', array_keys($values))];
                $axes[] = $values;
            }
            $combos = $this->combinations($axes);
            $isVariant = count($axes) > 0;

            $stockRows = [];
            if ($isVariant) {
                foreach ($combos as $combo) {
                    $variant = implode('-', array_map(fn ($v) => str_replace(' ', '', $v), array_keys($combo)));
                    $price = $p['p'] + array_sum($combo);
                    $stockRows[] = [
                        'variant' => $variant,
                        'sku' => $skuBase . '-' . Str::upper(Str::slug($variant)),
                        'price' => $price,
                        'qty' => $this->qty($skuBase . $variant),
                    ];
                }
            } else {
                $stockRows[] = ['variant' => '', 'sku' => $skuBase, 'price' => $p['p'], 'qty' => $this->qty($skuBase)];
            }
            $unitPrice = min(array_column($stockRows, 'price'));

            $discount = $p['disc'] ?? 0;
            $slugBase = Str::slug($p['n']);
            $slug = Product::where('slug', $slugBase)->exists() ? $slugBase . '-' . Str::lower(Str::random(5)) : $slugBase;
            $description = '<p>' . e($p['d']) . '</p><p>' . e($this->data['category_notes'][$mainName] ?? '') . '</p>';

            $product = new Product;
            $product->name = $p['n'];
            $product->added_by = $vendorKey === 'admin' ? 'admin' : 'seller';
            $product->user_id = $owner->id;
            $product->category_id = $catId;
            $product->brand_id = null;
            $product->photos = (string) $img;
            $product->thumbnail_img = (string) $img;
            $product->tags = implode(',', [$mainName, $catName]);
            $product->description = $description;
            $product->unit_price = $unitPrice;
            $product->purchase_price = null;
            $product->variant_product = $isVariant ? 1 : 0;
            $product->attributes = json_encode($attrIds);
            $product->choice_options = json_encode($choiceOptions, JSON_UNESCAPED_UNICODE);
            $product->colors = json_encode($colorCodes);
            $product->todays_deal = !empty($p['deal']) ? 1 : 0;
            $product->published = 1;
            $product->approved = 1;
            $product->draft = 0;
            $product->stock_visibility_state = 'quantity';
            $product->cash_on_delivery = 1;
            $product->featured = !empty($p['feat']) ? 1 : 0;
            $product->seller_featured = !empty($p['feat']) ? 1 : 0;
            $product->current_stock = array_sum(array_column($stockRows, 'qty'));
            $product->unit = $p['u'];
            $product->weight = $p['w'] ?? 0;
            $product->min_qty = 1;
            $product->low_stock_quantity = 5;
            $product->discount = $discount;
            $product->discount_type = 'percent';
            $product->discount_start_date = null;
            $product->discount_end_date = null;
            $product->tax = 0;
            $product->tax_type = 'amount';
            $product->shipping_type = 'flat_rate';
            $product->shipping_cost = 60;
            $product->is_quantity_multiplied = 0;
            $product->est_shipping_days = 3;
            $product->num_of_sale = 0;
            $product->meta_title = $p['n'];
            $product->meta_description = Str::limit($p['d'], 155);
            $product->meta_img = (string) $img;
            $product->slug = $slug;
            $product->digital = 0;
            $product->auction_product = 0;
            $product->wholesale_product = 0;
            $product->save();

            $product->categories()->syncWithoutDetaching($pivotIds);

            foreach ($stockRows as $row) {
                ProductStock::create($row + ['product_id' => $product->id]);
            }

            ProductTranslation::create([
                'product_id' => $product->id,
                'name' => $p['n'],
                'unit' => $p['u'],
                'description' => $description,
                'lang' => $this->lang(),
            ]);

            $this->count('products');
            $this->count($mainName === 'Grocery & Organic Products' || $mainName === 'Food & Beverages' ? 'products: grocery & food' : 'products: other categories');
            if ($isVariant) {
                $this->count('product variants', count($stockRows));
            }
        }
    }

    // -------------------------------------------------------------- flash deal

    private function seedFlashDeal(): void
    {
        $cfg = $this->data['flash_deal'];
        $slug = Str::slug($cfg['title']) . '-demo';
        $deal = FlashDeal::where('slug', $slug)->first();
        $flashProducts = collect($this->data['products'])->filter(fn ($p) => !empty($p['flash']));

        if (!$deal) {
            if ($this->dry) {
                $this->count('flash deals');
                $this->count('flash deal products', $flashProducts->count());
                return;
            }
            $now = time();
            // Only feature it on the homepage if no other featured deal is running.
            $otherFeatured = FlashDeal::where('featured', 1)->where('status', 1)->where('end_date', '>=', $now)->exists();
            $deal = new FlashDeal;
            $deal->title = $cfg['title'];
            $deal->start_date = strtotime(date('Y-m-d 00:00:00'));
            $deal->end_date = strtotime(date('Y-m-d 23:59:59', strtotime("+{$cfg['days']} days")));
            $deal->status = 1;
            $deal->featured = $otherFeatured ? 0 : 1;
            $deal->background_color = $cfg['color'];
            $deal->text_color = 'white';
            $deal->slug = $slug;
            $deal->banner = $this->image('flash-deal-banner.jpg', $this->admin->id,
                fn () => $this->drawBanner(872, 886, $cfg['color'], $cfg['title'], 'Limited-time prices across categories', ['f06b', 'f290', 'f07a']));
            $deal->save();
            FlashDealTranslation::firstOrCreate(['lang' => $this->lang(), 'flash_deal_id' => $deal->id], ['title' => $cfg['title']]);
            $this->count('flash deals');
        }
        if ($this->dry) {
            return;
        }

        foreach ($this->data['products'] as $i => $p) {
            if (empty($p['flash'])) {
                continue;
            }
            $product = $this->demoProductFor($i, $p);
            if (!$product || FlashDealProduct::where('flash_deal_id', $deal->id)->where('product_id', $product->id)->exists()) {
                continue;
            }
            // Mirrors ProductFlashDealService::store().
            $fdp = new FlashDealProduct;
            $fdp->flash_deal_id = $deal->id;
            $fdp->product_id = $product->id;
            $fdp->discount = $p['flash'];
            $fdp->discount_type = 'percent';
            $fdp->save();
            $product->discount = $p['flash'];
            $product->discount_type = 'percent';
            $product->discount_start_date = $deal->start_date;
            $product->discount_end_date = $deal->end_date;
            $product->promotional = 1;
            $product->save();
            $this->count('flash deal products');
        }
    }

    // ---------------------------------------------------------------- homepage

    private function seedHomepage(): void
    {
        $lang = $this->lang();
        $keys = ['home_slider_images', 'home_slider_links', 'home_banner1_images', 'home_banner1_links',
            'home_banner2_images', 'home_banner2_sm_images', 'home_banner2_links', 'home_categories'];

        if (!$this->dry) {
            $backup = BusinessSetting::whereIn('type', $keys)->get(['type', 'value', 'lang'])->toArray();
            $dir = storage_path('app/marketplace-demo');
            @mkdir($dir, 0755, true);
            file_put_contents($dir . '/homepage-settings-backup-' . date('Ymd-His') . '.json', json_encode($backup, JSON_PRETTY_PRINT));
        }

        if ($this->dry) {
            $this->count('homepage settings', count($keys));
            return;
        }

        $ids = $links = [];
        foreach ($this->homeBanners() as $file => [$setting, $w, $h, $color, $title, $sub, $glyphs, $link]) {
            $ids[$setting][] = (string) $this->image($file, $this->admin->id,
                fn ($photo = null) => $this->drawBanner($w, $h, $color, $title, $sub, $glyphs, $photo));
            if ($link) {
                $links[$setting][] = $link;
            }
        }
        $this->setSetting('home_slider_images', json_encode($ids['home_slider']), $lang);
        $this->setSetting('home_slider_links', json_encode($links['home_slider']), $lang);
        $this->setSetting('home_banner1_images', json_encode($ids['home_banner1']), $lang);
        $this->setSetting('home_banner1_links', json_encode($links['home_banner1']), $lang);
        $this->setSetting('home_banner2_images', json_encode($ids['home_banner2']), $lang);
        $this->setSetting('home_banner2_sm_images', json_encode($ids['home_banner2_sm']), $lang);
        $this->setSetting('home_banner2_links', json_encode($links['home_banner2']), $lang);

        $homeCats = ['Grocery & Organic Products', 'Fashion & Clothing', 'Electronics', 'Home & Living', 'Baby, Kids & Toys', 'Health & Beauty'];
        $this->setSetting('home_categories', json_encode(array_map(fn ($n) => (string) $this->categoryIds[$n], $homeCats)), null);
        $this->count('homepage settings', 8);
    }

    /** file => [setting group, width, height, colour, title, subtitle, glyphs, link] */
    private function homeBanners(): array
    {
        $catUrl = function (string $name) {
            $id = $this->categoryIds[$name] ?? null;
            $cat = $id ? Category::find($id) : Category::where('level', 0)->where('name', $name)->first();
            return $cat ? route('products.category', $cat->slug) : route('categories.all');
        };
        return [
            'home-slider-1.jpg' => ['home_slider', 1108, 1032, '#F57224', 'Shop Everything in One Place', 'Fashion, electronics, groceries and more from local stores', ['f553', 'f3cd', 'f5d1', 'f4b8'], route('categories.all')],
            'home-slider-2.jpg' => ['home_slider', 1108, 1032, '#1565C0', "Today's Deals", 'Save on selected products across every category', ['f06b', 'f290', 'f07a'], route('flash-deals')],
            'home-slider-3.jpg' => ['home_slider', 1108, 1032, '#6A1B9A', 'Discover Popular Stores', 'Bangladeshi sellers, delivered to your door', ['f54e', 'f290', 'f06b'], route('sellers')],
            'home-banner1-1.jpg' => ['home_banner1', 872, 480, '#AD1457', 'New in Fashion', 'Everyday and traditional wear', ['f553'], $catUrl('Fashion & Clothing')],
            'home-banner1-2.jpg' => ['home_banner1', 872, 480, '#1565C0', 'Gadgets & Accessories', 'Phones, audio and smart wearables', ['f025'], $catUrl('Electronics')],
            'home-banner1-3.jpg' => ['home_banner1', 872, 480, '#2E7D32', 'Pantry Staples', 'Rice, spices, honey and more', ['f5d1'], $catUrl('Grocery & Organic Products')],
            'home-banner2.jpg' => ['home_banner2', 1370, 420, '#37474F', 'Sell on our marketplace', 'Open your store and reach customers across Bangladesh', ['f54e', 'f466', 'f07a'], route('shops.create')],
            'home-banner2-sm.jpg' => ['home_banner2_sm', 872, 886, '#37474F', 'Sell with us', 'Open your store today', ['f54e'], null],
        ];
    }

    // ------------------------------------------------------------------ photos

    /**
     * Redraws the generated demo images using the photos listed in
     * database/demo/marketplace_images.php (CC0 / public domain sources).
     * Files keep their names and upload ids; a ledger skips finished ones.
     */
    private function applyPhotos(): void
    {
        $manifest = require database_path('demo/marketplace_images.php');
        $dir = storage_path('app/marketplace-demo');
        @mkdir($dir . '/photo-cache', 0755, true);
        $ledgerFile = $dir . '/photos-applied.json';
        $ledger = is_file($ledgerFile) ? json_decode(file_get_contents($ledgerFile), true) : [];
        @ini_set('memory_limit', '1024M');

        $targets = $this->imageTargets();
        $uploads = Upload::where('file_name', 'like', $this->data['marker']['upload_dir'] . '/%')->get();
        $failed = [];
        $bar = $this->output->createProgressBar($uploads->count());
        foreach ($uploads as $up) {
            $bar->advance();
            $file = basename($up->file_name);
            if (!isset($targets[$file])) {
                continue;
            }
            [$key, $draw] = $targets[$file];
            $src = $manifest[$key] ?? null;
            if (!$src || (($ledger[$file] ?? null) === $src['url'] && is_file(public_path($up->file_name)))) {
                continue;
            }
            $photo = $this->loadPhoto($src['url'], $dir . '/photo-cache');
            if (!$photo) {
                $failed[] = $key;
                continue;
            }
            $im = $draw($photo);
            imagedestroy($photo);
            $abs = public_path($up->file_name);
            str_ends_with($file, '.png') ? imagepng($im, $abs, 9) : imagejpeg($im, $abs, 82);
            imagedestroy($im);
            $up->file_size = filesize($abs);
            $up->save();
            $ledger[$file] = $src['url'];
            file_put_contents($ledgerFile, json_encode($ledger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->count('images replaced with photos');
        }
        $bar->finish();
        $this->newLine();
        foreach (array_unique($failed) as $key) {
            $this->warn("Could not download the photo for {$key}; kept the generated image.");
        }
    }

    /** Generated file name => [manifest key, fn (GdImage $photo) => GdImage]. */
    private function imageTargets(): array
    {
        $t = [];
        foreach ($this->data['products'] as $p) {
            $slug = Str::slug($p['n']);
            $catName = $p['c'];
            $main = collect($this->data['categories'])->first(fn ($m) => collect($m['children'])->contains(fn ($c) => $c[0] === $catName));
            $glyph = $p['g'] ?? collect($main['children'])->first(fn ($c) => $c[0] === $catName)[1];
            $shop = $p['v'] === 'admin' ? 'In-house' : $this->data['vendors'][$p['v']]['shop'];
            $t["product-{$slug}.jpg"] = ["product-{$slug}", fn ($ph) => $this->drawProduct($p['n'], $shop, $main['color'], $glyph, $ph)];
        }
        foreach ($this->data['categories'] as $m) {
            $items = array_merge([[$m['name'], $m['g'], true]], array_map(fn ($c) => [$c[0], $c[1], false], $m['children']));
            foreach ($items as [$name, $glyph, $isMain]) {
                $slug = Str::slug($name);
                $key = "category-{$slug}";
                $t["{$key}-icon.png"] = [$key, fn ($ph) => $this->drawIcon($m['color'], $glyph, 200, $ph)];
                $t["{$key}-banner.jpg"] = [$key, fn ($ph) => $this->drawTile($m['color'], $glyph, 600, 600, $isMain ? $name : null, $ph)];
                if ($isMain) {
                    $t["{$key}-cover.jpg"] = [$key, fn ($ph) => $this->drawCover($m['color'], $glyph, 600, 800, $ph)];
                }
            }
        }
        foreach ($this->data['vendors'] as $k => $v) {
            $t["shop-{$k}-top-banner.jpg"] = ["shop-{$k}", fn ($ph) => $this->drawBanner(1920, 360, $v['color'], $v['shop'], $v['tagline'], [$v['g']], $ph)];
            $t["shop-{$k}-slider.jpg"] = ["shop-{$k}", fn ($ph) => $this->drawBanner(1500, 450, $v['color'], $v['shop'], $v['about'], [$v['g']], $ph)];
        }
        foreach ($this->homeBanners() as $file => [, $w, $h, $color, $title, $sub, $glyphs]) {
            $t[$file] = [pathinfo($file, PATHINFO_FILENAME), fn ($ph) => $this->drawBanner($w, $h, $color, $title, $sub, $glyphs, $ph)];
        }
        $fd = $this->data['flash_deal'];
        $t['flash-deal-banner.jpg'] = ['flash-deal-banner', fn ($ph) => $this->drawBanner(872, 886, $fd['color'], $fd['title'], 'Limited-time prices across categories', ['f06b', 'f290', 'f07a'], $ph)];
        return $t;
    }

    /** Downloads (cached) and decodes a JPEG/PNG photo, upright and at most 2400 px wide. */
    private function loadPhoto(string $url, string $cacheDir)
    {
        $cache = $cacheDir . '/' . sha1($url) . '.img';
        if (!is_file($cache)) {
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'marketplace-demo-images/1.0', CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP]);
            $body = curl_exec($c);
            $ok = curl_getinfo($c, CURLINFO_HTTP_CODE) == 200 && $body && strlen($body) < 25_000_000;
            curl_close($c);
            if (!$ok) {
                return null;
            }
            file_put_contents($cache, $body);
        }
        $info = @getimagesize($cache);
        $types = [IMAGETYPE_JPEG, IMAGETYPE_PNG];
        if (function_exists('imagecreatefromwebp') && (gd_info()['WebP Support'] ?? false)) {
            $types[] = IMAGETYPE_WEBP;
        }
        if (!$info || !in_array($info[2], $types, true) || $info[0] * $info[1] > 50_000_000) {
            if ($info && $info[2] === IMAGETYPE_WEBP) {
                $this->warn('This PHP build has no WebP support in GD.');
            }
            @unlink($cache);
            return null;
        }
        $im = match ($info[2]) {
            IMAGETYPE_PNG => @imagecreatefrompng($cache),
            IMAGETYPE_WEBP => @imagecreatefromwebp($cache),
            default => @imagecreatefromjpeg($cache),
        };
        if (!$im) {
            return null;
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $o = (@exif_read_data($cache)['Orientation'] ?? 1);
            $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($angle) {
                $im = imagerotate($im, $angle, 0);
            }
        }
        if (imagesx($im) > 2400) {
            $im = imagescale($im, 2400);
        }
        return $im;
    }

    /** Scales and centre-crops $photo to fill $w x $h. */
    private function coverCrop($photo, int $w, int $h)
    {
        $sw = imagesx($photo);
        $sh = imagesy($photo);
        $scale = max($w / $sw, $h / $sh);
        $cw = $w / $scale;
        $ch = $h / $scale;
        $im = $this->canvas($w, $h);
        imagecopyresampled($im, $photo, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), $w, $h, (int) $cw, (int) $ch);
        imageantialias($im, false); // antialiased lines ignore alpha, which the overlays need
        return $im;
    }

    // ------------------------------------------------------------------ remove

    private function remove(): int
    {
        $marker = $this->data['marker'];
        $productIds = $this->demoProductIds();
        $users = User::where('email', 'like', '%@' . $marker['email_domain'])->get();

        $ordered = DB::table('order_details')->whereIn('product_id', $productIds)->pluck('product_id')->unique()->all();
        $sellerOrders = DB::table('orders')->whereIn('seller_id', $users->pluck('id'))->exists();

        $this->line(sprintf('Demo products: %d (%d with orders, kept). Demo vendors: %d%s.',
            count($productIds), count($ordered), $users->count(), $sellerOrders ? ' (some have orders, kept)' : ''));
        if ($this->dry || !$this->confirm('Remove the demo records listed above?', true)) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($productIds, $ordered, $users, $sellerOrders, $marker) {
            $removable = array_values(array_diff($productIds, $ordered));
            foreach (['product_stocks', 'product_translations', 'product_categories', 'flash_deal_products', 'product_taxes', 'carts', 'wishlists', 'last_viewed_products', 'frequently_bought_products'] as $table) {
                if (\Schema::hasTable($table) && \Schema::hasColumn($table, 'product_id')) {
                    DB::table($table)->whereIn('product_id', $removable)->delete();
                }
            }
            Product::whereIn('id', $removable)->delete();

            $deal = FlashDeal::where('slug', Str::slug($this->data['flash_deal']['title']) . '-demo')->first();
            if ($deal && !FlashDealProduct::where('flash_deal_id', $deal->id)->exists()) {
                FlashDealTranslation::where('flash_deal_id', $deal->id)->delete();
                $deal->delete();
            }

            if (!$sellerOrders) {
                foreach ($users as $u) {
                    if (Product::where('user_id', $u->id)->exists()) {
                        continue;
                    }
                    Shop::where('user_id', $u->id)->delete();
                    $u->delete();
                }
            }

            // Categories this command created (they carry demo images) and that are now empty.
            $demoUploadIds = Upload::where('file_name', 'like', $marker['upload_dir'] . '/category-%')->pluck('id')->map(fn ($v) => (string) $v)->all();
            $cats = Category::whereIn('icon', $demoUploadIds)->orderByDesc('level')->get();
            foreach ($cats as $cat) {
                if ($cat->products()->exists() || Product::where('category_id', $cat->id)->exists() || Category::where('parent_id', $cat->id)->exists()) {
                    continue;
                }
                AttributeCategory::where('category_id', $cat->id)->delete();
                CategoryTranslation::where('category_id', $cat->id)->delete();
                $cat->delete();
            }
        });

        // Restore homepage settings from the oldest backup, if this command made one.
        $backups = glob(storage_path('app/marketplace-demo/homepage-settings-backup-*.json')) ?: [];
        sort($backups);
        if ($backups) {
            foreach (json_decode(file_get_contents($backups[0]), true) as $row) {
                $this->setSetting($row['type'], $row['value'], $row['lang']);
            }
            $this->line('Homepage settings restored from ' . basename($backups[0]));
        }

        Artisan::call('cache:clear');
        $this->info('Demo data removed. Generated image files are left in public/' . $marker['upload_dir'] . ' and its upload rows are kept for any record still using them.');
        return self::SUCCESS;
    }

    // ----------------------------------------------------------------- helpers

    private function demoProductIds(): array
    {
        return ProductStock::where('sku', 'like', $this->data['marker']['sku_prefix'] . '%')->pluck('product_id')->unique()->values()->all();
    }

    private function demoProductFor(int $i, array $p): ?Product
    {
        $code = $p['v'] === 'admin' ? 'IH' : $this->data['vendors'][$p['v']]['code'];
        $sku = sprintf('%s%s-%03d', $this->data['marker']['sku_prefix'], $code, $i + 1);
        $stock = ProductStock::where('sku', 'like', $sku . '%')->first();
        return $stock ? Product::find($stock->product_id) : null;
    }

    private function combinations(array $axes): array
    {
        $result = [[]];
        foreach ($axes as $axis) {
            $next = [];
            foreach ($result as $partial) {
                foreach ($axis as $value => $delta) {
                    $next[] = $partial + [(string) $value => $delta];
                }
            }
            $result = $next;
        }
        return $axes ? $result : [];
    }

    private function countVariants(array $p): void
    {
        $n = max(1, count($p['colors'] ?? []));
        foreach ($p['var'] ?? [] as $values) {
            $n *= count($values);
        }
        if (!empty($p['colors']) || !empty($p['var'])) {
            $this->count('product variants', $n);
        }
    }

    /** Deterministic stock level between 12 and 140. */
    private function qty(string $seed): int
    {
        return 12 + (crc32($seed) % 129);
    }

    private function setSetting(string $type, ?string $value, ?string $lang): void
    {
        $row = BusinessSetting::where('type', $type)->where(fn ($q) => $lang === null ? $q->whereNull('lang') : $q->where('lang', $lang))->first()
            ?? BusinessSetting::where('type', $type)->first()
            ?? new BusinessSetting;
        $row->type = $type;
        $row->value = $value;
        $row->lang = $lang;
        $row->save();
    }

    private function lang(): string
    {
        return env('DEFAULT_LANGUAGE', 'en');
    }

    private function count(string $what, int $n = 1): void
    {
        $this->created[$what] = ($this->created[$what] ?? 0) + $n;
    }

    // ------------------------------------------------------------------ images

    /** Draws an image once, registers it in `uploads`, returns the upload id. */
    private function image(string $file, int $userId, callable $draw): int
    {
        $rel = $this->data['marker']['upload_dir'] . '/' . $file;
        $existing = Upload::where('file_name', $rel)->first();
        if ($existing && is_file(public_path($rel))) {
            return $existing->id;
        }
        $abs = public_path($rel);
        @mkdir(dirname($abs), 0755, true);
        $im = $draw();
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $ext === 'png' ? imagepng($im, $abs, 9) : imagejpeg($im, $abs, 82);
        imagedestroy($im);

        $up = $existing ?? new Upload;
        $up->file_original_name = pathinfo($file, PATHINFO_FILENAME);
        $up->file_name = $rel;
        $up->user_id = $userId;
        $up->file_size = filesize($abs);
        $up->extension = $ext;
        $up->type = 'image';
        $up->save();
        $this->count('images');
        return $up->id;
    }

    private function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    private function mix(array $c, array $with, float $t): array
    {
        return [(int) round($c[0] + ($with[0] - $c[0]) * $t), (int) round($c[1] + ($with[1] - $c[1]) * $t), (int) round($c[2] + ($with[2] - $c[2]) * $t)];
    }

    private function col($im, array $c, int $alpha = 0)
    {
        return imagecolorallocatealpha($im, $c[0], $c[1], $c[2], $alpha);
    }

    private function gradient($im, int $w, int $h, array $top, array $bottom): void
    {
        for ($y = 0; $y < $h; $y++) {
            imageline($im, 0, $y, $w, $y, $this->col($im, $this->mix($top, $bottom, $y / max(1, $h - 1))));
        }
    }

    private function glyph($im, string $code, float $size, int $cx, int $cy, $color): void
    {
        $ch = mb_chr(hexdec($code));
        $b = imagettfbbox($size, 0, $this->fontGlyph, $ch);
        $gw = $b[2] - $b[0];
        $gh = $b[1] - $b[7];
        imagettftext($im, $size, 0, (int) ($cx - $gw / 2 - $b[0]), (int) ($cy + $gh / 2 - $b[1]), $color, $this->fontGlyph, $ch);
    }

    /** Word-wraps text into at most $maxLines lines no wider than $maxW. */
    private function wrap(string $text, float $size, int $maxW, int $maxLines = 2): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/', $text) as $word) {
            $try = $line === '' ? $word : "{$line} {$word}";
            $b = imagettfbbox($size, 0, $this->fontText, $try);
            if ($b[2] - $b[0] > $maxW && $line !== '') {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        $lines[] = $line;
        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $lines[$maxLines - 1] = rtrim($lines[$maxLines - 1], ' .,') . '…';
        }
        return $lines;
    }

    private function textCentered($im, string $text, float $size, int $cx, int $y, $color): void
    {
        $b = imagettfbbox($size, 0, $this->fontText, $text);
        imagettftext($im, $size, 0, (int) ($cx - ($b[2] - $b[0]) / 2), $y, $color, $this->fontText, $text);
    }

    private function canvas(int $w, int $h)
    {
        $im = imagecreatetruecolor($w, $h);
        imageantialias($im, true);
        imagealphablending($im, true);
        return $im;
    }

    private function drawProduct(string $name, string $shop, string $hex, string $glyph, $photo = null)
    {
        if ($photo) {
            return $this->coverCrop($photo, 800, 800);
        }
        $c = $this->rgb($hex);
        $white = [255, 255, 255];
        $im = $this->canvas(800, 800);
        $this->gradient($im, 800, 800, $this->mix($c, $white, 0.93), $this->mix($c, $white, 0.80));
        imagefilledellipse($im, 400, 330, 430, 430, $this->col($im, $this->mix($c, $white, 0.97)));
        imagefilledellipse($im, 400, 330, 410, 410, $this->col($im, $white));
        $this->glyph($im, $glyph, 150, 400, 330, $this->col($im, $c));
        $dark = $this->col($im, [33, 33, 33]);
        $y = 630;
        foreach ($this->wrap($name, 34, 700) as $line) {
            $this->textCentered($im, $line, 34, 400, $y, $dark);
            $y += 50;
        }
        $this->textCentered($im, $shop, 18, 400, 752, $this->col($im, $this->mix($c, [0, 0, 0], 0.2)));
        imagettftext($im, 12, 0, 690, 785, $this->col($im, [130, 130, 130]), $this->fontText, 'Demo image');
        return $im;
    }

    private function drawIcon(string $hex, string $glyph, int $s, $photo = null)
    {
        $c = $this->rgb($hex);
        $im = $this->canvas($s, $s);
        imagesavealpha($im, true);
        imagealphablending($im, false);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        if ($photo) {
            // Round photo thumbnail on a transparent background.
            $sq = $this->coverCrop($photo, $s, $s);
            $r = ($s - 2) / 2;
            for ($y = 0; $y < $s; $y++) {
                for ($x = 0; $x < $s; $x++) {
                    $d = sqrt(($x + 0.5 - $s / 2) ** 2 + ($y + 0.5 - $s / 2) ** 2);
                    if ($d <= $r + 0.5) {
                        $rgb = imagecolorat($sq, $x, $y);
                        $a = $d > $r - 0.5 ? (int) (127 * ($d - ($r - 0.5))) : 0; // soft edge
                        imagesetpixel($im, $x, $y, imagecolorallocatealpha($im, ($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255, $a));
                    }
                }
            }
            imagedestroy($sq);
            return $im;
        }
        imagealphablending($im, true);
        imagefilledellipse($im, $s / 2, $s / 2, $s - 4, $s - 4, $this->col($im, $this->mix($c, [255, 255, 255], 0.88)));
        $this->glyph($im, $glyph, $s * 0.32, (int) ($s / 2), (int) ($s / 2), $this->col($im, $c));
        return $im;
    }

    private function drawTile(string $hex, string $glyph, int $w, int $h, ?string $label, $photo = null)
    {
        $c = $this->rgb($hex);
        if ($photo) {
            $im = $this->coverCrop($photo, $w, $h);
            if ($label) {
                // Darken the bottom third so the white label stays readable.
                $from = (int) ($h * 0.6);
                for ($y = $from; $y < $h; $y++) {
                    imageline($im, 0, $y, $w, $y, imagecolorallocatealpha($im, 0, 0, 0, (int) (127 - 85 * ($y - $from) / ($h - $from))));
                }
                $this->textCentered($im, $label, 30, (int) ($w / 2), (int) ($h * 0.9), $this->col($im, [255, 255, 255]));
            }
            return $im;
        }
        $im = $this->canvas($w, $h);
        $this->gradient($im, $w, $h, $this->mix($c, [255, 255, 255], 0.90), $this->mix($c, [255, 255, 255], 0.75));
        $this->glyph($im, $glyph, min($w, $h) * 0.28, (int) ($w / 2), (int) ($h * ($label ? 0.42 : 0.5)), $this->col($im, $c));
        if ($label) {
            $this->textCentered($im, $label, 30, (int) ($w / 2), (int) ($h * 0.82), $this->col($im, $this->mix($c, [0, 0, 0], 0.35)));
        }
        return $im;
    }

    private function drawCover(string $hex, string $glyph, int $w, int $h, $photo = null)
    {
        $c = $this->rgb($hex);
        if ($photo) {
            // The theme writes the category name over this image in white.
            $im = $this->coverCrop($photo, $w, $h);
            imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocatealpha($im, 0, 0, 0, 80));
            return $im;
        }
        $im = $this->canvas($w, $h);
        $this->gradient($im, $w, $h, $this->mix($c, [255, 255, 255], 0.15), $this->mix($c, [0, 0, 0], 0.35));
        $this->glyph($im, $glyph, $w * 0.33, (int) ($w / 2), (int) ($h * 0.42), $this->col($im, [255, 255, 255], 60));
        return $im;
    }

    private function drawLogo(string $hex, string $glyph, string $name)
    {
        $c = $this->rgb($hex);
        $im = $this->canvas(300, 300);
        imagefill($im, 0, 0, $this->col($im, [255, 255, 255]));
        imagefilledellipse($im, 150, 150, 296, 296, $this->col($im, $c));
        $this->glyph($im, $glyph, 70, 150, 120, $this->col($im, [255, 255, 255]));
        $initials = collect(preg_split('/\s+/', preg_replace('/\bBD\b/', '', $name)))->filter()->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode('');
        $this->textCentered($im, mb_strtoupper($initials), 34, 150, 235, $this->col($im, [255, 255, 255]));
        return $im;
    }

    private function drawBanner(int $w, int $h, string $hex, string $title, string $sub, array $glyphs, $photo = null)
    {
        $c = $this->rgb($hex);
        $tall = $h / $w > 0.6;
        if ($photo) {
            // Photo background with a brand-coloured fade behind the text.
            $im = $this->coverCrop($photo, $w, $h);
            $d = $this->mix($c, [0, 0, 0], 0.35);
            $span = $tall ? $h : $w;
            $end = (int) ($span * ($tall ? 0.62 : 0.72));
            for ($i = 0; $i < $end; $i++) {
                $col = imagecolorallocatealpha($im, $d[0], $d[1], $d[2], (int) (18 + 109 * ($i / $end) ** 1.6));
                $tall ? imageline($im, 0, $i, $w, $i, $col) : imageline($im, $i, 0, $i, $h, $col);
            }
            $glyphs = [];
        } else {
            $im = $this->canvas($w, $h);
            $this->gradient($im, $w, $h, $c, $this->mix($c, [0, 0, 0], 0.30));
        }
        $white = $this->col($im, [255, 255, 255]);
        $soft = $this->col($im, [255, 255, 255], 85);

        $titleSize = $tall ? $w * 0.065 : min($h * 0.14, $w * 0.05);
        $subSize = $titleSize * ($tall ? 0.45 : 0.58);
        $textW = (int) ($tall ? $w * 0.84 : $w * 0.55);
        $x = (int) ($w * 0.08);
        $y = (int) ($tall ? $h * 0.18 : $h * 0.38);

        foreach ($this->wrap($title, $titleSize, $textW, 3) as $line) {
            imagettftext($im, $titleSize, 0, $x, $y, $white, $this->fontText, $line);
            $y += (int) ($titleSize * 1.35);
        }
        $y += (int) ($subSize * 0.6);
        foreach ($this->wrap($sub, $subSize, $textW, 3) as $line) {
            imagettftext($im, $subSize, 0, $x, $y, $this->col($im, [255, 255, 255], 25), $this->fontText, $line);
            $y += (int) ($subSize * 1.5);
        }

        // Glyph row: along the bottom on tall images, on the right on wide ones.
        $n = count($glyphs);
        foreach ($glyphs as $k => $g) {
            if ($tall) {
                $size = $w * 0.09;
                $cx = (int) ($x + $size * 0.7 + $k * $size * 2.1);
                $cy = (int) ($h * 0.78);
            } else {
                $size = $h * ($n > 1 ? 0.2 : 0.32);
                $cx = (int) ($w * 0.80 - ($n - 1) * $size * 0.9 + $k * $size * 1.8);
                $cy = (int) ($h / 2);
            }
            imagefilledellipse($im, $cx, $cy, (int) ($size * 1.9), (int) ($size * 1.9), $soft);
            $this->glyph($im, $g, $size * 0.75, $cx, $cy, $white);
        }
        return $im;
    }
}
