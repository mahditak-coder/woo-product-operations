<?php
/**
 * Price history admin page: filters/search, secure CSV export, previewed
 * restore with conflict detection and tokenized apply.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_History
{
    public const RESTORE_PREFIX = 'wcpm_restore_preview_';
    private const PREVIEW_TTL = 300;
    private const EXPORT_CAP = 10000;

    public static function registerHooks(): void
    {
        add_action('admin_post_wcpm_restore_preview', [self::class, 'handleRestorePreview']);
        add_action('admin_post_wcpm_restore_apply', [self::class, 'handleRestoreApply']);
        add_action('admin_post_wcpm_export_history', [self::class, 'handleExport']);
    }

    public static function handleRestorePreview(): void
    {
        Admin::guardPost(Admin::CAP_RESTORE, 'wcpm_restore_preview');
        $rawIds = [];
        $list = isset($_POST['history_ids']) && is_array($_POST['history_ids']) ? $_POST['history_ids'] : [];
        foreach (array_slice($list, 0, 200) as $raw) {
            if (is_scalar($raw)) {
                $rawIds[] = trim((string) wp_unslash((string) $raw));
            }
        }
        $plan = Operations::buildRestorePlan($rawIds);
        if (empty($plan['ok'])) {
            Admin::flash('error', (string) ($plan['error'] ?? __('ساخت پیش‌نمایش بازگردانی ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm-history');
        }
        $counts = self::planCounts($plan);
        set_transient(self::RESTORE_PREFIX . get_current_user_id(), [
            'token' => wp_generate_password(32, false, false),
            'plan' => $plan,
            'created_at' => time(),
        ], self::PREVIEW_TTL);
        $message = sprintf(
            /* translators: 1: pending count, 2: conflict count, 3: skipped count, 4: failed count. */
            __('پیش‌نمایش بازگردانی آماده شد: %1$d مورد قابل اعمال، %2$d تعارض (بازنویسی نمی‌شود)، %3$d ردشده، %4$d ناموفق. پیش از تأیید، مقادیر را بررسی کنید.', 'woo-product-operations'),
            $counts['pending'],
            $counts['conflict'],
            $counts['skipped'],
            $counts['failed']
        );
        Admin::flash(($counts['conflict'] > 0 || $counts['failed'] > 0) ? 'warning' : ($counts['pending'] > 0 ? 'success' : 'warning'), $message);
        Admin::redirect('wcpm-history', ['restore' => '1']);
    }

    public static function handleRestoreApply(): void
    {
        Admin::guardPost(Admin::CAP_RESTORE, 'wcpm_restore_apply');
        $key = self::RESTORE_PREFIX . get_current_user_id();
        $stored = get_transient($key);
        $token = Admin::scalarInput($_POST, 'preview_token');
        if (!is_array($stored) || !isset($stored['plan']) || !is_array($stored['plan']) || empty($stored['token'])) {
            Admin::flash('error', __('پیش‌نمایش بازگردانی معتبر یا منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-product-operations'));
            Admin::redirect('wcpm-history');
        }
        if ($token === '' || !hash_equals((string) $stored['token'], $token)) {
            Admin::flash('error', __('توکن پیش‌نمایش بازگردانی معتبر نیست.', 'woo-product-operations'));
            Admin::redirect('wcpm-history');
        }
        if ((time() - (int) ($stored['created_at'] ?? 0)) > self::PREVIEW_TTL) {
            delete_transient($key);
            Admin::flash('error', __('پیش‌نمایش بازگردانی منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-product-operations'));
            Admin::redirect('wcpm-history');
        }
        $counts = self::planCounts($stored['plan']);
        if ($counts['pending'] === 0) {
            delete_transient($key);
            Admin::flash('error', __('هیچ مورد قابل اعمالی در پیش‌نمایش بازگردانی وجود ندارد؛ عملیاتی ایجاد نشد.', 'woo-product-operations'));
            Admin::redirect('wcpm-history');
        }
        $result = Operations::createFromRestorePlan($stored['plan'], get_current_user_id());
        delete_transient($key);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ایجاد عملیات بازگردانی ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm-history');
        }
        $operationId = (int) ($result['id'] ?? 0);
        Admin::flash('success', sprintf(
            /* translators: 1: operation ID, 2: pending count, 3: terminal count. */
            __('عملیات بازگردانی #%1$d ایجاد شد و در پس‌زمینه اجرا می‌شود (%2$d مورد در انتظار، %3$d مورد تعارض/ردشده/ناموفق بدون اعمال). موارد متعارض هرگز قیمت‌های جدید را بازنویسی نمی‌کنند.', 'woo-product-operations'),
            $operationId,
            $counts['pending'],
            $counts['conflict'] + $counts['skipped'] + $counts['failed']
        ));
        Admin::redirect('wcpm-reports', ['operation_id' => $operationId]);
    }

    public static function handleExport(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcpm_export_history');
        $filters = self::filtersFromRequest($_POST);
        $export = History::exportData($filters, self::EXPORT_CAP);
        $csv = Csv::build($export['headers'], $export['rows']);
        Events::log('history_exported', sprintf(
            /* translators: %d: exported row count. */
            __('خروجی CSV امن تاریخچه قیمت با %d ردیف تولید شد.', 'woo-product-operations'),
            count($export['rows'])
        ), ['rows' => count($export['rows']), 'truncated' => !empty($export['truncated'])]);
        $filename = 'wcpm-price-history-' . gmdate('Ymd-His') . '.csv';
        self::sendCsv($filename, $csv);
    }

    /**
     * Exposed for tests: builds the CSV body for the current filters.
     *
     * @param array<string, mixed> $filters
     */
    public static function buildExport(array $filters): string
    {
        $export = History::exportData($filters, self::EXPORT_CAP);
        return Csv::build($export['headers'], $export['rows']);
    }

    /**
     * @param array<string, mixed> $plan
     * @return array{pending:int, conflict:int, skipped:int, failed:int}
     */
    private static function planCounts(array $plan): array
    {
        $counts = ['pending' => 0, 'conflict' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ((array) ($plan['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $status = (string) ($item['item_status'] ?? '');
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
        }
        return $counts;
    }

    /**
     * Sanitized raw filter values suitable for echoing back into form inputs.
     *
     * @param array<string, mixed> $source
     * @return array<string, string>
     */
    public static function rawFilters(array $source): array
    {
        $out = [
            'search' => '',
            'product_id' => '',
            'field' => '',
            'source' => '',
            'actor_id' => '',
            'operation_id' => '',
            'campaign_id' => '',
            'date_from' => '',
            'date_to' => '',
        ];
        $search = trim(sanitize_text_field(Admin::scalarInput($source, 'search')));
        if ($search !== '') {
            $out['search'] = mb_substr($search, 0, 100, 'UTF-8');
        }
        $productId = max(0, (int) Admin::scalarInput($source, 'product_id', '0'));
        if ($productId > 0) {
            $out['product_id'] = (string) $productId;
        }
        $field = sanitize_key(Admin::scalarInput($source, 'field'));
        if (in_array($field, History::FIELDS, true)) {
            $out['field'] = $field;
        }
        $origin = sanitize_key(Admin::scalarInput($source, 'source'));
        if (in_array($origin, History::SOURCES, true)) {
            $out['source'] = $origin;
        }
        $actor = trim(Admin::scalarInput($source, 'actor_id'));
        if ($actor !== '' && preg_match('/^\d+$/', $actor)) {
            $out['actor_id'] = (string) (int) $actor;
        }
        $operationId = max(0, (int) Admin::scalarInput($source, 'operation_id', '0'));
        if ($operationId > 0) {
            $out['operation_id'] = (string) $operationId;
        }
        $campaignId = max(0, (int) Admin::scalarInput($source, 'campaign_id', '0'));
        if ($campaignId > 0) {
            $out['campaign_id'] = (string) $campaignId;
        }
        foreach (['date_from', 'date_to'] as $key) {
            $date = trim(Admin::scalarInput($source, $key));
            if (self::isStoreDate($date)) {
                $out[$key] = $date;
            }
        }
        return $out;
    }

    /**
     * Converts raw store-local filter values into query filters (UTC dates).
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public static function filtersFromRequest(array $source): array
    {
        $raw = self::rawFilters($source);
        $filters = [];
        if ($raw['search'] !== '') {
            $filters['search'] = $raw['search'];
        }
        if ($raw['product_id'] !== '') {
            $filters['product_id'] = (int) $raw['product_id'];
        }
        if ($raw['field'] !== '') {
            $filters['field'] = $raw['field'];
        }
        if ($raw['source'] !== '') {
            $filters['source'] = $raw['source'];
        }
        if ($raw['actor_id'] !== '') {
            $filters['actor_id'] = (int) $raw['actor_id'];
        }
        if ($raw['operation_id'] !== '') {
            $filters['operation_id'] = (int) $raw['operation_id'];
        }
        if ($raw['campaign_id'] !== '') {
            $filters['campaign_id'] = (int) $raw['campaign_id'];
        }
        $timezone = wp_timezone();
        $fromDate = $raw['date_from'] !== '' ? Jalali::normalizeDateInput($raw['date_from']) : null;
        if ($fromDate !== null) {
            $utc = Schedule::toUtc($fromDate . ' 00:00:00', $timezone);
            if ($utc !== null) {
                $filters['date_from'] = $utc;
            }
        }
        $toDate = $raw['date_to'] !== '' ? Jalali::normalizeDateInput($raw['date_to']) : null;
        if ($toDate !== null) {
            $utc = Schedule::toUtc($toDate . ' 23:59:59', $timezone);
            if ($utc !== null) {
                $filters['date_to'] = $utc;
            }
        }
        return $filters;
    }

    /**
     * A store date is valid when it parses as Gregorian `Y-m-d` or Jalali
     * `YYYY/MM/DD` (Persian digits accepted).
     */
    private static function isStoreDate(string $value): bool
    {
        return Jalali::normalizeDateInput($value) !== null;
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PRICING);
        $raw = self::rawFilters($_GET);
        $filters = self::filtersFromRequest($_GET);
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $canRestore = current_user_can(Admin::CAP_RESTORE);
        $result = History::query($filters, $paged, 50);

        echo '<div class="wrap wcpm-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('تاریخچه قیمت', 'woo-product-operations'),
            __('هر تغییر قیمت با مقدار قبل/بعد، زمان دقیق UTC، عامل، منبع و شناسه عملیات/کمپین ثبت می‌شود. بازگردانی فقط با پیش‌نمایش و تأیید انجام می‌شود و اگر قیمت فعلی با مقدار ثبت‌شده تاریخچه متفاوت باشد، به‌عنوان تعارض رد می‌شود و تغییرات جدید هرگز بازنویسی نمی‌شوند.', 'woo-product-operations')
        );

        $restoreKey = self::RESTORE_PREFIX . get_current_user_id();
        $stored = get_transient($restoreKey);
        if (is_array($stored) && (time() - (int) ($stored['created_at'] ?? 0)) > self::PREVIEW_TTL) {
            delete_transient($restoreKey);
            $stored = null;
        }
        if ($stored !== null && $canRestore && isset($stored['plan']) && is_array($stored['plan'])) {
            self::renderRestorePreview($stored);
        }

        echo '<section class="wcpm-panel"><h2>' . esc_html__('فیلتر و جست‌وجو', 'woo-product-operations') . '</h2>';
        echo '<form method="get" class="wcpm-filter-form"><input type="hidden" name="page" value="wcpm-history">';
        echo '<label for="wcpm-hist-search">' . esc_html__('جست‌وجو (نام/شناسه محصول)', 'woo-product-operations') . '</label> ';
        echo '<input type="search" id="wcpm-hist-search" name="search" value="' . esc_attr($raw['search']) . '"> ';
        echo '<label for="wcpm-hist-product">' . esc_html__('شناسه محصول', 'woo-product-operations') . '</label> ';
        echo '<input type="number" min="0" id="wcpm-hist-product" name="product_id" value="' . esc_attr($raw['product_id']) . '" class="small-text" dir="ltr"> ';
        echo '<label for="wcpm-hist-field">' . esc_html__('فیلد', 'woo-product-operations') . '</label> ';
        echo '<select id="wcpm-hist-field" name="field"><option value="">' . esc_html__('همه فیلدها', 'woo-product-operations') . '</option>';
        foreach (History::FIELDS as $fieldOption) {
            echo '<option value="' . esc_attr($fieldOption) . '"' . selected($raw['field'], $fieldOption, false) . '>' . esc_html(Pricing::fieldLabel($fieldOption)) . '</option>';
        }
        echo '</select> ';
        echo '<label for="wcpm-hist-source">' . esc_html__('منبع', 'woo-product-operations') . '</label> ';
        echo '<select id="wcpm-hist-source" name="source"><option value="">' . esc_html__('همه منابع', 'woo-product-operations') . '</option>';
        foreach (History::SOURCES as $sourceOption) {
            echo '<option value="' . esc_attr($sourceOption) . '"' . selected($raw['source'], $sourceOption, false) . '>' . esc_html(History::sourceLabel($sourceOption)) . '</option>';
        }
        echo '</select> ';
        echo '<label for="wcpm-hist-actor">' . esc_html__('شناسه عامل (۰ = سیستم)', 'woo-product-operations') . '</label> ';
        echo '<input type="number" min="0" id="wcpm-hist-actor" name="actor_id" value="' . esc_attr($raw['actor_id']) . '" class="small-text" dir="ltr"> ';
        echo '<label for="wcpm-hist-op">' . esc_html__('شناسه عملیات', 'woo-product-operations') . '</label> ';
        echo '<input type="number" min="0" id="wcpm-hist-op" name="operation_id" value="' . esc_attr($raw['operation_id']) . '" class="small-text" dir="ltr"> ';
        echo '<label for="wcpm-hist-camp">' . esc_html__('شناسه کمپین', 'woo-product-operations') . '</label> ';
        echo '<input type="number" min="0" id="wcpm-hist-camp" name="campaign_id" value="' . esc_attr($raw['campaign_id']) . '" class="small-text" dir="ltr"> ';
        echo '<label for="wcpm-hist-from">' . esc_html__('از تاریخ (شمسی ۱۴۰۵/۱۰/۰۶ یا میلادی 2026-12-27)', 'woo-product-operations') . '</label> ';
        echo '<input type="text" id="wcpm-hist-from" name="date_from" value="' . esc_attr($raw['date_from']) . '" placeholder="1405/10/06" dir="ltr"> ';
        echo '<label for="wcpm-hist-to">' . esc_html__('تا تاریخ (شمسی یا میلادی)', 'woo-product-operations') . '</label> ';
        echo '<input type="text" id="wcpm-hist-to" name="date_to" value="' . esc_attr($raw['date_to']) . '" placeholder="1405/10/08" dir="ltr"> ';
        submit_button(__('اعمال فیلتر', 'woo-product-operations'), 'secondary', '', false);
        echo ' <a class="button-link" href="' . esc_url(admin_url('admin.php?page=wcpm-history')) . '">' . esc_html__('حذف فیلترها', 'woo-product-operations') . '</a>';
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-inline-form">';
        echo '<input type="hidden" name="action" value="wcpm_export_history">';
        Admin::nonceField('wcpm_export_history');
        foreach ($raw as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        echo '<button class="button" type="submit">' . esc_html__('خروجی CSV امن با فیلترهای فعلی (حداکثر ۱۰٬۰۰۰ ردیف)', 'woo-product-operations') . '</button> ';
        echo '<span class="wcpm-muted">' . esc_html__('سلول‌های آغازشده با = + - @ یا کاراکترهای کنترلی خنثی می‌شوند.', 'woo-product-operations') . '</span>';
        echo '</form></section>';

        echo '<section class="wcpm-panel"><h2>' . esc_html__('ردیف‌های تاریخچه', 'woo-product-operations') . '</h2>';
        echo '<p class="wcpm-meta">' . esc_html(Admin::faDigits(sprintf(
            /* translators: %d: total number of matching history rows. */
            __('%d ردیف مطابق فیلتر پیدا شد.', 'woo-product-operations'),
            (int) $result['total']
        ))) . '</p>';
        if ($canRestore) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="wcpm_restore_preview">';
            Admin::nonceField('wcpm_restore_preview');
        }
        $cols = $canRestore ? 10 : 9;
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        if ($canRestore) {
            echo '<th class="check-column"><input type="checkbox" data-wcpm-check-all aria-label="' . esc_attr__('انتخاب همه', 'woo-product-operations') . '"></th>';
        }
        echo '<th>#</th><th>' . esc_html__('زمان (فروشگاه / UTC)', 'woo-product-operations') . '</th><th>' . esc_html__('محصول / تنوع', 'woo-product-operations') . '</th><th>' . esc_html__('فیلد', 'woo-product-operations') . '</th><th>' . esc_html__('قبل', 'woo-product-operations') . '</th><th>' . esc_html__('بعد', 'woo-product-operations') . '</th><th>' . esc_html__('منبع', 'woo-product-operations') . '</th><th>' . esc_html__('عامل', 'woo-product-operations') . '</th><th>' . esc_html__('مرجع', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        if (($result['items'] ?? []) === []) {
            echo '<tr><td colspan="' . esc_attr((string) $cols) . '" class="wcpm-muted">' . esc_html__('ردیف تاریخچه‌ای با این فیلتر پیدا نشد.', 'woo-product-operations') . '</td></tr>';
        }
        foreach (($result['items'] ?? []) as $row) {
            $id = (int) $row->id;
            $productId = (int) $row->product_id;
            $variationId = (int) $row->variation_id;
            $refs = [];
            if ((int) ($row->operation_id ?? 0) > 0) {
                $refs[] = __('عملیات', 'woo-product-operations') . ' #' . (int) $row->operation_id;
            }
            if ((int) ($row->campaign_id ?? 0) > 0) {
                $refs[] = __('کمپین', 'woo-product-operations') . ' #' . (int) $row->campaign_id;
            }
            if ((int) ($row->restore_of_id ?? 0) > 0) {
                $refs[] = __('بازگردانی از', 'woo-product-operations') . ' #' . (int) $row->restore_of_id;
            }
            if ((string) ($row->legacy_id ?? '') !== '') {
                $refs[] = __('قدیمی:', 'woo-product-operations') . ' ' . (string) $row->legacy_id;
            }
            $oldValue = (string) ($row->old_value ?? '');
            $newValue = (string) ($row->new_value ?? '');
            echo '<tr>';
            if ($canRestore) {
                echo '<th scope="row" class="check-column"><input type="checkbox" name="history_ids[]" data-wcpm-row-check value="' . esc_attr((string) $id) . '" aria-label="' . esc_attr(sprintf(/* translators: %d: history row ID. */ __('انتخاب ردیف #%d', 'woo-product-operations'), $id)) . '"></th>';
            }
            echo '<td>' . esc_html((string) $id) . '</td>';
            $jalaliChanged = Jalali::formatUtc((string) $row->changed_at);
            echo '<td><span dir="ltr">' . esc_html(Schedule::formatForStore((string) $row->changed_at)) . '</span><br><small>' . esc_html__('شمسی:', 'woo-product-operations') . ' <span dir="ltr">' . esc_html(Admin::faDigits($jalaliChanged)) . '</span><br><span dir="ltr">' . esc_html((string) $row->changed_at) . '</span></small></td>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . esc_html(History::fieldLabel((string) $row->field)) . '</td>';
            echo '<td dir="ltr">' . esc_html($oldValue !== '' ? $oldValue : '—') . '</td>';
            echo '<td dir="ltr"><strong>' . esc_html($newValue !== '' ? $newValue : '—') . '</strong></td>';
            echo '<td>' . esc_html(History::sourceLabel((string) $row->source)) . '</td>';
            echo '<td>' . esc_html(History::actorLabel((int) $row->actor_id)) . '</td>';
            echo '<td><small>' . esc_html($refs !== [] ? implode(' · ', $refs) : '—') . '</small></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if ($canRestore) {
            echo '<p><button class="button button-primary" type="submit">' . esc_html__('ساخت پیش‌نمایش بازگردانی موارد انتخاب‌شده', 'woo-product-operations') . '</button> ';
            echo '<span class="wcpm-muted">' . esc_html__('حداکثر ۱۰۰ ردیف؛ برای هر محصول/فیلد فقط یک ردیف؛ در صورت تغییر قیمت فعلی نسبت به تاریخچه، مورد تعارض ثبت و بازنویسی نمی‌شود.', 'woo-product-operations') . '</span></p>';
            echo '</form>';
        } else {
            echo '<p class="wcpm-muted">' . esc_html__('بازگردانی تاریخچه فقط برای کاربر دارای قابلیت اختصاصی بازگردانی قیمت (Administrator) فعال است؛ مشاهده، فیلتر و خروجی CSV برای شما در دسترس است.', 'woo-product-operations') . '</p>';
        }
        $pageArgs = array_merge(['page' => 'wcpm-history'], array_filter($raw, static fn (string $value): bool => $value !== ''));
        Admin::renderPagination((int) $result['page'], (int) $result['pages'], (int) $result['total'], $pageArgs);
        echo '</section></div>';
    }

    /**
     * @param array<string, mixed> $stored
     */
    private static function renderRestorePreview(array $stored): void
    {
        $plan = $stored['plan'];
        $items = is_array($plan['items'] ?? null) ? $plan['items'] : [];
        $notes = is_array($plan['notes'] ?? null) ? $plan['notes'] : [];
        $counts = self::planCounts($plan);
        echo '<section class="wcpm-panel wcpm-preview" id="wcpm-restore-preview"><h2>' . esc_html__('پیش‌نمایش بازگردانی امن', 'woo-product-operations') . '</h2>';
        echo '<p class="wcpm-meta">' . esc_html(sprintf(
            /* translators: 1: pending count, 2: conflict count, 3: skipped count, 4: failed count. */
            __('قابل اعمال: %1$d · تعارض: %2$d · ردشده: %3$d · ناموفق: %4$d', 'woo-product-operations'),
            $counts['pending'],
            $counts['conflict'],
            $counts['skipped'],
            $counts['failed']
        )) . '</p>';
        if ($notes !== []) {
            echo '<p class="wcpm-warning">' . esc_html(implode(' | ', array_slice(array_map('strval', $notes), 0, 20))) . '</p>';
        }
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-product-operations') . '</th><th>' . esc_html__('فیلد', 'woo-product-operations') . '</th><th>' . esc_html__('مقدار ثبت‌شده/فعلی', 'woo-product-operations') . '</th><th>' . esc_html__('بازگردانی به', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('پیام', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            $variationId = (int) ($item['variation_id'] ?? 0);
            $field = (string) ($item['field'] ?? 'regular_price');
            $before = is_array($item['before'] ?? null) ? $item['before'] : [];
            $after = is_array($item['after'] ?? null) ? $item['after'] : null;
            $beforeValue = (string) ($before[$field] ?? '');
            $afterValue = is_array($after) ? (string) ($after[$field] ?? '') : '';
            echo '<tr>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . esc_html(History::fieldLabel($field)) . '</td>';
            echo '<td>' . esc_html(Admin::money($beforeValue)) . '</td>';
            echo '<td><strong>' . esc_html(Admin::money($afterValue)) . '</strong></td>';
            echo '<td>' . wp_kses_post(Admin::itemBadge((string) ($item['item_status'] ?? 'pending'))) . '</td>';
            echo '<td><small class="wcpm-error-text">' . esc_html((string) ($item['error'] ?? '')) . '</small></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if ($counts['pending'] > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-apply-form">';
            echo '<input type="hidden" name="action" value="wcpm_restore_apply">';
            echo '<input type="hidden" name="preview_token" value="' . esc_attr((string) $stored['token']) . '">';
            Admin::nonceField('wcpm_restore_apply');
            echo '<p><button class="button button-primary" type="submit" data-confirm="' . esc_attr__('عملیات بازگردانی با همین پیش‌نمایش در پس‌زمینه اجرا شود؟', 'woo-product-operations') . '">' . esc_html__('تأیید و اجرای بازگردانی امن', 'woo-product-operations') . '</button></p>';
            echo '<p class="wcpm-muted">' . esc_html__('پیش‌نمایش تا ۵ دقیقه معتبر است. پیش از اعمال هر مورد، قیمت فعلی دوباره با مقدار ثبت‌شده تاریخچه مقایسه می‌شود؛ در صورت تغییر جدید، مورد به‌عنوان تعارض ثبت و بدون بازنویسی رد می‌شود.', 'woo-product-operations') . '</p>';
            echo '</form>';
        } else {
            echo '<p class="wcpm-warning">' . esc_html__('مورد قابل اعمالی وجود ندارد؛ ردیف‌ها یا وضعیت قیمت‌ها را بررسی و پیش‌نمایش جدید بگیرید.', 'woo-product-operations') . '</p>';
        }
        echo '</section>';
    }

    private static function sendCsv(string $filename, string $csv): void
    {
        if (defined('WCPM_TESTING') && WCPM_TESTING) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only control-flow signal; never rendered.
            throw new \RuntimeException('WCPM_CSV:' . $filename);
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
        header('X-Content-Type-Options: nosniff');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body is escaped by Csv::safeCell and sent as a file attachment.
        echo $csv;
        exit;
    }
}
