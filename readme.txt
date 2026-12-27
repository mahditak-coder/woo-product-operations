=== WooCommerce Product Operations Manager ===
Contributors: mahditak-coder
Tags: woocommerce, pricing, bulk edit, campaigns, price history, scheduled sale
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 8.5
WC tested up to: 11.3

Previewed bulk price operations, time-scheduled price campaigns, complete price history, conflict-aware restore and reports for WooCommerce products and variations — fully independent from Telegram/Bale or any messaging plugin.

== Description ==

WooCommerce Product Operations Manager is an independent pricing-operations plugin for WooCommerce. WooCommerce remains the single source of truth for products and prices; this plugin never sends messages and never communicates with Telegram, Bale or any external API.

Key features:

* **Bulk pricing** for simple products, variable products (all variations) and individual variation IDs. Methods: percent increase/decrease, fixed amount increase/decrease and set-to-value, on regular price or sale price. Every change requires a preview; the preview shows before/after values, skipped items and conflicts before anything is queued.
* **Background operation engine** using Action Scheduler (group `wcpm`): chunked processing with a cursor, leases, per-target MySQL named locks, next-chunk rescheduling, stale-operation recovery and final operation statuses (`completed`, `partial`, `failed`, `needs_review`, `canceled`). No bulk price change is processed inside the normal admin request.
* **Scheduled campaigns** in the store timezone (stored in UTC): preview, anti-stacking validation against overlapping/active campaigns and active operations, automatic start and end, catch-up recovery for missed schedules, explicit confirmed stop, and safe restoration at end/stop only when the current price still equals the price applied by the campaign.
* **Complete price history**: old value, new value, exact UTC time, actor, source (`bulk`, `campaign`, `restore`, `legacy_import`), operation/campaign linkage and restore linkage. Filters for product, field, source, actor, operation, campaign and store-timezone date range, plus text search and pagination.
* **Safe CSV exports** for history and operations, capped at 10,000 rows, with spreadsheet formula-injection protection on every cell and `nosniff` download headers.
* **Previewed manual restore** from history with duplicate target/field rejection and current-value verification. If the current price differs from the recorded new value, the item is marked conflict and the newer change is preserved; it is never overwritten. Successful restores write a new history row linked through `restore_of_id`.
* **Reports** page with operation summaries, item details, filters, CSV exports, AJAX status polling with a minimal safe payload, and escaped rendering.
* **Read-only one-time migration wizard** for legacy OmniSeller Hub pricing data (`osh_*`): copies only WooCommerce-channel price history, campaigns, campaign items, price-type batches and batch items; refuses while the legacy plugin is active; requires a fresh preflight and explicit confirmation; is chunked, resumable and idempotent via unique `legacy_id`; never modifies `osh_*`; imports unfinished legacy campaigns/batches as `needs_review` with no automatic continuation.
* **Dedicated capabilities and nonces** on every admin POST and AJAX path, sanitized inputs, prepared SQL and context-escaped output.
* **Isolated uninstall**: keep data by default; opt-in delete removes only this plugin's own tables (`wcpm_*`), options/transients (`wcpm_*`), post meta (`_wcpm_*`), WP-Cron hooks (`wcpm_*`) and Action Scheduler group `wcpm`. Legacy `osh_*` and sibling `wctbp_*` data are never touched.

== Installation ==

1. Upload the plugin ZIP to `/wp-content/plugins/` and activate it, or install the ZIP from WordPress Plugins → Add New → Upload Plugin.
2. Make sure WooCommerce (11.3 or later, including Action Scheduler) is active.
3. Open **عملیات محصول** in the WordPress admin menu. The five screens are: داشبورد عملیات (`wcpm`), قیمت‌گذاری گروهی (`wcpm-bulk`), کمپین‌ها (`wcpm-campaigns`), تاریخچه قیمت (`wcpm-history`) and گزارش عملیات (`wcpm-reports`).
4. Select products, choose a price rule, build a preview, review it, then apply. Applying queues a background operation; follow its progress on the Reports page.
5. Optional: if you have legacy OmniSeller Hub pricing data, deactivate (not delete) the legacy plugin, run the preflight and migration from the Dashboard after reviewing the backup note.

== Frequently Asked Questions ==

= Does this plugin publish or message anything to Telegram, Bale or other channels? =

No. This is a pricing-operations product only. It makes no external HTTP requests, stores no bot tokens or credentials, and shares no runtime code, tables, options or hooks with `woo-telegram-bale-publisher`, the legacy OmniSeller Hub plugin or any messaging plugin.

= What happens if the price changes after a preview but before an item is applied? =

The operation item verifies that the current price still equals the recorded "before" value. If it differs, the item is marked `conflict` and skipped; the newer price is never overwritten. Campaign end/stop and manual history restore use the same conflict rule.

= Are multiple campaigns allowed on the same product? =

No. A campaign preview marks a product as conflicting if it belongs to an active/scheduled/paused/needs-review campaign in an overlapping or active state, or if an active operation targets the same product. Creating a campaign with conflicts is refused. Active campaigns also block bulk pricing/restore on their products to prevent stacking.

= What does "stop campaign" do? =

A scheduled campaign is canceled with no price change. A running campaign with applied items is put into a restoring operation: only items whose current price still equals the campaign-applied value are restored to their before values; newer changes are marked `conflict`/`needs_review` and preserved. Stop requires explicit confirmation.

= How does the migration handle legacy data? =

The wizard only reads legacy `osh_*` tables; it never INSERTs/UPDATEs/DELETEs there. It refuses if the legacy plugin is active. It imports WooCommerce-channel history rows (`channel_key` empty or `woocommerce`), campaigns, campaign items, price-type batches and batch items with unique `legacy_id` values, and skips rows outside this product's scope. Active legacy campaigns become `needs_review` with current-price snapshots and no schedules; unfinished legacy batches are recorded as historical/`needs_review` and are never resumed. It is chunked, resumable and idempotent, requires a fresh preflight (30-minute gate) and explicit confirmation of backup and legacy-plugin deactivation.

= What does uninstall remove? =

By default (keep data), uninstalling removes only this plugin's capability additions. If an Administrator explicitly enables "delete data on uninstall" on the Dashboard, uninstall also drops this plugin's own `wcpm_*` tables, options/transients, `_wcpm_*` post meta, `wcpm_*` scheduled hooks and Action Scheduler group `wcpm`. It never touches `osh_*` or sibling product data.

= Does the plugin work with HPOS? =

The plugin performs no order reads or writes at all. It declares WooCommerce custom order tables (HPOS) compatibility and its schema/queries are limited to its own tables and product price APIs.

== Screenshots ==

1. Dashboard with operation/campaign counters, recent operations, recent events, limited settings and migration wizard.
2. Bulk pricing page with product search/picker, preview table and apply action.
3. Campaigns page with preview, schedule summary, campaign list/detail and confirmed stop.
4. Price history page with filters, restore preview and safe CSV export.
5. Operation reports with summary/detail tables, filters and background status polling.

== Changelog ==

= 1.1.1 =
* UI/UX polish: responsive mobile layout (full-width filters, compact cards, horizontal-scroll hint for wide tables), clear Persian labels for apply/restore times, corrected right-to-left ordering of mixed dates and labels, consistent Persian digits in counters, accessible row checkboxes, live status announcements for screen readers, keyboard focus outlines and simpler help texts.

= 1.1.0 =
* Product selection by category and "select all products matching the current filter" (up to 500 products) in bulk pricing and campaigns.
* Jalali (Solar Hijri) date-time input for campaigns and Jalali/Gregorian date filters for price history, Persian digits accepted; Jalali time shown in campaign previews and history.
* Prices in previews, restore preview, product list and operation reports are shown with the store currency, thousand separators and Persian digits.
* One-click "restore all changes of this operation" from the operation report (still preview-first and conflict-aware).
* New settings: maximum percent decrease for non-administrator roles and automatic retention cleanup for events and finished operations (price history is never deleted automatically).
* Lowered minimum requirements to WordPress 6.5 / WooCommerce 8.5 (tested up to WordPress 7.2 / WooCommerce 11.3).
* Clamping-to-zero now shows an explanatory note; expanded-variation target cap (5,000 items); catch-up also ends needs-review campaigns that still have applied prices; schema upgrades run even when WooCommerce is inactive.

= 1.0.0 =
* Initial independent release as `woo-product-operations`.
* Previewed bulk pricing for simple products, variable products and variations with background chunked operations.
* Store-timezone scheduled campaigns with automatic start/end, anti-stacking, catch-up and conflict-aware restoration.
* Complete price history with filters/search/safe CSV export and previewed conflict-aware restore.
* Reports, item filtering, safe CSV exports and AJAX status polling.
* Read-only chunked idempotent migration wizard for legacy `osh_*` pricing data.
* Isolated uninstall preserving legacy `osh_*` and sibling `wctbp_*` data.
* Focused PHPCS ruleset, POT builder, deterministic release ZIP and CI/release workflows.

== Upgrade Notice ==

= 1.1.1 =
UI/UX and accessibility fixes on top of 1.1.0. Upgrade together with 1.1.0.

= 1.0.0 =
First independent release. See docs/MIGRATION.md before importing legacy pricing data.
