# Testing Guide & Executed Results

## Test layers

| Layer | Config | What it covers |
|---|---|---|
| Unit | `phpunit.xml.dist` | Pure-PHP logic with minimal WordPress/WooCommerce stubs: pricing rule validation/computation/rounding, schedule timezone/UTC/DST/overlap logic, safe CSV builder. No DB. |
| Integration | `phpunit-integration.xml.dist` | Real WordPress 7.2 + WooCommerce 11.3.2 + MySQL/MariaDB + Action Scheduler + plugin runtime in `WCPM_TESTING` mode. Covers boot, bulk preview/apply/chunk/conflicts/leases, campaign preview/create/start/end/catch-up/anti-stacking, history filters/CSV/restore, reports/CSV/status, and all admin security/UI handlers. No external HTTP calls exist in this product; nothing is HTTP-mocked. |
| Stateful | `phpunit-stateful.xml.dist` | Separate disposable DB without transaction rollback reliance: legacy migration read-only/idempotency/no-resume, uninstall keep/delete isolation from `osh_*`/`wctbp_*`, activation defaults/capabilities/schedules. |

## Commands (from plugin root)

```bash
# Unit
composer test:unit

# Integration (WordPress core + WooCommerce + disposable test DB)
WCPM_TEST_WP_CORE_DIR=/path/to/wordpress \
WCPM_TEST_DB_NAME=wcpm_phpunit_test \
WCPM_TEST_DB_USER=root WCPM_TEST_DB_PASSWORD= \
WCPM_TEST_DB_HOST=127.0.0.1:3307 \
composer test:integration

# Stateful (separate test DB; name must contain test/qa/sandbox/ci)
WCPM_TEST_WP_CORE_DIR=/path/to/wordpress \
WCPM_TEST_DB_NAME=wcpm_stateful_test \
WCPM_TEST_DB_USER=root WCPM_TEST_DB_PASSWORD= \
WCPM_TEST_DB_HOST=127.0.0.1:3307 \
composer test:stateful

# Focused PHPCS + php -l + node --check
PHPCS_BIN=/path/to/vendor/bin/phpcs composer lint

# POT check, deterministic runtime-only ZIP
composer pot:check
composer build
```

The integration/stateful bootstraps refuse any DB name not containing `test`, `qa`, `sandbox` or `ci`, generate a temporary wp-tests config in the system temp dir (never committed), and define test-only salts. `WCPM_VENDOR_DIR` can point to a shared development vendor directory instead of local `vendor/`.

## Test inventory

* **Unit (26 tests / 2,598 assertions):** `PricingTest` (10), `ScheduleTest` (4), `CsvTest` (4), `JalaliTest` (8: known conversions, 1,200-day round-trip, leap-year validation, Persian digits, mixed Gregorian/Jalali parsing, DST-gap rejection, date-only normalization, display formatting).
* **Integration (34 tests):** `OperationsV11Test` (5): category/filter selection and merged IDs, Jalali campaign preview conversion and invalid-date rejection, percent-decrease cap for shop managers only, one-click operation restore preview → apply, retention cleanup removing old events/finished operations while keeping price history.
* **Integration (29 tests / 735 assertions in 1.0.0):**
  * `SmokeTest` (1): plugin boots on real WooCommerce, schema/options/caps/hooks present.
  * `PricingFlowTest` (5): bulk plan expansion for simple/variable/variation and skips; invalid sale rules/unchanged prices; chunked apply writes prices and history; stale preview conflict preserves newer price; lease respected and expired lease recovered.
  * `OperationsTest` (3): validation/duplicate collapse, finalize statuses (`completed`/`partial`/`failed`/`needs_review`) and reporting queries, snapshot/error sanitization helpers.
  * `CampaignFlowTest` (6): preview validation/timezone conversion; preview/create anti-stacking and scheduled cancel; apply/restore lifecycle with history; end preserves newer manual price as conflict; start conflict moves campaign to `needs_review` without overwrite; catch-up starts due campaigns and expires missed ones.
  * `HistoryRestoreTest` (4): history filters/pagination/CSV safety; restore applies with preview and links history; conflicts/duplicates/invalid targets; concurrent price change detected at execution.
  * `AdminTest` (10): hooks/capabilities/nonce rejection for all handlers; five menu pages + assets + localized nonces; AJAX product search security/minimal fields; bulk admin preview token/operation creation; campaign admin preview/create/conflict/confirmed stop; history filters/export/previewed restore; reports export/AJAX status/detail; settings + migration confirmation/fresh preflight; all pages render/escape input; input helpers/flash/notices.
* **Stateful (7 tests / 275 assertions):** `MigrationTest` (4): blocked while legacy active; read-only preflight counts; chunked idempotent migration preserves legacy and never resumes unfinished campaigns/batches/schedules (also checks WooCommerce-only history and campaign item snapshots); missing tables yield safe completion. `UninstallTest` (3): keep mode removes only capabilities and keeps all own data/tables/options/postmeta/AS; delete mode removes only own data and preserves legacy `osh_*` + sibling `wctbp_*` tables/options/postmeta/cron; activation seeds defaults/caps/AS hooks.

## Executed results in local development environment (2026-12-25)

Environment: PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2 (with bundled Action Scheduler), MariaDB 13.1.2 (server), PHPUnit 10.5.67. WordPress/WooCommerce loaded from a disposable local installation; Composer dependencies from a shared development vendor directory (not committed).

| Check | Result | Evidence |
|---|---|---|
| Unit | OK | 18 tests, 154 assertions |
| Integration | OK | 29 tests, 735 assertions |
| Stateful | OK | 7 tests, 275 assertions |
| Focused PHPCS | PASS | 21 runtime PHP files, 0 violations |
| `php -l` + `node --check` | PASS | all runtime/test PHP files + admin JS |
| POT freshness | PASS | 444 strings, up to date (`php bin/build-pot.php --check`) |
| Deterministic runtime-only build | PASS | ZIP + SHA-256 generated; verified entries/integrity; see report/build output |

## GitHub CI verification

GitHub Actions workflow `.github/workflows/ci.yml` runs on pushes/PRs to `main`:

* Quality job matrix **PHP 8.1 and PHP 8.3** on Ubuntu: composer install, `composer lint`, `composer test:unit`, `composer pot:check`, `composer build`, checksum verification, `unzip -t`, artifact upload.
* Integration job **PHP 8.3 + MySQL 8.0**: downloads WordPress 7.2, installs/activates WooCommerce 11.3.2 via WP-CLI, creates `wcpm_stateful_test`, records versions in the job summary, runs integration and stateful suites against MySQL.

### Executed CI run — 2026-12-25 (PR #1, head `9e2a244`)

Run [51730251234](https://github.com/mahditak-coder/woo-product-operations/actions/runs/51730251234) — **conclusion: success** (all three jobs pass):

| Job | Environment | Result |
|---|---|---|
| Lint, unit tests and package (PHP 8.1) | PHP 8.1.34, Ubuntu | PASS — lint/PHPCS, unit 18 tests / 154 assertions, POT 444 strings, deterministic build 26 files (106,822 bytes) |
| Lint, unit tests and package (PHP 8.3) | PHP 8.3.38, Ubuntu | PASS — lint/PHPCS, unit 18 tests / 154 assertions, POT 444 strings, deterministic build 26 files (106,822 bytes) |
| WordPress integration and stateful tests | PHP 8.3.38, WordPress 7.2, WooCommerce 11.3.2, MySQL 8.0 | PASS — integration 29 tests / 735 assertions, stateful 7 tests / 275 assertions |

## Version 1.1.1 local verification (2026-12-27)

UI/UX polish round. Same environment as below.

| Check | Result |
|---|---|
| `php -l` on all 22 runtime PHP files | PASS |
| Focused PHPCS (`bin/lint.sh`, 22 runtime PHP files) | PASS, 0 violations |
| Unit suite | PASS — 26 tests, 2,598 assertions |
| POT freshness (`composer pot:check`) | PASS — 475 strings |
| Deterministic build (`bin/build-plugin.sh`) | PASS — `build/woo-product-operations-1.1.1.zip`, 27 runtime files, 117,350 bytes |

Integration, stateful and browser checks were still not executed here. The responsive layout and accessibility changes were not viewed in a real browser; they are code-reviewed only.

## Version 1.1.0 local verification (2026-12-27)

Environment used for this round: statically linked PHP 8.3.14 CLI on Linux, Composer 2.11.4, PHPUnit 10.5.67, no WordPress/WooCommerce runtime and no database.

| Check | Result |
|---|---|
| `php -l` (all runtime + test PHP files) | PASS |
| `node --check assets/admin.js` (via lint) | PASS |
| Focused PHPCS (`bin/lint.sh`, 22 runtime PHP files) | PASS, 0 violations |
| Unit suite | PASS — 26 tests, 2,598 assertions |
| POT freshness (`composer pot:check`) | PASS — 471 strings |
| Deterministic build (`bin/build-plugin.sh`) | PASS — `build/woo-product-operations-1.1.0.zip`, 27 runtime files, SHA-256 recorded |

**Not executed in this round:** the integration and stateful suites (they need WordPress core + WooCommerce + MySQL, which were not available here), CI workflows, and any real-browser click-through. The 1.0.0 executed results below remain the last recorded full-suite run and are **not** claimed for the 1.1.0 code; CI (.github/workflows/ci.yml) is expected to run the integration/stateful suites on push.

## Explicit limitations (not falsely claimed as tested)

* **HPOS**: compatibility is declared (`custom_order_tables`) and the plugin does not touch orders, but a real site with HPOS enabled vs disabled was **not separately executed** in this environment; only the default WooCommerce runtime was tested.
* **PHP/DB matrix**: locally only PHP 8.5.14 + MariaDB 13.1.2 were used. PHP 8.1.34 and 8.3.38 are verified by CI for lint/unit/POT/build; WordPress integration + stateful suites ran on PHP 8.3.38 + MySQL 8.0 (not separately on PHP 8.1 or MariaDB in CI).
* **Minimum versions**: WordPress 7.2 and WooCommerce 11.3.2 were exercised. The 1.1.0 declared lower bounds (WordPress 6.5 / WooCommerce 8.5) were **not** executed in tests or CI; verify them on a real older-version site before promising them.
* **Browser/E2E**: no browser automation, visual regression or real click-through test was executed. JS is syntax-checked only; admin behavior is covered by PHPUnit HTML/endpoint assertions including escaping and JS-dependent data attributes/nonces.
* **Concurrency/load**: lease claim, expired lease recovery, per-target lock contention branch and chunk scheduling are unit/integration tested in a single process with simulated lease states; a multi-process stress/concurrency benchmark and large-scale (100k products) performance test were not executed. Indexes exist for the main query paths, but no EXPLAIN/benchmark was recorded.
* **Real legacy production data**: migration is tested against synthetic `osh_*` fixtures matching the audited legacy schema, not a production dataset; no real production backup/restore drill was performed by the agent.
* **Action Scheduler queue workers**: tests run Action Scheduler tables/actions and invoke the operation engine via test flows; a live WP-Cron/AS queue runner loop in a production-like server was not load tested.
* **Telegram/Bale/live network**: not applicable to this product — it makes no external HTTP requests and contains no messaging code.
