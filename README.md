# WooCommerce Product Operations Manager

Independent WordPress/WooCommerce plugin (`woo-product-operations`) for previewed bulk price changes, time-scheduled price campaigns, complete price history, conflict-aware restore, background operations and operational reports. It works directly on WooCommerce product prices and has no dependency on or integration with Telegram, Bale, the legacy OmniSeller Hub plugin or the sibling `woo-telegram-bale-publisher` plugin.

## Highlights

* Bulk pricing for simple products, variable products (all variations) and individual variations: percent increase/decrease, fixed amount increase/decrease and set-to-value on regular or sale price. Product selection by search (name/SKU/ID), type, **category**, or «all products matching the current filter» (up to 500 products / 5,000 expanded targets).
* Persian-friendly admin: **Jalali (Solar Hijri) date-time input** for campaigns (Gregorian still accepted, Persian digits accepted), Jalali/Gregorian history date filters, Jalali time shown next to store/UTC times, and prices displayed with store currency, thousand separators and Persian digits.
* Mandatory preview before any change; apply queues a chunked background operation through Action Scheduler (group `wcpm`) and never processes bulk work in the normal request.
* Time-scheduled campaigns using the store timezone, stored in UTC; automatic start and end, explicit stop with confirmation, anti-stacking checks, and DST-gap validation.
* Conflict-aware restore: every apply checks that the current price still matches the recorded "before" value; newer manual changes are never overwritten and are recorded as conflicts. Finished bulk/restore operations also offer a one-click «restore all changes of this operation» button that still goes through the safe preview.
* Complete price history: old/new value, UTC time, actor, source, operation/campaign references, restore linkage, filters, search, pagination and safe CSV export (formula-injection protected, capped at 10,000 rows).
* Reports: operation status counts, item details, safe CSV export, AJAX status polling and escaped rendering everywhere.
* Durable operation engine with leases, cursor-based chunks, MySQL named locks per product target and stale-operation recovery.
* Read-only, chunked, idempotent, explicitly confirmed migration wizard for legacy pricing data in `osh_*` tables; legacy `osh_*` data is never modified and unfinished legacy campaigns/batches are imported for review without automatic continuation.
* Dedicated capabilities + nonces on every admin/AJAX path, sanitized input, prepared SQL, escaped output. Optional settings: maximum percent decrease for non-administrator roles and automatic retention cleanup for events and finished operations (price history is never deleted automatically).
* Independent uninstall: keeps data by default; opt-in delete removes only this plugin's own `wcpm_*` data/schedules and never touches legacy `osh_*` or sibling `wctbp_*` data.

## Documentation

* [User Guide](docs/USER-GUIDE.md)
* [Architecture](docs/ARCHITECTURE.md)
* [Security](docs/SECURITY.md)
* [Migration](docs/MIGRATION.md)
* [Testing & Executed Results](docs/TESTING.md)

## Installation

Download the release ZIP from GitHub Releases, install it via WordPress Plugins → Add New → Upload Plugin and activate it with WooCommerce active. Action Scheduler (bundled with WooCommerce) is required for creating bulk operations and campaigns. See the User Guide for details.

## Testing

```bash
composer install
composer lint
composer test:unit
composer test:integration   # requires WordPress + WooCommerce + disposable test DB
composer test:stateful      # requires a second disposable test DB
composer pot:check
composer build
```

See [docs/TESTING.md](docs/TESTING.md) for the executed results, environment and explicit limitations.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
