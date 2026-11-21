# 04 — Code Quality & Architecture Audit

**Approach:** the goal is targeted refactoring that lowers risk while keeping the codebase mergeable with future vendor updates. A rewrite is **not** recommended.

---

## 1. Size and complexity hotspots

| File | Lines | Concern |
|---|---|---|
| `app/Http/Helpers.php` | 3,804 | About 362 global functions mixing settings, pricing, shipping, uploads, licensing and backdoor code |
| `HomeController.php` | 1,262 | Storefront, auth helpers, password reset and data import all in one class |
| `ProductController.php` | 1,174 | |
| `BusinessSettingsController.php` | 1,166 | Writes `.env` from requests |
| `CheckoutController.php` | 914 | Checkout, shipping, coupons, guest user creation, and the payment "done" handlers |
| `OrderController.php` | 864 | Order creation with stock and invoice logic |
| `Seller/ProductController.php` | 761 | |
| `SearchController.php` | 721 | `index` and `index2` are near-duplicates |
| `DemoController.php` | 591 | One-off migrations exposed as public routes |
| `Api/V2/AuthController.php` | 500 | |
| `resources/views/backend/inc/admin_sidenav.blade.php` | 3,017 | |

Totals: 238 controllers (about 45k lines), about 65.7k lines in `app/`.

## 2. Separation of concerns and duplication

- **Web and API duplication:** the 73 `Api/V2` controllers re-implement the web logic.
  - Order creation exists twice: `OrderController::store` (`:141+`) and `Api/V2/OrderController::store` (`:22+`), with the same stock code.
  - Cart logic exists in three places: `CartController`, `Api/V2/CartController` and `app/Utility/CartUtility.php`.
  - Upload logic is copied four times: `AizUploadController`, `Api/V2/AizUploadController`, `CustomerFileUploadController` and `SellerFileUploadController`.
  - Many API vulnerabilities in `02-security-audit.md` come from this divergence.
- `app/Services/OrderService.php` is used only by the seller API.
- `FrequentlyBoughtProductService.php` and `FrequentlyBroughtProductService.php` are byte-identical.
- Dead code:
  - `CheckoutController::checkout_done1` (`:335`)
  - `Api/V2/AizUploadController@upload`, shadowed by the duplicate route at `api.php:477`
  - `/search2`
- Controllers call other controllers directly (`new CheckoutController`, `new OrderController`, `new WalletController`). This couples HTTP classes to each other and makes testing hard.

**Recommendation (P2): extract services incrementally, starting with money paths.**
1. `OrderPlacementService` covering cart → orders, stock, coupon and invoice number, inside a transaction. The web and API controllers both become thin adapters over it.
2. `PaymentCompletionService::complete(PaymentRecord $p)`. This idempotent service is the single place that marks orders paid, credits wallets and calculates commission. Every gateway callback calls it after verification.
3. `UploadService` with a single validated write path.
4. `CartService`, which replaces the three cart implementations.

Keep new code in `app/Domain/*` or `app/Services/*`. Leave vendor files untouched where practical, to reduce merge conflicts with CodeCanyon updates.

## 3. Authorisation design

- There are no Laravel Policies. Ownership checks are ad hoc and often missing (see SEC-12, SEC-20, SEC-21, SEC-24).
- Staff permissions are declared in constructors, and only for some actions (SEC-29).
- **Recommendation:** add Policies for Order, Product, Address, Coupon, Upload and Conversation, and register them in `AuthServiceProvider`. Add `seller` and `delivery_boy` middleware to the API route groups.

## 4. Validation

- There are 21 Form Requests, used in 28 controllers. There are 37 inline `validate()` calls and 65 uses of `$request->all()`.
- Many money and identity endpoints have no validation at all (SEC-10, SEC-13, SEC-19).
- `CouponRequest::authorize()` returns true.
- `Product` guards only `choice_attributes` (`app/Models/Product.php:15`).
- **Recommendation:** add Form Requests for every state-changing API endpoint. Replace `$guarded` with an explicit `$fillable` on Product, Order, Shop and User.

## 5. Error handling and logging

- There are 165 catch blocks. 150 of them catch `\Exception`, about 19 are empty one-liners, and about 28 have only a comment as the body. Examples: `LoginController.php:193`, `RegisterController.php:184,201`, `CheckoutController.php:276`, `EmailUtility.php:153,211,335,386,436`.
- Leftover `dd()` calls: `AddonController.php:98`, `RegisterController.php:174`.
- `app/Exceptions/Handler.php:51-52` contains a vendor kill-switch hook (SEC-02).
- The log level is `debug` in every environment (`config/logging.php:45,51`).
- **Recommendation:**
  - Log, with context, in every catch block. Remove the `dd()` calls.
  - Set `LOG_LEVEL=warning` in production.
  - Add Sentry or another error tracker.
  - Never log full gateway payloads that contain personal data.

## 6. Configuration management

- Runtime settings live in the `business_settings` table (`get_setting`). That is acceptable, but slow without memoisation (see doc 03).
- `env()` is called 372 times in `app/` and 522 times in views. This breaks `config:cache`.
- Admin screens write `.env` from requests (`BusinessSettingsController`, `InstallController::writeEnvironmentFile`), with no newline sanitisation.
- Values are hard-coded: label ids `'202'`/`'203'` (`product_box_1.blade.php:29-30`), alert ids 1 and 200 (`app.blade.php:304,315`), and about 24 lookups of `user_type='admin'->first()`.
- **Recommendation:**
  - Move env reads into `config/*.php`.
  - Keep secrets in env or a secrets manager. Do not edit them from a web UI.
  - Replace magic ids with named settings.

## 7. Naming and readability

- Misleading names hide licence and backdoor code: `SitemapItems`, `SitemapAuthorization`, `seller_homepage_urls`, `TimeDateFormatter`, `create_initial_category` (the purchase-code check), `NgeniusUtility::initPayment`, `PayhereUtility::create_wallet_reference`.
- There are typos in identifiers and in database columns, for example `new_email_verificiation_code`, `commision_rate`, `selelr_registration_email` and `remove_invalid_charcaters`.
- Helper names mix camelCase and snake_case.
- There are 1,573 `//` comment lines in `app/`, about 452 of them commented-out code.

## 8. Schema and dependency management

- The schema is managed through `shop.sql` and 130 SQL patch files, not migrations. There is no reliable way to rebuild a test database. **Recommendation (P2):** generate a baseline migration, for example with `kitloong/laravel-migrations-generator` in a dev environment, and add all new schema changes as migrations.
- Unstable Composer constraints (`dev-master`, `dev-main`, `*`). See doc 07.

## 9. Addon architecture

- `RouteServiceProvider.txt` loads 26 route files unconditionally. Addon activation is checked at runtime with `addon_is_activated()`. Routes for addons that are not installed point to missing controllers.
- `AddonController` installs addons by extracting uploaded zip files and running their SQL, gated by a remote purchase check. Any addon is therefore effectively arbitrary code.
- **Recommendation:** register addon routes only when the addon is active. Install addons only through the deployment pipeline, never through the web UI in production.

## 10. Testability and maintainability scores (qualitative)

| Dimension | Rating | Notes |
|---|---|---|
| Separation of concerns | Poor | Fat controllers, global helpers, controller-to-controller calls |
| DRY | Poor | Web and API duplication, multiple upload and cart implementations |
| Testability | Very poor | Static helpers, global state, no factories, no migrations |
| Readability | Fair | Consistent Laravel idioms, but misleading names and dead code |
| Security architecture | Poor | No Policies, ad hoc ownership checks, embedded backdoors |
| Upgradeability | Poor | Self-modifying files, vendor-coupled code, out-of-support framework |
