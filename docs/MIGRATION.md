# Migrating Legacy `osh_*` Pricing Data

The Dashboard includes an explicit, manual, one-time migration wizard for legacy OmniSeller Hub pricing data (`osh_*` tables). It is **read-only** toward legacy data, chunked, resumable and idempotent. Access requires `wcpm_restore_prices` (Administrator default). The legacy plugin's own code is never loaded.

## Guarantees

1. **Read-only legacy side**: no INSERT/UPDATE/DELETE is ever issued against `osh_*` tables, options or meta. Only `SELECT` queries are executed against whitelisted legacy tables built as `{$wpdb->prefix}osh_<name>`.
2. **Refuses while legacy plugin is active**: `Migration::legacyPluginActive()` checks `active_plugins`, network `active_sitewide_plugins` and the loaded `OSH_Plugin` class; `preflight()` sets `can_run=false` and `begin()`/`run()` return an explicit error. The administrator must deactivate (not delete) the legacy plugin; both plugins running price engines simultaneously would conflict. Legacy data stays untouched and frozen.
3. **No legacy work is continued automatically**: active/unfinished legacy campaigns and unfinished bulk batches are imported as `needs_review`/historical records with no schedule, no lease and no Action Scheduler action. Nothing is enqueued or resumed.
4. **Explicit preconditions**: execution requires (a) a fresh read-only preflight transient for the current user (`wcpm_migration_preflight_<user>`, TTL 30 minutes) and (b) the explicit confirmation checkbox (full DB backup taken and legacy plugin inactive).
5. **Chunked & resumable**: steps run with keyset cursors, bounded rows per query and a 3-second / 20-iteration budget per request. State (status, steps/cursors, counts, notes) is stored in option `wcpm_migration_legacy_v1` (autoload off). Each click advances the work or finishes a step and reports the next step to continue.
6. **Idempotent**: every imported row has a unique `legacy_id` enforced by a unique DB index plus an existence check before insert. Repeating a step or the whole wizard skips already-imported rows and does not duplicate records. Completed state is terminal; re-running returns the completed state without changes.
7. **Scope**: only the pricing data owned by this product is copied. Legacy channels other than WooCommerce (`channel_key` not empty/`woocommerce`) are counted as excluded and not copied; non-price legacy bulk batches are skipped with notes.

## Wizard steps (in order)

1. `campaigns` — reads `osh_campaigns` in chunks of 50 by `id`.
   * Name/description sanitized (length capped); legacy type/amount converted to a valid product rule (`percent_decrease` / `fixed_decrease` / `set` on `sale_price`; invalid rule falls back to a safe default with a note and preserves original values inside `rule_json.legacy`).
   * Legacy local timestamps (`current_time('mysql')`) converted from the store timezone to UTC; invalid ranges get an informational +1h window with a note; `store_timezone` stored.
   * Status mapping:
     * `ACTIVE`, `SCHEDULED`, `RUNNING` → `needs_review` (no schedules; finished_at null; review required)
     * `COMPLETED`, `COMPLETE`, `DONE` → `completed`
     * `CANCELLED`, `CANCELED` → `canceled`
     * `DRAFT` → `canceled`
     * `FAILED`, `ERROR` → `failed`
     * anything else → `needs_review`
2. `campaign_items` — reads `osh_campaign_products` in chunks of 100 by `id`.
   * Maps legacy campaign ID to new campaign ID via `legacy_id`; rows without a mapped campaign are skipped with a note.
   * Captures **current WooCommerce snapshots** for before/after fields (regular/sale/sale schedule) instead of trusting legacy computed prices.
   * For active/unfinished legacy campaigns: `item_status = needs_review` with an explanatory error; for historical/completed campaigns: `skipped` with a note. Missing products become `needs_review`/`failed`. No `applied_at` values are fabricated.
3. `price_history` — reads `osh_price_history` in chunks of 100 by `id` filtered to `channel_key IN ('', 'woocommerce')`.
   * Field inferred as `sale_price` when legacy `rule_id > 0`, else `regular_price`; values normalized to store decimals; invalid/missing old or new prices and invalid product IDs are skipped with notes (counted as skipped in the step).
   * Legacy campaign reference mapped when possible (`campaign_id` null if unmapped).
   * Timestamps converted to UTC; actor from legacy `user_id` (0 if absent); source `legacy_import`; `legacy_id = osh_price_history:<id>`.
4. `batches` — reads `osh_batches` in chunks of 50 by string ID key.
   * Only price-type batches (`price`, `pricing`, or type containing `price`) are imported; others are skipped with a note.
   * Status mapping: done/completed/complete/success → `completed`; failed/error → `failed`; cancelled/canceled → `canceled`; anything else (pending/running/paused/etc.) → `needs_review` with no schedule/lease and explanatory error.
   * Stored as `wcpm_operations` rows of type `bulk_price`; original batch details preserved in `params_json.legacy`; progress counters capped from legacy counts; timestamps converted to UTC.
5. `batch_items` — reads `osh_batch_items` in chunks of 100 by `id`.
   * Maps batch to imported operation via `legacy_id = osh_batch:<batch_id>`.
   * Before snapshot uses current WooCommerce snapshot when available, overlaid with the legacy old price from the matching WooCommerce-channel history row (fallback current snapshot; if product missing, legacy old price as regular price). Target normalized from legacy `new_price`.
   * Legacy item statuses: done/applied/success/completed → `applied` (with UTC applied_at); failed/error → `failed`; unfinished → `skipped` history with note “no automatic continuation”; invalid product/target → `failed`. No pending items are created, so imported operations are never scheduled or processed.

## What is NOT migrated

* Telegram/Bale/message templates, destinations, credentials, jobs, states, options or meta (owned by the sibling product `woo-telegram-bale-publisher`).
* Legacy non-WooCommerce price-history channels.
* Legacy non-price operations (e.g. publishing/messaging batches).
* Legacy schedules, tasks, leases or pending execution state — by design, nothing is auto-resumed.

## Preflight report

The read-only preflight (`Migration::preflight()`) reports: whether each legacy table exists and its row count; `osh_db_version`; pending/unfinished legacy batch count (`status IN ('pending','running','paused','building','queued')`); active legacy campaign count (`UPPER(status) IN ('ACTIVE','SCHEDULED','RUNNING')`); eligible vs excluded WooCommerce history row counts; current migration state and `can_run` (legacy plugin inactive and at least one legacy table exists). The UI shows counts and warnings before any execution; execution is blocked when the legacy plugin is active or no preflight transient is fresh.

## Legacy data preservation & cutover

* Legacy `osh_*` tables/options/meta remain exactly as-is after migration; the plugin provides no delete/cleanup for legacy data. Backups and eventual removal/freezing of legacy data remain explicit administrator decisions outside this plugin.
* Deactivate the legacy plugin before migration and keep it deactivated (cutover); this plugin does not disable/deactivate legacy code automatically.
* After migration, review imported `needs_review` campaigns/operations and any notes in the Dashboard wizard, and inspect price-history rows with source `legacy_import`.

## Uninstall policy

* Default (`wcpm_delete_data_on_uninstall = no`): uninstall removes only capabilities; data remains.
* Delete mode (`yes`): uninstall drops only this plugin's `wcpm_*` tables, options/transients (including `wcpm_migration_legacy_v1`), `_wcpm_*` post meta, `wcpm_*` hooks and Action Scheduler group `wcpm`. Legacy `osh_*` and sibling `wctbp_*` data are never touched.
