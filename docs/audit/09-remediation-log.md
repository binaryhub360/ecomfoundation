# 09 — Security Remediation Log (P0 and P1)

**Branch:** `security/p0-p1-fixes` (base: tag `upstream-baseline`, the untouched vendor copy)
**Dates:** 2026-11-21 to 2026-11-22
**Scope:** P0 and P1 security items from `08-executive-summary.md`. Each fix is its own commit with its own tests.

---

## 1. Must-do deployment steps

Do these on every environment that receives this branch. **Read this section before deploying.**

| # | Step | Why |
|---|---|---|
| 1 | Add `APP_INSTALLED=true` to `.env`, **or** create an empty file `storage/installed`. | The route map now depends on this flag. Without it, only the installer routes are mapped (SEC-17). |
| 2 | Run `php artisan migrate --path=database/migrations/security --force`. | Creates `payment_callback_receipts`, which provides SSLCommerz replay protection. Do **not** run a plain `php artisan migrate`: the vendor schema does not record all of its migrations. |
| 3 | Rotate `PHONEPE_CLIENT_SECRET` if the old code was ever reachable in production. Also rotate DB, mail and gateway credentials if `shop.sql`, `.env` or logs could have been downloaded. | SEC-26, SEC-16 |
| 4 | Expect every user to be logged out once. | Cookie encryption and `AuthenticateSession` are now enabled (SEC-37). |
| 5 | Deploy with `composer install --no-dev --optimize-autoloader` and set `APP_ENV=production` and `APP_DEBUG=false`. | SEC-41 (debugbar and ignition are currently present in `vendor/`). |
| 6 | Block outbound traffic to `*.activeitzone.com` at the firewall. Re-run `tests/Unit/Security/NoBackdoorPatternsTest.php` after **every** vendor update. | The backdoors (SEC-01 to SEC-03 and SEC-50) were vendor code and may come back with an update. |
| 7 | Remove or disable the demo seller (id 3) and demo customer (id 8) that `shop.sql` creates. | SEC-42 |
| 8 | On nginx, port the deny rules from `.htaccess` (see §5). | `.htaccess` only applies on Apache. IIS is covered by `web.config`. |

### Mobile app coordination (secure defaults that change the API contract)

| Setting | Default | Effect | Temporary legacy switch |
|---|---|---|---|
| Password reset (`/api/v2/auth/password/confirm_reset`) | requires `email_or_phone` with the code | Older app builds cannot reset passwords | `API_PASSWORD_RESET_LEGACY=true` (still throttled; the code must still match) |
| Password change (`/api/v2/profile/update`) | requires `current_password` | Older builds cannot change passwords | `API_PASSWORD_CHANGE_REQUIRES_CURRENT=false` |
| Sanctum tokens | expire after 30 days | Users sign in again monthly | `SANCTUM_TOKEN_EXPIRATION` (minutes) |
| `/api/v2/phonepe-credentials` | no longer returns `client_secret` | Any client-side PhonePe call that needs the secret must move server-side | none (by design) |
| Seller / delivery-boy endpoints | need a token of that user type | Customer tokens get 403 | none |
| Cart, coupon and shipping endpoints | `user_id` comes from the bearer token only | Logged-in app requests must send the token (guests keep using `temp_user_id`) | none |
| New-account passwords | at least 8 characters (was 6) | Signup with a 6 or 7 character password is rejected | none |

---

## 2. What was fixed

| Commit | Roadmap | Findings | Summary |
|---|---|---|---|
| `07997af` | P0-03 (part) | SEC-17 | Installer locked: an installed flag replaces the self-overwriting route provider; `.env` writes allow-listed and newline-safe; Docker test harness added |
| `a58140d` | P0-01 | SEC-01, 02, 03, **50** | Removed the time-key admin login, the remote "bad" admin-login switches (4 entry points) and the remote DB-dump/drop switch. Also removed the **newly found** `/compare/details/{addon}` route, which dropped addon tables unconditionally |
| `79cc512` | P0-02 | SEC-04, 18 | Removed public `/import-data` (uploaded SQL and zip extraction) and the public DemoController data-rewrite routes |
| `5760a07` | P0-03 | SEC-05 | Web updater now requires admin plus `system_update` |
| `168d204` | P0-04 | SEC-06, 07 | Parameterised SQL in uploader preview, storefront search (5 places) and dashboard intervals. Uploader requires login |
| `0ac4984` | P0-05 | SEC-09, 10, 11, **51** | Web and API password reset (empty code no longer matches `NULL`, throttled, single use, tokens revoked). **Newly found:** email-change callback hijack fixed. Social login uses the provider-verified id |
| `95b9066` | P0-06 | SEC-08 | One validated base64 image service: random names, raster images only, no client paths |
| `d5f6b8e` | P0-07 | SEC-12, 13, 14 | `api_user_type` middleware; order status changes limited to the owner; wallet checkout charges the authenticated user the server-computed total inside a transaction; delivery-boy endpoints scoped to the caller |
| `8592ade` | P0-08 (part) | SEC-15 | SSLCommerz callback validated with the gateway, `tran_id` and amount rebuilt from server data, replay guard. SSLCommerz client fixed (credentials always loaded, TLS verification on). `checkout_done` is idempotent |
| `562de7c` | P0-09 | SEC-16, 30, 40 | `.htaccess`, `web.config` and `public/uploads/.htaccess` deny rules |
| `1e11274` | P0-10 | SEC-26 | PhonePe secret no longer served |
| `3f836d9` | P1-01 | SEC-19, 20, 21 | Cart, coupon and shipping endpoints take the owner from the token; cart rows and addresses scoped to the owner |
| `864d94f` | P1-01 | SEC-21, 22, 23, 24, 27, 28 | Ownership checks on seller products, coupons and bids, uploads, club points, classified products, payment info, invoices, chat, refunds, offline payment, seller packages |
| `41adcb5` | (test run) | — | Existing bug: `ajax_search` returned HTTP 500 on no results. Test fixtures |
| `82fb948` | P1-02 | SEC-29 | Staff write actions inherit the controller's declared permissions |
| `121ca66` | P1-03 | SEC-31 | Order placement is transactional with atomic stock decrement; web checkout aborts cleanly |
| `31fd68c` | P1-04 | SEC-32 to 38, 40 | Cookie encryption, AuthenticateSession, SameSite and Secure cookies; captcha action allow-list; no account enumeration; `api-auth` rate limiter; hidden secrets; token expiry; password-change rules; banned check on all API requests; `System-Key` constant-time compare; minimum 8 character passwords; security headers middleware |
| `09113c3` | — | SEC-45, 46 | Removed `dd()` dumps in request paths; validated `App-Language` |

**New findings discovered while fixing** (added to the audit as Critical, both fixed):
- **SEC-50:** `GET /compare/details/{addon}` hard-coded the remote reply as `"bad"` and dropped that addon's tables for any visitor.
- **SEC-51:** `GET /email-change/callback` with an empty code matched the first account that had no pending email change (normally the admin). It logged the visitor in and overwrote that account's email.

---

## 3. Verification evidence

### 3.1 Automated tests

Run them with:
```
docker compose -f docker-compose.test.yml up -d --wait db
docker compose -f docker-compose.test.yml run --rm --no-deps app vendor/bin/phpunit
docker compose -f docker-compose.test.yml down -v
```

The test DB is MariaDB 10.4, loaded from `shop.sql` on tmpfs.

| Run | Result |
|---|---|
| Fixed branch (final, `09113c3`) | **178 tests, 355 assertions, 0 failures**, 2 skipped. The skips are delivery-boy tests that need the addon's `orders.assign_delivery_boy` column, which this copy does not have. |
| Same security suite against the **original vendor code** (installed-state routes), run at commit `864d94f` | **92 failures or errors across all 14 security test classes.** Every security test class fails on the original code. |
| `RegressionSmokeTest` (home, search, cart, compare, login and registration pages, dashboards, API login and system key) | Passes on **both** the original and the fixed code, so core flows are unchanged. |

### 3.2 Live web-server check (Apache 2.4, project root as docroot, `.htaccess` enabled)

- **403:** `/shop.sql`, `/public/demo.sql`, `/public/uploads.zip`, `/storage/logs/*`, `/vendor/...`, `/.env`, `/composer.json`, `/_ide_helper.php`, `/artisan`, `/app/...`, `/config/...`, `/routes/...`, `/database/...`, `/sqlupdates/...`, `/docs/...`, `/.git/...`, `/web.config`, `/phpunit.xml`.
- **200 (still served):** `/robots.txt`, `/sitemap.xml`, `/public/assets/js/vendors.js`, `/public/assets/css/vendors.css`, `/public/download/*.xlsx`.
- **Uploads:** `*.php` and `*.html` return 403. `*.svg` returns 200 with a sandboxing CSP. Images return 200 with `nosniff`.
- **Headers:** `X-Content-Type-Options`, `X-Frame-Options` and `Referrer-Policy` are present.

---

## 4. Not done in this pass (still open)

| Item | Status | Recommendation |
|---|---|---|
| **P0-08 for the other gateways.** Only SSLCommerz was fixed. These still contain risky callback patterns: Paystack and Razorpay (`Auth::login` inside callbacks), Aamarpay (`loginUsingId`), and 16 others never reviewed. | **Open, high risk** | Apply the SSLCommerz pattern (server-side verification, amount and reference from server data, `PaymentCallbackGuard`) to every **enabled** gateway. Disable gateways that are not used. |
| P1-05: move the docroot to `public/` | Deferred | Interim deny rules are in place and verified. The full move changes every `public/...` asset URL, so it needs a staging rollout. |
| P1-09: patch-level dependency updates | Deferred | Needs `composer update` with network access plus a regression run. See doc 07 §3. |
| P1-10: manual review | Open | Stored XSS in Blade, web coupons and refunds, digital-download authorisation, addon controllers. |
| SEC-41 (dev packages), SEC-42 (demo accounts) | Deployment actions | See §1, steps 5 and 7. |
| SEC-43 (coupon reuse via guest-cart merge), SEC-44 (public business-settings dump) | Open | Re-validate coupons inside order placement. Allow-list the public settings keys. |
| Content-Security-Policy | Not set | The vendor views use many inline scripts. Start with `Content-Security-Policy-Report-Only`. |

---

## 5. nginx equivalent of the deny rules

```nginx
location ~ ^/(app|bootstrap|cgi-bin|config|database|docker|docs|resources|routes|sqlbackups|sqlupdates|storage|temp|tests|updates|vendor)(/|$) { return 403; }
location ~ /\.(?!well-known/) { return 403; }
location ~* \.(sql|zip|gz|tar|bak|log|sh|yml|yaml|dist|lock|env)$ { return 403; }
location ~* ^/(artisan|server\.php|_ide_helper\.php|phpunit\.xml|web\.config|composer\.json)$ { return 403; }
location ~* ^/public/uploads/.*\.(php\d?|phtml|phar|pl|py|cgi|sh|html?)$ { return 403; }
```
