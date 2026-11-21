# 07 — Dependency & Version Compatibility Audit

**Sources:** `composer.json`, `composer.lock` (162 packages + 47 dev), `vendor/composer/installed.json`, `package.json`, `yarn.lock`, and version banners inside `public/assets/js/vendors.js`.
**Nothing was upgraded.** CVE identifiers appear only where the advisory is well established. Everything else is marked "verify with `composer audit` / `npm audit`". Run both tools in CI before acting on this list.

**Classification:**
- **V (Vulnerable):** a known advisory affects the installed version.
- **EOL:** the framework or library branch no longer receives security fixes.
- **D (Deprecated/Abandoned):** the maintainer has abandoned it, or it is flagged abandoned in the lock file.
- **U (Unstable constraint):** `dev-*` or `*` in `composer.json`.
- **N (OK, newer available).**

---

## 1. PHP / Composer

| Package | Installed | Class | Notes and upgrade risk |
|---|---|---|---|
| php (platform) | ^8.2 | N | 8.2 receives security fixes until end of 2026. Plan for 8.3/8.4. |
| **laravel/framework** | **v10.48.25** | **EOL**, V (verify) | 10.x security support ended Feb 2025. Later 10.48.x patches exist (believed to include a file-validation fix, CVE-2025-27515; verify). **Short term:** apply the last 10.48.x patch. **Long term:** move 10 → 11 → 12. That is a **Large** effort because of the app's `Kernel.php` structure, the `laravel/ui` auth, and vendor coupling. |
| laravel/sanctum | 3.3.3 | N | v4 needs Laravel 11+. |
| laravel/ui | 4.x | N | Legacy auth scaffolding. Keep it until the Laravel upgrade. |
| spatie/laravel-permission | 5.11.1 | N | v6 has a namespace change: `Middlewares` → `Middleware` (used in `Kernel.php:91-93`). |
| intervention/image | 2.7.2 | N (v2 unmaintained) | v3 rewrites the API, and `AizUploadController` plus 3 API copies depend on v2. Medium effort. |
| guzzlehttp/guzzle | 7.9.2 | N | Low risk patch update. |
| maatwebsite/excel | 3.1.61 | N | — |
| phpoffice/phpspreadsheet | 1.29.6 | **V (likely)** | Several 2025 XSS and SSRF advisories were fixed in later 1.29.x releases. Patch-level update; low risk. Verify with `composer audit`. |
| mpdf/mpdf | 8.2.5 | N | Verify with audit. Invoice rendering needs regression testing. |
| league/commonmark | 2.6.0 | V (verify) | A 2025 advisory was fixed in 2.7.x. Low risk. |
| league/flysystem (+ aws-s3-v3) | 3.29.1 | N | — |
| symfony/* | 6.4.13–6.4.16 | N (patch behind) | LTS branch. Apply the latest 6.4.x. |
| monolog/monolog | 3.8.1 | N | — |
| nesbot/carbon | 2.72.5 | N | v3 comes with Laravel 11+. |
| **paypal/paypal-checkout-sdk** | **dev-master** (2021) | **D + U** | Abandoned in favour of `paypal/paypal-server-sdk`. Rewrite `PaypalController` (Medium). |
| **niklasravnsborg/laravel-pdf** | 4.1.0 (2021) | **D** | Flagged abandoned in the lock file. Use mpdf directly or barryvdh/laravel-dompdf. |
| kingflamez/laravelrave | dev-master | U | Flutterwave. Pin to a tagged release or replace with direct API calls. |
| aiz-packages/color-code-converter, combination-generate | dev-main | U | Vendor packages. Vendor them, or pin to a commit hash. |
| genealabs/laravel-sign-in-with-apple, laravel-socialiter | `*` (0.8.0, 10.0.0) | U | Pin to caret versions. |
| mehedi-iitdu/core-component-repository | 2.2 | **Risk** | Licence phone-home with blocking cURL (no timeout). See SEC-47. |
| stripe/stripe-php | 10.21.0 | N (many majors behind) | API version pinning matters. Upgrade alongside webhook verification work. |
| twilio/sdk | 6.44.4 | N | v8 current. |
| razorpay/razorpay | 2.9.0 (`2.*`) | N | — |
| firebase/php-jwt | 6.10.2 | N | — |
| lcobucci/jwt | 4.0.4 | N | v5 available. Used for Apple sign-in. |
| google/apiclient | 2.19.0 (exact pin) | N | Large package. Consider `google/apiclient-services` cleanup. |
| anandsiddharth/laravel-paytm-wallet | 2.0.0 (2020) | D (unmaintained) | Replace with direct Paytm API calls if Paytm is used. |
| instamojo/instamojo-php | 0.4 (2019) | D (unmaintained) | — |
| unicodeveloper/laravel-paystack | 1.2.0 | N | — |
| enshrined/svg-sanitize | 0.15.4 | V (verify) | Older release. Update and verify the sanitiser is applied on every SVG path. |
| stichoza/google-translate-php | 5.3.1 | N | Uses an unofficial Google endpoint, so it is fragile. |
| simplesoftwareio/simple-qrcode | 4.2.0 (2021) | N | — |
| psr/log | 2.0.0 (pinned) | N | The pin may block upgrades. |
| **Dev packages installed in vendor** (barryvdh/laravel-debugbar 3.14.9, spatie/laravel-ignition 2.9.0, fakerphp, phpunit 10.5.39) | — | **Risk** | `installed.json` shows `"dev": true` and `APP_ENV=local`. Deploy with `--no-dev`. |

**Composer constraints summary:** 4 `dev-*` and 2 `*` constraints, with `minimum-stability: stable` overridden per package. A `composer update` can therefore pull untested code. Commit `composer.lock` and run only `composer install` during deployment.

## 2. JavaScript

### 2.1 What is actually shipped (`public/assets/js/vendors.js`, prebuilt)

| Library | Version | Class | Notes |
|---|---|---|---|
| jQuery | 3.6.0 | N | 3.7.1 is current. No open high-severity advisory is known for 3.6.0. |
| Bootstrap | 4.5.0 | **EOL** | Bootstrap 4 is EOL. A 2024 carousel XSS advisory is reported for 4.x (verify). |
| moment.js | 2.18.1 | **V** | CVE-2017-18214 (ReDoS, fixed in 2.19.3) and CVE-2022-31129 (ReDoS, fixed in 2.29.4). The project itself is in maintenance mode. |
| Summernote | 0.8.16 | V (verify) | Rich-text editor. Historic XSS issues; verify and update. |
| bootstrap-select | 1.13.12 | N | — |
| intl-tel-input | 16.1.0 | N | — |
| Uppy, slick, lazysizes | bundled | N | — |

Because these files are prebuilt, `npm audit` cannot see them. They must be tracked and updated by hand, or the vendor bundle must be rebuilt from source.

### 2.2 `package.json` / `yarn.lock` (not used by the build)

| Package | Resolved | Class |
|---|---|---|
| laravel-mix | 2.1.14 | EOL (webpack 3 era) |
| axios | 0.18.0 | **V** (multiple advisories fixed in 0.21+/1.x; run `npm audit`) |
| vue | 2.5.17 | **EOL** (Vue 2 EOL 31 Dec 2023) |
| bootstrap | 4.1.3 | EOL |
| jquery | 3.3.1 | **V** (CVE-2020-11022 and CVE-2020-11023 affect versions below 3.5.0) |
| lodash | 4.17.11 | **V** (prototype pollution fixed in 4.17.12, 4.17.19 and 4.17.21) |

**Recommendation:** these packages are not built or served, so delete `package.json`, `yarn.lock` and `webpack.mix.js`, or replace them with a minimal Vite config used only for custom code. This removes misleading scanner noise.

## 3. Upgrade strategy and risks

1. **Patch level first (P1, small):**
   - Latest `laravel/framework` 10.48.x, `symfony/*` 6.4.x, `phpoffice/phpspreadsheet`, `league/commonmark`, `enshrined/svg-sanitize`, guzzle.
   - Run the test baseline and a manual checkout smoke test.
2. **Pin unstable constraints (P1, small):** replace `dev-master`, `dev-main` and `*` with tagged versions or commit hashes.
3. **Replace abandoned packages (P2, medium):** the PayPal SDK, laravel-pdf, Paytm and Instamojo wrappers. Only do this for gateways that are actually enabled.
4. **Frontend vendors (P2, medium):** replace moment with dayjs or remove it. Update Summernote. Bootstrap 5 is a **Large**, theme-wide change, so defer it.
5. **Framework major upgrade (P3, large):** move 10 → 11 → 12 after the test suite exists.
   - Risks:
     - The custom Kernel middleware layout, including the commented-out EncryptCookies.
     - The `laravel/ui` auth flows.
     - The spatie permission v6 namespace change.
     - Sanctum v4.
     - Carbon 3 date semantics.
     - Every CodeCanyon update after the upgrade will need manual merging. Before committing to a framework upgrade, decide whether to keep tracking vendor updates.
