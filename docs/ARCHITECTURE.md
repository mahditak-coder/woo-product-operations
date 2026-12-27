# Architecture — WooCommerce Product Operations Manager

## Independence

This plugin is standalone: namespace `WCPM`, prefix `wcpm_`, text domain `woo-product-operations`, own DB schema and version option (`wcpm_db_version`), own option storage, own capabilities (`wcpm_*`), own Action Scheduler group (`wcpm`), own hooks (`wcpm_*`). It shares no runtime code, tables, options, hooks, credentials or HTTP client with `woo-telegram-bale-publisher` or the legacy OmniSeller Hub plugin. It makes no outbound network requests and does not load any legacy code.

## Runtime components

All classes live in `includes/` and are loaded by the PSR-4-like autoloader in `woo-product-operations.php` (`WCPM\*` → `includes/class-*.php`).

| Class | Responsibility |
|---|---|
| `Plugin` | Bootstrap, constants, HPOS compatibility declaration, table-name allowlist, Action Scheduler availability check, UTC helper, capability grants. |
| `Install` | Activation, schema creation via `dbDelta` (`createTables`), default options, capability grants, recurring schedule registration, deactivation cleanup, guarded schema upgrade (`maybeUpgrade`). |
| `Uninstall` | Keep/delete data policy. Removes only own capabilities, tables, options/transients, post meta, cron hooks and Action Scheduler group `wcpm`; multisite-aware. |
| `Pricing` | Rule validation/normalization (field, mode, amount), price normalization/comparison, rule computation for snapshots, rule summary/hash. |
| `Schedule` | Store-timezone ↔ UTC conversion with DST-gap rejection, UTC validation, overlap check, store-timezone formatting. |
| `Jalali` | Pure Jalali (Solar Hijri) calendar conversion (round-trip validated), Persian/Arabic digit normalization, mixed Gregorian/Jalali local date-time parsing through `Schedule`, date-only normalization and Jalali display formatting. |
| `Csv` | Safe CSV builder neutralizing spreadsheet formula prefixes (`= + - @`, tab, CR, BOM), removing NUL bytes, RFC-style quoting. |
| `Events` | Append-only event log (`wcpm_events`) with severity, message, sanitized JSON context, operation/campaign references. |
| `Products` | WooCommerce product/variation loading via CRUD APIs, price snapshots, target expansion for simple/variable products and variations, admin product listing and search (HPOS-friendly, no direct post queries for prices). |
| `History` | Price history insert/query/filter/search/pagination and capped export rows; source/field/actor labels. |
| `Operations` | Preview-based bulk plan, restore plan, operation/item persistence, duplicate target collapse, chunked lease/cursor engine, per-target MySQL locks, conflict verification, history writes, final operation status, stale recovery, restoration of campaign state linkage. |
| `Campaigns` | Campaign preview (timezone conversion, anti-stacking conflict detection), creation from preview with fresh conflict re-check, scheduling start/end actions, start/end/catch-up/cancel flow, campaign item snapshots, conflict-aware end restoration, campaign-operation completion sync. |
| `Migration` | Read-only, chunked, resumable, idempotent import of WooCommerce-channel legacy price history, campaigns, campaign items, price-type batches and batch items from `osh_*`; requires legacy plugin inactive; imports unfinished legacy work as `needs_review`/history without scheduling. |
| `Hooks` | Registers the product-owned Action Scheduler hooks (group `wcpm`): process operation, campaign start/end/catch-up, recovery and retention cleanup. |
| `Admin` | Menu/pages (`wcpm`, `wcpm-bulk`, `wcpm-campaigns`, `wcpm-history`, `wcpm-reports`), asset loading and localized nonces, capability/nonce guards, flash notices, safe redirect helper, shared UI helpers and sanitized input collectors. |
| `Admin_Bulk` | Bulk pricing preview/apply handlers, AJAX product search, product picker/rule UI and preview table. |
| `Admin_Campaigns` | Campaign preview/create/stop handlers, confirmed stop, campaign list/detail UI. |
| `Admin_History` | History filters/search/table, restore preview/apply handlers (Administrator), safe CSV export. |
| `Admin_Reports` | Reports summary/detail, item filters, safe CSV exports, AJAX operation status with minimal safe payload. |
| `Admin_Dashboard` | Dashboard counters/recent lists/events, data-policy settings, migration preflight/run wizard and status UI. |

## Database schema

Tables are created with `dbDelta` in `Install::createTables()` using the site's table prefix plus `wcpm_`. Schema version is stored in option `wcpm_db_version`; `Install::maybeUpgrade()` only runs DDL/defaults/caps when the installed version differs and never downgrades a newer stored version.

* `wcpm_campaigns` — id, name, description, status, starts_at_utc, ends_at_utc, store_timezone, rule_json, conflict_policy, created_by, created_at, updated_at, finished_at, legacy_id. Indexes: unique `legacy_id`, `(status, starts_at_utc)`, `(status, ends_at_utc)`.
* `wcpm_campaign_items` — id, campaign_id, product_id, variation_id, before/after regular & sale & sale schedule snapshots, item_status, applied_at, restored_at, error, legacy_id. Unique `(campaign_id, product_id, variation_id)`, unique `legacy_id`, target and campaign/status indexes.
* `wcpm_operations` — id, type (`bulk_price`, `campaign_apply`, `campaign_end`, `restore`), status, params_json, `cursor`, total, processed, failed, lease_owner, lease_expires_at, scheduled_at, started_at, finished_at, error, created_by, created_at, updated_at, legacy_id. Unique `legacy_id`; indexes `(status, scheduled_at)`, `(type, status)`, `created_at`.
* `wcpm_operation_items` — id, operation_id, product_id, variation_id, field, before_json, after_json, item_status (`pending`, `applied`, `restored`, `skipped`, `conflict`, `failed`), error, restore_of_id, applied_at, restored_at, legacy_id. Unique `(operation_id, product_id, variation_id, field)`, unique `legacy_id`, target and operation/status indexes.
* `wcpm_price_history` — id, operation_id, campaign_id, product_id, variation_id, field, old_value, new_value, changed_at (UTC), actor_id, source (`bulk`, `campaign`, `restore`, `legacy_import`), restore_of_id, legacy_id, created_at. Unique `legacy_id`; indexes target/time, operation, campaign, source/time, changed_at.
* `wcpm_events` — id, operation_id, campaign_id, severity, event, message, context_json, created_at. Indexes on created_at, operation_id, campaign_id.

Options: `wcpm_db_version` (autoload off), `wcpm_delete_data_on_uninstall` (default `no`, autoload off), `wcpm_retention_days` (default `0` = keep forever, autoload off), `wcpm_max_percent_decrease` (default `0` = no cap, autoload off), `wcpm_migration_legacy_v1` (migration state, autoload off). Per-user transients use `wcpm_bulk_preview_<user>`, `wcpm_campaign_preview_<user>`, `wcpm_restore_preview_<user>`, `wcpm_notice_<user>`, and `wcpm_migration_preflight_<user>`; previews expire after 300 seconds, notices after 120 seconds, preflight after 1800 seconds. Uninstall delete mode removes all `wcpm_*` options/transients.

## Operation engine

* Every plan is generated from a **preview**:
  * Bulk preview expands selections (simple product = itself; variable = all variations; individual variation IDs allowed), computes before/after per target, validates rules, detects unchanged/invalid items and blocks targets in active/scheduled/paused/needs_review campaigns or active operations (`campaign_apply`, `bulk_price`, `restore`).
  * Restore preview validates selected history rows, rejects duplicate target+field, expired/invalid values, missing products, incompatible sale prices, unchanged prices, and blocks targets with non-terminal campaigns or active operations.
* Preview storage is a per-user transient with a random one-time 32-char token. Apply handlers verify capability, nonce, token with `hash_equals`, TTL and at least one `pending` item, then consume the preview and insert the operation.
* `Operations::createOperation()` collapses duplicate `product:variation:field` rows, encodes snapshots, counts pending/terminal items, refuses to create pending work without Action Scheduler, and queues `wcpm_process_operation` in group `wcpm`. Operations with no pending items finalize immediately.
* `processChunk()` atomically claims a 120-second lease (`status IN (pending,running)` and expired/no lease or same owner), selects up to 20 pending items by `id > cursor`, and for each item:
  1. Acquires a per-target MySQL `GET_LOCK` (5s wait; busy → defer and retry next chunk).
  2. Loads the WooCommerce product via CRUD, builds the current snapshot.
  3. Verifies current field value equals the recorded before value; mismatch → `conflict` (newer price preserved). Missing/invalid target → `failed`; already at target or invalid sale price → `skipped`.
  4. Saves the price via `WC_Product::set_regular_price`/`set_sale_price` + `save()`.
  5. Writes a `wcpm_price_history` row (old/new, UTC timestamp, actor, source, operation/campaign, `restore_of_id` if applicable) and marks the item `applied`/`restored`; logs warnings for conflict/failure.
  6. Releases the lock; advances cursor and updates counters. After the chunk, releases the lease, reschedules the next chunk when work remains, or finalizes the operation.
* Final status (`finalizeOperation`): `completed` if all succeeded/skipped; `partial` if successes plus conflicts/failures; `failed` if only failures (or failures with conflicts); `needs_review` if only conflicts; completed with no pending otherwise. Finalization triggers campaign state sync for `campaign_apply`/`campaign_end`.
* `wcpm_recover` (every 300s) re-queues up to 20 stale operations that have no valid lease and have not been updated for 180s, only if no action is already scheduled. `wcpm_operation_chunk_size` filter bounds chunk size 1–100.
* `wcpm_cleanup` (daily) runs `Operations::cleanup()`: when `wcpm_retention_days` > 0 it deletes events older than N days and at most 500 finished operations (plus their items) per run; price history and campaigns are never deleted automatically.
* Bulk and campaign plans reject selections whose expanded variation targets exceed 5,000 items (`Products::MAX_TARGETS`); selected product IDs remain capped at 500 (`Products::MAX_SELECTION`). Selected-limit and percent-decrease cap (`wcpm_max_percent_decrease`, non-administrators only) are enforced in the admin preview handlers.

## Campaign engine

* Times are entered in store local time, converted with `wp_timezone()` to UTC via `Schedule::toUtc()`; nonexistent DST-gap times return null and are rejected. Stored UTC values drive all schedules/comparisons.
* Preview validates name/rule/times/products, clamps past starts to now, requires future end after start, expands targets, computes before/after snapshots, and flags anti-stacking conflicts: overlapping `scheduled` campaigns, any `running`/`paused`/`needs_review` campaign on the target, or active operation in `campaign` context.
* Start and end inputs may be Gregorian or Jalali local date-times (Persian digits accepted); both are normalized and converted through `Jalali::parseLocal()` → `Schedule::toUtc()`.
* `createFromPreview()` requires Action Scheduler, rejects any conflict or zero pending rows, re-checks conflicts again at creation time, inserts a `scheduled` campaign with snapshot items, and schedules `wcpm_campaign_start` at start and `wcpm_campaign_end` at end.
* `start()` claims `scheduled` → `running` only when within start time (60s tolerance), expires missed windows (`ends_at <= now`) as `completed` without price changes, then creates a `campaign_apply` operation with snapshot items. On failure it restores `scheduled`. If no items need changes it transitions to `running` and ensures the end action exists. Campaign items are updated per operation item finish.
* `end($id, $manual, $actor)`:
  * `scheduled` auto-end after expiry → `completed`; manual stop → `canceled`; both unschedule actions and change no prices.
  * running/paused/needs_review: refuses while a `campaign_apply` operation is active; returns safely if a `campaign_end` operation is active; builds restore specs only for `applied` items (before = campaign after snapshot, after = before value for the rule field), sets status to `paused` while the `campaign_end` operation is queued (restoring previous status on failure). If no applied items exist, closes the campaign: manual stop of `needs_review`/`paused` → `canceled`, otherwise `needs_review` if unresolved items exist, else `completed`.
* `onOperationFinished()` for `campaign_apply`: if any item conflict/failure → campaign `needs_review`; otherwise stays `running`. For `campaign_end`: `completed` if no conflict/failure, else `needs_review` with `finished_at`.
* `catchUp()` runs every 300s: starts up to 20 due `scheduled` campaigns (expiring missed ones) and ends up to 20 due `running` campaigns plus `needs_review` campaigns that still have at least one `applied` item. A single campaign start/end action also remains scheduled in Action Scheduler for normal timing.

## Security model

* Every state-changing admin POST calls `Admin::guardPost($capability, $action)` (`current_user_can` + `check_admin_referer($action, '_wcpm_nonce')`). Capability mapping: pricing page/actions and history/report exports `wcpm_manage_pricing`; campaigns `wcpm_manage_campaigns`; restore preview/apply, settings and migration `wcpm_restore_prices`. Page render calls `Admin::requireCap()`.
* AJAX endpoints check `check_ajax_referer` with dedicated actions (`wcpm_product_search`, `wcpm_operation_status`) and capability; responses are JSON with whitelisted fields only.
* Input sanitized/validated (`sanitize_text_field`, `sanitize_textarea_field`, `sanitize_key`, `absint`/int casts, allowlists, regex for IDs/dates/times). SQL uses `$wpdb->prepare` and format arrays; table names come from the internal allowlist.
* Output escaped by context (`esc_html`, `esc_attr`, `esc_url`, `esc_textarea`, `wp_kses_post` on internal badge markup). No raw request value is echoed unsafely.
* Redirects use `wp_safe_redirect`; test-only `WCPM_TESTING` mode throws `WCPM_REDIRECT:` / `WCPM_CSV:` exceptions for asserting flows without exiting. Production never defines it.
* CSV cells pass through `Csv::safeCell()`; filesystem downloads send `Content-Type: text/csv`, `X-Content-Type-Options: nosniff`, `Content-Disposition: attachment`. Exports are capped at 10,000 rows and logged as events without sensitive data.
* Migration only SELECTs `osh_*`; no INSERT/UPDATE/DELETE against legacy tables/options; refuses while legacy plugin is active; has no external HTTP calls and no stored secrets.
* `uninstall.php` only loads this plugin's classes and removes only its own data (when delete mode is enabled). Legacy `osh_*` and sibling `wctbp_*` data are explicitly preserved.

## HPOS

`woo-product-operations.php` declares compatibility with WooCommerce custom order tables (`FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true)`) on `before_woocommerce_init`. The plugin reads/writes no orders and no order meta; its data lives in its own six tables and price changes use WooCommerce product CRUD APIs. HPOS enabled/disabled real-site scenarios were not separately exercised in tests (see `docs/TESTING.md`).
