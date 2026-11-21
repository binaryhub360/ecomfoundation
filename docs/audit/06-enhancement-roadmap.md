# 06 — Enhancement Roadmap

These enhancements should start **only after the P0 and P1 security work in `08-executive-summary.md` is complete**. Adding features on top of the current authorisation model would multiply the attack surface.

**Complexity:** S = under 1 week, M = 1–4 weeks, L = more than 1 month (for one senior developer).

---

## 1. Platform and operations (highest value)

| # | Enhancement | Business value | Technical requirements | Complexity | Dependencies |
|---|---|---|---|---|---|
| E-01 | **Git + CI/CD pipeline** (lint, Larastan, tests, `composer audit`, build artefact, zero-downtime deploy with Deployer or Envoyer) | Safe, repeatable releases; vendor updates become diffable | Git hosting; CI runners; MySQL service for tests | M | Test baseline (doc 05) |
| E-02 | **Docker local development** (PHP-FPM 8.2/8.3, nginx with `public/` as docroot, MySQL 8, Redis, Mailpit, queue worker) | Onboarding in minutes; parity with production; proves the `public/` docroot restructure | Dockerfile and compose; `public/index.php` | S–M | Docroot restructure (P1) |
| E-03 | **Monitoring and error reporting** (Sentry or Bugsnag, uptime checks, slow-query log, Laravel Pulse or Horizon dashboards) | Faster incident detection; visibility of payment failures | Sentry DSN; Redis for Horizon | S | Queues (P1) |
| E-04 | **Automated backups and restore drills** (spatie/laravel-backup to off-site S3, encrypted, with retention; monthly restore test) | Ransomware and data-loss resilience | S3 bucket; scheduler | S | Scheduler |
| E-05 | **Audit log / activity tracking** (spatie/laravel-activitylog on orders, payments, refunds, payouts, settings, staff and roles, product prices) | Fraud investigation, accountability, dispute evidence | Activity table; admin viewer | M | — |
| E-06 | **Secrets management**: stop editing `.env` from the web UI; use a vault or environment-injected secrets | Removes a whole class of RCE and tampering risk | Deployment changes | S | E-01 |

## 2. Commerce capabilities

| # | Enhancement | Business value | Technical requirements | Complexity | Dependencies |
|---|---|---|---|---|---|
| E-07 | **Payment reconciliation module**: a `payments` table recording gateway, reference, amount, currency, status and raw verified payload; webhooks plus daily reconciliation against gateway reports | Detects missing or duplicate payments and chargebacks; finance close | Per-gateway verification and webhook handlers; scheduler | L | P0 payment hardening (shared `PaymentCompletionService`) |
| E-08 | **Advanced inventory**: stock reservations at checkout with expiry, low-stock alerts, stock movement ledger, multi-warehouse | Prevents overselling; supplier planning | `stock_movements` table, atomic decrements, jobs | M–L | Transactional order placement (P1) |
| E-09 | **Automated order processing**: order state machine (spatie/laravel-model-states), auto-cancel unpaid orders after N hours, courier label and tracking sync through queued jobs | Lower ops cost; consistent statuses | State machine; queues | M | Queues; audit log |
| E-10 | **Search and filtering**: Laravel Scout with Meilisearch or Typesense; facets on category, brand, price and attributes; typo tolerance; synonyms | Higher conversion; removes LIKE full scans | Search service container; indexing jobs | M | Queues; data normalisation of attributes |
| E-11 | **Admin reporting**: daily summary tables (sales, AOV, refunds, top products, seller payouts), cohort and retention views, CSV export as background jobs | Faster dashboard; better decisions | Scheduler; summary tables | M | Indexes (P1) |
| E-12 | **Notifications**: queued email, SMS and push with templates; per-user preferences; retry and dead-letter handling; WhatsApp channel where relevant | Reliable customer communication; no checkout latency | Queues; notification channels | M | Queues |
| E-13 | **API improvements**: OpenAPI spec (Scribe or l5-swagger), consistent API Resources, per-endpoint rate limits, v3 namespace with Policies, token expiry | Safer mobile app evolution; partner integrations | Scribe; Policies | M–L | P0/P1 API authorisation fixes |

## 3. AI features (only where genuinely useful)

The codebase already has `AiService`, `AIController`, the `ai_prompts` table and `ai_usage_logs`. Before extending them, review how they handle prompt and response logging, API key storage and per-seller quotas (`users.seller_monthly_token_limit`).

| # | Feature | Business value | Technical requirements | Complexity | Dependencies / cautions |
|---|---|---|---|---|---|
| AI-01 | **AI product descriptions and SEO meta** (seller- and admin-triggered, human review before publish) | Faster catalogue onboarding; better SEO | LLM API (for example Claude); queued generation; moderation; HTML sanitisation of output | S–M | Stored XSS review of description rendering |
| AI-02 | **Semantic product search** (embeddings stored in Meilisearch/Typesense vector fields or pgvector) | Better "natural language" search on large catalogues | Embedding job per product; hybrid ranking | M | E-10 |
| AI-03 | **Recommendations** ("frequently bought together" already exists as `FrequentlyBoughtProductService`; upgrade to co-purchase plus embedding similarity) | Higher AOV | Nightly batch job; cache | M | Order data volume; indexes |
| AI-04 | **AI customer support assistant** (order status and returns FAQ, grounded on the customer's own orders via tool calls; hands off to the ticket system) | Lower support load | LLM with tool use; strict per-user authorisation on every tool | M–L | **Only after IDOR fixes.** The assistant must use the same Policies. |
| AI-05 | **Sales forecasting and automated insights** (weekly summary of anomalies, stock-out risk) | Inventory planning | Summary tables; scheduled job; LLM narrative over aggregates only (no PII) | M | E-11 |

Guardrails for every AI feature:
- Never send customer PII or payment data to the model unless that is strictly necessary.
- Log usage per tenant.
- Sanitise model output before rendering it as HTML.
- Rate-limit and budget-cap.

## 4. Suggested sequencing

1. Weeks 0–2: P0 security (doc 08), git, backups (E-04).
2. Weeks 2–8: P1 security and performance, CI (E-01), Docker (E-02), monitoring (E-03), queues.
3. Months 2–4: payment reconciliation (E-07), audit log (E-05), inventory reservations (E-08), search (E-10).
4. Months 4+: reporting (E-11), API v3 (E-13), AI features.
