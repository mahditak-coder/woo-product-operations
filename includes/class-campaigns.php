<?php
/**
 * Scheduled price campaigns with store-timezone conversion, automatic
 * start/end, catch-up, conflict-aware stop/end and anti-stacking guards.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Campaigns
{
    public const STATUSES = ['scheduled', 'running', 'paused', 'completed', 'canceled', 'needs_review', 'failed'];
    public const ACTIVE_STATUSES = ['scheduled', 'running', 'paused', 'needs_review'];
    public const TERMINAL_STATUSES = ['completed', 'canceled', 'failed'];
    public const ITEM_STATUSES = ['pending', 'applied', 'skipped', 'conflict', 'failed', 'restored', 'needs_review'];

    /**
     * Validates inputs, computes preview rows and detects conflicts. No writes.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function preview(array $input): array
    {
        $name = isset($input['name']) && is_scalar($input['name']) ? sanitize_text_field((string) $input['name']) : '';
        $description = isset($input['description']) && is_scalar($input['description']) ? sanitize_textarea_field((string) $input['description']) : '';
        if ($name === '' || mb_strlen($name) > 190) {
            return ['ok' => false, 'error' => __('نام کمپین را وارد کنید (حداکثر ۱۹۰ کاراکتر).', 'woo-product-operations')];
        }
        if (mb_strlen($description) > 2000) {
            $description = mb_substr($description, 0, 2000, 'UTF-8');
        }
        $ruleInput = isset($input['rule']) && is_array($input['rule']) ? $input['rule'] : [
            'field' => isset($input['rule_field']) ? $input['rule_field'] : '',
            'mode' => isset($input['rule_mode']) ? $input['rule_mode'] : '',
            'amount' => isset($input['rule_amount']) ? $input['rule_amount'] : '',
        ];
        $ruleResult = Pricing::normalizeRule($ruleInput);
        if (empty($ruleResult['ok'])) {
            return ['ok' => false, 'error' => (string) ($ruleResult['error'] ?? __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-product-operations'))];
        }
        $rule = $ruleResult['rule'];

        $startLocal = self::normalizeLocalInput($input['starts_at'] ?? null);
        $endLocal = self::normalizeLocalInput($input['ends_at'] ?? null);
        if ($startLocal === null || $endLocal === null) {
            return ['ok' => false, 'error' => __('تاریخ و زمان شروع و پایان را به‌صورت معتبر وارد کنید.', 'woo-product-operations')];
        }
        $timezone = wp_timezone();
        $timezoneName = $timezone->getName();
        $startsUtc = Jalali::parseLocal($startLocal, $timezone);
        $endsUtc = Jalali::parseLocal($endLocal, $timezone);
        if ($startsUtc === null) {
            return ['ok' => false, 'error' => __('زمان شروع در منطقه زمانی فروشگاه معتبر نیست (ممکن است در بازه تغییر ساعت تابستانی قرار داشته باشد).', 'woo-product-operations')];
        }
        if ($endsUtc === null) {
            return ['ok' => false, 'error' => __('زمان پایان در منطقه زمانی فروشگاه معتبر نیست (ممکن است در بازه تغییر ساعت تابستانی قرار داشته باشد).', 'woo-product-operations')];
        }
        $now = Plugin::nowUtc();
        if ($endsUtc <= $now) {
            return ['ok' => false, 'error' => __('زمان پایان کمپین باید در آینده باشد.', 'woo-product-operations')];
        }
        if ($startsUtc < $now) {
            $startsUtc = $now;
        }
        if ($startsUtc >= $endsUtc) {
            return ['ok' => false, 'error' => __('زمان پایان باید بعد از زمان شروع باشد.', 'woo-product-operations')];
        }

        $productIds = isset($input['product_ids']) && is_array($input['product_ids']) ? $input['product_ids'] : [];
        $ids = [];
        foreach ($productIds as $raw) {
            if (is_scalar($raw) && preg_match('/^\d+$/', trim((string) $raw))) {
                $ids[] = (int) $raw;
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['ok' => false, 'error' => __('حداقل یک محصول برای کمپین انتخاب کنید.', 'woo-product-operations')];
        }
        if (count($ids) > Products::MAX_SELECTION) {
            return ['ok' => false, 'error' => __('تعداد محصولات انتخاب‌شده بیش از حد مجاز است.', 'woo-product-operations')];
        }
        $expanded = Products::expandTargets($ids);
        if ($expanded['targets'] === []) {
            return ['ok' => false, 'error' => __('هیچ محصول یا تنوع معتبری برای این کمپین پیدا نشد.', 'woo-product-operations'), 'skipped_selection' => $expanded['skipped']];
        }
        if (count($expanded['targets']) > Products::MAX_TARGETS) {
            return ['ok' => false, 'error' => sprintf(
                /* translators: 1: expanded variation target count, 2: maximum allowed targets. */
                __('تعداد تنوع‌های این انتخاب (%1$d مورد) از سقف مجاز کمپین (%2$d قلم) بیشتر است؛ انتخاب را به چند بخش تقسیم کنید.', 'woo-product-operations'),
                count($expanded['targets']),
                Products::MAX_TARGETS
            ), 'skipped_selection' => $expanded['skipped']];
        }
        $decimals = Products::priceDecimals();
        $items = [];
        $conflictMessages = [];
        foreach ($expanded['targets'] as $target) {
            $productId = (int) $target['product_id'];
            $variationId = (int) $target['variation_id'];
            $snapshot = Products::snapshotFor($productId, $variationId);
            if ($snapshot === null) {
                $items[] = self::previewItem($productId, $variationId, $rule['field'], null, null, 'failed', __('محصول یا تنوع پیدا نشد.', 'woo-product-operations'));
                continue;
            }
            $computed = Pricing::computeForSnapshot($snapshot, $rule, $decimals);
            if (empty($computed['ok'])) {
                $items[] = self::previewItem($productId, $variationId, $rule['field'], $snapshot, null, 'skipped', (string) ($computed['error'] ?? __('محاسبه قیمت ناموفق بود.', 'woo-product-operations')));
                continue;
            }
            if (empty($computed['changed'])) {
                $items[] = self::previewItem($productId, $variationId, $rule['field'], $snapshot, null, 'skipped', __('قیمت تغییر نمی‌کند.', 'woo-product-operations'));
                continue;
            }
            $after = $snapshot;
            $after[$rule['field']] = (string) $computed['to'];
            $conflict = self::campaignConflictFor($productId, $variationId, $startsUtc, $endsUtc);
            if ($conflict === null) {
                $conflict = Operations::conflictForTarget($productId, $variationId, 0, 'campaign');
            }
            if ($conflict !== null) {
                $items[] = self::previewItem($productId, $variationId, $rule['field'], $snapshot, $after, 'conflict', $conflict);
                $conflictMessages[] = $conflict;
                continue;
            }
            $clampNote = !empty($computed['clamped']) ? __('قیمت پس از محاسبه به صفر محدود شد؛ پیش از اعمال بررسی کنید.', 'woo-product-operations') : '';
            $items[] = self::previewItem($productId, $variationId, $rule['field'], $snapshot, $after, 'pending', $clampNote);
        }
        $hasConflicts = $conflictMessages !== [];
        $pendingCount = 0;
        $skippedCount = 0;
        foreach ($items as $item) {
            if ($item['item_status'] === 'pending') {
                $pendingCount++;
            } elseif ($item['item_status'] === 'skipped') {
                $skippedCount++;
            }
        }
        return [
            'ok' => true,
            'name' => $name,
            'description' => $description,
            'rule' => $rule,
            'starts_at_utc' => $startsUtc,
            'ends_at_utc' => $endsUtc,
            'starts_at_local' => Schedule::fromUtc($startsUtc, $timezone),
            'ends_at_local' => Schedule::fromUtc($endsUtc, $timezone),
            'store_timezone' => $timezoneName,
            'items' => $items,
            'skipped_selection' => $expanded['skipped'],
            'has_conflicts' => $hasConflicts,
            'pending_count' => $pendingCount,
            'skipped_count' => $skippedCount,
        ];
    }

    /**
     * Accepts Gregorian (`YYYY-MM-DD HH:MM[:SS]`) or Jalali
     * (`YYYY/MM/DD HH:MM[:SS]`) local date-times, Persian digits included.
     */
    private static function normalizeLocalInput($raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $text = trim(Jalali::normalizeDigits((string) $raw));
        if ($text === '') {
            return null;
        }
        if (Jalali::normalizeLocalText($text) === null) {
            return null;
        }
        return $text;
    }

    /**
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     * @return array<string, mixed>
     */
    private static function previewItem(int $productId, int $variationId, string $field, ?array $before, ?array $after, string $status, string $error): array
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
     * Creates a scheduled campaign from a previewed, still-valid plan.
     *
     * @param array<string, mixed> $preview
     * @return array{ok:bool, id?:int, error?:string}
     */
    public static function createFromPreview(array $preview, int $userId): array
    {
        global $wpdb;
        if (empty($preview['ok']) || empty($preview['items']) || !is_array($preview['items'])) {
            return ['ok' => false, 'error' => __('پیش‌نمایش کمپین معتبر نیست.', 'woo-product-operations')];
        }
        if (!Plugin::asAvailable()) {
            return ['ok' => false, 'error' => __('زمان‌بند Action Scheduler در دسترس نیست؛ کمپین زمان‌بندی نشد.', 'woo-product-operations')];
        }
        if (!empty($preview['has_conflicts']) || !empty($preview['conflicts'])) {
            return ['ok' => false, 'error' => __('در پیش‌نمایش تعارض وجود دارد؛ ابتدا محصولات متعارض را بررسی و پیش‌نمایش را دوباره اجرا کنید.', 'woo-product-operations')];
        }
        $name = sanitize_text_field((string) ($preview['name'] ?? ''));
        $ruleResult = Pricing::normalizeRule($preview['rule'] ?? []);
        if ($name === '' || empty($ruleResult['ok'])) {
            return ['ok' => false, 'error' => __('اطلاعات کمپین معتبر نیست؛ پیش‌نمایش را دوباره اجرا کنید.', 'woo-product-operations')];
        }
        $rule = $ruleResult['rule'];
        $startsUtc = (string) ($preview['starts_at_utc'] ?? '');
        $endsUtc = (string) ($preview['ends_at_utc'] ?? '');
        if (!self::isUtc($startsUtc) || !self::isUtc($endsUtc)) {
            return ['ok' => false, 'error' => __('زمان‌های کمپین معتبر نیستند.', 'woo-product-operations')];
        }
        $now = Plugin::nowUtc();
        if ($endsUtc <= $now) {
            return ['ok' => false, 'error' => __('زمان پایان کمپین گذشته است؛ پیش‌نمایش جدید بگیرید.', 'woo-product-operations')];
        }
        if ($startsUtc < $now) {
            $startsUtc = $now;
        }
        if ($startsUtc >= $endsUtc) {
            return ['ok' => false, 'error' => __('زمان پایان باید بعد از زمان شروع باشد.', 'woo-product-operations')];
        }
        $pendingRows = 0;
        foreach ((array) $preview['items'] as $previewItem) {
            if (is_array($previewItem) && ($previewItem['item_status'] ?? '') === 'pending') {
                $pendingRows++;
            }
        }
        if ($pendingRows === 0) {
            return ['ok' => false, 'error' => __('هیچ مورد قابل اعمالی در پیش‌نمایش کمپین وجود ندارد؛ پیش‌نمایش جدید بگیرید.', 'woo-product-operations')];
        }
        // Re-check conflicts at creation time; prices/ops may have changed since preview.
        foreach ((array) $preview['items'] as $item) {
            if (!is_array($item) || ($item['item_status'] ?? '') === 'skipped') {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            $variationId = (int) ($item['variation_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $conflict = self::campaignConflictFor($productId, $variationId, $startsUtc, $endsUtc);
            if ($conflict === null) {
                $conflict = Operations::conflictForTarget($productId, $variationId, 0, 'campaign');
            }
            if ($conflict !== null) {
                return ['ok' => false, 'error' => sprintf(
                    /* translators: %s: conflict message. */
                    __('از زمان پیش‌نمایش تاکنون تعارض جدیدی ایجاد شده است: %s', 'woo-product-operations'),
                    $conflict
                )];
            }
        }
        $campaigns = Plugin::table('campaigns');
        $campaignItems = Plugin::table('campaign_items');
        $timezoneName = wp_timezone()->getName();
        $inserted = $wpdb->insert(
            $campaigns,
            [
                'name' => mb_substr($name, 0, 190, 'UTF-8'),
                'description' => (string) ($preview['description'] ?? ''),
                'status' => 'scheduled',
                'starts_at_utc' => $startsUtc,
                'ends_at_utc' => $endsUtc,
                'store_timezone' => substr($timezoneName, 0, 100),
                'rule_json' => wp_json_encode(['version' => 1, 'rule' => $rule]),
                'conflict_policy' => 'skip',
                'created_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
                'finished_at' => null,
                'legacy_id' => null,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s']
        );
        if (!$inserted) {
            return ['ok' => false, 'error' => __('ثبت کمپین در پایگاه‌داده ناموفق بود.', 'woo-product-operations')];
        }
        $campaignId = (int) $wpdb->insert_id;
        foreach ((array) $preview['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $variationId = max(0, (int) ($item['variation_id'] ?? 0));
            $status = (string) ($item['item_status'] ?? 'pending');
            if (!in_array($status, ['pending', 'skipped', 'conflict', 'failed'], true)) {
                $status = 'pending';
            }
            if ($status === 'conflict' || $status === 'failed') {
                // Conflicts are rejected above; failed items remain skipped so they never auto-run.
                $status = 'skipped';
            }
            $before = is_array($item['before'] ?? null) ? $item['before'] : null;
            $after = is_array($item['after'] ?? null) ? $item['after'] : null;
            $beforeRegular = $before !== null ? (string) ($before['regular_price'] ?? '') : null;
            $beforeSale = $before !== null ? (string) ($before['sale_price'] ?? '') : null;
            $beforeFrom = $before !== null ? (string) ($before['sale_from'] ?? '') : null;
            $beforeTo = $before !== null ? (string) ($before['sale_to'] ?? '') : null;
            $afterRegular = $after !== null ? (string) ($after['regular_price'] ?? '') : $beforeRegular;
            $afterSale = $after !== null ? (string) ($after['sale_price'] ?? '') : $beforeSale;
            $afterFrom = $after !== null ? (string) ($after['sale_from'] ?? '') : $beforeFrom;
            $afterTo = $after !== null ? (string) ($after['sale_to'] ?? '') : $beforeTo;
            $wpdb->insert(
                $campaignItems,
                [
                    'campaign_id' => $campaignId,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'before_regular' => $beforeRegular,
                    'before_sale' => $beforeSale,
                    'before_sale_from' => $beforeFrom,
                    'before_sale_to' => $beforeTo,
                    'after_regular' => $afterRegular,
                    'after_sale' => $afterSale,
                    'after_sale_from' => $afterFrom,
                    'after_sale_to' => $afterTo,
                    'item_status' => $status,
                    'applied_at' => null,
                    'restored_at' => null,
                    'error' => $item['error'] !== '' ? Operations::cleanError((string) $item['error']) : null,
                    'legacy_id' => null,
                ],
                ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
            );
        }
        self::scheduleActions($campaignId, $startsUtc, $endsUtc);
        Install::ensureRecurringScheduled();
        Events::log(
            'campaign_created',
            sprintf(
                /* translators: 1: campaign name, 2: rule summary, 3: pending count, 4: skipped count. */
                __('کمپین «%1$s» زمان‌بندی شد (%2$s؛ %3$d مورد در انتظار، %4$d مورد ردشده).', 'woo-product-operations'),
                $name,
                Pricing::ruleSummary($rule),
                (int) ($preview['pending_count'] ?? 0),
                (int) ($preview['skipped_count'] ?? 0)
            ),
            [
                'starts_at_utc' => $startsUtc,
                'ends_at_utc' => $endsUtc,
                'store_timezone' => $timezoneName,
            ],
            null,
            $campaignId
        );
        return ['ok' => true, 'id' => $campaignId];
    }

    /**
     * Action Scheduler callback for `wcpm_campaign_start`.
     */
    public static function handleStartAction($campaignId = 0): void
    {
        $id = is_array($campaignId) ? (int) ($campaignId[0] ?? 0) : (int) $campaignId;
        if ($id > 0) {
            self::start($id);
        }
    }

    /**
     * Action Scheduler callback for `wcpm_campaign_end`.
     */
    public static function handleEndAction($campaignId = 0): void
    {
        $id = is_array($campaignId) ? (int) ($campaignId[0] ?? 0) : (int) $campaignId;
        if ($id > 0) {
            self::end($id, false, 0);
        }
    }

    /**
     * Action Scheduler recurring callback `wcpm_campaign_catchup`.
     */
    public static function catchUp(): void
    {
        global $wpdb;
        $campaigns = Plugin::table('campaigns');
        $now = Plugin::nowUtc();
        $dueStarts = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$campaigns} WHERE status = 'scheduled' AND starts_at_utc <= %s ORDER BY starts_at_utc ASC, id ASC LIMIT 20",
            $now
        )) ?: [];
        foreach ($dueStarts as $campaign) {
            $id = (int) $campaign->id;
            if ((string) $campaign->ends_at_utc <= $now) {
                $wpdb->update(
                    $campaigns,
                    ['status' => 'completed', 'finished_at' => $now, 'updated_at' => $now],
                    ['id' => $id, 'status' => 'scheduled'],
                    ['%s', '%s', '%s'],
                    ['%d', '%s']
                );
                self::unscheduleActions($id);
                Events::log('campaign_expired', __('بازه زمانی کمپین بدون اجرا سپری شده بود؛ بدون تغییر قیمت بسته شد.', 'woo-product-operations'), [], null, $id, 'warning');
                continue;
            }
            self::start($id);
        }
        $campaignItems = Plugin::table('campaign_items');
        $dueEnds = $wpdb->get_results($wpdb->prepare(
            "SELECT c.* FROM {$campaigns} c
             WHERE c.ends_at_utc <= %s
               AND (c.status = 'running' OR (c.status = 'needs_review' AND EXISTS (
                    SELECT 1 FROM {$campaignItems} ci WHERE ci.campaign_id = c.id AND ci.item_status = 'applied'
               )))
             ORDER BY c.ends_at_utc ASC, c.id ASC LIMIT 20",
            $now
        )) ?: [];
        foreach ($dueEnds as $campaign) {
            self::end((int) $campaign->id, false, 0);
        }
    }

    /**
     * Starts a scheduled campaign at (or after) its start time.
     *
     * @return array{ok:bool, started?:bool, operation_id?:int, status?:string, error?:string}
     */
    public static function start(int $campaignId): array
    {
        global $wpdb;
        $campaign = self::get($campaignId);
        if (!$campaign) {
            return ['ok' => false, 'error' => __('کمپین پیدا نشد.', 'woo-product-operations')];
        }
        $status = (string) $campaign->status;
        if (in_array($status, self::TERMINAL_STATUSES, true)) {
            return ['ok' => true, 'started' => false, 'status' => $status];
        }
        if ($status !== 'scheduled') {
            return ['ok' => true, 'started' => false, 'status' => $status];
        }
        $now = Plugin::nowUtc();
        if ((string) $campaign->starts_at_utc > gmdate('Y-m-d H:i:s', time() + 60)) {
            return ['ok' => false, 'started' => false, 'status' => 'scheduled', 'error' => __('هنوز زمان شروع کمپین نرسیده است.', 'woo-product-operations')];
        }
        if ((string) $campaign->ends_at_utc <= $now) {
            $wpdb->update(
                Plugin::table('campaigns'),
                ['status' => 'completed', 'finished_at' => $now, 'updated_at' => $now],
                ['id' => $campaignId, 'status' => 'scheduled'],
                ['%s', '%s', '%s'],
                ['%d', '%s']
            );
            self::unscheduleActions($campaignId);
            Events::log('campaign_expired', __('بازه زمانی کمپین بدون اجرا سپری شده بود؛ بدون تغییر قیمت بسته شد.', 'woo-product-operations'), [], null, $campaignId, 'warning');
            return ['ok' => true, 'started' => false, 'status' => 'completed'];
        }
        $rule = self::campaignRule($campaign);
        if ($rule === null) {
            $wpdb->update(Plugin::table('campaigns'), ['status' => 'needs_review', 'updated_at' => $now], ['id' => $campaignId], ['%s', '%s'], ['%d']);
            Events::log('campaign_rule_invalid', __('قاعده قیمت کمپین معتبر نیست؛ کمپین نیازمند بازبینی شد.', 'woo-product-operations'), [], null, $campaignId, 'error');
            return ['ok' => false, 'error' => __('قاعده قیمت کمپین معتبر نیست.', 'woo-product-operations')];
        }
        $items = self::items($campaignId);
        $specs = [];
        foreach ($items as $item) {
            if (in_array((string) $item->item_status, ['applied', 'skipped', 'restored'], true)) {
                continue;
            }
            $field = $rule['field'];
            $beforeSnapshot = [
                'regular_price' => (string) ($item->before_regular ?? ''),
                'sale_price' => (string) ($item->before_sale ?? ''),
                'sale_from' => (string) ($item->before_sale_from ?? ''),
                'sale_to' => (string) ($item->before_sale_to ?? ''),
            ];
            $afterSnapshot = [
                'regular_price' => (string) ($item->after_regular ?? ''),
                'sale_price' => (string) ($item->after_sale ?? ''),
                'sale_from' => (string) ($item->after_sale_from ?? ''),
                'sale_to' => (string) ($item->after_sale_to ?? ''),
            ];
            $specs[] = [
                'product_id' => (int) $item->product_id,
                'variation_id' => (int) $item->variation_id,
                'field' => $field,
                'before' => $beforeSnapshot,
                'after' => $afterSnapshot,
                'item_status' => 'pending',
                'error' => '',
            ];
        }
        if ($specs === []) {
            // All items were skipped at planning time; no price change is needed.
            $wpdb->update(Plugin::table('campaigns'), ['status' => 'running', 'updated_at' => $now], ['id' => $campaignId, 'status' => 'scheduled'], ['%s', '%s'], ['%d', '%s']);
            self::ensureEndScheduled($campaign);
            Events::log('campaign_started', __('کمپین شروع شد؛ موردی برای تغییر قیمت وجود ندارد.', 'woo-product-operations'), [], null, $campaignId);
            return ['ok' => true, 'started' => true, 'status' => 'running'];
        }
        $claimed = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Plugin::table('campaigns') . " SET status = 'running', updated_at = %s WHERE id = %d AND status = 'scheduled'",
            $now,
            $campaignId
        ));
        if (!$claimed) {
            $fresh = self::get($campaignId);
            return ['ok' => true, 'started' => false, 'status' => $fresh ? (string) $fresh->status : ''];
        }
        $result = Operations::createOperation(
            'campaign_apply',
            $specs,
            ['campaign_id' => $campaignId, 'rule' => $rule, 'actor_id' => 0],
            0
        );
        if (empty($result['ok'])) {
            $wpdb->update(Plugin::table('campaigns'), ['status' => 'scheduled', 'updated_at' => Plugin::nowUtc()], ['id' => $campaignId, 'status' => 'running'], ['%s', '%s'], ['%d', '%s']);
            Events::log('campaign_start_failed', (string) ($result['error'] ?? __('شروع کمپین ناموفق بود.', 'woo-product-operations')), [], null, $campaignId, 'error');
            return ['ok' => false, 'started' => false, 'status' => 'scheduled', 'error' => (string) ($result['error'] ?? '')];
        }
        self::ensureEndScheduled(self::get($campaignId));
        Events::log(
            'campaign_started',
            sprintf(
                /* translators: 1: campaign ID, 2: operation ID. */
                __('کمپین #%1$d شروع شد و عملیات اعمال #%2$d ایجاد گردید.', 'woo-product-operations'),
                $campaignId,
                (int) $result['id']
            ),
            ['operation_id' => (int) $result['id']],
            (int) $result['id'],
            $campaignId
        );
        $fresh = self::get($campaignId);
        return [
            'ok' => true,
            'started' => true,
            'operation_id' => (int) $result['id'],
            'status' => $fresh ? (string) $fresh->status : 'running',
        ];
    }

    /**
     * Ends or stops a campaign with conflict-aware price restoration.
     *
     * @return array{ok:bool, ended?:bool, operation_id?:int, status?:string, error?:string}
     */
    public static function end(int $campaignId, bool $manual = false, int $actorId = 0): array
    {
        global $wpdb;
        $campaign = self::get($campaignId);
        if (!$campaign) {
            return ['ok' => false, 'error' => __('کمپین پیدا نشد.', 'woo-product-operations')];
        }
        $status = (string) $campaign->status;
        if (in_array($status, self::TERMINAL_STATUSES, true)) {
            return ['ok' => true, 'ended' => false, 'status' => $status];
        }
        $now = Plugin::nowUtc();
        $campaigns = Plugin::table('campaigns');

        if ($status === 'scheduled') {
            if (!$manual) {
                if ((string) $campaign->ends_at_utc > $now) {
                    return ['ok' => false, 'ended' => false, 'status' => 'scheduled', 'error' => __('هنوز زمان پایان کمپین نرسیده است.', 'woo-product-operations')];
                }
                self::unscheduleActions($campaignId);
                $wpdb->update(
                    $campaigns,
                    ['status' => 'completed', 'finished_at' => $now, 'updated_at' => $now],
                    ['id' => $campaignId, 'status' => 'scheduled'],
                    ['%s', '%s', '%s'],
                    ['%d', '%s']
                );
                Events::log('campaign_expired', __('بازه زمانی کمپین بدون اجرا سپری شده بود؛ بدون تغییر قیمت بسته شد.', 'woo-product-operations'), [], null, $campaignId, 'warning');
                return ['ok' => true, 'ended' => true, 'status' => 'completed'];
            }
            self::unscheduleActions($campaignId);
            $wpdb->update(
                $campaigns,
                ['status' => 'canceled', 'finished_at' => $now, 'updated_at' => $now],
                ['id' => $campaignId, 'status' => 'scheduled'],
                ['%s', '%s', '%s'],
                ['%d', '%s']
            );
            Events::log('campaign_canceled', __('کمپین زمان‌بندی‌شده پیش از شروع متوقف/لغو شد.', 'woo-product-operations'), [], null, $campaignId);
            return ['ok' => true, 'ended' => true, 'status' => 'canceled'];
        }

        if (self::hasActiveOperation('campaign_apply', $campaignId)) {
            return ['ok' => false, 'ended' => false, 'status' => $status, 'error' => __('عملیات اعمال کمپین هنوز در حال اجراست؛ برای توقف/پایان، چند لحظه بعد دوباره تلاش کنید.', 'woo-product-operations')];
        }
        if (self::hasActiveOperation('campaign_end', $campaignId)) {
            return ['ok' => true, 'ended' => false, 'status' => $status];
        }
        $rule = self::campaignRule($campaign);
        if ($rule === null) {
            $rule = ['field' => 'regular_price', 'mode' => 'set', 'amount' => 0.0];
        }
        $items = self::items($campaignId);
        $specs = [];
        $hasUnresolved = false;
        foreach ($items as $item) {
            if (in_array((string) $item->item_status, ['conflict', 'failed', 'needs_review'], true)) {
                $hasUnresolved = true;
            }
            if ((string) $item->item_status !== 'applied') {
                continue;
            }
            $afterSnapshot = [
                'regular_price' => (string) ($item->after_regular ?? ''),
                'sale_price' => (string) ($item->after_sale ?? ''),
                'sale_from' => (string) ($item->after_sale_from ?? ''),
                'sale_to' => (string) ($item->after_sale_to ?? ''),
            ];
            $beforeSnapshot = [
                'regular_price' => (string) ($item->before_regular ?? ''),
                'sale_price' => (string) ($item->before_sale ?? ''),
                'sale_from' => (string) ($item->before_sale_from ?? ''),
                'sale_to' => (string) ($item->before_sale_to ?? ''),
            ];
            $restoreSnapshot = $afterSnapshot;
            $restoreSnapshot[$rule['field']] = (string) ($beforeSnapshot[$rule['field']] ?? '');
            $specs[] = [
                'product_id' => (int) $item->product_id,
                'variation_id' => (int) $item->variation_id,
                'field' => $rule['field'],
                'before' => $afterSnapshot,
                'after' => $restoreSnapshot,
                'item_status' => 'pending',
                'error' => '',
            ];
        }
        $previousStatus = $status;
        if ($specs === []) {
            if ($manual && in_array($previousStatus, ['needs_review', 'paused'], true)) {
                // Explicit manual stop/acknowledgement closes a campaign that has no applied prices to restore.
                $finalStatus = 'canceled';
            } elseif ($previousStatus === 'needs_review' || $hasUnresolved) {
                $finalStatus = 'needs_review';
            } else {
                $finalStatus = 'completed';
            }
            $wpdb->update(
                $campaigns,
                ['status' => $finalStatus, 'finished_at' => $now, 'updated_at' => $now],
                ['id' => $campaignId],
                ['%s', '%s', '%s'],
                ['%d']
            );
            self::unscheduleActions($campaignId);
            Events::log('campaign_ended', __('کمپین پایان یافت؛ مورد اعمال‌شده‌ای برای بازگردانی وجود نداشت.', 'woo-product-operations'), [], null, $campaignId, $finalStatus === 'needs_review' ? 'warning' : 'info');
            return ['ok' => true, 'ended' => true, 'status' => $finalStatus];
        }
        // Mark paused while the end operation is queued so it cannot auto-start or duplicate.
        $wpdb->update(
            $campaigns,
            ['status' => 'paused', 'updated_at' => $now],
            ['id' => $campaignId],
            ['%s', '%s'],
            ['%d']
        );
        self::unscheduleActions($campaignId);
        $result = Operations::createOperation(
            'campaign_end',
            $specs,
            ['campaign_id' => $campaignId, 'rule' => $rule, 'actor_id' => $manual ? $actorId : 0],
            $manual ? $actorId : 0
        );
        if (empty($result['ok'])) {
            $wpdb->update(
                $campaigns,
                ['status' => $previousStatus, 'updated_at' => Plugin::nowUtc()],
                ['id' => $campaignId],
                ['%s', '%s'],
                ['%d']
            );
            return ['ok' => false, 'ended' => false, 'status' => $previousStatus, 'error' => (string) ($result['error'] ?? '')];
        }
        Events::log(
            $manual ? 'campaign_stopped' : 'campaign_ending',
            sprintf(
                /* translators: 1: campaign ID, 2: operation ID. */
                __('عملیات پایان/بازگردانی کمپین #%1$d ایجاد شد (عملیات #%2$d).', 'woo-product-operations'),
                $campaignId,
                (int) $result['id']
            ),
            ['operation_id' => (int) $result['id'], 'manual' => $manual],
            (int) $result['id'],
            $campaignId
        );
        $fresh = self::get($campaignId);
        return [
            'ok' => true,
            'ended' => true,
            'operation_id' => (int) $result['id'],
            'status' => $fresh ? (string) $fresh->status : 'paused',
        ];
    }

    /**
     * Called by the operation engine when a campaign operation finishes.
     */
    public static function onOperationFinished(string $type, int $campaignId, int $operationId): void
    {
        global $wpdb;
        $campaign = self::get($campaignId);
        if (!$campaign) {
            return;
        }
        $items = self::items($campaignId);
        $conflicts = 0;
        $failures = 0;
        foreach ($items as $item) {
            if ((string) $item->item_status === 'conflict') {
                $conflicts++;
            } elseif ((string) $item->item_status === 'failed') {
                $failures++;
            }
        }
        $now = Plugin::nowUtc();
        $campaigns = Plugin::table('campaigns');
        $current = (string) $campaign->status;
        if ($type === 'campaign_apply') {
            if ($conflicts > 0 || $failures > 0) {
                $wpdb->update(
                    $campaigns,
                    ['status' => 'needs_review', 'updated_at' => $now],
                    ['id' => $campaignId],
                    ['%s', '%s'],
                    ['%d']
                );
                Events::log(
                    'campaign_needs_review',
                    sprintf(
                        /* translators: 1: campaign ID, 2: conflict count, 3: failure count. */
                        __('کمپین #%1$d به دلیل %2$d تعارض و %3$d خطا نیازمند بازبینی است؛ قیمت‌های متعارض بازنویسی نشدند.', 'woo-product-operations'),
                        $campaignId,
                        $conflicts,
                        $failures
                    ),
                    ['operation_id' => $operationId, 'conflicts' => $conflicts, 'failures' => $failures],
                    $operationId,
                    $campaignId,
                    'warning'
                );
            }
            return;
        }
        if ($type === 'campaign_end') {
            $final = ($conflicts > 0 || $failures > 0) ? 'needs_review' : 'completed';
            $wpdb->update(
                $campaigns,
                ['status' => $final, 'finished_at' => $now, 'updated_at' => $now],
                ['id' => $campaignId],
                ['%s', '%s', '%s'],
                ['%d']
            );
            Events::log(
                $final === 'needs_review' ? 'campaign_end_needs_review' : 'campaign_completed',
                sprintf(
                    /* translators: 1: campaign ID, 2: conflict count, 3: failure count. */
                    __('کمپین #%1$d پایان یافت (%2$d تعارض، %3$d خطا).', 'woo-product-operations'),
                    $campaignId,
                    $conflicts,
                    $failures
                ),
                ['operation_id' => $operationId, 'conflicts' => $conflicts, 'failures' => $failures],
                $operationId,
                $campaignId,
                $final === 'needs_review' ? 'warning' : 'info'
            );
        }
    }

    public static function scheduleActions(int $campaignId, string $startsUtc, string $endsUtc): void
    {
        if (!Plugin::asAvailable()) {
            return;
        }
        $now = time();
        as_schedule_single_action(max($now, Schedule::timestampUtc($startsUtc)), 'wcpm_campaign_start', [$campaignId], 'wcpm');
        as_schedule_single_action(max($now, Schedule::timestampUtc($endsUtc)), 'wcpm_campaign_end', [$campaignId], 'wcpm');
    }

    public static function ensureEndScheduled(?object $campaign): void
    {
        if (!$campaign || !Plugin::asAvailable()) {
            return;
        }
        $id = (int) $campaign->id;
        if (as_has_scheduled_action('wcpm_campaign_end', [$id], 'wcpm')) {
            return;
        }
        as_schedule_single_action(max(time(), Schedule::timestampUtc((string) $campaign->ends_at_utc)), 'wcpm_campaign_end', [$id], 'wcpm');
    }

    public static function unscheduleActions(int $campaignId): void
    {
        if (!function_exists('as_unschedule_all_actions')) {
            return;
        }
        as_unschedule_all_actions('wcpm_campaign_start', [$campaignId], 'wcpm');
        as_unschedule_all_actions('wcpm_campaign_end', [$campaignId], 'wcpm');
    }

    public static function hasActiveOperation(string $type, int $campaignId): bool
    {
        global $wpdb;
        $table = Plugin::table('operations');
        $like1 = '%"campaign_id":' . $campaignId . ',%';
        $like2 = '%"campaign_id":' . $campaignId . '}%';
        $found = (int) ($wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE type = %s AND status IN ('pending','running') AND (params_json LIKE %s OR params_json LIKE %s)",
            $type,
            $like1,
            $like2
        )) ?: 0);
        return $found > 0;
    }

    public static function campaignConflictFor(int $productId, int $variationId, string $startsUtc, string $endsUtc, int $excludeCampaignId = 0): ?string
    {
        global $wpdb;
        $items = Plugin::table('campaign_items');
        $campaigns = Plugin::table('campaigns');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT c.id, c.status, c.starts_at_utc, c.ends_at_utc, c.name
             FROM {$items} ci INNER JOIN {$campaigns} c ON c.id = ci.campaign_id
             WHERE ci.product_id = %d AND ci.variation_id = %d AND c.id <> %d
               AND c.status IN ('scheduled','running','paused','needs_review')
               AND (c.status IN ('running','paused','needs_review')
                    OR (c.starts_at_utc < %s AND %s < c.ends_at_utc))
             ORDER BY c.id DESC LIMIT 1",
            $productId,
            $variationId,
            $excludeCampaignId,
            $endsUtc,
            $startsUtc
        ));
        if (!$row) {
            return null;
        }
        return sprintf(
            /* translators: 1: campaign ID, 2: campaign name. */
            __('این محصول در کمپین #%1$d («%2$s») عضو است و کمپین‌ها نمی‌توانند روی یک محصول انباشته شوند.', 'woo-product-operations'),
            (int) $row->id,
            (string) $row->name
        );
    }

    /**
     * @return array{field:string, mode:string, amount:float}|null
     */
    public static function campaignRule(object $campaign): ?array
    {
        $decoded = json_decode((string) $campaign->rule_json, true);
        $rule = is_array($decoded) && isset($decoded['rule']) && is_array($decoded['rule']) ? $decoded['rule'] : (is_array($decoded) ? $decoded : []);
        $result = Pricing::normalizeRule($rule);
        return !empty($result['ok']) ? $result['rule'] : null;
    }

    public static function get(int $id): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('campaigns') . ' WHERE id = %d', $id));
        return $row ?: null;
    }

    /**
     * @return array<int, object>
     */
    public static function items(int $campaignId): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('campaign_items') . ' WHERE campaign_id = %d ORDER BY id ASC',
            $campaignId
        )) ?: [];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items:array<int, object>, total:int, pages:int, page:int}
     */
    public static function query(array $filters = [], int $page = 1, int $perPage = 30): array
    {
        global $wpdb;
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $table = Plugin::table('campaigns');
        $where = [];
        $values = [];
        $status = isset($filters['status']) && is_scalar($filters['status']) ? (string) $filters['status'] : '';
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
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
     * @return array{total:int, scheduled:int, running:int, needs_review:int}
     */
    public static function dashboardCounts(): array
    {
        global $wpdb;
        $table = Plugin::table('campaigns');
        return [
            'total' => (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table}") ?: 0),
            'scheduled' => (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'scheduled'") ?: 0),
            'running' => (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'running'") ?: 0),
            'needs_review' => (int) ($wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'needs_review'") ?: 0),
        ];
    }

    public static function statusLabel(string $status): string
    {
        $map = [
            'scheduled' => __('زمان‌بندی‌شده', 'woo-product-operations'),
            'running' => __('در حال اجرا', 'woo-product-operations'),
            'paused' => __('در حال پایان/متوقف', 'woo-product-operations'),
            'completed' => __('تکمیل‌شده', 'woo-product-operations'),
            'canceled' => __('لغوشده', 'woo-product-operations'),
            'needs_review' => __('نیازمند بازبینی', 'woo-product-operations'),
            'failed' => __('ناموفق', 'woo-product-operations'),
        ];
        return $map[$status] ?? $status;
    }

    public static function itemStatusLabel(string $status): string
    {
        $map = [
            'pending' => __('در انتظار', 'woo-product-operations'),
            'applied' => __('اعمال‌شده', 'woo-product-operations'),
            'skipped' => __('ردشده', 'woo-product-operations'),
            'conflict' => __('تعارض', 'woo-product-operations'),
            'failed' => __('ناموفق', 'woo-product-operations'),
            'restored' => __('بازگردانده‌شده', 'woo-product-operations'),
            'needs_review' => __('نیازمند بازبینی', 'woo-product-operations'),
        ];
        return $map[$status] ?? $status;
    }

    private static function isUtc(string $value): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d H:i:s') === $value;
    }
}
