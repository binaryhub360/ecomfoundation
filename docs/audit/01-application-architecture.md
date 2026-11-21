# 01 — Application Architecture Overview

**Application:** Active eCommerce CMS (CodeCanyon, ActiveITzone), multi-vendor build
**Audit date:** 2026-11-21
**Audit type:** Static, read-only source review (no code executed, no DB modified)
**Path reviewed:** `e:\Triad\ecom_foundation`

---

## 1. Deployment state of this copy (read first)

| Item | Observation | Evidence |
|---|---|---|
| Install state | **Pre-install.** `RouteServiceProvider::map()` loads only `routes/install.php`. Every other route group is commented out. | `app/Providers/RouteServiceProvider.php:41-97` |
| Post-install routing | The installer overwrites the live provider with `RouteServiceProvider.txt`. That file maps 26 route files and disables the install and update maps. | `app/Http/Controllers/InstallController.php:88-90`, `app/Providers/RouteServiceProvider.txt:43-97` |
| Self-modifying code | The installer and updater copy PHP source files at runtime, so the app overwrites its own source code. | `InstallController.php:90`, `UpdateController.php:112,145` |
| Document root | **The project root is the web root.** `index.php`, `.htaccess` and `web.config` sit at the top level. There is no `public/.htaccess`. | `/index.php`, `/.htaccess` |
| Environment flags (non-secret) | `APP_ENV=local`, `APP_DEBUG=false`, `DEMO_MODE=Off`, `FORCE_HTTPS=Off`, `CACHE_DRIVER=file`, `SESSION_DRIVER=file`, `QUEUE_CONNECTION=sync`, `BROADCAST_DRIVER=log`. `SYSTEM_KEY` is empty. | `.env` (values not reproduced) |
| Version control | The project is not a git repository. There is no CI config and no Docker config. | — |

All route-level findings in this audit describe the **installed** state, because that is what runs in production.

---

## 2. Technology stack

| Layer | Technology | Version / notes |
|---|---|---|
| Language | PHP | `^8.2` (composer platform). Dump generated on PHP 8.2.12. |
| Framework | Laravel | **v10.48.25**. The 10.x line no longer receives security fixes. |
| DB | MySQL / MariaDB | Dump from MariaDB 10.4.32. 122 tables: 121 InnoDB, 1 MyISAM (`countries`). |
| Auth (web) | Laravel session guard `web` + `laravel/ui` `AuthenticatesUsers` | `config/auth.php:38-43` |
| Auth (API) | Laravel Sanctum v3.3.3 personal access tokens; static `System-Key` header | `config/sanctum.php`, `app/Http/Middleware/EnsureSystemKey.php` |
| RBAC | spatie/laravel-permission 5.11.1; `user_type` column; `Super Admin` role with `Gate::before` | `app/Providers/AuthServiceProvider.php:29-30` |
| Frontend | Blade (853 templates, 7 themes), jQuery 3.6.0, Bootstrap 4.5.0, Summernote 0.8.16, lazysizes, Uppy, slick | Prebuilt `public/assets/js/vendors.js` (1.6 MB) |
| Build | `webpack.mix.js`/`package.json` (laravel-mix 2) are **not used**. The assets ship prebuilt. | No `mix-manifest.json` |
| Mobile | Flutter apps use `/api/v2/*` (approx. 360 routes) | `routes/api.php`, `routes/api_seller.php` |
| PDF | mpdf 8.2.5, niklasravnsborg/laravel-pdf | Invoices |
| Excel | maatwebsite/excel 3.1.61 (phpspreadsheet 1.29.6) | Bulk product/brand import |
| Images | intervention/image 2.7.2 | Resize and watermark on upload |
| Storage | Local `public/uploads` (disk root = `public_path()`); optional S3 (flysystem-aws-s3-v3) | `config/filesystems.php:46-49` |
| Cache / session / queue | File / file / **sync**. Redis (predis) is installed but not configured. | `.env` |
| Scheduler | **None.** `Console\Kernel::schedule()` is empty, and `/demo/cron_1`, `/demo/cron_2` are public HTTP "crons". | `app/Console/Kernel.php`, `routes/web.php:69-70` |
| Logging | Monolog `stack` → `daily`, level `debug`, 7 days, written to `storage/logs` | `config/logging.php:39-52` |

---

## 3. Directory structure and size

| Area | Count / size |
|---|---|
| `app/` PHP files | 638 files, about 65.7k lines |
| Controllers | 238 (about 45k lines). 73 of them are under `Api/V2` and mirror the web controllers. |
| Models | 179 (`app/Models`) |
| `app/Http/Helpers.php` | 3,804 lines, about 362 global functions, autoloaded on every request |
| Services / Utility | `app/Services` (11 + OTP + Revoke), `app/Utility` (16 static helper classes), `app/Http/Services` (empty) |
| Form Requests | 21 (`app/Http/Requests`) |
| Route files | 30 files, about 1,666 route definitions (`web.php` 549 lines, `admin.php` 990, `api.php` 497) |
| Views | 853 Blade templates. 7 frontend themes: classic, megamart, metro, minima, nexa, reclassic, thecore |
| Schema management | 4 Laravel migrations. The real schema lives in `shop.sql` (8.6 MB) plus 130 hand-written `sqlupdates/*.sql` files. |
| Tests | 2 example tests only |

---

## 4. Request pipeline

**Global middleware** (`app/Http/Kernel.php:27-34`): ValidatePostSize, TrimStrings, ConvertEmptyStringsToNull, TrustProxies, **StartSession (global)**, ShareErrorsFromSession.

**`web` group** (`Kernel.php:41-53`):
- **EncryptCookies commented out**
- AddQueuedCookies
- VerifyCsrfToken (with a long `$except` list, `VerifyCsrfToken.php:21-41`)
- SubstituteBindings
- Language
- HttpsProtocol (reads `env('FORCE_HTTPS')`)
- CheckForMaintenanceMode

**`api` group** (`Kernel.php:55-61`):
- Sanctum stateful
- `throttle:api` (**600/min**, `RouteServiceProvider.txt` `configureRateLimiting`)
- SubstituteBindings
- maintenance
- EnsureSystemKey

**Role middleware aliases**:

| Alias | Allows |
|---|---|
| `admin` (IsAdmin) | admin or staff, no ban check |
| `seller` | seller and not banned; shop approval is not checked |
| `customer` | customer |
| `user` | customer, seller or delivery_boy |
| `unbanned` | not banned |
| spatie | `role`, `permission`, `role_or_permission` |

**Staff permissions** are enforced in controller constructors, typically `->only('index','create','edit','destroy')`. Write actions such as `store` and `update` are not listed (example: `StaffController.php:15-18`).

---

## 5. User roles

`users.user_type` takes one of these values: `admin`, `staff`, `seller`, `customer`, `delivery_boy`. Staff receive spatie roles and permissions. The installer gives the first admin the `Super Admin` role (`InstallController.php:86`).

---

## 6. Business modules (verified in code)

| Module | Present | Key code |
|---|---|---|
| Customers and addresses | Yes | `CustomerController`, `AddressController`, `Api/V2/AddressController` |
| Products, categories, brands, attributes, variants | Yes | `ProductController` (1,174 lines), `app/Services/ProductService.php`, `ProductStockService.php`, `CategoryController` |
| Inventory | Basic: `product_stocks.qty` per variant, decremented at order time with no locking | `OrderController.php:248-256` |
| Cart | Yes. Guests use `temp_user_id`. | `CartController.php`, `Api/V2/CartController.php`, `app/Utility/CartUtility.php` |
| Checkout and orders | Yes. Uses `combined_orders` → `orders` (one per seller) → `order_details`. | `CheckoutController.php:151-223`, `OrderController.php:141-395` |
| Payments | 20 web gateway controllers (`app/Http/Controllers/Payment/*`) plus API equivalents, PhonePe, offline/manual payment | See §7 |
| Wallet | Yes. Stored as `users.balance` plus a `wallets` ledger. | `WalletController.php`, `Api/V2/WalletController.php` |
| Coupons / flash deals / today's deal | Yes | `CouponController`, `FlashDealController`, `TodaysDealController` |
| Shipping | Yes: flat, product-wise, seller-wise, area/zone/carrier-based, pickup points | `getShippingCost()` `Helpers.php:1013-1122`, `CarrierController`, `ZoneController` |
| Multi-vendor | Yes: shops, seller packages, commission, withdraw requests, payouts | `Seller/*` (21 controllers), `CommissionController.php:111-164` |
| Admin dashboard and reports | Yes | `AdminController.php:30-170`, `ReportController`, `Admin/Report/EarningReportController` |
| Blog, pages, sliders, popups, newsletters | Yes | Various |
| Support tickets and conversations | Yes | `SupportTicketController`, `ConversationController` |
| AI features | Yes (`AiService`, `AIController`, `ai_prompts`, `ai_usage_logs`) | `app/Services/AiService.php` |
| Marketing feeds | Facebook Catalogue, Google Merchant Center, Facebook Conversion API | `FacebookCatalogueController`, `GoogleMerchantCenterController`, `FacebookConversionService` |
| Addons (route files present, **controllers missing**) | Delivery boy (web), refund (web), POS (web), OTP, affiliate, club points, seller package (web), Paytm/African PG/Knet/Uddoktapay/Cybersource/PhonePe web controllers | Routes in `routes/*.php` reference controllers that are not in `app/`. They are dead until the addon is installed. |
| Preorder | Controllers present (`Preorder/`), 228-line route file | `routes/preorder.php` |

---

## 7. Integrations

- **Payment gateways (web):** Aamarpay, Authorize.net, bKash, COD, Instamojo, Iyzico, MercadoPago, Nagad, N-Genius, PayHere, Payku, Paymob, PayPal (abandoned SDK), Paystack, Razorpay, SSLCommerz, Stripe, Tap, VoguePay, Wallet.
- **SMS/OTP:** Twilio, Nexmo, Fast2SMS, MIMO, MiMSMS, Msegat, Sparrow, SSL Wireless, Zender (`app/Services/OTP`).
- **Social login:** Google, Facebook, Apple, Twitter (Socialite, sign-in-with-apple).
- **Google:** Analytics (spatie), API client, reCAPTCHA (`app/Rules/Recaptcha.php`), Translate (stichoza).
- **Courier:** Shiprocket, Steadfast, Pathao, RedX (route files).
- **Pusher:** configured in env. The broadcast driver is `log`.
- **Vendor phone-home:** licence and activation checks to `activeitzone.com` / `activation.activeitzone.com`. These are blocking cURL calls with no timeout (`vendor/mehedi-iitdu/core-component-repository`, `CategoryUtility.php:78-102`, `AdminController.php:293-310`). Several of these checks also contain code paths that grant admin sessions or drop the database. See SEC-01 to SEC-03 in `02-security-audit.md`.

---

## 8. Key workflow: web checkout

1. **Add to cart:** `CartController::addToCart` (`CartController.php:67-192`). The price comes from the server (`CartUtility::get_price`, `CartUtility.php:31-49`). Quantity is checked against `min_qty`.
2. **Checkout page:** `CheckoutController::index` (`:34-148`) calculates shipping per cart row and stores it in `carts.shipping_cost`. The coupon is applied to `carts.discount` (`:552-675`).
3. **Place order:** `POST /checkout/payment` → `CheckoutController::checkout` (`:151-223`) → `OrderController::store` (`OrderController.php:141-395`). This builds the orders, decrements stock (`:248-256`), records coupon usage, writes `combined_order_id` to the session and deletes the cart.
4. **Gateway:** `Payment\{Gateway}Controller::pay()` reads the amount from the session or the combined order.
5. **Callback:** the gateway success handler calls `CheckoutController::checkout_done($combined_order_id, $payment)` (`:355-373`). That marks every order paid, sends email, and runs `calculateCommissionAffilationClubPoint` (`Helpers.php:1664-1681`).
6. **Cross-cutting gaps:**
   - No database transaction or row lock anywhere in this flow (0 uses of `DB::transaction` or `lockForUpdate` in `app/`).
   - The done-handlers do not check idempotency or order ownership.
   - The paid amount is not reconciled against the order total.

The mobile flow duplicates this logic in `Api/V2/OrderController::store` (`:22-120`) and `Api/V2/WalletController`.

---

## 9. Areas not fully inspected

| Area | Reason |
|---|---|
| Web payment gateways other than SSLCommerz and Stripe (18 controllers), coupon abuse, refunds, club points, affiliate | The automated deep-review pass was interrupted. Each needs manual review against the gateway's verification API (see roadmap P0-08). |
| Stored XSS in Blade (`{!! !!}`), mass assignment, digital-product download authorisation, security headers beyond a grep | Same interruption. Manual review is scheduled in the roadmap (P1). |
| Addon controllers referenced by routes but absent from `app/` | Not present in this copy. They must be reviewed if the addons are installed. |
| Runtime behaviour, real DB contents, server configuration (nginx/Apache/IIS) | Static review only. Nothing was executed. |
| `vendor/` third-party code | Only reviewed where the application calls it directly (licence package). |
