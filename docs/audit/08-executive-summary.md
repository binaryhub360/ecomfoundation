# 08 — Executive Summary and Prioritised Implementation Roadmap

**Application:** Active eCommerce CMS (multi-vendor), Laravel 10.48.25 / PHP 8.2, MySQL/MariaDB
**Audit date:** 2026-11-21 · **Type:** static, read-only source review

---

## 1. Overall health

| Dimension | Rating | Summary |
|---|---|---|
| **Security** | **Critical** | Hidden vendor code paths can grant admin sessions or wipe the database. There are unauthenticated SQL-execution, SQL-injection and file-write paths, broken authorisation across the mobile API, and an unverified payment callback. **The current code should not process real customer data or payments.** |
| Performance | Poor | Missing indexes on every core table. Settings and translation helpers run thousands of times per page from the file cache. N+1 queries on product cards. Synchronous mail. No queues. |
| Data integrity | Poor | No transactions or locks in checkout. Money stored as DOUBLE. Only 5 foreign keys. |
| Code quality | Poor–Fair | Fat controllers, web and API duplicated, 3.8k-line global helper file, misleading names hiding licence and backdoor code. |
| Testing | None | 0% effective coverage. No CI. Not under version control. |
| Dependencies | Outdated | Laravel 10 is out of security support. Abandoned PayPal and PDF packages. Dev packages deployed. Vulnerable moment.js. |

> **Update 2026-11-22:** P0 and P1 security fixes are implemented on branch `security/p0-p1-fixes`, with 178 automated tests. Of those, 92 fail on the original code and all pass on the fixed branch. Two further Critical issues were found and fixed (SEC-50, SEC-51). Still open: server-side verification for the payment gateways other than SSLCommerz. See `09-remediation-log.md` for the deployment steps and remaining items.

## 2. Security findings by severity

| Critical | High | Medium | Low/Info | Total |
|---|---|---|---|---|
| 15 | 16 | 12 | 6 | **49** |

Details are in `02-security-audit.md`. **All 15 Critical findings were independently re-validated against the code. None was a false positive. See `02-security-audit.md` §I.** Refinements: SEC-05 (needs a zip upload id), SEC-14 (the payment effect needs the Delivery Boy addon), and SEC-13 (a negative amount also credits the wallet). Some areas were not audited. Treat these as open risk: 18 web payment gateways, stored XSS, web coupons, refunds, and the addon controllers.

### Top security concerns
1. **SEC-01 / SEC-02 / SEC-03: vendor backdoors.**
   - A public route logs anyone in as admin using a value derived from the current time.
   - Three more routes log in as admin when a remote vendor server replies `"bad"`.
   - A public "VoguePay callback" dumps the database to a web-accessible folder and drops every table on the same signal.
2. **SEC-04 / SEC-05: unauthenticated or low-privilege code execution.** `/import-data` runs uploaded SQL and extracts zips into the web root. The `/update` routes sit outside the admin group.
3. **SEC-06 / SEC-07: unauthenticated SQL injection** in the uploader preview and storefront search ordering.
4. **SEC-09 / SEC-10 / SEC-11: account takeover.** Password reset accepts an empty code (web) or no identifier (API). Social login trusts a provider id supplied by the client.
5. **SEC-12 – SEC-15: payment and order fraud.**
   - Any API token can mark orders paid or re-credit wallets.
   - The wallet debits a user and amount taken from the request.
   - Delivery-boy endpoints can mark COD orders paid.
   - The SSLCommerz callback is not verified and logs in any user id.

### Top performance concerns
1. Missing indexes on `products`, `orders`, `order_details`, `carts`, `product_stocks` and `translations`. Slugs and order codes are stored as TEXT.
2. `get_setting()` and `translate()` deserialize full collections from the file cache on each of about 17,000 call sites. `translate()` writes to the DB during GET requests.
3. Product-card N+1 queries (about 5–7 queries per card) and full-row loads used only to count (`SearchController::index`).
4. Synchronous email, SMS, FB CAPI and sitemap crawling inside requests, with `QUEUE_CONNECTION=sync`. Vendor cURL calls without timeouts.
5. `rand()` cache-busting on core CSS and JS forces about 485 KB to be re-downloaded on every page view.

---

## 3. Prioritised implementation roadmap

**Complexity:** S = up to 3 days, M = 1–3 weeks, L = more than 3 weeks.

### P0 — Critical (before any production use; target: 1–2 weeks)

| Task | Description | Reason | Affected files | Approach | Deps | Size | Testing | Risks |
|---|---|---|---|---|---|---|---|---|
| **P0-00** | Put the code under git; snapshot the pristine vendor copy on a `vendor/upstream` branch; take an off-site DB backup | Every later change must be reversible and diffable | Whole repo | `git init`; commit; tag `upstream-v<x>` | — | S | — | None |
| **P0-01** | Remove backdoor and kill-switch code | SEC-01, SEC-02, SEC-03 | `routes/admin.php:990`; `AdminController.php:242-376`; `Helpers.php:678-684, 754-759`; `routes/web.php:381, 440, 492`; `LanguageController.php:307-336`; `StripeController.php:84-111`; `VoguepayController.php:72-111`; `Handler.php:51-52`; `NgeniusUtility.php:177-206` | Delete the routes and methods. Grep for `auth()->login(`, `Schema::drop`, `base64_decode("aHR0`, `activeitzone`. Block egress to the vendor domain. | P0-00 | S | T-SEC-01 | Vendor licence checks may break. Review the licence terms. Re-check after **every** vendor update. |
| **P0-02** | Remove `/import-data` and the demo/maintenance routes; remove CSRF exemption | SEC-04, SEC-18 | `routes/web.php:68-78, 135`; `HomeController.php:1043-1059`; `VerifyCsrfToken.php:39`; `DemoController` | Delete them. Move any needed one-off jobs to Artisan commands. | P0-00 | S | T-SEC-02 | None |
| **P0-03** | Lock down update and install routes | SEC-05, SEC-17 | `routes/admin.php:94-100`; `UpdateController`; `routes/install.php`; `InstallController` | Move update routes inside `auth`+`admin`+`permission:system_update`, or remove them. Ensure install routes are unmapped. Check the result of `copy()`. Prefer CLI install and update. | P0-00 | S | T-SEC-03 | Breaks the vendor's web updater, which is intended |
| **P0-04** | Fix SQL injection | SEC-06, SEC-07 (and admin raw SQL) | `AizUploadController.php:391-396`; `SearchController.php:125-131, 257-262, 418-424, 529-535, 653-658`; `AdminController.php:210-281` | Integer-cast ids and bind parameters. Add auth to the uploader routes. | — | S | T-SEC-04, T-SEC-05 | Search ranking must behave identically. Snapshot-test the results. |
| **P0-05** | Fix password reset and social login | SEC-09, SEC-10, SEC-11 | `HomeController.php:928-943`; `Api/V2/PasswordResetController.php`; `Api/V2/AuthController.php:241-326` | Require identifier and code; hashed token with expiry; `hash_equals`; throttle; no auto-login; revoke tokens. Use the provider id returned by the provider. | — | M | T-SEC-06, T-SEC-11 | Mobile app may send a different payload. Coordinate the app release. |
| **P0-06** | Fix the API base64 upload | SEC-08 | `Api/V2/ProfileController.php:104-133, 217-248`; `Api/V2/FileController.php:36-67` | Shared `UploadService`: random name, image validation in memory, no SVG | — | S | T-SEC-07 | Mobile app relies on `filename` only for display. Verify. |
| **P0-07** | API role middleware and ownership on money/order endpoints | SEC-12, SEC-13, SEC-14 | `routes/api_seller.php`; `routes/api.php:55-66, 190`; `OrderService.php`; `Api/V2/WalletController.php`; `Api/V2/DeliveryBoyController.php` | Add `seller` and `delivery_boy` middleware to the groups. Owner and assignment checks. Server-computed wallet amount inside a transaction with `lockForUpdate`. Status-transition whitelist. | — | M | T-SEC-08, T-SEC-09 | Seller and delivery apps need regression testing |
| **P0-08** | Verify **every** enabled payment callback server-side | SEC-15 plus the unaudited gateways | `Payment/*Controller.php` (20), `Api/V2/*` gateway controllers, `CheckoutController::checkout_done` | Create a `payments` record at `pay()`. Verify with the gateway API or signature. Match amount, currency and reference. Idempotent `PaymentCompletionService`. Never `Auth::login` from callback data. **Disable gateways you do not use.** | P0-07 | L | §3.3 of doc 05 | Largest P0 item. Do it per gateway, starting with the gateways actually in use. |
| **P0-09** | Protect deployment artefacts and the docroot | SEC-16, SEC-30, SEC-41, SEC-42 | `.htaccess`, server config, `shop.sql`, `public/demo.sql`, `public/uploads.zip`, `storage/`, `vendor/` | Interim: deny rules plus no PHP in `public/uploads`. Remove the dumps and zip from production. Deploy with `--no-dev`, `APP_ENV=production`. Disable or reset the demo accounts. | — | S | External URL checks (doc 02 SEC-16) | Misconfigured deny rules can break assets. Test on staging. |
| **P0-10** | Rotate secrets | SEC-26, plus any exposure from SEC-03/SEC-16 | PhonePe credentials; all gateway, mail and DB credentials if the instance was ever public | Remove the `/phonepe-credentials` endpoint. Rotate secrets. | P0-01, P0-09 | S | — | Gateway downtime during rotation |

### P1 — High priority (target: weeks 2–8)

| Task | Description | Affected | Approach | Deps | Size | Testing | Risks |
|---|---|---|---|---|---|---|---|
| P1-01 | Fix remaining API IDOR and authorisation issues (SEC-19 – SEC-25, SEC-27, SEC-28) | `Api/V2/*` controllers listed in doc 02 | Policies (Order, Address, Product, Coupon, Upload, Conversation, PaymentInformation, ClubPoint, Refund); `auth:sanctum` on cart, checkout and shipping endpoints | P0-07 | M | T-SEC-12 | Guest cart flow must keep working |
| P1-02 | Staff permission coverage for every admin write action (SEC-29) | All admin controllers' constructors | Map `store`/`update` to permissions, or use route `can:`. Run an automated route sweep test. | — | M | T-SEC-13 | Staff may lose access they rely on. Communicate the change. |
| P1-03 | Transactional order placement and atomic stock (SEC-31) | `OrderController::store`, `Api/V2/OrderController::store`, `CheckoutController` | Extract `OrderPlacementService`; `DB::transaction`; conditional `UPDATE ... qty >= ?`; invoice sequence | P0-08 | M | §3.2 doc 05 incl. concurrency | Behaviour change on partial stock failure, which is intended |
| P1-04 | Session, cookie, token and header hardening (SEC-33 – SEC-40) | `Kernel.php`, `config/session.php`, `config/sanctum.php`, `User::$hidden`, new headers middleware | Re-enable EncryptCookies and AuthenticateSession; secure cookies; token expiry; revoke on password change; CSP/HSTS/XFO; per-endpoint rate limits | — | M | T-SEC-14, T-SEC-15 | Re-enabling EncryptCookies logs out every current session once. CSP may break inline scripts, so start in report-only mode. |
| P1-05 | Move docroot to `public/` (permanent fix for SEC-16) | `index.php`, server config, asset paths, `uploaded_asset()` URLs | Standard Laravel layout. Keep `/public/...` URL compatibility with rewrites. | P0-09 | M | Full smoke test | Asset and upload URLs referenced in the DB may include `public/`. Test thoroughly. |
| P1-06 | Database indexes and slug/code column types | New migration | See doc 03 §1.2. Use online schema change on large tables. | Git, backup | M | Query-plan checks (`EXPLAIN`) | Lock time on big tables |
| P1-07 | Redis cache and session, memoised `get_setting`/`translate`/`addon_is_activated`; stop translate writes on GET | `Helpers.php:927-1004, 1410-1424, 1685-1693` | Request-level static memo plus Redis | Redis infra | S–M | Unit tests on the helpers | Stale settings if invalidation is missed |
| P1-08 | Queues and scheduler | Mailables, notifications, `OrderController:389-392`, newsletter, sitemap | `ShouldQueue`; Redis queue; Supervisor; `schedule:run` cron; timeouts on outbound HTTP | Redis | M | Mail fakes | Worker monitoring needed |
| P1-09 | Patch-level dependency updates and pin unstable constraints | `composer.json/lock` | Doc 07 §3 steps 1–2 | Test baseline | S | Smoke tests | Minor regressions |
| P1-10 | Manual review of the areas not audited (stored XSS, web coupons and refunds, digital downloads, addon controllers) | See doc 02 §J | Manual review plus a targeted penetration test on staging | P0 done | M | — | — |
| P1-11 | Fix `rand()` cache-busting; enable gzip/brotli | `frontend/layouts/app.blade.php:73, 522` | Use a version constant | — | S | Visual check | None |

### P2 — Medium priority (months 2–4)

| Task | Description | Size |
|---|---|---|
| P2-01 | Test baseline: phpunit.xml for v10, factories, MySQL CI database, security and checkout suites (doc 05) | M (start alongside P0) |
| P2-02 | CI pipeline: Larastan, Pint, tests, `composer audit`, Semgrep rules | S–M |
| P2-03 | Extract `PaymentCompletionService`, `CartService`, `UploadService`; delete the web/API duplication | L |
| P2-04 | Money columns DOUBLE → DECIMAL(20,2), with code review of comparisons and rounding | M |
| P2-05 | Baseline migrations generated from the schema; all future changes as migrations | M |
| P2-06 | Fix N+1 queries: eager-load stocks and labels, batch `uploaded_asset`, cached layout composers, `count()` instead of `get()->count()` | M |
| P2-07 | Replace `env()` in app and views with `config()`; enable config, route and view caching | M |
| P2-08 | Remove dead code (`index2`, `checkout_done1`, duplicate services, unused themes and gateways); log or handle empty catch blocks | S–M |
| P2-09 | Replace abandoned packages (PayPal SDK, laravel-pdf) for gateways in use; update moment and Summernote | M |
| P2-10 | Audit log (E-05) and automated backups (E-04) | S–M |

### P3 — Future enhancements

| Task | Description | Size |
|---|---|---|
| P3-01 | Laravel 11 → 12 upgrade (after the test suite exists) | L |
| P3-02 | Docker dev environment and zero-downtime deployment (E-01, E-02) | M |
| P3-03 | Search engine (Scout + Meilisearch/Typesense) and semantic search (E-10, AI-02) | M |
| P3-04 | Payment reconciliation module (E-07) | L |
| P3-05 | Inventory reservations and stock ledger (E-08); order state machine (E-09) | M–L |
| P3-06 | Reporting summary tables and insights (E-11, AI-05) | M |
| P3-07 | API v3 with OpenAPI docs and Policies (E-13) | L |
| P3-08 | AI descriptions, recommendations, support assistant (AI-01, AI-03, AI-04) | M–L |

---

## 4. Coordination guidance

**Can be done independently, in parallel, with low risk:**
- P0-01, P0-02, P0-04, P0-06, P0-09 and P1-11 are deletions or local fixes with no cross-module effects.
- P1-06 (indexes) is additive.
- P1-09 (patch updates) is safe once a smoke test exists.

**Require careful coordination:**
- **P0-05, P0-07 and P1-01** change API contracts. Coordinate with the Flutter customer, seller and delivery apps, and release the backend and app together, or keep backward-compatible request shapes.
- **P0-08 and P1-03** both touch checkout and payment completion. Do them in sequence, on one branch, behind a feature flag. Test each enabled gateway in sandbox.
- **P1-04** (EncryptCookies, AuthenticateSession, CSP) logs out every user once and can break inline scripts. Schedule a maintenance window, and use CSP report-only mode first.
- **P1-05** (docroot move) affects every asset and upload URL. Stage it with URL rewrites.
- **P2-04** (DECIMAL) touches every price comparison. Do it after the test baseline.
- **Vendor updates:** any future CodeCanyon update must be diffed against the `vendor/upstream` branch, and the P0-01 checks must be re-run, **because the backdoors may be reintroduced**.

## 5. Recommended first five tasks
1. **P0-00:** git, a pristine vendor snapshot, and an off-site DB backup.
2. **P0-01:** remove the backdoor and kill-switch code, and block egress to the vendor domain.
3. **P0-02 + P0-03:** remove `/import-data` and the demo routes. Lock down the update and install routes.
4. **P0-04:** parameterise the SQL in the uploader and search, and add auth to the uploader routes.
5. **P0-05:** fix web and API password reset and social login.

Follow these immediately with P0-06 – P0-10, then P1.

## 6. Audit limitations
- Static review only. No code was executed, no database was queried, and no live system was tested. Severities assume the installed (post-`RouteServiceProvider.txt`) state.
- Automated deep-review passes for **web payment gateways, web authorisation, uploads, XSS and injection** were interrupted before completion. Every Critical item above was re-verified by direct code reading, but the following still need a manual review (P1-10):
  - 18 payment gateway callbacks
  - stored XSS
  - web coupons, refunds and club points
  - digital download authorisation
  - full staff-permission mapping
- Addon controllers referenced by routes (delivery boy web, refund web, POS web, OTP, affiliate, club points, several gateways) are absent from this copy and were not reviewed.
- Web-server behaviour (Apache vs nginx vs IIS) determines which files are reachable. That must be verified on the target host.
- CVE status for dependencies must be confirmed with `composer audit` and `npm audit`. Identifiers are cited only where well established.
