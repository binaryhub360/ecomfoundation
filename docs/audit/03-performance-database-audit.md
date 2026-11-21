# 03 — Performance & Database Audit

This is a static analysis. **No benchmarks were run**, so impact ratings are qualitative. Before and after any change, profile with Laravel Telescope, Debugbar (in a non-production environment) or slow-query logs.

---

## 1. Database schema

**Source:** `shop.sql`, a phpMyAdmin dump from MariaDB 10.4.32. The schema evolves through 130 `sqlupdates/*.sql` files, not Laravel migrations.

### 1.1 Overview
- 122 tables. 121 are InnoDB and 1 is MyISAM (`countries`, `shop.sql:50814`).
- Charsets are mixed: 80 tables use utf8 (utf8mb3), 41 use utf8mb4 and 1 uses latin1 (`transactions`). Joins across charsets, such as utf8mb4 `product_categories` with utf8 `products`, can stop indexes from being used.
- **Foreign keys: 5 in total**, all on spatie permission tables and `payku_payments` (`shop.sql:85901-85920`). No core commerce table has referential integrity.
- **Secondary indexes: 24 across 17 tables.** Most core tables have only a primary key.

### 1.2 Missing indexes (high impact)

| Table | Columns used in WHERE/JOIN without an index | Evidence |
|---|---|---|
| `products` | `user_id`, `category_id`, `brand_id`, `published`, `approved`, `added_by`, `featured`, `todays_deal`, `digital`, `auction_product`, `wholesale_product`, **`slug` (MEDIUMTEXT, cannot be indexed normally)** | `shop.sql:52734, 84993-84997` |
| `product_stocks` | `product_id`, `variant` | `shop.sql:85009` |
| `orders` | `user_id`, `seller_id`, `combined_order_id`, `payment_status`, `delivery_status`, `code` (MEDIUMTEXT), `tracking_code` | `shop.sql:51978, 84900` |
| `order_details` | `order_id`, `seller_id`, `product_id`, `delivery_status` | `shop.sql:84906` |
| `combined_orders` | `user_id` | `shop.sql:84663` |
| `carts` | `user_id`, `temp_user_id` (varchar 255), `owner_id`, `product_id` | `shop.sql:84626` |
| `shops` | `user_id`, `slug`, `verification_status` | `shop.sql:85104` |
| `uploads` | `user_id` | `shop.sql:85190` |
| `business_settings` | `type` | `shop.sql:84602` |
| `translations` | `lang`, `lang_key` (TEXT) | `shop.sql:57428, 85178` |
| `reviews` | `product_id`, `user_id`, `status` | `shop.sql:85041` |
| `wallets` | `user_id` | `shop.sql:85203` |
| `product_translations` / `category_translations` | `product_id`/`category_id`, `lang` | `shop.sql:84639, 85021` |
| `categories` | `parent_id`, `level`, `featured` | `shop.sql:84632-84633` |
| `users` | `user_type`, `phone`, `referral_code`, `provider_id` | `shop.sql:85196-85197` |
| `product_categories` | **No primary key and no index at all** | `shop.sql:52761` |

**Recommendation (P1).** Add indexes with a new migration. Do not edit `shop.sql`.
1. Convert `products.slug`, `shops.slug` and `orders.code` to `VARCHAR(255)`. Before converting, check that no existing values exceed 255 characters. Then add unique or normal indexes.
2. Add composite indexes:
   - `products(published, approved, category_id)`
   - `products(user_id, published)`
   - `order_details(order_id)`, `order_details(seller_id, delivery_status)`
   - `orders(user_id, created_at)`, `orders(combined_order_id)`
   - `carts(user_id)`, `carts(temp_user_id)`
   - `product_stocks(product_id, variant)`
   - `translations(lang, lang_key(191))`
   - `business_settings(type)`
   - `product_categories(product_id, category_id)` as the primary key
3. Run `ALTER` on large tables with `pt-online-schema-change` or `gh-ost`.

### 1.3 Column types
- **Money is stored as DOUBLE or FLOAT everywhere:** 53 double columns, 4 float columns and no DECIMAL columns. Examples: `products.unit_price`, `orders.grand_total`, `order_details.price`, `users.balance`, `wallets.amount`, `shops.admin_to_pay`. Floating-point rounding builds up in commission and wallet arithmetic. Migrate to `DECIMAL(20,2)` and coordinate this with every code path that compares prices.
- Dates are stored as INT Unix timestamps: `orders.date`, `products.discount_start_date` and `discount_end_date`.
- Lists are stored as denormalised strings: `products.photos` (CSV of upload ids), `tags`, `custom_label_id` (CSV), `choice_options` and `colors` (JSON in MEDIUMTEXT), `reviews.photos`. These are filtered with `LIKE '%…%'`, which cannot use an index.
- ID widths are inconsistent: `users.id int(9) unsigned`, `products.id int(11)` signed, `product_translations.product_id bigint`.

### 1.4 Transactions and integrity
- `DB::transaction`, `beginTransaction` and `lockForUpdate` are each used 0 times in `app/`.
- Order creation, stock decrement, wallet debit, commission calculation and coupon usage are separate autocommitted writes (`OrderController.php:141-395`, `CheckoutController.php:355-373`).
- See SEC-31. **Recommendation (P1):** wrap order creation and payment completion in a transaction, and use atomic stock decrements.

---

## 2. Backend performance

### 2.1 Global helpers (`app/Http/Helpers.php`, 3,804 lines)

| Helper | Issue | Call sites | Evidence |
|---|---|---|---|
| `get_setting()` | Loads every `BusinessSetting` (about 222 models) from the **file** cache on each call, then runs a linear `Collection->where()` | ~3,028 | `Helpers.php:1410-1424` |
| `translate()` | Up to 3 `rememberForever` reads of the full translation arrays (about 26.8k rows). A cache miss **INSERTs on GET requests** and then forgets the whole cache. | ~14,557 in views | `Helpers.php:927-1004`, `:940-954` |
| `addon_is_activated()` | The same pattern over `Addon::all()` | 469 | `Helpers.php:1685-1693` |
| `uploaded_asset()` | One `Upload::find()` query per call, uncached | 593 in views | `Helpers.php:1317-1323` |
| `get_first_product_image`, `get_images_path` | One query per image | — | `Helpers.php:2650`, `:1488` |
| `get_custom_label(s)` | One query per label, plus eager-loaded translations | — | `Helpers.php:3308-3333` |
| `home_price`, `home_discounted_price` | Lazy-load `$product->stocks` once per product card | — | `Helpers.php:634, 689` |
| `filter_products`, `get_best_selling_products`, `get_todays_deal_products` | Not cached | — | `Helpers.php:145-163, 1953+` |

**Recommendations:**
- **(P1)** Memoise settings, addons and translations in a request-scoped static array, or a singleton, after the first cache read. Index settings by `type` so lookups are O(1). Switch the cache to **Redis**. Together these remove the thousands of deserialisations per request.
- **(P1)** Stop `translate()` from writing during requests. Collect missing keys and persist them through a queued job or an admin "scan" action.
- **(P2)** Batch-load uploads with `Upload::whereIn('id', $ids)->get()->keyBy('id')` in a view composer or presenter.

### 2.2 Product listing and search
- **Product card N+1:** `resources/views/frontend/classic/partials/product_box_1.blade.php:22, 29-30` calls `get_first_product_image` and `get_custom_label('202')`/`('203')` on every card, and stocks are lazy-loaded. That is roughly 5–7 queries per card, or about 150 extra queries for a 24-item grid.
- `Product::$with = ['product_translations','taxes','thumbnail']` (`app/Models/Product.php:17`) adds 3 queries to every Product query, including counts. 17 other models also auto-eager-load translations.
- `SearchController::index`:
  - `:40-68` runs, per attribute, `Product::whereJsonContains(...)->get()` and then `->count()`. It loads full rows just to count them.
  - It then runs one `LIKE` count per attribute value and per colour.
- Keyword search uses `LIKE '%word%'` across name, tags, translations and stock SKU (`:243-252`), with CASE ordering. There is no FULLTEXT index.
- `ajax_search` (`:623`) loads every published product matching tags with no `LIMIT`, then filters in PHP.
- `index2` (`:305-590`) is a near-duplicate of `index` (`/search2`, `web.php:219`).

**Recommendations:**
- **(P1)** Fix the SQL injection here first (SEC-07).
- **(P1)** Replace `->get()->count()` with `->count()`, or with a single grouped aggregate.
- **(P1)** Add `stocks` (and labels) to the eager loads used by listing queries.
- **(P2)** Add a `LIMIT` to `ajax_search`.
- **(P2)** Add a MySQL FULLTEXT index on `products(name, tags)`, or adopt Laravel Scout with Meilisearch/Typesense (see doc 06).
- **(P2)** Delete `index2`.

### 2.3 Home page and layout
- Every page load runs queries from the layout (`resources/views/frontend/layouts/app.blade.php`):
  - `:292`: CustomAlert `get()`
  - `:298-299`: Order pluck plus an OrderDetail exists check on unindexed columns
  - `:382`: DynamicPopup `get()`
- 207 `Model::where/find/all` calls appear across 116 Blade files, plus 118 `->get()` calls in views.
- `HomeController`:
  - `load_todays_deal_section` (`:82`) uses an unbounded `get()`.
  - The Blog list (`:66`) is not cached.
  - `top_10_settings` (`:679, :689`) loads `Category::all()` and `Brand::all()`.
- `CartComposer` and `CategoryComposer` exist but are commented out (`app/Providers/ComposerServiceProvider.php:29-32`).

**Recommendation (P2):** move layout queries into cached view composers, keyed per user where needed, and add limits to the home sections.

### 2.4 Caching strategy
- There are 30 `Cache::remember` calls in `app/` and none in views.
- Invalidation is blunt: 64 `Artisan::call(...)` calls and 85 `cache:clear`/`optimize:clear`/`forget` calls, often whole-cache clears on admin saves.
- `rememberForever` keys rely on those global clears.
- **Recommendations:**
  - **(P1)** Use the Redis cache driver with tagged caches (`products`, `categories`, `settings`). Invalidate them from model `saved`/`deleted` observers.
  - **(P2)** Stop calling `Artisan::call('cache:clear')` from request handlers.
  - Enable `php artisan config:cache`, `route:cache` and `view:cache` in deployment. This first requires replacing the 372 `env()` calls in `app/` and the 522 in views, because `env()` returns null once the config is cached.

### 2.5 Synchronous work in the request path
- `QUEUE_CONNECTION=sync`, and no class implements `ShouldQueue`. Some classes import it without implementing it, for example `app/Mail/EmailManager.php:8-10` and `app/Notifications/OrderNotification.php:6-10`.
- As a result, all 28 `Mail::...->queue()` calls send inline. This includes order emails sent per recipient inside `checkout_done` (`EmailUtility.php:159-211`).
- Newsletter sending loops over every subscriber inside one request (`NewsletterController.php:30-55`).
- The Facebook CAPI HTTP call runs inside order creation (`OrderController.php:389-392`).
- Image resizing and watermarking run during upload (`AizUploadController.php:205-280`), and `Upload::all()` is called at `:412`.
- The sitemap is generated by crawling the whole site synchronously (`DoSitemapGenerate`).
- Vendor licence cURL calls with no timeout run on admin pages: 47 `instantiateShopRepository` calls and 46 `initializeCache` calls.

**Recommendations:**
- **(P1)** Use Redis or database queues with Supervisor-managed workers. Implement `ShouldQueue` on mailables and notifications, and dispatch FB CAPI, sitemap and newsletter work as jobs.
- **(P1)** Add timeouts to every outbound call.

### 2.6 Admin dashboard and reports
- `AdminController.php:30-170`: about 20 uncached `count()`/`sum()` queries on unindexed status columns, plus an N+1 per top seller (`:270-283`).
- `cached_graph_data` loads every product with its stocks for each root category (cached for 24h).
- `EarningReportController.php:30-130`: about 10 aggregate `get()` calls followed by PHP loops.

**Recommendation (P2):** use SQL aggregates with `GROUP BY`, cached for 5–15 minutes. For larger stores, keep a daily summary table populated by the scheduler.

---

## 3. Frontend performance

| Issue | Evidence | Recommendation |
|---|---|---|
| **Cache busting by random number:** `?v={{ rand(1000,9999) }}` forces about 485 KB to be re-downloaded on every page view | `resources/views/frontend/layouts/app.blade.php:73, 522` | Use a fixed version string or file-hash (P1, quick win) |
| Large unsplit bundles: `vendors.js` 1.6 MB, `vendors.css` 479 KB, `aiz-core.css` 336 KB and `aiz-core.js` 149 KB (both unminified) | `public/assets/` | Minify, enable gzip/brotli, defer non-critical JS, and load per-page plugins only where they are used |
| 21 `<script>` tags, of which only 3 are async or deferred. 16+ inline blocks. 18 Google Font weights. | `app.blade.php:64-66, 79-1579` | Reduce font weights, add `defer`, move inline JS into cached files |
| Lazy loading is partial: 319 `lazyload` class uses vs 355 `<img>` tags. Only 5 use native `loading="lazy"`. | frontend views | Add `loading="lazy"` with width and height attributes; generate WebP/AVIF thumbnails |
| No build pipeline: `webpack.mix.js` is unused and no source for the bundles is in the repo | `webpack.mix.js` | Keep the vendor assets as they are. Put custom CSS and JS in a separate Vite build so vendor updates stay mergeable. |
| 7 themes × 11–13 near-duplicate templates | `resources/views/frontend/*` | Remove unused themes from the deployment to reduce maintenance |

Mobile responsiveness was not tested at runtime (static review only).

---

## 4. Scalability

| Concern | Current | Recommendation |
|---|---|---|
| Concurrent checkout | No locks, so overselling and wallet races are possible | Use atomic decrements inside a transaction, and an idempotency key per payment |
| Horizontal scaling | File sessions and file cache, with uploads on local disk under the web root | Redis for sessions and cache. S3-compatible storage (the flysystem S3 adapter is installed) behind a CDN. |
| Background processing | Sync queue; no scheduler; HTTP "cron" routes | Queue workers plus `schedule:run` cron. Convert `/demo/cron_*` into scheduled commands. |
| Large catalogues | LIKE search, JSON-in-text filters, unindexed slugs | Indexes, a search engine, and normalised attribute tables in the long term |
| High order volume | Synchronous email, SMS and FB CAPI; uncached dashboard aggregates | Queues and summary tables |
