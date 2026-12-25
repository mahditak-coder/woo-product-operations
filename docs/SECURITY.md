# Security Policy & Controls — WooCommerce Product Operations Manager

## Capabilities

* `wcpm_manage_pricing` — Administrator and Shop Manager. Dashboard, bulk pricing, history view/CSV export, reports/CSV export.
* `wcpm_manage_campaigns` — Administrator and Shop Manager. Campaign preview/create/stop, operation AJAX status polling.
* `wcpm_restore_prices` — Administrator only. Restore preview/apply, uninstall data policy, migration preflight/run.

Capabilities are granted on activation only to existing roles and removed on uninstall. No custom roles are created. Pages and handlers always check capabilities server-side, not only in menus.

## Request guards

* All admin POST handlers call `Admin::guardPost($capability, $action)` which performs `current_user_can()` and `check_admin_referer($action, Admin::NONCE)`.
* Guarded handlers: `wcpm_preview_bulk`, `wcpm_apply_bulk` (`wcpm_manage_pricing`); `wcpm_preview_campaign`, `wcpm_create_campaign`, `wcpm_stop_campaign` (`wcpm_manage_campaigns`); `wcpm_restore_preview`, `wcpm_restore_apply` (`wcpm_restore_prices`); `wcpm_export_history`, `wcpm_export_operations` (`wcpm_manage_pricing`); `wcpm_save_settings`, `wcpm_migration_preflight`, `wcpm_migration_run` (`wcpm_restore_prices`).
* AJAX: `wp_ajax_wcpm_product_search` checks nonce action `wcpm_product_search` (`nonce` field) and `wcpm_manage_pricing`; `wp_ajax_wcpm_operation_status` checks `wcpm_operation_status` and either `wcpm_manage_pricing` or `wcpm_manage_campaigns`. Errors use generic messages and proper JSON/HTTP status codes.
* Destructive/expensive actions require extra confirmation/state: campaign stop requires `confirm_stop`; delete-data policy requires `confirm_delete`; migration execution requires `confirm_migration` plus a fresh preflight transient (30-minute TTL, per user); campaign creation requires a valid, unexpired, one-time preview token; bulk/restore apply require their preview token verified with `hash_equals` and TTL 300s.
* Redirects use `wp_safe_redirect` and `exit`. Test mode (`WCPM_TESTING`) throws dedicated exceptions for test assertions; production never defines it.

## Input handling and SQL

* Superglobals are unslashed and sanitized: `sanitize_text_field`, `sanitize_textarea_field`, `sanitize_key`, integer casts, regex validation for IDs/dates, and allowlists for fields (`regular_price`, `sale_price`), modes, sources, campaign/operation statuses, filters and page types.
* Product selections collect only positive integer IDs, deduplicated, capped at 500 for plans and 100 for restores; list arrays are sliced to prevent oversized payloads.
* SQL uses `$wpdb->prepare` with placeholders, `$wpdb->insert`/`update` with format arrays, or direct queries only against table names built by `Plugin::table()` from a fixed allowlist. `LIKE` values use `$wpdb->esc_like()`.
* Migration reads only whitelisted `osh_*` table names built via `Migration::legacyTable()`; every identifier query is prepared/escaped; only SELECT queries run on legacy tables.
* Date/time inputs are strictly validated (`YYYY-MM-DD HH:MM[:SS]`) and converted in the store timezone with DST-gap rejection. History date filters are converted to UTC and validated.

## Output escaping and XSS

* All HTML echoes use context-appropriate escaping (`esc_html`, `esc_attr`, `esc_url`, `esc_textarea`); internal badge fragments pass through `wp_kses_post`.
* Errors stored/displayed are stripped of tags and whitespace-normalized/capped by `Operations::cleanError()` (also strips legacy messages). Flash notices strip tags and are escaped on render.
* Product labels, campaign names/descriptions, operation params, snapshots, notes and request filters echoed in pages or previews are escaped; tests assert `<script>`/quote payloads are neutralized.
* `Admin::redirect()` builds URLs with `add_query_arg` from internal page slugs and sanitized values.

## CSV export safety

* All cells pass through `Csv::safeCell()`: NUL bytes removed; values beginning with `=`, `+`, `-`, `@`, tab, CR or UTF-8 BOM are prefixed with `'` to neutralize spreadsheet formula injection.
* Exports are capped at 10,000 rows, labeled as truncated in events, streamed as attachments with `Content-Type: text/csv; charset=utf-8`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, and contain no credentials or secrets (the product stores none).
* In test mode, CSV responses throw `WCPM_CSV:<filename>` after building the body so headers/content can be asserted; `buildExport()` methods are tested directly.

## Secrets, network and privacy

* The plugin stores no bot tokens, API keys or credentials and performs no outbound HTTP requests. It has no Telegram/Bale integration and no external API client. There is therefore no secret material in code, Git, logs, reports, URLs or database beyond normal WordPress user IDs/product IDs.
* Events/logs contain operation/campaign IDs, counts, statuses and sanitized messages only; migration notes avoid dumping row contents and never expose secrets.
* Reports/dashboards do not expose raw `params_json` or snapshots; AJAX status returns only whitelisted fields (`id`, `type`, labels, status, counts, timestamps, error, `terminal`).

## Legacy data and migration safety

* Migration never writes to `osh_*` tables, options or meta; it uses only SELECT statements.
* `Migration::legacyPluginActive()` detects legacy plugin activation in `active_plugins`, network-active plugins (`active_sitewide_plugins`) and loaded `OSH_Plugin` class; migration refuses to start while active.
* Preflight is read-only and counts rows; execution additionally requires a fresh preflight transient and explicit confirmation checkbox.
* Imported rows receive unique `legacy_id` values (`osh_price_history:<id>`, `osh_campaign:<id>`, `osh_campaign_product:<id>`, `osh_batch:<id>`, `osh_batch_item:<id>`), giving idempotency via unique DB indexes and explicit existence checks. Chunking uses keyset cursors (`id` or batch string key) with a 3-second time budget and bounded iterations, so requests stay small and resumable.
* Unfinished legacy campaigns (`ACTIVE`/`SCHEDULED`/`RUNNING`) are stored as `needs_review` with current-price snapshots, no schedules and no leases; unfinished legacy batches become `needs_review` history with no schedule. Nothing from legacy work is enqueued or resumed. Non-price legacy batches are skipped with notes; non-WooCommerce price-history channels are excluded.

## Uninstall isolation

* Keep mode (default `wcpm_delete_data_on_uninstall = no`): removes only `wcpm_*` capabilities; all data remains.
* Delete mode (`yes`): clears `wcpm_*` Action Scheduler group/actions and `wcpm_*` cron hooks, drops only the six `wcpm_*` tables, deletes `wcpm_*` options/transients, deletes `_wcpm_*` post meta and clears caches. Never touches `osh_*`, `wctbp_*`, WooCommerce order/product data or unrelated options.
* `uninstall.php` exits unless `WP_UNINSTALL_PLUGIN` is defined, loads only this plugin's files, and handles multisite per-site cleanup.

## Testing security coverage

* Integration `AdminTest` verifies: capability and nonce denial on all admin POST handlers/AJAX (anonymous, subscriber, insufficient caps), all five pages require their capabilities, menu capability mapping, settings/migration confirmation + fresh preflight + role gating, preview token requirement for bulk/campaign/restore, campaign stop confirmation, CSV formula-injection neutralization, XSS escaping of request/stored payloads, and minimal safe AJAX payloads.
* Integration flow tests verify conflict protection (stale preview, concurrent price change at execution), no overwrite of newer prices at campaign end/start, duplicate restore rejection, history linkage and CSV safety.
* Stateful tests verify migration read-only behavior + legacy plugin refusal + idempotency + no automatic resumption/no schedule, and uninstall keep/delete isolation preserving legacy `osh_*` and sibling `wctbp_*` tables, options, post meta and schedules.
* See `docs/TESTING.md` for executed counts and explicit limitations.

## Reporting

Independent plugin maintained by `mahditak-coder`. Report security issues privately to the repository owner instead of opening a public issue with exploit details.
