<?php
/**
 * Explicit, one-time, read-only migration wizard for the legacy
 * OmniSeller Hub (`osh_*`) data owned by this product (pricing history,
 * campaigns and bulk batches). Legacy rows are only SELECTed, never modified
 * or deleted. Every imported row carries a unique legacy_id so the wizard is
 * safe to repeat, safe to continue after interruption and safe to run
 * alongside the sibling product.
 *
 * Unfinished legacy campaigns/batches are imported as needs_review/history
 * and are NEVER resumed or enqueued automatically.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Migration
{
    public const OPTION = 'wcpm_migration_legacy_v1';
    private const STEP_ORDER = ['campaigns', 'campaign_items', 'price_history', 'batches', 'batch_items'];
    private const TABLES = ['price_history', 'campaigns', 'campaign_products', 'batches', 'batch_items'];
    private const TIME_BUDGET = 3.0;
    private const MAX_ITERATIONS = 20;
    private const ACTIVE_CAMPAIGN_STATUSES = ['ACTIVE', 'SCHEDULED', 'RUNNING'];

    public static function legacyTable(string $name): string
    {
        global $wpdb;
        if (!in_array($name, self::TABLES, true)) {
            return '';
        }
        return $wpdb->prefix . 'osh_' . $name;
    }

    public static function tableExists(string $name): bool
    {
        global $wpdb;
        $table = self::legacyTable($name);
        if ($table === '') {
            return false;
        }
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        return is_string($found) && strcasecmp($found, $table) === 0;
    }

    public static function legacyPluginActive(): bool
    {
        $active = (array) get_option('active_plugins', []);
        foreach ($active as $plugin) {
            $plugin = (string) $plugin;
            if (str_contains($plugin, 'omniseller-hub/') || str_contains($plugin, 'omni-seller-hub/')) {
                return true;
            }
        }
        if (is_multisite()) {
            $network = (array) get_site_option('active_sitewide_plugins', []);
            foreach (array_keys($network) as $plugin) {
                $plugin = (string) $plugin;
                if (str_contains($plugin, 'omniseller-hub/') || str_contains($plugin, 'omni-seller-hub/')) {
                    return true;
                }
            }
        }
        return class_exists('OSH_Plugin', false);
    }

    /**
     * @return array<string, mixed>
     */
    public static function emptyState(): array
    {
        return [
            'status' => 'idle',
            'steps' => [],
            'started_at' => '',
            'updated_at' => '',
            'finished_at' => '',
            'actor' => 0,
            'summary' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function state(): array
    {
        $raw = get_option(self::OPTION, '');
        if (!is_string($raw) || $raw === '') {
            return self::emptyState();
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return self::emptyState();
        }
        $decoded += self::emptyState();
        $decoded['steps'] = is_array($decoded['steps']) ? $decoded['steps'] : [];
        $decoded['summary'] = is_array($decoded['summary']) ? $decoded['summary'] : [];
        return $decoded;
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function saveState(array $state): void
    {
        $state['updated_at'] = Plugin::nowUtc();
        update_option(self::OPTION, (string) wp_json_encode($state, JSON_UNESCAPED_UNICODE), false);
    }

    public static function isCompleted(): bool
    {
        $state = self::state();
        return (string) $state['status'] === 'completed';
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyStep(): array
    {
        return [
            'done' => false,
            'after_id' => 0,
            'after_key' => '',
            'processed' => 0,
            'imported' => 0,
            'skipped' => 0,
            'failed' => 0,
            'notes' => [],
        ];
    }

    /**
     * Read-only preflight report. Never exposes secrets.
     *
     * @return array<string, mixed>
     */
    public static function preflight(): array
    {
        global $wpdb;
        $tables = [];
        foreach (self::TABLES as $name) {
            $exists = self::tableExists($name);
            $count = 0;
            if ($exists) {
                $table = self::legacyTable($name);
                $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
            }
            $tables[$name] = ['exists' => $exists, 'count' => $count];
        }
        $pendingBatches = 0;
        $activeCampaigns = 0;
        $eligibleHistory = 0;
        $excludedHistory = 0;
        if ($tables['batches']['exists']) {
            $pendingBatches = (int) $wpdb->get_var(
                'SELECT COUNT(*) FROM ' . self::legacyTable('batches') . " WHERE status IN ('pending','running','paused','building','queued')"
            );
        }
        if ($tables['campaigns']['exists']) {
            $activeCampaigns = (int) $wpdb->get_var(
                'SELECT COUNT(*) FROM ' . self::legacyTable('campaigns') . " WHERE UPPER(status) IN ('ACTIVE','SCHEDULED','RUNNING')"
            );
        }
        if ($tables['price_history']['exists']) {
            $historyTable = self::legacyTable('price_history');
            $eligibleHistory = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$historyTable} WHERE channel_key IN ('','woocommerce')"
            );
            $excludedHistory = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$historyTable} WHERE channel_key NOT IN ('','woocommerce')"
            );
        }
        $state = self::state();
        $hasSource = false;
        foreach (self::TABLES as $name) {
            if (!empty($tables[$name]['exists'])) {
                $hasSource = true;
                break;
            }
        }
        return [
            'legacy_plugin_active' => self::legacyPluginActive(),
            'legacy_db_version' => (string) get_option('osh_db_version', ''),
            'tables' => $tables,
            'pending_batches' => $pendingBatches,
            'active_campaigns' => $activeCampaigns,
            'eligible_history' => $eligibleHistory,
            'excluded_history' => $excludedHistory,
            'migration' => $state,
            'can_run' => !self::legacyPluginActive() && $hasSource,
        ];
    }

    /**
     * Initializes (or resumes) the wizard state. Never migrates by itself.
     *
     * @return array<string, mixed>
     */
    public static function begin(): array
    {
        if (self::legacyPluginActive()) {
            return ['ok' => false, 'error' => __('افزونه قدیمی OmniSeller Hub فعال است. پیش از مهاجرت آن را غیرفعال کنید (نه حذف) و سپس دوباره تلاش کنید.', 'woo-product-operations')];
        }
        $state = self::state();
        if ((string) $state['status'] === 'completed') {
            return ['ok' => true, 'completed' => true, 'state' => $state];
        }
        if ((string) $state['status'] === 'idle' || empty($state['steps'])) {
            $state['status'] = 'running';
            $state['started_at'] = Plugin::nowUtc();
            $state['finished_at'] = '';
            $state['actor'] = get_current_user_id();
            $steps = [];
            foreach (self::STEP_ORDER as $step) {
                $steps[$step] = self::emptyStep();
            }
            $state['steps'] = $steps;
            $state['summary'] = [];
            self::saveState($state);
            Events::log('migration_started', __('Wizard مهاجرت یک‌باره داده قدیمی آغاز شد.', 'woo-product-operations'), []);
        }
        return ['ok' => true, 'completed' => false, 'state' => $state];
    }

    /**
     * Runs migration chunks within a bounded time budget. Safe to call again.
     *
     * @return array<string, mixed>
     */
    public static function run(): array
    {
        $startedAt = microtime(true);
        $begin = self::begin();
        if (empty($begin['ok'])) {
            return $begin;
        }
        $state = self::state();
        if ((string) $state['status'] === 'completed') {
            return ['ok' => true, 'completed' => true, 'state' => $state];
        }
        $iterations = 0;
        while ($iterations < self::MAX_ITERATIONS && (microtime(true) - $startedAt) < self::TIME_BUDGET) {
            $step = self::firstOpenStep($state);
            if ($step === null) {
                break;
            }
            $iterations++;
            $result = self::runStep($step, $state);
            self::saveState($state);
            if (!empty($result['remaining'])) {
                return ['ok' => true, 'completed' => false, 'state' => $state];
            }
            $state['steps'][$step]['done'] = true;
            self::saveState($state);
        }
        $allDone = true;
        foreach (self::STEP_ORDER as $step) {
            if (empty($state['steps'][$step]['done'])) {
                $allDone = false;
                break;
            }
        }
        if (!$allDone) {
            self::saveState($state);
            return ['ok' => true, 'completed' => false, 'state' => $state];
        }
        $state['status'] = 'completed';
        $state['finished_at'] = Plugin::nowUtc();
        $summary = [];
        foreach (self::STEP_ORDER as $step) {
            $summary[$step] = [
                'imported' => (int) ($state['steps'][$step]['imported'] ?? 0),
                'skipped' => (int) ($state['steps'][$step]['skipped'] ?? 0),
                'failed' => (int) ($state['steps'][$step]['failed'] ?? 0),
                'notes' => array_values(array_slice((array) ($state['steps'][$step]['notes'] ?? []), 0, 20)),
            ];
        }
        $state['summary'] = $summary;
        self::saveState($state);
        Events::log('migration_completed', __('Wizard مهاجرت یک‌باره داده قدیمی پایان یافت.', 'woo-product-operations'), ['summary' => $summary]);
        return ['ok' => true, 'completed' => true, 'state' => $state];
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function firstOpenStep(array $state): ?string
    {
        foreach (self::STEP_ORDER as $step) {
            if (empty($state['steps'][$step]['done'])) {
                return $step;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $state
     * @return array{remaining:bool}
     */
    private static function runStep(string $step, array &$state): array
    {
        $result = match ($step) {
            'price_history' => self::stepPriceHistory($state),
            'campaigns' => self::stepCampaigns($state),
            'campaign_items' => self::stepCampaignItems($state),
            'batches' => self::stepBatches($state),
            'batch_items' => self::stepBatchItems($state),
            default => ['remaining' => false, 'notes' => []],
        };
        foreach ((array) ($result['notes'] ?? []) as $note) {
            $notes = (array) ($state['steps'][$step]['notes'] ?? []);
            if (count($notes) < 30) {
                $notes[] = Operations::cleanError((string) $note);
                $state['steps'][$step]['notes'] = array_values($notes);
            }
        }
        return ['remaining' => !empty($result['remaining'])];
    }

    /**
     * Copies WooCommerce-channel price history rows from the legacy table.
     * Legacy rows for other channels (telegram/bale/market) stay frozen and
     * are not part of this product.
     *
     * @param array<string, mixed> $state
     * @return array{remaining:bool, notes?:array<int,string>}
     */
    private static function stepPriceHistory(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['price_history'];
        if (!self::tableExists('price_history')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('price_history');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %d AND channel_key IN ('','woocommerce') ORDER BY id ASC LIMIT 100",
            (int) $step['after_id']
        )) ?: [];
        $notes = [];
        $decimals = Products::priceDecimals();
        $timezone = wp_timezone();
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $step['after_id'] = $id;
            $step['processed']++;
            $legacyId = 'osh_price_history:' . $id;
            if (History::existsLegacy($legacyId)) {
                $step['skipped']++;
                continue;
            }
            $kind = (int) ($row->rule_id ?? 0) > 0 ? 'sale_price' : 'regular_price';
            $oldValue = Pricing::normalizePrice($row->old_price ?? '', $decimals);
            $newValue = Pricing::normalizePrice($row->new_price ?? '', $decimals);
            if ($oldValue === '' || $newValue === '') {
                $step['skipped']++;
                /* translators: %d: legacy price history row ID. */
                $notes[] = sprintf(__('ردیف تاریخچه قدیمی #%d مقدار قیمت معتبر نداشت و منتقل نشد.', 'woo-product-operations'), $id);
                continue;
            }
            $productId = (int) $row->product_id;
            if ($productId <= 0) {
                $step['skipped']++;
                continue;
            }
            $campaignId = null;
            if ((int) ($row->rule_id ?? 0) > 0) {
                $mapped = self::mapCampaignId((int) $row->rule_id);
                $campaignId = $mapped > 0 ? $mapped : null;
            }
            $changedAt = self::legacyLocalToUtc((string) ($row->created_at ?? ''), $timezone);
            $inserted = History::log([
                'operation_id' => null,
                'campaign_id' => $campaignId,
                'product_id' => $productId,
                'variation_id' => max(0, (int) ($row->variation_id ?? 0)),
                'field' => $kind,
                'old_value' => $oldValue,
                'new_value' => $newValue,
                'changed_at' => $changedAt,
                'actor_id' => max(0, (int) ($row->user_id ?? 0)),
                'source' => 'legacy_import',
                'legacy_id' => $legacyId,
            ]);
            if ($inserted > 0) {
                $step['imported']++;
            } else {
                $step['failed']++;
                /* translators: %d: legacy price history row ID. */
                $notes[] = sprintf(__('درج ردیف تاریخچه قدیمی #%d ناموفق بود.', 'woo-product-operations'), $id);
            }
        }
        return ['remaining' => count($rows) >= 100, 'notes' => $notes];
    }

    /**
     * @param array<string, mixed> $state
     * @return array{remaining:bool, notes?:array<int,string>}
     */
    private static function stepCampaigns(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['campaigns'];
        if (!self::tableExists('campaigns')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('campaigns');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 50",
            (int) $step['after_id']
        )) ?: [];
        $notes = [];
        $timezone = wp_timezone();
        $timezoneName = $timezone->getName();
        $now = Plugin::nowUtc();
        $campaignsTable = Plugin::table('campaigns');
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $step['after_id'] = $id;
            $step['processed']++;
            $legacyId = 'osh_campaign:' . $id;
            $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$campaignsTable} WHERE legacy_id = %s", $legacyId));
            if ($existing > 0) {
                $step['skipped']++;
                continue;
            }
            $name = trim(sanitize_text_field((string) ($row->name ?? '')));
            if ($name === '') {
                /* translators: %d: legacy campaign ID. */
                $name = sprintf(__('کمپین مهاجرت‌شده #%d', 'woo-product-operations'), $id);
            }
            $description = isset($row->description) ? sanitize_textarea_field((string) $row->description) : '';
            if (mb_strlen($description) > 2000) {
                $description = mb_substr($description, 0, 2000, 'UTF-8');
            }
            $legacyType = strtolower((string) ($row->type ?? 'percent'));
            $mode = match ($legacyType) {
                'fixed' => 'fixed_decrease',
                'set' => 'set',
                default => 'percent_decrease',
            };
            $ruleInput = [
                'field' => 'sale_price',
                'mode' => $mode,
                'amount' => abs((float) ($row->amount ?? 0)),
            ];
            $ruleResult = Pricing::normalizeRule($ruleInput);
            if (empty($ruleResult['ok'])) {
                $rule = ['field' => 'sale_price', 'mode' => 'percent_decrease', 'amount' => 0.0];
                /* translators: %d: legacy campaign ID. */
                $notes[] = sprintf(__('قاعده کمپین قدیمی #%d معتبر نبود؛ با قاعده امن پیش‌فرض منتقل شد.', 'woo-product-operations'), $id);
            } else {
                $rule = $ruleResult['rule'];
            }
            $legacyStatus = strtoupper((string) ($row->status ?? 'DRAFT'));
            $newStatus = self::mapLegacyCampaignStatus($legacyStatus);
            $startsAt = self::legacyLocalToUtc((string) ($row->start_at ?? ''), $timezone, '');
            if ($startsAt === '') {
                $startsAt = self::legacyLocalToUtc((string) ($row->created_at ?? ''), $timezone, '');
            }
            if ($startsAt === '') {
                $startsAt = $now;
            }
            $endsAt = self::legacyLocalToUtc((string) ($row->end_at ?? ''), $timezone, '');
            if ($endsAt === '' || $endsAt <= $startsAt) {
                $endsAt = gmdate('Y-m-d H:i:s', Schedule::timestampUtc($startsAt) + 3600);
                /* translators: %d: legacy campaign ID. */
                $notes[] = sprintf(__('بازه زمانی کمپین قدیمی #%d نامعتبر بود و با بازه اطلاعاتی اصلاح شد.', 'woo-product-operations'), $id);
            }
            $createdAt = self::legacyLocalToUtc((string) ($row->created_at ?? ''), $timezone, '');
            if ($createdAt === '') {
                $createdAt = $now;
            }
            $updatedAt = self::legacyLocalToUtc((string) ($row->updated_at ?? ''), $timezone, '');
            if ($updatedAt === '') {
                $updatedAt = $createdAt;
            }
            $finishedAt = in_array($newStatus, Campaigns::TERMINAL_STATUSES, true) ? $updatedAt : null;
            $inserted = $wpdb->insert(
                $campaignsTable,
                [
                    'name' => mb_substr($name, 0, 190, 'UTF-8'),
                    'description' => $description,
                    'status' => $newStatus,
                    'starts_at_utc' => $startsAt,
                    'ends_at_utc' => $endsAt,
                    'store_timezone' => substr($timezoneName, 0, 100),
                    'rule_json' => wp_json_encode([
                        'version' => 1,
                        'rule' => $rule,
                        'legacy' => [
                            'type' => (string) ($row->type ?? ''),
                            'amount' => (float) ($row->amount ?? 0),
                            'round_to' => (int) ($row->round_to ?? 0),
                            'channels' => (string) ($row->channels ?? ''),
                            'category_ids' => (string) ($row->category_ids ?? ''),
                        ],
                    ], JSON_UNESCAPED_UNICODE),
                    'conflict_policy' => 'skip',
                    'created_by' => 0,
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                    'finished_at' => $finishedAt,
                    'legacy_id' => $legacyId,
                ],
                ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s']
            );
            if ($inserted) {
                $step['imported']++;
                if ($newStatus === 'needs_review') {
                    /* translators: 1: legacy campaign ID, 2: legacy status. */
                    $notes[] = sprintf(__('کمپین قدیمی #%1$d (%2$s) به‌صورت نیازمند بازبینی و متوقف منتقل شد و هرگز خودکار ادامه نمی‌یابد.', 'woo-product-operations'), $id, $legacyStatus);
                }
            } else {
                $step['failed']++;
                /* translators: %d: legacy campaign ID. */
                $notes[] = sprintf(__('درج کمپین قدیمی #%d ناموفق بود.', 'woo-product-operations'), $id);
            }
        }
        return ['remaining' => count($rows) >= 50, 'notes' => $notes];
    }

    /**
     * @param array<string, mixed> $state
     * @return array{remaining:bool, notes?:array<int,string>}
     */
    private static function stepCampaignItems(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['campaign_items'];
        if (!self::tableExists('campaign_products') || !self::tableExists('campaigns')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('campaign_products');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 100",
            (int) $step['after_id']
        )) ?: [];
        $notes = [];
        $itemsTable = Plugin::table('campaign_items');
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $step['after_id'] = $id;
            $step['processed']++;
            $legacyId = 'osh_campaign_product:' . $id;
            $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$itemsTable} WHERE legacy_id = %s", $legacyId));
            if ($existing > 0) {
                $step['skipped']++;
                continue;
            }
            $legacyCampaignId = (int) $row->campaign_id;
            $newCampaignId = self::mapCampaignId($legacyCampaignId);
            if ($newCampaignId <= 0) {
                $step['skipped']++;
                /* translators: %d: legacy campaign product row ID. */
                $notes[] = sprintf(__('قلم کمپین قدیمی #%d کمپین مقصد معتبری نداشت و منتقل نشد.', 'woo-product-operations'), $id);
                continue;
            }
            $campaign = Campaigns::get($newCampaignId);
            $legacyCampaign = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . self::legacyTable('campaigns') . ' WHERE id = %d',
                $legacyCampaignId
            ));
            $isActiveLegacy = $legacyCampaign && self::mapLegacyCampaignStatus(strtoupper((string) $legacyCampaign->status)) === 'needs_review';
            $productId = (int) $row->product_id;
            $variationId = max(0, (int) $row->variation_id);
            $snapshot = Products::snapshotFor($productId, $variationId);
            $before = $snapshot;
            $after = $snapshot;
            if ($isActiveLegacy) {
                $itemStatus = 'needs_review';
                $error = __('کمپین قدیمی فعال/زمان‌بندی‌شده بود؛ قیمت فعلی به‌عنوان Snapshot پایه ثبت شد و ادامه خودکار انجام نمی‌شود. پیش از تغییر قیمت باید کمپین بازبینی و متوقف شود.', 'woo-product-operations');
            } else {
                $itemStatus = 'skipped';
                $error = __('قلم تاریخی کمپین قدیمی؛ اقدام خودکاری انجام نمی‌شود.', 'woo-product-operations');
            }
            if ($snapshot === null) {
                $itemStatus = $isActiveLegacy ? 'needs_review' : 'failed';
                $error = __('محصول یا تنوع این قلم در ووکامرس پیدا نشد؛ نیازمند بررسی دستی است.', 'woo-product-operations');
            }
            $inserted = $wpdb->insert(
                $itemsTable,
                [
                    'campaign_id' => $newCampaignId,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'before_regular' => $before['regular_price'] ?? null,
                    'before_sale' => $before['sale_price'] ?? null,
                    'before_sale_from' => $before['sale_from'] ?? '',
                    'before_sale_to' => $before['sale_to'] ?? '',
                    'after_regular' => $after['regular_price'] ?? null,
                    'after_sale' => $after['sale_price'] ?? null,
                    'after_sale_from' => $after['sale_from'] ?? '',
                    'after_sale_to' => $after['sale_to'] ?? '',
                    'item_status' => $itemStatus,
                    'applied_at' => null,
                    'restored_at' => null,
                    'error' => Operations::cleanError($error),
                    'legacy_id' => $legacyId,
                ],
                ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
            );
            if ($inserted) {
                $step['imported']++;
                if ($isActiveLegacy) {
                    /* translators: 1: legacy campaign ID, 2: product ID, 3: variation ID. */
                    $notes[] = sprintf(__('کمپین قدیمی #%1$d برای محصول %2$d (تنوع %3$d) نیازمند بازبینی است.', 'woo-product-operations'), $legacyCampaignId, $productId, $variationId);
                }
            } else {
                $step['failed']++;
                /* translators: %d: legacy campaign product row ID. */
                $notes[] = sprintf(__('درج قلم کمپین قدیمی #%d ناموفق بود.', 'woo-product-operations'), $id);
            }
        }
        return ['remaining' => count($rows) >= 100, 'notes' => $notes];
    }

    /**
     * @param array<string, mixed> $state
     * @return array{remaining:bool, notes?:array<int,string>}
     */
    private static function stepBatches(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['batches'];
        if (!self::tableExists('batches')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('batches');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %s ORDER BY id ASC LIMIT 50",
            (string) $step['after_key']
        )) ?: [];
        $notes = [];
        $timezone = wp_timezone();
        $now = Plugin::nowUtc();
        $operationsTable = Plugin::table('operations');
        foreach ($rows as $row) {
            $batchId = (string) $row->id;
            $step['after_key'] = $batchId;
            $step['processed']++;
            $legacyId = 'osh_batch:' . $batchId;
            $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$operationsTable} WHERE legacy_id = %s", $legacyId));
            if ($existing > 0) {
                $step['skipped']++;
                continue;
            }
            $type = strtolower((string) ($row->type ?? 'price'));
            if ($type !== 'price' && $type !== 'pricing' && !str_contains($type, 'price')) {
                $step['skipped']++;
                /* translators: 1: legacy batch ID, 2: batch type. */
                $notes[] = sprintf(__('عملیات قدیمی %1$s از نوع «%2$s» خارج از حوزه قیمت این محصول است و منتقل نشد.', 'woo-product-operations'), $batchId, $type);
                continue;
            }
            $legacyStatus = strtolower((string) ($row->status ?? 'pending'));
            $newStatus = match ($legacyStatus) {
                'done', 'completed', 'complete', 'success' => 'completed',
                'failed', 'error' => 'failed',
                'cancelled', 'canceled' => 'canceled',
                default => 'needs_review',
            };
            $createdAt = self::legacyLocalToUtc((string) ($row->created_at ?? ''), $timezone, '');
            if ($createdAt === '') {
                $createdAt = $now;
            }
            $updatedAt = self::legacyLocalToUtc((string) ($row->updated_at ?? ''), $timezone, '');
            if ($updatedAt === '') {
                $updatedAt = $createdAt;
            }
            $finishedAt = in_array($newStatus, ['completed', 'failed', 'canceled'], true) ? $updatedAt : null;
            $total = max(0, (int) ($row->total ?? 0));
            $success = max(0, (int) ($row->success ?? 0));
            $failed = max(0, (int) ($row->failed ?? 0));
            $inserted = $wpdb->insert(
                $operationsTable,
                [
                    'type' => 'bulk_price',
                    'status' => $newStatus,
                    'params_json' => wp_json_encode([
                        'legacy' => [
                            'batch_id' => $batchId,
                            'type' => (string) $row->type,
                            'message' => Operations::cleanError((string) ($row->message ?? '')),
                            'correlation_id' => (string) ($row->correlation_id ?? ''),
                        ],
                        'actor_id' => max(0, (int) ($row->actor_id ?? 0)),
                    ], JSON_UNESCAPED_UNICODE),
                    'cursor' => 0,
                    'total' => $total,
                    'processed' => min($total, $success + $failed),
                    'failed' => $failed,
                    'lease_owner' => '',
                    'lease_expires_at' => null,
                    'scheduled_at' => $createdAt,
                    'started_at' => $createdAt,
                    'finished_at' => $finishedAt,
                    'error' => $newStatus === 'needs_review'
                        ? __('عملیات قدیمی ناتمام بود؛ به‌صورت تاریخی/نیازمند بازبینی منتقل شد و ادامه خودکار ندارد.', 'woo-product-operations')
                        : (Operations::cleanError((string) ($row->message ?? '')) !== '' ? Operations::cleanError((string) $row->message) : null),
                    'created_by' => max(0, (int) ($row->actor_id ?? 0)),
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                    'legacy_id' => $legacyId,
                ],
                ['%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
            );
            if ($inserted) {
                $step['imported']++;
                if ($newStatus === 'needs_review') {
                    /* translators: 1: legacy batch ID, 2: legacy status. */
                    $notes[] = sprintf(__('عملیات گروهی قدیمی %1$s (%2$s) ناتمام بود؛ ادامه خودکار ندارد و نیازمند بازبینی است.', 'woo-product-operations'), $batchId, $legacyStatus);
                }
            } else {
                $step['failed']++;
                /* translators: %s: legacy batch ID. */
                $notes[] = sprintf(__('درج عملیات گروهی قدیمی %s ناموفق بود.', 'woo-product-operations'), $batchId);
            }
        }
        return ['remaining' => count($rows) >= 50, 'notes' => $notes];
    }

    /**
     * @param array<string, mixed> $state
     * @return array{remaining:bool, notes?:array<int,string>}
     */
    private static function stepBatchItems(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['batch_items'];
        if (!self::tableExists('batch_items')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('batch_items');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 100",
            (int) $step['after_id']
        )) ?: [];
        $notes = [];
        $itemsTable = Plugin::table('operation_items');
        $decimals = Products::priceDecimals();
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $step['after_id'] = $id;
            $step['processed']++;
            $legacyId = 'osh_batch_item:' . $id;
            $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$itemsTable} WHERE legacy_id = %s", $legacyId));
            if ($existing > 0) {
                $step['skipped']++;
                continue;
            }
            $batchId = (string) $row->batch_id;
            $operationId = self::mapOperationId($batchId);
            if ($operationId <= 0) {
                $step['skipped']++;
                continue;
            }
            $productId = (int) $row->product_id;
            $variationId = max(0, (int) $row->variation_id);
            $target = Pricing::normalizePrice($row->new_price ?? '', $decimals);
            $snapshot = Products::snapshotFor($productId, $variationId);
            $old = self::legacyBatchOldPrice($batchId, $productId, $variationId, $decimals);
            $before = $snapshot;
            if ($before === null) {
                $before = ['regular_price' => $old, 'sale_price' => '', 'sale_from' => '', 'sale_to' => ''];
            } elseif ($old !== '') {
                $before['regular_price'] = $old;
            }
            $after = null;
            if ($target !== '') {
                $after = $before;
                $after['regular_price'] = $target;
            }
            $legacyStatus = strtolower((string) ($row->status ?? 'pending'));
            if (in_array($legacyStatus, ['done', 'applied', 'success', 'completed'], true)) {
                $itemStatus = 'applied';
                $error = '';
            } elseif (in_array($legacyStatus, ['failed', 'error'], true)) {
                $itemStatus = 'failed';
                $error = Operations::cleanError((string) ($row->error ?? ''));
                if ($error === '') {
                    $error = __('قلم عملیات قدیمی ناموفق بود.', 'woo-product-operations');
                }
            } else {
                $itemStatus = 'skipped';
                $error = __('قلم عملیات قدیمی ناتمام بود؛ ادامه خودکار ندارد و نیازمند بازبینی است.', 'woo-product-operations');
                /* translators: 1: legacy batch ID, 2: product ID, 3: variation ID. */
                $notes[] = sprintf(__('قلم عملیات قدیمی %1$s برای محصول %2$d (تنوع %3$d) ناتمام بود و فقط تاریخی ثبت شد.', 'woo-product-operations'), $batchId, $productId, $variationId);
            }
            if ($productId <= 0 || $target === '') {
                $itemStatus = 'failed';
                $error = __('اطلاعات قلم عملیات قدیمی معتبر نبود.', 'woo-product-operations');
            }
            $inserted = $wpdb->insert(
                $itemsTable,
                [
                    'operation_id' => $operationId,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'field' => 'regular_price',
                    'before_json' => wp_json_encode($before),
                    'after_json' => $after !== null ? wp_json_encode($after) : null,
                    'item_status' => $itemStatus,
                    'error' => $error !== '' ? Operations::cleanError($error) : null,
                    'restore_of_id' => null,
                    'applied_at' => $itemStatus === 'applied' ? self::legacyLocalToUtc((string) ($row->updated_at ?? ''), wp_timezone(), Plugin::nowUtc()) : null,
                    'restored_at' => null,
                    'legacy_id' => $legacyId,
                ],
                ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
            );
            if ($inserted) {
                $step['imported']++;
            } else {
                $step['failed']++;
                /* translators: %d: legacy batch item row ID. */
                $notes[] = sprintf(__('درج قلم عملیات قدیمی #%d ناموفق بود.', 'woo-product-operations'), $id);
            }
        }
        return ['remaining' => count($rows) >= 100, 'notes' => $notes];
    }

    private static function mapLegacyCampaignStatus(string $status): string
    {
        return match ($status) {
            'ACTIVE', 'SCHEDULED', 'RUNNING' => 'needs_review',
            'COMPLETED', 'COMPLETE', 'DONE' => 'completed',
            'CANCELLED', 'CANCELED' => 'canceled',
            'DRAFT' => 'canceled',
            'FAILED', 'ERROR' => 'failed',
            default => 'needs_review',
        };
    }

    /**
     * Converts a legacy local MySQL datetime (stored with current_time('mysql'))
     * to UTC. Returns $fallback when invalid.
     */
    private static function legacyLocalToUtc(string $local, \DateTimeZone $timezone, ?string $fallback = null): ?string
    {
        $fallback = $fallback ?? Plugin::nowUtc();
        $local = trim($local);
        if ($local === '' || str_starts_with($local, '0000-00-00')) {
            return $fallback;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $local)) {
            $local .= ':00';
        }
        $utc = Schedule::toUtc($local, $timezone);
        if ($utc === null) {
            // Legacy rows may contain a UTC value even when local conversion failed; accept an exact valid UTC string.
            $utcCheck = Schedule::toUtc($local, new \DateTimeZone('UTC'));
            return $utcCheck ?? $fallback;
        }
        return $utc;
    }

    private static function mapCampaignId(int $legacyId): int
    {
        global $wpdb;
        if ($legacyId <= 0) {
            return 0;
        }
        return (int) ($wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . Plugin::table('campaigns') . ' WHERE legacy_id = %s LIMIT 1',
            'osh_campaign:' . $legacyId
        )) ?: 0);
    }

    private static function mapOperationId(string $batchId): int
    {
        global $wpdb;
        if ($batchId === '') {
            return 0;
        }
        return (int) ($wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . Plugin::table('operations') . ' WHERE legacy_id = %s LIMIT 1',
            'osh_batch:' . $batchId
        )) ?: 0);
    }

    private static function legacyBatchOldPrice(string $batchId, int $productId, int $variationId, int $decimals): string
    {
        global $wpdb;
        if (!self::tableExists('price_history')) {
            return '';
        }
        $old = $wpdb->get_var($wpdb->prepare(
            "SELECT old_price FROM " . self::legacyTable('price_history') . " WHERE batch_id = %s AND product_id = %d AND variation_id = %d AND channel_key IN ('','woocommerce') ORDER BY id ASC LIMIT 1",
            $batchId,
            $productId,
            $variationId
        ));
        return $old === null ? '' : Pricing::normalizePrice((string) $old, $decimals);
    }
}
