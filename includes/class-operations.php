<?php
/**
 * Durable, chunked pricing operation engine: plans, leases, per-product locks,
 * conflict detection, history logging and recovery.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Operations
{
    public const TYPES = ['bulk_price', 'campaign_apply', 'campaign_end', 'restore', 'campaign_catchup'];
    public const ACTIVE_STATUSES = ['pending', 'running'];
    public const LEASE_SECONDS = 120;
    public const STALE_SECONDS = 180;
    public const DEFAULT_CHUNK = 20;

    /**
     * Builds a complete bulk pricing plan (no writes).
     *
     * @param array<int, mixed> $productIds
     * @param array<string, mixed> $ruleInput
     * @return array{ok:bool, rule?:array{field:string,mode:string,amount:float}, items?:array<int,array<string,mixed>>, skipped?:array<int,array{id:int,reason:string}>, error?:string}
     */
    public static function buildBulkPlan(array $productIds, array $ruleInput): array
    {
        $ruleResult = Pricing::normalizeRule($ruleInput);
        if (empty($ruleResult['ok'])) {
            return ['ok' => false, 'error' => (string) ($ruleResult['error'] ?? __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-product-operations'))];
        }
        $rule = $ruleResult['rule'];
        $ids = [];
        foreach ($productIds as $raw) {
            if (is_scalar($raw) && preg_match('/^\d+$/', trim((string) $raw))) {
                $ids[] = (int) $raw;
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['ok' => false, 'error' => __('حداقل یک محصول انتخاب کنید.', 'woo-product-operations')];
        }
        if (count($ids) > Products::MAX_SELECTION) {
            return ['ok' => false, 'error' => __('تعداد محصولات انتخاب‌شده بیش از حد مجاز است.', 'woo-product-operations')];
        }
        $expanded = Products::expandTargets($ids);
        if ($expanded['targets'] === []) {
            return ['ok' => false, 'error' => __('هیچ محصول یا تنوع معتبری برای این عملیات پیدا نشد.', 'woo-product-operations'), 'skipped' => $expanded['skipped']];
        }
        if (count($expanded['targets']) > Products::MAX_TARGETS) {
            return ['ok' => false, 'error' => sprintf(
                /* translators: 1: expanded variation target count, 2: maximum allowed targets. */
                __('تعداد تنوع‌های این انتخاب (%1$d مورد) از سقف مجاز عملیات (%2$d قلم) بیشتر است؛ انتخاب را به چند بخش تقسیم کنید.', 'woo-product-operations'),
                count($expanded['targets']),
                Products::MAX_TARGETS
            ), 'skipped' => $expanded['skipped']];
        }
        $decimals = Products::priceDecimals();
        $items = [];
        foreach ($expanded['targets'] as $target) {
            $productId = (int) $target['product_id'];
            $variationId = (int) $target['variation_id'];
            $snapshot = Products::snapshotFor($productId, $variationId);
            if ($snapshot === null) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], null, null, 'failed', __('محصول یا تنوع پیدا نشد.', 'woo-product-operations'));
                continue;
            }
            $computed = Pricing::computeForSnapshot($snapshot, $rule, $decimals);
            if (empty($computed['ok'])) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, null, 'skipped', (string) ($computed['error'] ?? __('محاسبه قیمت ناموفق بود.', 'woo-product-operations')));
                continue;
            }
            if (empty($computed['changed'])) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, null, 'skipped', __('قیمت تغییر نمی‌کند.', 'woo-product-operations'));
                continue;
            }
            $after = $snapshot;
            $after[$rule['field']] = (string) $computed['to'];
            $conflict = self::conflictForTarget($productId, $variationId, 0, 'bulk_price');
            if ($conflict !== null) {
                $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, $after, 'conflict', $conflict);
                continue;
            }
            $clampNote = !empty($computed['clamped']) ? __('قیمت پس از محاسبه به صفر محدود شد؛ پیش از اعمال بررسی کنید.', 'woo-product-operations') : '';
            $items[] = self::planItem($productId, $variationId, $rule['field'], $snapshot, $after, 'pending', $clampNote);
        }
        return ['ok' => true, 'rule' => $rule, 'items' => $items, 'skipped' => $expanded['skipped']];
    }

    /**
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     * @return array<string, mixed>
     */
    private static function planItem(int $productId, int $variationId, string $field, ?array $before, ?array $after, string $status, string $error): array
    {
        return [
            'product_id' => $productId,
            'variation_id' => $variationId,
            'field' => $field,
            'before' => $before,
            'after' => $after,
            'item_status' => $status,
            'error' => $error,
        ];
    }

    /**
     * Creates a bulk pricing operation from a previewed plan.
     *
     * @param array<string, mixed> $plan
     * @return array{ok:bool, id?:int, error?:string, warning?:string}
     */
    public static function createFromBulkPlan(array $plan, int $userId): array
    {
        if (empty($plan['ok']) || empty($plan['rule']) || !isset($plan['items']) || !is_array($plan['items'])) {
            return ['ok' => false, 'error' => __('پیش‌نمایش معتبر نیست.', 'woo-product-operations')];
        }
        $items = [];
        foreach ($plan['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'product_id' => (int) ($item['product_id'] ?? 0),
                'variation_id' => (int) ($item['variation_id'] ?? 0),
                'field' => (string) ($item['field'] ?? $plan['rule']['field'] ?? 'regular_price'),
                'before' => $item['before'] ?? null,
                'after' => $item['after'] ?? null,
                'item_status' => (string) ($item['item_status'] ?? 'pending'),
                'error' => (string) ($item['error'] ?? ''),
            ];
        }
        return self::createOperation(
            'bulk_price',
            $items,
            ['rule' => $plan['rule'], 'actor_id' => $userId],
            $userId
        );
    }

    /**
     * Builds a restore plan for selected history rows (no writes).
     *
     * @param array<int, mixed> $historyIds
     * @return array{ok:bool, items?:array<int,array<string,mixed>>, notes?:array<int,string>, error?:string}
     */
    public static function buildRestorePlan(array $historyIds): array
    {
        $ids = [];
        foreach ($historyIds as $raw) {
            if (is_scalar($raw) && preg_match('/^\d+$/', trim((string) $raw))) {
                $ids[] = (int) $raw;
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['ok' => false, 'error' => __('حداقل یک ردیف تاریخچه را برای بازگردانی انتخاب کنید.', 'woo-product-operations')];
        }
        if (count($ids) > 100) {
            return ['ok' => false, 'error' => __('در هر درخواست حداکثر ۱۰۰ ردیف قابل بازگردانی است.', 'woo-product-operations')];
        }
        $decimals = Products::priceDecimals();
        $items = [];
        $notes = [];
        $seen = [];
        foreach ($ids as $id) {
            $row = History::find($id);
            if (!$row) {
                $notes[] = sprintf(
                    /* translators: %d: history row ID. */
                    __('ردیف تاریخچه #%d پیدا نشد.', 'woo-product-operations'),
                    $id
                );
                continue;
            }
            $productId = (int) $row->product_id;
            $variationId = (int) $row->variation_id;
            $field = (string) $row->field;
            if (!in_array($field, History::FIELDS, true)) {
                $notes[] = sprintf(
                    /* translators: %d: history row ID. */
                    __('ردیف #%d فیلد قابل بازگردانی ندارد.', 'woo-product-operations'),
                    $id
                );
                continue;
            }
            $key = $productId . ':' . $variationId . ':' . $field;
            if (isset($seen[$key])) {
                $notes[] = sprintf(
                    /* translators: %d: history row ID. */
                    __('ردیف #%d برای همین محصول و فیلد تکراری است؛ فقط یک ردیف قابل انتخاب است.', 'woo-product-operations'),
                    $id
                );
                continue;
            }
            $seen[$key] = true;
            $snapshot = Products::snapshotFor($productId, $variationId);
            $base = [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'field' => $field,
                'restore_of_id' => (int) $row->id,
                'history_id' => (int) $row->id,
            ];
            if ($snapshot === null) {
                $items[] = array_merge($base, [
                    'before' => null,
                    'after' => null,
                    'item_status' => 'failed',
                    'error' => __('محصول یا تنوع پیدا نشد.', 'woo-product-operations'),
                ]);
                continue;
            }
            $expected = Pricing::normalizePrice($row->new_value, $decimals);
            $restoreTo = Pricing::normalizePrice($row->old_value, $decimals);
            if ($restoreTo === '') {
                $items[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => null,
                    'item_status' => 'skipped',
                    'error' => __('مقدار قبلی برای بازگردانی معتبر نیست.', 'woo-product-operations'),
                ]);
                continue;
            }
            if (!Pricing::sameValue($snapshot[$field], $expected, $decimals)) {
                $items[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => null,
                    'item_status' => 'conflict',
                    'error' => __('قیمت فعلی با مقدار ثبت‌شده در تاریخچه متفاوت است؛ برای جلوگیری از حذف تغییرات جدید بازگردانی انجام نمی‌شود.', 'woo-product-operations'),
                ]);
                continue;
            }
            if ($field === 'sale_price' && $restoreTo !== '') {
                $regular = $snapshot['regular_price'];
                if ($regular !== '' && (float) $regular > 0 && (float) $restoreTo > 0 && (float) $restoreTo >= (float) $regular) {
                    $items[] = array_merge($base, [
                        'before' => $snapshot,
                        'after' => null,
                        'item_status' => 'skipped',
                        'error' => __('مقدار قبلی قیمت فروش با قیمت عادی فعلی سازگار نیست.', 'woo-product-operations'),
                    ]);
                    continue;
                }
            }
            if (Pricing::sameValue($snapshot[$field], $restoreTo, $decimals)) {
                $items[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => $snapshot,
                    'item_status' => 'skipped',
                    'error' => __('قیمت فعلی همان مقدار قبلی است؛ تغییری لازم نیست.', 'woo-product-operations'),
                ]);
                continue;
            }
            $conflict = self::conflictForTarget($productId, $variationId, 0, 'restore');
            if ($conflict !== null) {
                $items[] = array_merge($base, [
                    'before' => $snapshot,
                    'after' => null,
                    'item_status' => 'conflict',
                    'error' => $conflict,
                ]);
                continue;
            }
            $before = $snapshot;
            $before[$field] = $expected;
            $after = $snapshot;
            $after[$field] = $restoreTo;
            $items[] = array_merge($base, [
                'before' => $before,
                'after' => $after,
                'item_status' => 'pending',
                'error' => '',
            ]);
        }
        if ($items === []) {
            return ['ok' => false, 'error' => __('هیچ ردیف قابل بازگردانی پیدا نشد.', 'woo-product-operations'), 'notes' => $notes];
        }
        return ['ok' => true, 'items' => $items, 'notes' => $notes];
    }

    /**
     * Creates a restore operation from a previewed plan.
     *
     * @param array<string, mixed> $plan
     * @return array{ok:bool, id?:int, error?:string, warning?:string}
     */
    public static function createFromRestorePlan(array $plan, int $userId): array
    {
        if (empty($plan['ok']) || !isset($plan['items']) || !is_array($plan['items'])) {
            return ['ok' => false, 'error' => __('پیش‌نمایش بازگردانی معتبر نیست.', 'woo-product-operations')];
        }
        $items = [];
        foreach ($plan['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'product_id' => (int) ($item['product_id'] ?? 0),
                'variation_id' => (int) ($item['variation_id'] ?? 0),
                'field' => (string) ($item['field'] ?? 'regular_price'),
                'before' => $item['before'] ?? null,
                'after' => $item['after'] ?? null,
                'item_status' => (string) ($item['item_status'] ?? 'pending'),
                'error' => (string) ($item['error'] ?? ''),
                'restore_of_id' => isset($item['restore_of_id']) ? (int) $item['restore_of_id'] : null,
            ];
        }
        return self::createOperation(
            'restore',
            $items,
            ['actor_id' => $userId],
            $userId
        );
    }

    /**
     * Checks if a product/variation is blocked by a non-terminal campaign or
     * another active operation.
     */
    public static function conflictForTarget(int $productId, int $variationId, int $excludeOperationId = 0, string $context = 'bulk_price'): ?string
    {
        global $wpdb;
        $campaignItems = Plugin::table('campaign_items');
        $campaigns = Plugin::table('campaigns');
        $campaignId = (int) ($wpdb->get_var($wpdb->prepare(
            "SELECT ci.campaign_id FROM {$campaignItems} ci INNER JOIN {$campaigns} c ON c.id = ci.campaign_id
             WHERE ci.product_id = %d AND ci.variation_id = %d AND c.status IN ('scheduled','running','paused','needs_review')
             ORDER BY c.id DESC LIMIT 1",
            $productId,
            $variationId
        )) ?: 0);
        if ($campaignId > 0) {
            return sprintf(
                /* translators: %d: campaign ID. */
                __('این محصول در کمپین فعال یا زمان‌بندی‌شده #%d عضو است؛ برای جلوگیری از تداخل قیمت، تغییر انجام نشد.', 'woo-product-operations'),
                $campaignId
            );
        }
        $opItems = Plugin::table('operation_items');
        $operations = Plugin::table('operations');
        $sql = "SELECT o.id FROM {$opItems} oi INNER JOIN {$operations} o ON o.id = oi.operation_id
                WHERE oi.product_id = %d AND oi.variation_id = %d AND oi.item_status = 'pending'
                AND o.status IN ('pending','running') AND o.id <> %d";
        $params = [$productId, $variationId, $excludeOperationId];
        if ($context === 'campaign') {
            $sql .= " AND o.type IN ('bulk_price','restore','campaign_apply','campaign_end')";
        } else {
            $sql .= " AND o.type IN ('bulk_price','restore','campaign_apply')";
        }
        $sql .= ' ORDER BY o.id DESC LIMIT 1';
        $activeOp = (int) ($wpdb->get_var($wpdb->prepare($sql, ...$params)) ?: 0);
        if ($activeOp > 0) {
            return sprintf(
                /* translators: %d: operation ID. */
                __('عملیات فعال #%d روی همین محصول در حال اجراست؛ برای جلوگیری از تداخل، تغییر انجام نشد.', 'woo-product-operations'),
                $activeOp
            );
        }
        return null;
    }

    /**
     * Inserts an operation and its items. Returns immediately if the scheduler
     * is unavailable for operations that still have pending work.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $params
     * @return array{ok:bool, id?:int, error?:string, warning?:string}
     */
    public static function createOperation(string $type, array $items, array $params, int $userId, ?string $legacyId = null): array
    {
        global $wpdb;
        if (!in_array($type, self::TYPES, true)) {
            return ['ok' => false, 'error' => __('نوع عملیات معتبر نیست.', 'woo-product-operations')];
        }
        if ($items === []) {
            return ['ok' => false, 'error' => __('هیچ موردی برای این عملیات وجود ندارد.', 'woo-product-operations')];
        }
        $prepared = [];
        $seen = [];
        $pending = 0;
        $terminal = 0;
        $failed = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $variationId = max(0, (int) ($item['variation_id'] ?? 0));
            $field = (string) ($item['field'] ?? 'regular_price');
            if (!in_array($field, History::FIELDS, true)) {
                continue;
            }
            $key = $productId . ':' . $variationId . ':' . $field;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $status = (string) ($item['item_status'] ?? 'pending');
            if (!in_array($status, ['pending', 'skipped', 'conflict', 'failed'], true)) {
                $status = 'pending';
            }
            $before = isset($item['before']) && is_array($item['before']) ? $item['before'] : null;
            $after = isset($item['after']) && is_array($item['after']) ? $item['after'] : null;
            $error = self::cleanError((string) ($item['error'] ?? ''));
            if ($status === 'pending' && ($before === null || $after === null)) {
                $status = 'failed';
                $error = __('اطلاعات قبل/بعد این مورد ناقص است.', 'woo-product-operations');
            }
            if ($status === 'pending') {
                $pending++;
            } else {
                $terminal++;
                if ($status === 'conflict' || $status === 'failed') {
                    $failed++;
                }
            }
            $prepared[] = [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'field' => $field,
                'before_json' => $before !== null ? wp_json_encode($before) : null,
                'after_json' => $after !== null ? wp_json_encode($after) : null,
                'item_status' => $status,
                'error' => $error !== '' ? $error : null,
                'restore_of_id' => isset($item['restore_of_id']) && (int) $item['restore_of_id'] > 0 ? (int) $item['restore_of_id'] : null,
                'legacy_id' => isset($item['legacy_id']) && $item['legacy_id'] !== '' ? substr((string) $item['legacy_id'], 0, 64) : null,
            ];
        }
        if ($prepared === []) {
            return ['ok' => false, 'error' => __('هیچ مورد معتبری برای این عملیات پیدا نشد.', 'woo-product-operations')];
        }
        if ($pending > 0 && !Plugin::asAvailable()) {
            return ['ok' => false, 'error' => __('زمان‌بند Action Scheduler در دسترس نیست؛ برای جلوگیری از پردازش سنگین در درخواست عادی، عملیات ایجاد نشد.', 'woo-product-operations')];
        }
        $now = Plugin::nowUtc();
        $operations = Plugin::table('operations');
        $opParams = $params;
        if (!isset($opParams['actor_id'])) {
            $opParams['actor_id'] = $userId;
        }
        $inserted = $wpdb->insert(
            $operations,
            [
                'type' => $type,
                'status' => $pending > 0 ? 'pending' : 'completed',
                'params_json' => wp_json_encode($opParams),
                'cursor' => 0,
                'total' => count($prepared),
                'processed' => $terminal,
                'failed' => $failed,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'scheduled_at' => $now,
                'started_at' => null,
                'finished_at' => null,
                'error' => null,
                'created_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
                'legacy_id' => $legacyId,
            ],
            ['%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
        );
        if (!$inserted) {
            return ['ok' => false, 'error' => __('ثبت عملیات در پایگاه‌داده ناموفق بود.', 'woo-product-operations')];
        }
        $operationId = (int) $wpdb->insert_id;
        $itemsTable = Plugin::table('operation_items');
        foreach ($prepared as $row) {
            $wpdb->insert(
                $itemsTable,
                [
                    'operation_id' => $operationId,
                    'product_id' => $row['product_id'],
                    'variation_id' => $row['variation_id'],
                    'field' => $row['field'],
                    'before_json' => $row['before_json'],
                    'after_json' => $row['after_json'],
                    'item_status' => $row['item_status'],
                    'error' => $row['error'],
                    'restore_of_id' => $row['restore_of_id'],
                    'applied_at' => null,
                    'restored_at' => null,
                    'legacy_id' => $row['legacy_id'],
                ],
                ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
            );
        }
        $campaignId = isset($opParams['campaign_id']) ? (int) $opParams['campaign_id'] : 0;
        Events::log(
            'operation_created',
            sprintf(
                /* translators: 1: operation type, 2: item count, 3: pending count. */
                __('عملیات %1$s با %2$d مورد ایجاد شد (%3$d مورد در انتظار اجرا).', 'woo-product-operations'),
                $type,
                count($prepared),
                $pending
            ),
            ['type' => $type, 'total' => count($prepared), 'pending' => $pending],
            $operationId,
            $campaignId > 0 ? $campaignId : null
        );
        if ($pending === 0) {
            self::finalizeOperation($operationId);
            return ['ok' => true, 'id' => $operationId];
        }
        Install::ensureRecurringScheduled();
        self::scheduleOperation($operationId);
        return ['ok' => true, 'id' => $operationId];
    }

    public static function scheduleOperation(int $operationId): bool
    {
        if (!Plugin::asAvailable()) {
            Events::log('scheduler_missing', __('زمان‌بند Action Scheduler در دسترس نیست.', 'woo-product-operations'), [], $operationId, null, 'error');
            return false;
        }
        if (as_has_scheduled_action('wcpm_process_operation', [$operationId], 'wcpm')) {
            return true;
        }
        $result = as_enqueue_async_action('wcpm_process_operation', [$operationId], 'wcpm');
        if (!$result) {
            Events::log('scheduler_enqueue_failed', __('ثبت اکشن پردازش عملیات در زمان‌بند ناموفق بود؛ بازیابی خودکار تلاش خواهد کرد.', 'woo-product-operations'), [], $operationId, null, 'warning');
            return false;
        }
        return true;
    }

    public static function scheduleNextChunk(int $operationId): void
    {
        if (!Plugin::asAvailable()) {
            return;
        }
        as_schedule_single_action(time() + 1, 'wcpm_process_operation', [$operationId], 'wcpm');
    }

    /**
     * Action Scheduler callback for `wcpm_process_operation`.
     */
    public static function handleAction($operationId = 0): void
    {
        $id = is_array($operationId) ? (int) ($operationId[0] ?? 0) : (int) $operationId;
        if ($id <= 0) {
            return;
        }
        self::processChunk($id);
    }

    /**
     * Processes one bounded chunk of an operation with lease protection.
     *
     * @return array{ok:bool, acquired:bool, processed:int, remaining:int, status?:string, error?:string}
     */
    public static function processChunk(int $operationId, string $owner = '', int $chunkSize = 0): array
    {
        global $wpdb;
        if ($operationId <= 0) {
            return ['ok' => false, 'acquired' => false, 'processed' => 0, 'remaining' => 0, 'error' => 'invalid_operation'];
        }
        if ($owner === '') {
            $owner = 'wcpm-' . substr(md5(uniqid('', true) . (string) getmypid()), 0, 20);
        }
        $owner = substr($owner, 0, 64);
        $operations = Plugin::table('operations');
        $now = Plugin::nowUtc();
        $expires = gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS);

        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE {$operations}
             SET status = 'running', lease_owner = %s, lease_expires_at = %s,
                 started_at = COALESCE(started_at, %s), updated_at = %s
             WHERE id = %d AND status IN ('pending','running')
               AND (lease_expires_at IS NULL OR lease_expires_at < %s OR lease_owner = %s)",
            $owner,
            $expires,
            $now,
            $now,
            $operationId,
            $now,
            $owner
        ));
        if (!$claimed) {
            $row = self::get($operationId);
            return [
                'ok' => $row !== null,
                'acquired' => false,
                'processed' => 0,
                'remaining' => self::pendingCount($operationId),
                'status' => $row ? (string) $row->status : 'missing',
            ];
        }
        $operation = self::get($operationId);
        if (!$operation) {
            return ['ok' => false, 'acquired' => true, 'processed' => 0, 'remaining' => 0, 'error' => 'missing'];
        }
        if (!in_array((string) $operation->status, ['pending', 'running'], true)) {
            self::releaseLease($operationId, $owner);
            return ['ok' => true, 'acquired' => true, 'processed' => 0, 'remaining' => 0, 'status' => (string) $operation->status];
        }

        $limit = $chunkSize > 0 ? $chunkSize : self::DEFAULT_CHUNK;
        $limit = (int) apply_filters('wcpm_operation_chunk_size', $limit, $operationId, $operation);
        $limit = max(1, min(100, $limit));
        $itemsTable = Plugin::table('operation_items');
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$itemsTable}
             WHERE operation_id = %d AND item_status = 'pending' AND id > %d
             ORDER BY id ASC LIMIT %d",
            $operationId,
            (int) $operation->cursor,
            $limit
        )) ?: [];

        $processedCount = 0;
        $lastCursor = (int) $operation->cursor;
        $deferred = false;
        foreach ($items as $item) {
            $result = self::processItem($operation, $item);
            if (($result['status'] ?? '') === 'defer') {
                $deferred = true;
                break;
            }
            $processedCount++;
            $lastCursor = (int) $item->id;
            $counts = self::counts($operationId);
            $wpdb->update(
                $operations,
                [
                    'cursor' => $lastCursor,
                    'processed' => (int) array_sum($counts) - (int) ($counts['pending'] ?? 0),
                    'failed' => (int) ($counts['failed'] ?? 0) + (int) ($counts['conflict'] ?? 0),
                    'updated_at' => Plugin::nowUtc(),
                ],
                ['id' => $operationId],
                ['%d', '%d', '%d', '%s'],
                ['%d']
            );
        }

        self::releaseLease($operationId, $owner);
        $remaining = self::pendingCount($operationId);
        if ($remaining === 0) {
            self::finalizeOperation($operationId);
            $final = self::get($operationId);
            return [
                'ok' => true,
                'acquired' => true,
                'processed' => $processedCount,
                'remaining' => 0,
                'status' => $final ? (string) $final->status : '',
            ];
        }
        if ($processedCount > 0 || $deferred) {
            self::scheduleNextChunk($operationId);
        }
        return [
            'ok' => true,
            'acquired' => true,
            'processed' => $processedCount,
            'remaining' => $remaining,
            'status' => 'running',
        ];
    }

    private static function releaseLease(int $operationId, string $owner): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . Plugin::table('operations') . " SET lease_owner = '', lease_expires_at = NULL, updated_at = %s WHERE id = %d AND lease_owner = %s",
            Plugin::nowUtc(),
            $operationId,
            $owner
        ));
    }

    /**
     * @return array<string, int>
     */
    public static function counts(int $operationId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT item_status, COUNT(*) AS total FROM ' . Plugin::table('operation_items') . ' WHERE operation_id = %d GROUP BY item_status',
            $operationId
        )) ?: [];
        $counts = ['pending' => 0, 'applied' => 0, 'restored' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $status = (string) $row->item_status;
            if (isset($counts[$status])) {
                $counts[$status] = (int) $row->total;
            }
        }
        $counts['total'] = array_sum($counts);
        return $counts;
    }

    public static function pendingCount(int $operationId): int
    {
        global $wpdb;
        return (int) ($wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . Plugin::table('operation_items') . " WHERE operation_id = %d AND item_status = 'pending'",
            $operationId
        )) ?: 0);
    }

    /**
     * Processes one item inside a short MySQL lock.
     *
     * @param object $operation
     * @param object $item
     * @return array{status:string, error?:string}
     */
    private static function processItem(object $operation, object $item): array
    {
        global $wpdb;
        $operationId = (int) $operation->id;
        $itemId = (int) $item->id;
        $productId = (int) $item->product_id;
        $variationId = (int) $item->variation_id;
        $field = (string) $item->field;
        $type = (string) $operation->type;
        $params = self::decodeParams((string) ($operation->params_json ?? ''));
        $campaignId = isset($params['campaign_id']) ? (int) $params['campaign_id'] : 0;
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : (int) $operation->created_by;
        if (($type === 'campaign_apply' || $type === 'campaign_end') && !isset($params['actor_id'])) {
            $actorId = 0;
        }

        $lockName = 'wcpm_' . substr(md5('lock|' . $productId . '|' . $variationId), 0, 40);
        $locked = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 5));
        if ($locked !== '1') {
            return ['status' => 'defer'];
        }
        try {
            $before = self::decodeSnapshot($item->before_json ?? null);
            $after = self::decodeSnapshot($item->after_json ?? null);
            if ($before === null || $after === null) {
                return self::finishItem($operation, $item, 'failed', __('اطلاعات قبل/بعد این مورد ناقص است.', 'woo-product-operations'));
            }
            $product = Products::load($productId, $variationId);
            if (!$product instanceof \WC_Product) {
                return self::finishItem($operation, $item, 'failed', __('محصول یا تنوع پیدا نشد یا حذف شده است.', 'woo-product-operations'));
            }
            $decimals = Products::priceDecimals();
            $current = Products::snapshot($product, $decimals);
            $expected = $before[$field] ?? '';
            $target = $after[$field] ?? '';
            if ($target === '' || Pricing::normalizePrice($target, $decimals) === '') {
                return self::finishItem($operation, $item, 'failed', __('مقدار مقصد برای این فیلد معتبر نیست.', 'woo-product-operations'));
            }
            $target = Pricing::normalizePrice($target, $decimals);
            if (!Pricing::sameValue($current[$field] ?? '', $expected, $decimals)) {
                return self::finishItem($operation, $item, 'conflict', __('قیمت فعلی از زمان ثبت تغییر کرده است؛ برای جلوگیری از حذف تغییرات جدید اعمال نشد.', 'woo-product-operations'));
            }
            if (Pricing::sameValue($current[$field] ?? '', $target, $decimals)) {
                return self::finishItem($operation, $item, 'skipped', __('قیمت از قبل برابر مقدار مقصد است؛ تغییری لازم نیست.', 'woo-product-operations'));
            }
            if ($field === 'sale_price') {
                $regular = (string) ($current['regular_price'] ?? '');
                if ($regular !== '' && (float) $regular > 0 && (float) $target > 0 && (float) $target >= (float) $regular) {
                    return self::finishItem($operation, $item, 'skipped', __('قیمت فروش باید کمتر از قیمت عادی باشد.', 'woo-product-operations'));
                }
            }
            try {
                if ($field === 'regular_price') {
                    $product->set_regular_price($target);
                } else {
                    $product->set_sale_price($target);
                }
                $product->save();
            } catch (\Throwable $error) {
                return self::finishItem($operation, $item, 'failed', self::cleanError($error->getMessage()));
            }

            $oldValue = (string) ($current[$field] ?? '');
            $source = match ($type) {
                'bulk_price' => 'bulk',
                'campaign_apply' => 'campaign',
                'restore', 'campaign_end' => 'restore',
                default => 'bulk',
            };
            $historyData = [
                'operation_id' => $operationId,
                'campaign_id' => $campaignId > 0 ? $campaignId : null,
                'product_id' => $productId,
                'variation_id' => $variationId,
                'field' => $field,
                'old_value' => $oldValue,
                'new_value' => $target,
                'changed_at' => Plugin::nowUtc(),
                'actor_id' => $actorId,
                'source' => $source,
            ];
            if ($type === 'restore' && isset($item->restore_of_id) && (int) $item->restore_of_id > 0) {
                $historyData['restore_of_id'] = (int) $item->restore_of_id;
            }
            $historyId = History::log($historyData);
            if ($historyId <= 0) {
                return self::finishItem($operation, $item, 'failed', __('ثبت تاریخچه قیمت ناموفق بود؛ تغییر قیمت ذخیره شد ولی برای پیگیری نیازمند بررسی است.', 'woo-product-operations'));
            }
            $resultStatus = ($type === 'restore' || $type === 'campaign_end') ? 'restored' : 'applied';
            return self::finishItem($operation, $item, $resultStatus, '');
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        }
    }

    private static function finishItem(object $operation, object $item, string $status, string $error): array
    {
        global $wpdb;
        $now = Plugin::nowUtc();
        $operationId = (int) $operation->id;
        $itemId = (int) $item->id;
        $type = (string) $operation->type;
        $params = self::decodeParams((string) ($operation->params_json ?? ''));
        $campaignId = isset($params['campaign_id']) ? (int) $params['campaign_id'] : 0;
        $cleanError = self::cleanError($error);
        $data = [
            'item_status' => $status,
            'error' => $cleanError !== '' ? $cleanError : null,
        ];
        $formats = ['%s', '%s'];
        if ($status === 'restored') {
            $data['restored_at'] = $now;
            $formats[] = '%s';
            $data['applied_at'] = $now;
            $formats[] = '%s';
        } elseif ($status === 'applied') {
            $data['applied_at'] = $now;
            $formats[] = '%s';
        }
        $wpdb->update(
            Plugin::table('operation_items'),
            $data,
            ['id' => $itemId, 'operation_id' => $operationId],
            $formats,
            ['%d', '%d']
        );
        if ($campaignId > 0 && in_array($type, ['campaign_apply', 'campaign_end'], true)) {
            $campaignItem = [
                'item_status' => $status,
                'error' => $cleanError !== '' ? $cleanError : null,
            ];
            $cFormats = ['%s', '%s'];
            if ($status === 'applied') {
                $campaignItem['applied_at'] = $now;
                $cFormats[] = '%s';
            } elseif ($status === 'restored') {
                $campaignItem['restored_at'] = $now;
                $cFormats[] = '%s';
            }
            $wpdb->update(
                Plugin::table('campaign_items'),
                $campaignItem,
                [
                    'campaign_id' => $campaignId,
                    'product_id' => (int) $item->product_id,
                    'variation_id' => (int) $item->variation_id,
                ],
                $cFormats,
                ['%d', '%d', '%d']
            );
            if ($status === 'conflict' || $status === 'failed') {
                Events::log(
                    $type === 'campaign_apply' ? 'campaign_apply_conflict' : 'campaign_end_conflict',
                    $cleanError !== '' ? $cleanError : __('تعارض در اعمال/بازگردانی کمپین.', 'woo-product-operations'),
                    [
                        'product_id' => (int) $item->product_id,
                        'variation_id' => (int) $item->variation_id,
                        'status' => $status,
                    ],
                    $operationId,
                    $campaignId,
                    'warning'
                );
            }
        }
        return ['status' => $status, 'error' => $cleanError];
    }

    /**
     * Finalizes an operation and synchronizes campaign state if needed.
     */
    public static function finalizeOperation(int $operationId): void
    {
        global $wpdb;
        $operation = self::get($operationId);
        if (!$operation) {
            return;
        }
        $counts = self::counts($operationId);
        $pending = (int) ($counts['pending'] ?? 0);
        if ($pending > 0) {
            return;
        }
        $successes = (int) ($counts['applied'] ?? 0) + (int) ($counts['restored'] ?? 0);
        $failures = (int) ($counts['failed'] ?? 0);
        $conflicts = (int) ($counts['conflict'] ?? 0);
        if ($successes > 0 && ($failures > 0 || $conflicts > 0)) {
            $status = 'partial';
        } elseif ($failures > 0 && $successes === 0 && $conflicts === 0) {
            $status = 'failed';
        } elseif ($conflicts > 0 && $successes === 0 && $failures === 0) {
            $status = 'needs_review';
        } elseif ($conflicts > 0 && $successes === 0 && $failures > 0) {
            $status = 'failed';
        } elseif ($conflicts > 0 && $successes > 0) {
            $status = 'partial';
        } else {
            $status = 'completed';
        }
        $now = Plugin::nowUtc();
        $wpdb->update(
            Plugin::table('operations'),
            [
                'status' => $status,
                'processed' => (int) $counts['total'] - $pending,
                'failed' => $failures + $conflicts,
                'finished_at' => $now,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'updated_at' => $now,
            ],
            ['id' => $operationId],
            ['%s', '%d', '%d', '%s', '%s', '%s', '%s'],
            ['%d']
        );
        $params = self::decodeParams((string) ($operation->params_json ?? ''));
        $campaignId = isset($params['campaign_id']) ? (int) $params['campaign_id'] : 0;
        $severity = in_array($status, ['completed'], true) ? 'info' : (in_array($status, ['failed', 'needs_review'], true) ? 'error' : 'warning');
        Events::log(
            'operation_finished',
            sprintf(
                /* translators: 1: operation ID, 2: final status, 3: applied/restored count, 4: skipped count, 5: conflict count, 6: failed count. */
                __('عملیات #%1$d پایان یافت (%2$s): اجراشده %3$d، ردشده %4$d، تعارض %5$d، ناموفق %6$d.', 'woo-product-operations'),
                $operationId,
                $status,
                $successes,
                (int) ($counts['skipped'] ?? 0),
                $conflicts,
                $failures
            ),
            ['status' => $status, 'counts' => $counts],
            $operationId,
            $campaignId > 0 ? $campaignId : null,
            $severity
        );
        if ($campaignId > 0 && in_array((string) $operation->type, ['campaign_apply', 'campaign_end'], true)) {
            Campaigns::onOperationFinished((string) $operation->type, $campaignId, $operationId);
        }
    }

    /**
     * Action Scheduler callback for `wcpm_recover`: finds stale operations and
     * reschedules them without processing anything inline.
     */
    public static function recover(): void
    {
        global $wpdb;
        $operations = Plugin::table('operations');
        $now = Plugin::nowUtc();
        $staleBefore = gmdate('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id FROM {$operations}
             WHERE status IN ('pending','running')
               AND (lease_expires_at IS NULL OR lease_expires_at < %s)
               AND updated_at < %s
             ORDER BY updated_at ASC LIMIT 20",
            $now,
            $staleBefore
        )) ?: [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            if (function_exists('as_has_scheduled_action') && as_has_scheduled_action('wcpm_process_operation', [$id], 'wcpm')) {
                continue;
            }
            $wpdb->query($wpdb->prepare(
                'UPDATE ' . $operations . " SET lease_owner = '', lease_expires_at = NULL, status = 'pending', updated_at = %s WHERE id = %d AND status IN ('pending','running')",
                $now,
                $id
            ));
            self::scheduleOperation($id);
            Events::log('operation_recovered', __('عملیات نیمه‌کاره دوباره زمان‌بندی شد.', 'woo-product-operations'), [], $id, null, 'warning');
        }
    }

    /**
     * Retention cleanup (driven by `wcpm_cleanup`): removes old events and
     * finished operations when `wcpm_retention_days` is greater than zero.
     * Price history is never deleted automatically.
     */
    public static function cleanup(): void
    {
        global $wpdb;
        $days = (int) get_option(Install::OPTION_RETENTION_DAYS, 0);
        if ($days <= 0) {
            return;
        }
        $days = min($days, 3650);
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $events = Plugin::table('events');
        $operations = Plugin::table('operations');
        $items = Plugin::table('operation_items');
        $deletedEvents = (int) $wpdb->query($wpdb->prepare("DELETE FROM {$events} WHERE created_at < %s", $cutoff));
        $staleIds = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$operations} WHERE status IN ('completed','partial','failed','canceled','needs_review') AND finished_at IS NOT NULL AND finished_at < %s LIMIT 500",
            $cutoff
        )) ?: [];
        $deletedOps = 0;
        if ($staleIds !== []) {
            $ids = array_values(array_map('intval', $staleIds));
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $wpdb->query($wpdb->prepare("DELETE FROM {$items} WHERE operation_id IN ({$placeholders})", ...$ids));
            $deletedOps = (int) $wpdb->query($wpdb->prepare("DELETE FROM {$operations} WHERE id IN ({$placeholders})", ...$ids));
        }
        if ($deletedEvents > 0 || $deletedOps > 0) {
            Events::log(
                'cleanup_completed',
                sprintf(
                    /* translators: 1: deleted event count, 2: deleted operation count, 3: retention days. */
                    __('پاک‌سازی داده‌های قدیمی انجام شد: %1$d رویداد و %2$d عملیات قدیمی‌تر از %3$d روز حذف شد؛ تاریخچه قیمت حفظ شد.', 'woo-product-operations'),
                    $deletedEvents,
                    $deletedOps,
                    $days
                ),
                ['events' => $deletedEvents, 'operations' => $deletedOps, 'days' => $days]
            );
        }
    }

    public static function get(int $id): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('operations') . ' WHERE id = %d', $id));
        return $row ?: null;
    }

    /**
     * @return array<int, object>
     */
    public static function items(int $operationId, string $status = '', int $limit = 500): array
    {
        global $wpdb;
        $limit = max(1, min(1000, $limit));
        $table = Plugin::table('operation_items');
        if ($status !== '' && in_array($status, ['pending', 'applied', 'restored', 'skipped', 'conflict', 'failed'], true)) {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table} WHERE operation_id = %d AND item_status = %s ORDER BY id ASC LIMIT %d",
                $operationId,
                $status,
                $limit
            )) ?: [];
        }
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE operation_id = %d ORDER BY id ASC LIMIT %d",
            $operationId,
            $limit
        )) ?: [];
    }

    /**
     * Paginated operation list for reports/dashboard.
     *
     * @param array<string, mixed> $filters
     * @return array{items:array<int, object>, total:int, pages:int, page:int}
     */
    public static function query(array $filters = [], int $page = 1, int $perPage = 30): array
    {
        global $wpdb;
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $table = Plugin::table('operations');
        $where = [];
        $values = [];
        $type = isset($filters['type']) && is_scalar($filters['type']) ? (string) $filters['type'] : '';
        if ($type !== '' && in_array($type, self::TYPES, true)) {
            $where[] = 'type = %s';
            $values[] = $type;
        }
        $status = isset($filters['status']) && is_scalar($filters['status']) ? (string) $filters['status'] : '';
        $allowedStatuses = ['pending', 'running', 'paused', 'completed', 'partial', 'failed', 'canceled', 'needs_review'];
        if ($status !== '' && in_array($status, $allowedStatuses, true)) {
            $where[] = 'status = %s';
            $values[] = $status;
        }
        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);
        $countSql = "SELECT COUNT(*) FROM {$table} WHERE {$whereSql}";
        $total = (int) ($values === []
            ? $wpdb->get_var($countSql)
            : $wpdb->get_var($wpdb->prepare($countSql, ...$values)));
        $pages = $perPage > 0 ? (int) ceil($total / $perPage) : 0;
        if ($total === 0) {
            return ['items' => [], 'total' => 0, 'pages' => 0, 'page' => $page];
        }
        $offset = ($page - 1) * $perPage;
        $listSql = "SELECT * FROM {$table} WHERE {$whereSql} ORDER BY id DESC LIMIT %d OFFSET %d";
        $listValues = array_merge($values, [$perPage, $offset]);
        $items = $wpdb->get_results($wpdb->prepare($listSql, ...$listValues)) ?: [];
        return ['items' => $items, 'total' => $total, 'pages' => $pages, 'page' => $page];
    }

    /**
     * @return array{total:int, active:int, failed:int, conflicts:int}
     */
    public static function dashboardCounts(): array
    {
        global $wpdb;
        $table = Plugin::table('operations');
        $items = Plugin::table('operation_items');
        $total = (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table}") ?: 0);
        $active = (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('pending','running')") ?: 0);
        $failed = (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('failed','partial','needs_review')") ?: 0);
        $conflicts = (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$items} WHERE item_status = 'conflict'") ?: 0);
        return ['total' => $total, 'active' => $active, 'failed' => $failed, 'conflicts' => $conflicts];
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeParams(string $json): array
    {
        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }

    /**
     * @param mixed $json
     * @return array<string, string>|null
     */
    public static function decodeSnapshot($json): ?array
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        $out = [];
        foreach (['regular_price', 'sale_price', 'sale_from', 'sale_to'] as $key) {
            $out[$key] = isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : '';
        }
        return $out;
    }

    public static function cleanError(string $error): string
    {
        $error = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($error) : strip_tags($error);
        $error = trim(preg_replace('/\s+/', ' ', $error) ?? $error);
        if (function_exists('mb_substr')) {
            return mb_substr($error, 0, 500, 'UTF-8');
        }
        return substr($error, 0, 500);
    }

    public static function statusLabel(string $status): string
    {
        $map = [
            'pending' => __('در انتظار', 'woo-product-operations'),
            'running' => __('در حال اجرا', 'woo-product-operations'),
            'paused' => __('متوقف/موقت', 'woo-product-operations'),
            'completed' => __('تکمیل‌شده', 'woo-product-operations'),
            'partial' => __('تکمیل نسبی', 'woo-product-operations'),
            'failed' => __('ناموفق', 'woo-product-operations'),
            'canceled' => __('لغوشده', 'woo-product-operations'),
            'needs_review' => __('نیازمند بازبینی', 'woo-product-operations'),
        ];
        return $map[$status] ?? $status;
    }

    public static function typeLabel(string $type): string
    {
        $map = [
            'bulk_price' => __('قیمت‌گذاری گروهی', 'woo-product-operations'),
            'campaign_apply' => __('اجرای کمپین', 'woo-product-operations'),
            'campaign_end' => __('پایان/بازگردانی کمپین', 'woo-product-operations'),
            'restore' => __('بازگردانی تاریخچه', 'woo-product-operations'),
            'campaign_catchup' => __('بازیابی کمپین', 'woo-product-operations'),
        ];
        return $map[$type] ?? $type;
    }

    public static function itemStatusLabel(string $status): string
    {
        $map = [
            'pending' => __('در انتظار', 'woo-product-operations'),
            'applied' => __('اعمال‌شده', 'woo-product-operations'),
            'restored' => __('بازگردانده‌شده', 'woo-product-operations'),
            'skipped' => __('ردشده', 'woo-product-operations'),
            'conflict' => __('تعارض', 'woo-product-operations'),
            'failed' => __('ناموفق', 'woo-product-operations'),
        ];
        return $map[$status] ?? $status;
    }
}
