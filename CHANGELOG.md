# Changelog

## 1.1.1 — 2026-12-27

* UI/UX polish: responsive mobile layout (full-width filters, compact cards, horizontal-scroll hint for wide tables), clear Persian labels for apply/restore times, corrected right-to-left ordering of mixed dates and labels, consistent Persian digits in counters, accessible row checkboxes, live status announcements for screen readers, keyboard focus outlines and simpler help texts.

## 1.1.0 — 2026-12-27

* Product selection by category and "select all products matching the current filter" (up to 500 products, 5,000 expanded targets) in bulk pricing and campaigns.
* Jalali (Solar Hijri) date-time input for campaigns and Jalali/Gregorian date filters for price history, Persian/Arabic digits accepted; Jalali time shown in campaign preview, campaign list and history table.
* Prices in bulk/campaign previews, campaign detail, restore preview, product list and operation report items are displayed with the store currency, thousand separators and Persian digits (stored and CSV values stay raw).
* One-click "restore all changes of this operation" on the operation report, reusing the preview-first and conflict-aware restore pipeline (`wcpm_restore_operation`).
* New settings: maximum percent decrease for non-administrator roles and automatic daily retention cleanup for events and finished operations (price history is never deleted automatically).
* Lowered minimum requirements to WordPress 6.5 / WooCommerce 8.5 (tested up to WordPress 7.2 / WooCommerce 11.3).
* Clamping to zero now shows an explanatory note in preview; expanded-variation target cap (5,000 items); catch-up also ends `needs_review` campaigns that still have applied prices; schema upgrades run even when WooCommerce is inactive.
* History search product-name lookup limit raised from 100 to 300 products; new `OperationsV11Test` integration suite; 8 new unit tests for the Jalali engine.

## 1.0.0 — 2026-12-25

* Initial independent release as `woo-product-operations` (namespace `WCPM`, prefix `wcpm_`, text domain `woo-product-operations`, Action Scheduler group `wcpm`, namespace capabilities `wcpm_*`).
* Six-table schema (`wcpm_campaigns`, `wcpm_campaign_items`, `wcpm_operations`, `wcpm_operation_items`, `wcpm_price_history`, `wcpm_events`) with versioned `dbDelta` installation and optimistic upgrade guard.
* Bulk pricing for simple products, variable products and individual variations with preview tokens, conflict checks, chunked background operations and lease/cursor recovery.
* Scheduled campaigns with store-timezone to UTC conversion, DST-gap rejection, automatic start/end via Action Scheduler, anti-stacking validation, catch-up recovery and conflict-aware stop/end restoration.
* Complete price history with before/after values, actor/source/operation/campaign/restore references, filters, search, pagination and CSV injection-safe export.
* Previewed manual restore with duplicate target/field rejection, current-value verification, conflict recording and `restore_of_id` linkage.
* Operation reports, item filtering, CSV summary/item exports, AJAX status polling and escaped detail pages.
* Read-only, chunked, resumable, idempotent one-time migration wizard for legacy `osh_*` pricing history, campaigns, campaign items, bulk batches and batch items; legacy data is never modified and unfinished legacy work never resumes automatically.
* Isolated uninstall: keep mode removes only capabilities; delete mode removes only own tables/options/transients/post meta/cron/Action Scheduler group `wcpm` and preserves `osh_*` and `wctbp_*`.
* Focused PHPCS ruleset, POT builder, deterministic ZIP builder, GitHub CI/release workflows, unit/integration/stateful test suites.
