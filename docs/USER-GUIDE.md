# User Guide — WooCommerce Product Operations Manager

## Overview

This plugin adds independent pricing operations to WooCommerce: previewed bulk price changes, time-scheduled price campaigns, complete price history, conflict-aware restore, background operations and operational reports. WooCommerce is the single source of truth for products, variations and prices. The plugin never sends Telegram/Bale messages, makes no external HTTP requests, stores no credentials and shares no runtime code, tables, options or hooks with `woo-telegram-bale-publisher` or the legacy OmniSeller Hub (`osh_*`) plugin.

All admin actions require a dedicated capability and a nonce. Bulk work is only performed by Action Scheduler (bundled with WooCommerce) in group `wcpm`; creating a bulk operation or campaign while Action Scheduler is unavailable is refused with an explanatory message instead of processing in the request.

## Capabilities

| Capability | Default roles | Grants access to |
|---|---|---|
| `wcpm_manage_pricing` | Administrator, Shop Manager | Dashboard (`wcpm`), Bulk pricing (`wcpm-bulk`), Price history view/CSV (`wcpm-history`), Operations reports/CSV (`wcpm-reports`) |
| `wcpm_manage_campaigns` | Administrator, Shop Manager | Campaigns (`wcpm-campaigns`), campaign operation AJAX status polling |
| `wcpm_restore_prices` | Administrator only | Restore preview/apply from history, Dashboard data-policy settings, legacy migration preflight/run |

Capabilities are added on activation to existing roles and removed on uninstall (both keep and delete data modes).

## 1. Dashboard (`عملیات محصول → داشبورد عملیات`)

Requires `wcpm_manage_pricing`. Shows counters for operations (total, active, failed/partial/needs-review, price conflicts), campaigns (total, scheduled, running, needs-review), number of price-history rows, recent operations, recent events, quick links and notices.

For Administrators (`wcpm_restore_prices`) the Dashboard also contains:

* **Settings**: the uninstall data policy (keep by default / delete data on uninstall). Enabling delete mode requires the explicit confirmation checkbox.
* **Legacy migration wizard** for `osh_*` pricing data. See section 7.

## 2. Bulk Pricing (`قیمت‌گذاری گروهی`)

Requires `wcpm_manage_pricing`.

1. Select products with the filterable product table (search, type, **category**; simple and variable products), the AJAX quick search (name/SKU/ID) or by typing/commas-separating IDs. To work on a whole category or filtered result, tick **«همه محصولات مطابق فیلتر فعلی انتخاب شوند»** (up to 500 products; expanded variation targets are capped at 5,000). All selection methods are combined. Selecting a variable product expands all of its variations; individual variation IDs can also be entered.
2. Choose the price field (`regular_price` or `sale_price`), method (`percent_increase`, `percent_decrease`, `fixed_increase`, `fixed_decrease`, `set`) and amount. Prices are rounded with the store currency decimals. Sale price must be lower than regular price. Invalid values or unchanged results are shown as skipped, never silently applied.
3. Click **ساخت پیش‌نمایش (بدون تغییر قیمت)**. Preview is stored per-user for 5 minutes with a one-time token and shows before/after values and the status of every item (`pending`, `skipped`, `conflict`, `failed`). No price changes occur during preview.
4. Review the preview, then **تأیید و اجرای عملیات گروهی**. The token/plan expires after 5 minutes or after use. The operation is queued asynchronously and you are taken to its report page.

Safety rules:

* Items in an active/scheduled/paused/needs-review campaign or targeted by another pending/running operation on the same product/variation are marked `conflict` and not queued.
* At execution time the current price is verified against the recorded before value. If a newer price exists, the item becomes `conflict` and is skipped; newer changes are never overwritten.
* Applying with zero pending items is refused.

## 3. Campaigns (`کمپین‌ها`)

Requires `wcpm_manage_campaigns`.

1. Fill the campaign name (max 190 chars), optional description (max 2000), rule (same fields/methods as bulk), start and end date-times in the **store timezone** — either Gregorian (`datetime-local`) or **Jalali** (`1405/10/06 20:30`, Persian digits accepted; the Jalali field wins when filled) — and select products like in Bulk Pricing (including the category filter and «همه محصولات مطابق فیلتر فعلی» option).
2. Click preview. Times are converted with `wp_timezone()` and stored in UTC. Past start times are clamped to now; end must be in the future and after start; nonexistent local times in a DST gap (or invalid Jalali dates) are rejected. The preview shows Gregorian, UTC and Jalali ranges.
3. Preview reports `pending`/`skipped`/`conflict`/`failed` items and is available for 5 minutes with a one-time token.
4. If the preview contains **any conflict**, creating the campaign is refused. Conflicts include another scheduled campaign whose window overlaps, any running/paused/needs-review campaign on the same product, or an active/pending operation on the same product. Campaigns can never be stacked on the same product target. Conflicts are also re-checked when creating the campaign.
5. **تأیید و زمان‌بندی کمپین** creates a `scheduled` campaign and schedules start and end actions in Action Scheduler group `wcpm`.
6. At start, a chunked `campaign_apply` operation applies prices using the recorded snapshots. A recurring catch-up task (every 5 minutes) starts due campaigns and expires campaigns whose whole window was missed without any price change. If an apply item conflicts/fails, the campaign becomes `needs_review`.
7. At end (or explicit stop), a chunked `campaign_end` operation restores only items whose current price still equals the price the campaign applied. Items changed afterward by a newer price are marked `conflict` and preserved; a campaign whose end operation has any conflict or failure ends in `needs_review`. Stop/end has always an explicit confirmation checkbox. Stopping a campaign before it starts cancels it without price changes.

Campaign statuses: `scheduled`, `running`, `paused`, `completed`, `canceled`, `needs_review`, `failed`. Campaign item statuses: `pending`, `applied`, `skipped`, `conflict`, `failed`, `restored`, `needs_review`.

## 4. Price History (`تاریخچه قیمت`)

Requires `wcpm_manage_pricing` to view/export. Restoring requires `wcpm_restore_prices`.

* Every applied price change writes a history row with: old value, new value, exact UTC time, actor user ID (0 = system, e.g. a campaign), source (`bulk`, `campaign`, `restore`, `legacy_import`), operation ID, campaign ID and restore linkage (`restore_of_id`).
* Filters: text search (product name or ID), product ID, field, source, actor ID, operation ID, campaign ID and store-local date range — entered as Jalali (`1405/10/06`) or Gregorian (`2026-12-27`), validated and converted to UTC boundaries. Table is paginated; ordering is newest first; each row shows store time, Jalali time and UTC.
* **CSV export**: safe CSV of all matching rows up to 10,000 rows, protecting against spreadsheet formula injection (`= + - @`, tab/CR, BOM) and NUL bytes.
* **Restore** (Administrator only):
  1. Select one or more history rows (max 100) and click restore preview.
  2. Each row may restore the field from `new_value` back to `old_value` only if the current price still equals `new_value`; otherwise it is marked `conflict` and skipped. Duplicate product/variation/field selections after the first are ignored with a note. Missing products, invalid old values, sale prices not lower than the current regular price, unchanged targets and products blocked by active campaigns/operations are marked `failed`/`skipped`/`conflict`.
  3. Preview is stored for 5 minutes with a one-time token. Applying with no pending items is refused; otherwise a chunked `restore` operation is queued. The current price is verified **again** at execution time. Successful restores write new history rows with source `restore` and `restore_of_id` linking to the restored row.

## 5. Reports (`گزارش عملیات`)

Requires `wcpm_manage_pricing`.

* Summary table of operations with filters by type (`bulk_price`, `campaign_apply`, `campaign_end`, `restore`) and status (`pending`, `running`, `paused`, `completed`, `partial`, `failed`, `canceled`, `needs_review`), item result counts, creator, timestamps, pagination and safe CSV export.
* Operation detail view: per-item before/after, item status (`pending`, `applied`, `restored`, `skipped`, `conflict`, `failed`), error, timestamps and item filter; safe CSV export of items (up to 10,000 rows); safe AJAX status polling with nonce/capability and a minimal escaped payload.
* **One-click restore**: a finished bulk/restore operation with applied items shows «بازگردانی همه تغییرات این عملیات (با پیش‌نمایش امن)» for Administrators. It builds the standard restore preview (up to the last 100 history rows of that operation) on the History page; nothing changes until the preview is confirmed, and newer prices are still protected as conflicts. Campaign operations are restored from the Campaigns page (stop/end).
* Operation statuses reflect the terminal outcome: all succeeded → `completed`; some succeeded with conflict/failure → `partial`; only failures → `failed`; only conflicts → `needs_review`.

## Background processing

* Action Scheduler hooks in group `wcpm`: `wcpm_process_operation` (chunk of up to 20 items by default; filter `wcpm_operation_chunk_size` can change it within 1–100), `wcpm_campaign_start`, `wcpm_campaign_end`, `wcpm_campaign_catchup` (recurring every 300s), `wcpm_recover` (recurring every 300s), `wcpm_cleanup` (recurring daily, retention option).
* Each chunk claims a lease (120s) and advances a cursor (`id` of last processed item). A per-target MySQL named lock (`GET_LOCK`) serializes overlapping target updates. Stale operations (no valid lease, not updated for 180s) are re-queued by recovery; nothing is executed inline in normal requests.
* Deactivating the plugin clears its own scheduled hooks; uninstall delete mode clears its own Action Scheduler group.

## 6. Settings & data policy

Only Administrators (`wcpm_restore_prices`) can change settings: **delete data on uninstall** (default `no` = keep data; enabling `yes` requires explicit confirmation), **maximum percent decrease for non-administrator roles** (default `0` = no cap; applies to shop managers and other roles without the restore capability on bulk pricing and campaign previews) and **retention days** for events and finished operations (default `0` = keep forever; daily cleanup never deletes price history or campaigns). Regardless of the policy, uninstall removes this plugin's capabilities, and it never touches legacy `osh_*` or sibling `wctbp_*` data.

## 7. Legacy migration wizard (`osh_*` pricing data)

Only Administrators (`wcpm_restore_prices`). It is manual, one-time, read-only toward legacy tables, chunked and idempotent; see [MIGRATION.md](MIGRATION.md).

* Refuses while the legacy OmniSeller Hub plugin is active. The legacy plugin must be deactivated (not deleted) by the administrator; `osh_*` data remains untouched.
* Requires a successful **preflight** in the current request/user within the last 30 minutes and the explicit confirmation checkbox (database backup taken and legacy plugin deactivated).
* Imports WooCommerce-channel price history (`channel_key` empty or `woocommerce`), campaigns, campaign items, price-type bulk batches and batch items. Imported rows carry unique `legacy_id` values so re-running or continuing is safe.
* Unfinished legacy campaigns and batches are imported as `needs_review`/historical with no schedules, no leases and no automatic continuation. Legacy campaigns preserve current-price snapshots for review.

## Uninstall

* Keep mode (default): only capabilities are removed. Tables, options, transients, post meta and events remain.
* Delete mode: removes only `wcpm_*` tables, `wcpm_*` options/transients (including migration state and notices), `_wcpm_*` post meta, `wcpm_*` cron hooks and Action Scheduler group `wcpm`. It never modifies or deletes legacy `osh_*`, sibling `wctbp_*`, or other plugin data.
