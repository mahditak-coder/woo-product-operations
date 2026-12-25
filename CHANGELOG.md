# Changelog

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
