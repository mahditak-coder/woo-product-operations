<?php
/**
 * Operations reports: filterable operation list, detail view with item
 * results and before/after snapshots, safe CSV export and read-only AJAX
 * status polling.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Reports
{
    public const STATUSES = ['pending', 'running', 'paused', 'completed', 'partial', 'failed', 'canceled', 'needs_review'];
    public const ITEM_STATUSES = ['pending', 'applied', 'restored', 'skipped', 'conflict', 'failed'];
    public const EXPORT_CAP = 10000;

    public static function registerHooks(): void
    {
        add_action('admin_post_wcpm_export_operations', [self::class, 'handleExport']);
        add_action('admin_post_wcpm_restore_operation', [self::class, 'handleRestoreOperation']);
        add_action('wp_ajax_wcpm_operation_status', [self::class, 'ajaxOperationStatus']);
    }

    /**
     * One-click restore of a finished bulk/restore operation: builds the safe
     * restore preview from the history rows of that operation and shows it on
     * the history page (no price is changed until the preview is confirmed).
     */
    public static function handleRestoreOperation(): void
    {
        Admin::guardPost(Admin::CAP_RESTORE, 'wcpm_restore_operation');
        $operationId = max(0, (int) Admin::scalarInput($_POST, 'operation_id'));
        $redirect = ['operation_id' => $operationId];
        if (empty($_POST['confirm_restore_op'])) {
            Admin::flash('error', __('برای بازگردانی این عملیات باید کادر تأیید صریح را علامت بزنید.', 'woo-product-operations'));
            Admin::redirect('wcpm-reports', $redirect);
        }
        $operation = Operations::get($operationId);
        if (!$operation) {
            Admin::flash('error', __('عملیات انتخابی پیدا نشد.', 'woo-product-operations'));
            Admin::redirect('wcpm-reports');
        }
        if (!in_array((string) $operation->type, ['bulk_price', 'restore'], true)) {
            Admin::flash('error', __('بازگردانی کمپین‌ها از صفحه کمپین‌ها با توقف/پایان انجام می‌شود.', 'woo-product-operations'));
            Admin::redirect('wcpm-reports', $redirect);
        }
        if (in_array((string) $operation->status, Operations::ACTIVE_STATUSES, true)) {
            Admin::flash('error', __('این عملیات هنوز در حال اجراست؛ پس از پایان آن دوباره تلاش کنید.', 'woo-product-operations'));
            Admin::redirect('wcpm-reports', $redirect);
        }
        $historyIds = History::idsForOperation($operationId, 100);
        if ($historyIds === []) {
            Admin::flash('error', __('برای این عملیات تغییر قیمت قابل بازگردانی ثبت نشده است.', 'woo-product-operations'));
            Admin::redirect('wcpm-reports', $redirect);
        }
        $plan = Operations::buildRestorePlan($historyIds);
        if (empty($plan['ok'])) {
            Admin::flash('error', (string) ($plan['error'] ?? __('ساخت پیش‌نمایش بازگردانی ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm-reports', $redirect);
        }
        set_transient(Admin_History::RESTORE_PREFIX . get_current_user_id(), [
            'token' => wp_generate_password(32, false, false),
            'plan' => $plan,
            'created_at' => time(),
        ], 300);
        $message = __('پیش‌نمایش بازگردانی این عملیات آماده شد؛ آن را در صفحه تاریخچه بررسی و سپس تأیید کنید. هنوز هیچ قیمتی تغییر نکرده است.', 'woo-product-operations');
        if (count($historyIds) >= 100) {
            $message .= ' ' . __('توجه: فقط ۱۰۰ ردیف آخر این عملیات در این پیش‌نمایش بررسی شد.', 'woo-product-operations');
        }
        Admin::flash(count($historyIds) >= 100 ? 'warning' : 'success', $message);
        Admin::redirect('wcpm-history', ['restore' => '1']);
    }

    public static function handleExport(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcpm_export_operations');
        $filters = self::filtersFromRequest($_POST);
        if (!empty($filters['operation_id']) && !Operations::get((int) $filters['operation_id'])) {
            Admin::flash('error', __('عملیات انتخابی برای خروجی پیدا نشد.', 'woo-product-operations'));
            Admin::redirect('wcpm-reports');
        }
        $export = self::buildExport($filters);
        $csv = Csv::build($export['headers'], $export['rows']);
        Events::log('operations_exported', sprintf(
            /* translators: %d: exported row count. */
            __('خروجی CSV امن گزارش عملیات با %d ردیف تولید شد.', 'woo-product-operations'),
            count($export['rows'])
        ), [
            'rows' => count($export['rows']),
            'truncated' => !empty($export['truncated']),
            'scope' => !empty($filters['operation_id']) ? 'items' : 'summary',
        ]);
        $filename = !empty($filters['operation_id'])
            ? 'wcpm-operation-items-' . (int) $filters['operation_id'] . '-' . gmdate('Ymd-His') . '.csv'
            : 'wcpm-operations-' . gmdate('Ymd-His') . '.csv';
        self::sendCsv($filename, $csv);
    }

    public static function ajaxOperationStatus(): void
    {
        check_ajax_referer('wcpm_operation_status', 'nonce');
        if (!current_user_can(Admin::CAP_PRICING) && !current_user_can(Admin::CAP_CAMPAIGNS)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست.', 'woo-product-operations')], 403);
        }
        $id = isset($_REQUEST['operation_id']) && is_scalar($_REQUEST['operation_id'])
            ? max(0, (int) wp_unslash((string) $_REQUEST['operation_id']))
            : 0;
        if ($id <= 0) {
            wp_send_json_error(['message' => __('شناسه عملیات معتبر نیست.', 'woo-product-operations')], 400);
        }
        $operation = Operations::get($id);
        if (!$operation) {
            wp_send_json_error(['message' => __('عملیات پیدا نشد.', 'woo-product-operations')], 404);
        }
        $counts = Operations::counts($id);
        $status = (string) $operation->status;
        wp_send_json_success([
            'id' => $id,
            'type' => (string) $operation->type,
            'type_label' => Operations::typeLabel((string) $operation->type),
            'status' => $status,
            'status_label' => Operations::statusLabel($status),
            'total' => (int) $operation->total,
            'processed' => (int) $operation->processed,
            'failed' => (int) $operation->failed,
            'pending' => (int) ($counts['pending'] ?? 0),
            'counts' => array_map('intval', $counts),
            'updated_at' => (string) $operation->updated_at,
            'finished_at' => (string) ($operation->finished_at ?? ''),
            'error' => Operations::cleanError((string) ($operation->error ?? '')),
            'terminal' => in_array($status, ['completed', 'partial', 'failed', 'canceled', 'needs_review'], true),
        ]);
    }

    /**
     * @param array<string, mixed> $source
     * @return array{type?:string, status?:string, operation_id?:int, item_status?:string}
     */
    public static function filtersFromRequest(array $source): array
    {
        $filters = [];
        $type = sanitize_key(Admin::scalarInput($source, 'type'));
        if (in_array($type, Operations::TYPES, true)) {
            $filters['type'] = $type;
        }
        $status = sanitize_key(Admin::scalarInput($source, 'status'));
        if (in_array($status, self::STATUSES, true)) {
            $filters['status'] = $status;
        }
        $operationId = max(0, (int) Admin::scalarInput($source, 'operation_id', '0'));
        if ($operationId > 0) {
            $filters['operation_id'] = $operationId;
        }
        $itemStatus = sanitize_key(Admin::scalarInput($source, 'item_status'));
        if (in_array($itemStatus, self::ITEM_STATUSES, true)) {
            $filters['item_status'] = $itemStatus;
        }
        return $filters;
    }

    /**
     * Builds export headers/rows for either the operation summary or the items
     * of one operation.
     *
     * @param array<string, mixed> $filters
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, truncated:bool}
     */
    public static function buildExport(array $filters): array
    {
        $operationId = isset($filters['operation_id']) ? (int) $filters['operation_id'] : 0;
        if ($operationId > 0) {
            return self::buildItemsExport($operationId, (string) ($filters['item_status'] ?? ''));
        }
        return self::buildSummaryExport($filters);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, truncated:bool}
     */
    private static function buildSummaryExport(array $filters): array
    {
        $headers = [
            __('شناسه عملیات', 'woo-product-operations'),
            __('نوع', 'woo-product-operations'),
            __('وضعیت', 'woo-product-operations'),
            __('کل موارد', 'woo-product-operations'),
            __('اعمال/بازگردانده‌شده', 'woo-product-operations'),
            __('ردشده', 'woo-product-operations'),
            __('تعارض', 'woo-product-operations'),
            __('ناموفق', 'woo-product-operations'),
            __('در انتظار', 'woo-product-operations'),
            __('ایجادکننده', 'woo-product-operations'),
            __('زمان ایجاد (UTC)', 'woo-product-operations'),
            __('زمان شروع (UTC)', 'woo-product-operations'),
            __('زمان پایان (UTC)', 'woo-product-operations'),
            __('خطا', 'woo-product-operations'),
        ];
        $queryFilters = [
            'type' => isset($filters['type']) ? (string) $filters['type'] : '',
            'status' => isset($filters['status']) ? (string) $filters['status'] : '',
        ];
        $operations = [];
        $page = 1;
        $truncated = false;
        do {
            $result = Operations::query($queryFilters, $page, 100);
            foreach (($result['items'] ?? []) as $operation) {
                if (count($operations) >= self::EXPORT_CAP) {
                    $truncated = true;
                    break 2;
                }
                $operations[] = $operation;
            }
            $page++;
        } while ($page <= (int) ($result['pages'] ?? 0));

        $ids = array_map(static fn (object $operation): int => (int) $operation->id, $operations);
        $countsMap = self::countsForOperations($ids);
        $rows = [];
        foreach ($operations as $operation) {
            $id = (int) $operation->id;
            $c = $countsMap[$id] ?? self::emptyCounts();
            $rows[] = [
                $id,
                Operations::typeLabel((string) $operation->type),
                Operations::statusLabel((string) $operation->status),
                (int) $operation->total,
                (int) ($c['applied'] + $c['restored']),
                (int) $c['skipped'],
                (int) $c['conflict'],
                (int) $c['failed'],
                (int) $c['pending'],
                History::actorLabel((int) $operation->created_by),
                (string) $operation->created_at,
                (string) ($operation->started_at ?? ''),
                (string) ($operation->finished_at ?? ''),
                Operations::cleanError((string) ($operation->error ?? '')),
            ];
        }
        return ['headers' => $headers, 'rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, truncated:bool}
     */
    private static function buildItemsExport(int $operationId, string $itemStatus): array
    {
        global $wpdb;
        $headers = [
            __('شناسه قلم', 'woo-product-operations'),
            __('شناسه عملیات', 'woo-product-operations'),
            __('محصول / تنوع', 'woo-product-operations'),
            __('شناسه محصول', 'woo-product-operations'),
            __('شناسه تنوع', 'woo-product-operations'),
            __('فیلد', 'woo-product-operations'),
            __('مقدار قبل', 'woo-product-operations'),
            __('مقدار بعد', 'woo-product-operations'),
            __('وضعیت', 'woo-product-operations'),
            __('خطا', 'woo-product-operations'),
            __('زمان اعمال (UTC)', 'woo-product-operations'),
            __('زمان بازگردانی (UTC)', 'woo-product-operations'),
        ];
        $table = Plugin::table('operation_items');
        $sql = "SELECT * FROM {$table} WHERE operation_id = %d";
        $args = [$operationId];
        if ($itemStatus !== '' && in_array($itemStatus, self::ITEM_STATUSES, true)) {
            $sql .= ' AND item_status = %s';
            $args[] = $itemStatus;
        }
        $sql .= ' ORDER BY id ASC LIMIT %d';
        $args[] = self::EXPORT_CAP + 1;
        $items = $wpdb->get_results($wpdb->prepare($sql, ...$args)) ?: [];
        $truncated = count($items) > self::EXPORT_CAP;
        if ($truncated) {
            $items = array_slice($items, 0, self::EXPORT_CAP);
        }
        $rows = [];
        foreach ($items as $item) {
            $field = (string) $item->field;
            $before = Operations::decodeSnapshot($item->before_json ?? null);
            $after = Operations::decodeSnapshot($item->after_json ?? null);
            $oldValue = $before !== null ? (string) ($before[$field] ?? '') : '';
            $newValue = $after !== null ? (string) ($after[$field] ?? '') : '';
            $rows[] = [
                (int) $item->id,
                $operationId,
                Products::label((int) $item->product_id, (int) $item->variation_id),
                (int) $item->product_id,
                (int) $item->variation_id,
                Pricing::fieldLabel($field),
                $oldValue,
                $newValue,
                Operations::itemStatusLabel((string) $item->item_status),
                Operations::cleanError((string) ($item->error ?? '')),
                (string) ($item->applied_at ?? ''),
                (string) ($item->restored_at ?? ''),
            ];
        }
        return ['headers' => $headers, 'rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * @return array<string, int>
     */
    private static function emptyCounts(): array
    {
        return ['pending' => 0, 'applied' => 0, 'restored' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];
    }

    /**
     * Aggregated item counts for a list of operations (single grouped query).
     *
     * @param array<int, int> $ids
     * @return array<int, array<string, int>>
     */
    private static function countsForOperations(array $ids): array
    {
        global $wpdb;
        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $clean[$id] = true;
            }
        }
        $clean = array_keys($clean);
        if ($clean === []) {
            return [];
        }
        $table = Plugin::table('operation_items');
        $map = [];
        foreach (array_chunk($clean, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT operation_id, item_status, COUNT(*) AS total FROM {$table} WHERE operation_id IN ({$placeholders}) GROUP BY operation_id, item_status",
                ...$chunk
            )) ?: [];
            foreach ($rows as $row) {
                $opId = (int) $row->operation_id;
                if (!isset($map[$opId])) {
                    $map[$opId] = self::emptyCounts();
                }
                $status = (string) $row->item_status;
                if (array_key_exists($status, $map[$opId])) {
                    $map[$opId][$status] = (int) $row->total;
                }
            }
        }
        return $map;
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PRICING);
        $filters = self::filtersFromRequest($_GET);
        $operationId = (int) ($filters['operation_id'] ?? 0);

        echo '<div class="wrap wcpm-wrap">';
        Admin::renderNotices();
        if ($operationId > 0) {
            self::renderDetail($operationId, $filters);
            echo '</div>';
            return;
        }

        $counts = Operations::dashboardCounts();
        Admin::pageHeader(
            __('گزارش عملیات', 'woo-product-operations'),
            __('وضعیت عملیات قیمت‌گذاری گروهی، کمپین و بازگردانی را اینجا ببینید: پیشرفت، نتیجه هر قلم (قبل/بعد)، خطاها و خروجی CSV امن. عملیات‌ها در پس‌زمینه و به‌صورت دسته‌ای اجرا می‌شوند تا صفحه کند نشود.', 'woo-product-operations')
        );
        if (!Plugin::asAvailable()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Action Scheduler در دسترس نیست؛ عملیات جدید ایجاد نمی‌شود.', 'woo-product-operations') . '</p></div>';
        }
        echo '<div class="wcpm-cards">';
        Admin::statCard(__('کل عملیات', 'woo-product-operations'), (string) $counts['total']);
        Admin::statCard(__('در انتظار / در حال اجرا', 'woo-product-operations'), (string) $counts['active']);
        Admin::statCard(__('ناموفق / نسبی / نیازمند بازبینی', 'woo-product-operations'), (string) $counts['failed']);
        Admin::statCard(__('اقلام متعارض', 'woo-product-operations'), (string) $counts['conflicts']);
        echo '</div>';

        $typeFilter = (string) ($filters['type'] ?? '');
        $statusFilter = (string) ($filters['status'] ?? '');
        echo '<section class="wcpm-panel"><h2>' . esc_html__('فیلتر و خروجی', 'woo-product-operations') . '</h2>';
        echo '<form method="get" class="wcpm-filter-form"><input type="hidden" name="page" value="wcpm-reports">';
        echo '<label for="wcpm-rep-type">' . esc_html__('نوع عملیات', 'woo-product-operations') . '</label> ';
        echo '<select id="wcpm-rep-type" name="type"><option value="">' . esc_html__('همه نوع‌ها', 'woo-product-operations') . '</option>';
        foreach (Operations::TYPES as $typeOption) {
            echo '<option value="' . esc_attr($typeOption) . '"' . selected($typeFilter, $typeOption, false) . '>' . esc_html(Operations::typeLabel($typeOption)) . '</option>';
        }
        echo '</select> ';
        echo '<label for="wcpm-rep-status">' . esc_html__('وضعیت', 'woo-product-operations') . '</label> ';
        echo '<select id="wcpm-rep-status" name="status"><option value="">' . esc_html__('همه وضعیت‌ها', 'woo-product-operations') . '</option>';
        foreach (self::STATUSES as $statusOption) {
            echo '<option value="' . esc_attr($statusOption) . '"' . selected($statusFilter, $statusOption, false) . '>' . esc_html(Operations::statusLabel($statusOption)) . '</option>';
        }
        echo '</select> ';
        submit_button(__('اعمال فیلتر', 'woo-product-operations'), 'secondary', '', false);
        echo ' <a class="button-link" href="' . esc_url(admin_url('admin.php?page=wcpm-reports')) . '">' . esc_html__('حذف فیلترها', 'woo-product-operations') . '</a>';
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-inline-form">';
        echo '<input type="hidden" name="action" value="wcpm_export_operations">';
        echo '<input type="hidden" name="type" value="' . esc_attr($typeFilter) . '">';
        echo '<input type="hidden" name="status" value="' . esc_attr($statusFilter) . '">';
        Admin::nonceField('wcpm_export_operations');
        echo '<button class="button" type="submit">' . esc_html__('خروجی CSV امن خلاصه عملیات (حداکثر ۱۰٬۰۰۰ ردیف)', 'woo-product-operations') . '</button> ';
        echo '<span class="wcpm-muted">' . esc_html__('سلول‌های CSV در برابر فرمول‌های صفحه‌گسترده محافظت می‌شوند.', 'woo-product-operations') . '</span>';
        echo '</form></section>';

        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $result = Operations::query(['type' => $typeFilter, 'status' => $statusFilter], $paged, 30);
        $ids = array_map(static fn (object $operation): int => (int) $operation->id, ($result['items'] ?? []));
        $countsMap = self::countsForOperations($ids);

        echo '<section class="wcpm-panel"><h2>' . esc_html__('فهرست عملیات', 'woo-product-operations') . '</h2>';
        echo '<p class="wcpm-meta">' . esc_html(Admin::faDigits(sprintf(
            /* translators: %d: total matching operations. */
            __('%d عملیات مطابق فیلتر پیدا شد.', 'woo-product-operations'),
            (int) $result['total']
        ))) . '</p>';
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th>#</th><th>' . esc_html__('نوع', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('پیشرفت', 'woo-product-operations') . '</th><th>' . esc_html__('نتایج اقلام', 'woo-product-operations') . '</th><th>' . esc_html__('ایجادکننده', 'woo-product-operations') . '</th><th>' . esc_html__('ایجاد (فروشگاه / UTC)', 'woo-product-operations') . '</th><th>' . esc_html__('پایان (UTC)', 'woo-product-operations') . '</th><th>' . esc_html__('اقدام', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        if (($result['items'] ?? []) === []) {
            echo '<tr><td colspan="9" class="wcpm-muted">' . esc_html__('عملیاتی با این فیلتر پیدا نشد.', 'woo-product-operations') . '</td></tr>';
        }
        foreach (($result['items'] ?? []) as $operation) {
            $id = (int) $operation->id;
            $c = $countsMap[$id] ?? self::emptyCounts();
            echo '<tr>';
            echo '<td>' . esc_html((string) $id) . '</td>';
            echo '<td>' . esc_html(Operations::typeLabel((string) $operation->type)) . '</td>';
            echo '<td>' . wp_kses_post(Admin::operationBadge((string) $operation->status)) . '</td>';
            echo '<td><span dir="ltr">' . esc_html((string) (int) $operation->processed . ' / ' . (string) (int) $operation->total) . '</span><br><small>' . esc_html__('در انتظار:', 'woo-product-operations') . ' ' . esc_html(Admin::faDigits((string) $c['pending'])) . '</small></td>';
            echo '<td><small>' . esc_html(Admin::faDigits(sprintf(
                /* translators: 1: applied/restored count, 2: skipped count, 3: conflict count, 4: failed count. */
                __('موفق %1$d · رد %2$d · تعارض %3$d · ناموفق %4$d', 'woo-product-operations'),
                (int) ($c['applied'] + $c['restored']),
                (int) $c['skipped'],
                (int) $c['conflict'],
                (int) $c['failed']
            ))) . '</small></td>';
            echo '<td>' . esc_html(History::actorLabel((int) $operation->created_by)) . '</td>';
            echo '<td dir="ltr">' . esc_html(Schedule::formatForStore((string) $operation->created_at)) . '<br><small>' . esc_html((string) $operation->created_at) . '</small></td>';
            echo '<td dir="ltr">' . esc_html((string) ($operation->finished_at ?? '—')) . '</td>';
            echo '<td class="wcpm-actions"><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wcpm-reports&operation_id=' . $id)) . '">' . esc_html__('جزئیات', 'woo-product-operations') . '</a> <a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wcpm-history&operation_id=' . $id)) . '">' . esc_html__('تاریخچه', 'woo-product-operations') . '</a></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        Admin::renderPagination((int) $result['page'], (int) $result['pages'], (int) $result['total'], [
            'page' => 'wcpm-reports',
            'type' => $typeFilter,
            'status' => $statusFilter,
        ]);
        echo '</section></div>';
    }

    /**
     * @param array<string, mixed> $filters
     */
    private static function renderDetail(int $operationId, array $filters): void
    {
        $operation = Operations::get($operationId);
        Admin::pageHeader(__('جزئیات عملیات', 'woo-product-operations'));
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=wcpm-reports')) . '">' . esc_html__('بازگشت به فهرست عملیات', 'woo-product-operations') . '</a></p>';
        if (!$operation) {
            echo '<section class="wcpm-panel"><p class="wcpm-warning">' . esc_html__('عملیات انتخابی پیدا نشد.', 'woo-product-operations') . '</p></section>';
            return;
        }
        $counts = Operations::counts($operationId);
        $params = Operations::decodeParams((string) ($operation->params_json ?? ''));
        $rule = is_array($params['rule'] ?? null) ? $params['rule'] : null;
        $campaignId = isset($params['campaign_id']) ? (int) $params['campaign_id'] : 0;
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : (int) $operation->created_by;
        $status = (string) $operation->status;
        $isActive = in_array($status, Operations::ACTIVE_STATUSES, true);
        $error = Operations::cleanError((string) ($operation->error ?? ''));
        $itemStatus = (string) ($filters['item_status'] ?? '');

        echo '<section class="wcpm-panel" id="wcpm-operation-detail" data-wcpm-operation-id="' . esc_attr((string) $operationId) . '" data-wcpm-operation-active="' . esc_attr($isActive ? '1' : '0') . '">';
        echo '<h2>' . esc_html(sprintf(
            /* translators: 1: operation ID, 2: operation type label. */
            __('عملیات #%1$d: %2$s', 'woo-product-operations'),
            $operationId,
            Operations::typeLabel((string) $operation->type)
        )) . '</h2>';
        echo '<p class="wcpm-meta">' . wp_kses_post(Admin::operationBadge($status)) . ' <span data-wcpm-operation-status-text aria-live="polite" aria-atomic="true">' . esc_html(Operations::statusLabel($status)) . '</span></p>';
        echo '<div class="wcpm-cards">';
        Admin::statCard(__('کل موارد', 'woo-product-operations'), (string) (int) $counts['total']);
        Admin::statCard(__('در انتظار', 'woo-product-operations'), (string) (int) $counts['pending']);
        Admin::statCard(__('اعمال/بازگردانده‌شده', 'woo-product-operations'), (string) ((int) $counts['applied'] + (int) $counts['restored']));
        Admin::statCard(__('ردشده', 'woo-product-operations'), (string) (int) $counts['skipped']);
        Admin::statCard(__('تعارض', 'woo-product-operations'), (string) (int) $counts['conflict']);
        Admin::statCard(__('ناموفق', 'woo-product-operations'), (string) (int) $counts['failed']);
        echo '</div>';
        echo '<p class="wcpm-meta">' . esc_html(sprintf(
            /* translators: 1: actor label, 2: operation type, 3: creation time UTC, 4: start time UTC, 5: finish time UTC. */
            __('نوع: %1$s · ایجادکننده: %2$s · ایجاد (UTC): %3$s · شروع (UTC): %4$s · پایان (UTC): %5$s', 'woo-product-operations'),
            Operations::typeLabel((string) $operation->type),
            History::actorLabel($actorId),
            (string) $operation->created_at,
            (string) ($operation->started_at ?? '—'),
            (string) ($operation->finished_at ?? '—')
        )) . '</p>';
        if ($rule !== null) {
            echo '<p class="wcpm-meta">' . esc_html__('قاعده:', 'woo-product-operations') . ' ' . esc_html(Pricing::ruleSummary($rule)) . '</p>';
        }
        if ($campaignId > 0) {
            echo '<p class="wcpm-meta">' . esc_html__('کمپین مرتبط:', 'woo-product-operations') . ' <a href="' . esc_url(admin_url('admin.php?page=wcpm-campaigns&view_campaign=' . $campaignId)) . '">#' . esc_html((string) $campaignId) . '</a></p>';
        }
        if ($error !== '') {
            echo '<div class="notice notice-error inline"><p>' . esc_html($error) . '</p></div>';
        }
        if ($isActive) {
            echo '<p class="wcpm-muted" data-wcpm-operation-poll="1">' . esc_html__('این عملیات در پس‌زمینه و به‌صورت دسته‌ای اجرا می‌شود و وضعیت آن در همین صفحه به‌روزرسانی می‌شود. اگر اجرای قبلی قطع شود، زمان‌بند وردپرس آن را از همان‌جا ادامه می‌دهد و صفحه کند نمی‌شود.', 'woo-product-operations') . '</p>';
        }
        if (current_user_can(Admin::CAP_RESTORE)
            && !$isActive
            && in_array((string) $operation->type, ['bulk_price', 'restore'], true)
            && ((int) $counts['applied'] + (int) $counts['restored']) > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-inline-form wcpm-apply-form">';
            echo '<input type="hidden" name="action" value="wcpm_restore_operation">';
            echo '<input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
            Admin::nonceField('wcpm_restore_operation');
            echo '<label class="wcpm-confirm-line"><input type="checkbox" name="confirm_restore_op" value="1" required> ' . esc_html__('تأیید می‌کنم قیمت‌های اعمال‌شده این عملیات (فقط در صورت عدم تغییر جدید) برگردانده شوند.', 'woo-product-operations') . '</label> ';
            echo '<button class="button" type="submit" data-confirm="' . esc_attr__('پیش‌نمایش بازگردانی همه تغییرات این عملیات ساخته شود؟', 'woo-product-operations') . '">' . esc_html__('بازگردانی همه تغییرات این عملیات (با پیش‌نمایش امن)', 'woo-product-operations') . '</button>';
            echo '</form>';
            echo '<p class="wcpm-muted">' . esc_html__('ابتدا پیش‌نمایش امن در صفحه تاریخچه ساخته می‌شود؛ هیچ قیمتی تا تأیید نهایی تغییر نمی‌کند و قیمت‌های تغییرکرده بعدی حفظ می‌شوند.', 'woo-product-operations') . '</p>';
        }
        echo '</section>';

        echo '<section class="wcpm-panel"><h2>' . esc_html__('رخدادهای این عملیات', 'woo-product-operations') . '</h2>';
        Admin::renderEventTable(Events::forOperation($operationId, 50));
        echo '</section>';

        echo '<section class="wcpm-panel"><h2>' . esc_html__('اقلام عملیات', 'woo-product-operations') . '</h2>';
        echo '<form method="get" class="wcpm-filter-form"><input type="hidden" name="page" value="wcpm-reports"><input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
        echo '<label for="wcpm-rep-item-status">' . esc_html__('وضعیت قلم', 'woo-product-operations') . '</label> ';
        echo '<select id="wcpm-rep-item-status" name="item_status"><option value="">' . esc_html__('همه وضعیت‌ها', 'woo-product-operations') . '</option>';
        foreach (self::ITEM_STATUSES as $option) {
            echo '<option value="' . esc_attr($option) . '"' . selected($itemStatus, $option, false) . '>' . esc_html(Operations::itemStatusLabel($option)) . '</option>';
        }
        echo '</select> ';
        submit_button(__('اعمال فیلتر', 'woo-product-operations'), 'secondary', '', false);
        echo ' <a class="button-link" href="' . esc_url(admin_url('admin.php?page=wcpm-reports&operation_id=' . $operationId)) . '">' . esc_html__('حذف فیلتر', 'woo-product-operations') . '</a>';
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-inline-form">';
        echo '<input type="hidden" name="action" value="wcpm_export_operations">';
        echo '<input type="hidden" name="operation_id" value="' . esc_attr((string) $operationId) . '">';
        echo '<input type="hidden" name="item_status" value="' . esc_attr($itemStatus) . '">';
        Admin::nonceField('wcpm_export_operations');
        echo '<button class="button" type="submit">' . esc_html__('خروجی CSV امن اقلام این عملیات (قبل/بعد و خطاها، حداکثر ۱۰٬۰۰۰ ردیف)', 'woo-product-operations') . '</button>';
        echo '</form>';

        $items = Operations::items($operationId, $itemStatus, 500);
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th>#</th><th>' . esc_html__('محصول / تنوع', 'woo-product-operations') . '</th><th>' . esc_html__('فیلد', 'woo-product-operations') . '</th><th>' . esc_html__('قبل', 'woo-product-operations') . '</th><th>' . esc_html__('بعد', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('خطا', 'woo-product-operations') . '</th><th>' . esc_html__('اعمال/بازگردانی (UTC)', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        if ($items === []) {
            echo '<tr><td colspan="8" class="wcpm-muted">' . esc_html__('قلمی با این فیلتر پیدا نشد.', 'woo-product-operations') . '</td></tr>';
        }
        foreach ($items as $item) {
            $productId = (int) $item->product_id;
            $variationId = (int) $item->variation_id;
            $field = (string) $item->field;
            $before = Operations::decodeSnapshot($item->before_json ?? null);
            $after = Operations::decodeSnapshot($item->after_json ?? null);
            $oldValue = $before !== null ? (string) ($before[$field] ?? '') : '';
            $newValue = $after !== null ? (string) ($after[$field] ?? '') : '';
            echo '<tr>';
            echo '<td>' . esc_html((string) (int) $item->id) . '</td>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . esc_html(Pricing::fieldLabel($field)) . '</td>';
            echo '<td>' . esc_html(Admin::money($oldValue)) . '</td>';
            echo '<td><strong>' . esc_html(Admin::money($newValue)) . '</strong></td>';
            echo '<td>' . wp_kses_post(Admin::itemBadge((string) $item->item_status)) . '</td>';
            echo '<td><small class="wcpm-error-text">' . esc_html(Operations::cleanError((string) ($item->error ?? ''))) . '</small></td>';
            echo '<td><small>' . esc_html__('اعمال:', 'woo-product-operations') . ' <span dir="ltr">' . esc_html((string) ($item->applied_at ?? '—')) . '</span><br>' . esc_html__('بازگردانی:', 'woo-product-operations') . ' <span dir="ltr">' . esc_html((string) ($item->restored_at ?? '—')) . '</span></small></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if (count($items) >= 500) {
            echo '<p class="wcpm-warning">' . esc_html__('حداکثر ۵۰۰ قلم در این جدول نمایش داده شد؛ برای دریافت همه اقلام از خروجی CSV امن استفاده کنید.', 'woo-product-operations') . '</p>';
        }
        echo '<p class="wcpm-muted">' . esc_html__('قیمت‌های متعارض هرگز بازنویسی نمی‌شوند و تغییرات جدید مدیر حفظ می‌شوند.', 'woo-product-operations') . '</p>';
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
