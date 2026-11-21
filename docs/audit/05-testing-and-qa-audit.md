# 05 — Testing & QA Audit

## 1. Current state

| Item | Status | Evidence |
|---|---|---|
| Unit tests | Only the Laravel example test | `tests/Unit/ExampleTest.php` |
| Feature tests | Only the Laravel example test | `tests/Feature/ExampleTest.php` |
| API, integration, payment, auth tests | None | — |
| PHPUnit config | Uses the PHPUnit 9 `<filter><whitelist>` schema, but PHPUnit 10.5 is installed, so it will warn or fail | `phpunit.xml` |
| Factories | Only `UserFactory` | `database/factories/UserFactory.php` |
| Seeders | Legacy `database/seeds/DatabaseSeeder.php` | — |
| Migrations | 4 base migrations. The real schema is in `shop.sql` and `sqlupdates/` | `database/migrations` |
| CI | None (no `.github`, no GitLab CI), and the project is not a git repository | — |
| Static analysis / linting | None (no PHPStan, Larastan or Pint config) | — |

**Effective coverage: 0%.** Every change described in the roadmap carries regression risk until a baseline test suite exists.

## 2. Prerequisites for a test suite

1. **Put the project in git** before making any change. Commit the pristine vendor copy on a `vendor/upstream` branch so future CodeCanyon updates can be diffed against it.
2. **Build a reproducible test database:**
   - Short term: load `shop.sql` into a dedicated MySQL test database in CI. SQLite is incompatible with this schema.
   - Medium term: generate a baseline migration.
3. Update `phpunit.xml` to the PHPUnit 10 `<source>` schema. Set `APP_ENV=testing`, `DB_DATABASE=…_test`, `QUEUE_CONNECTION=sync` and `MAIL_MAILER=array`.
4. Add factories for User (with states for admin, staff, seller, customer and delivery_boy), Shop, Product, ProductStock, Cart, Address, CombinedOrder, Order, OrderDetail, Coupon, Upload and Wallet.
5. Add `Http::fake()` defaults so no test ever reaches `activeitzone.com` or a payment gateway.

## 3. Priority test scenarios

### 3.1 Security regression tests (write these alongside the P0 fixes)

| ID | Scenario | Expected result |
|---|---|---|
| T-SEC-01 | `GET /system/sitemap-item-add/{x}`, `/translation-check/{x}`, `/checkout-payment-detail`, `/vogue-pay/callback` | 404, or no session change; schema intact (mock vendor reply `"bad"`) |
| T-SEC-02 | `POST /import-data` anonymous | 404 or 405 |
| T-SEC-03 | `/update*` and `/purchase_code` as anonymous, customer and staff without permission | 403 or 404 |
| T-SEC-04 | Uploader preview with non-numeric ids | Only integer ids are used; query log shows bound parameters |
| T-SEC-05 | Search keyword containing `"` and `%` | No SQL error; parameters are bound |
| T-SEC-06 | Web reset with an empty code, and API reset with no identifier | 422; no password changed |
| T-SEC-07 | API image upload with `filename=../x` and `x.php` | Nothing written outside `uploads/all`; no PHP file on disk |
| T-SEC-08 | Customer token calls each `v2/seller/*` and `v2/delivery-boy/*` endpoint | 403 |
| T-SEC-09 | Wallet pay with `amount=0` or a foreign `user_id` | Rejected, or computed on the server |
| T-SEC-10 | Forged SSLCommerz success POST (validation API faked to return "invalid") | Order unpaid; no login |
| T-SEC-11 | Social login with a mismatched provider id | Never returns another user's token |
| T-SEC-12 | For each user-owned resource (address, order, invoice, conversation, payment info, club point, upload, refund, product, coupon), user B uses user A's id | 403 or 404 |
| T-SEC-13 | Staff with zero permissions: iterate every `admin.*` POST/PUT/DELETE route | 403 |
| T-SEC-14 | `/auth/user` response | Contains no `verification_code`, tokens or `device_token` |
| T-SEC-15 | Password change | Other Sanctum tokens and web sessions are revoked |

### 3.2 Checkout and order lifecycle (feature tests)
- Guest and registered checkout produce the correct `combined_orders` and per-seller `orders` and `order_details`, with correct totals, tax, shipping and coupon.
- Stock decrements exactly once per item. An out-of-stock item rolls back the **whole** order: no orphan combined order, and stock is restored.
- **Concurrency:** two parallel checkouts for the last unit result in exactly one success. Run this as an integration test against MySQL using two DB connections or processes.
- A coupon respects `min_buy`, `max_discount`, its single-use flag, its date window and its seller scope. It also cannot be reused through a guest-cart merge.
- Invoice numbers are unique under concurrency.
- Cancelling credits the wallet once. Status transitions follow the allowed state machine.

### 3.3 Payment workflow tests (per gateway, with HTTP faked)
- `pay()` creates a server-side payment record with the amount, currency and order reference.
- The callback with a valid verification response marks the order paid **once**. A replayed callback is a no-op.
- The callback with an amount or currency mismatch is rejected and logged.
- The callback for an order belonging to another user or session is rejected.
- Webhook signature verification for Stripe, Razorpay, Paystack and others: an invalid signature returns 400.

### 3.4 Authentication and authorisation
- Login throttling (web and API) locks out after N failures.
- Session ID is regenerated on login, and the session is invalidated on logout.
- Banned users are rejected on every authenticated route (web and API).
- Seller with an unapproved shop: seller-only actions are restricted according to business rules.

### 3.5 Unit tests
- Pricing helpers (`home_discounted_price`, `cart_product_price`, tax calculation) with discount windows and variant stock.
- `getShippingCost` for each shipping mode.
- `CommissionController::calculateCommission`: seller-based vs category-based commission, rounding (DECIMAL migration).
- Code and token generators use `random_int` with the right length.

## 4. QA tooling recommendations

| Tool | Purpose | Effort |
|---|---|---|
| PHPUnit/Pest + MySQL service in CI | Run the suites above | M |
| Larastan level 3→6 (with a baseline file) | Catch type and null bugs without fixing legacy code all at once | S |
| Laravel Pint (scoped to new and changed files) | Consistent style | S |
| `composer audit` + `npm audit` + Dependabot/Renovate | Dependency CVEs | S |
| Semgrep rules: `orderByRaw(` with concatenation, `auth()->login(`, `Schema::drop`, `file_put_contents` with request input, `$request->user_id` | Prevent backdoor and IDOR regressions | S |
| OWASP ZAP baseline scan against staging | Headers, exposure, injection smoke test | S |
| Playwright smoke test (home → product → cart → checkout with COD) | End-to-end checkout | M |
