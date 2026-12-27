<?php
/**
 * Admin bootstrap, shared guards, nonce/capability helpers and UI helpers.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin
{
    public const CAP_PRICING = 'wcpm_manage_pricing';
    public const CAP_CAMPAIGNS = 'wcpm_manage_campaigns';
    public const CAP_RESTORE = 'wcpm_restore_prices';
    public const NONCE = '_wcpm_nonce';
    public const PAGES = [
        'wcpm' => ['داشبورد عملیات', 'wcpm_manage_pricing'],
        'wcpm-bulk' => ['قیمت‌گذاری گروهی', 'wcpm_manage_pricing'],
        'wcpm-campaigns' => ['کمپین‌ها', 'wcpm_manage_campaigns'],
        'wcpm-history' => ['تاریخچه قیمت', 'wcpm_manage_pricing'],
        'wcpm-reports' => ['گزارش عملیات', 'wcpm_manage_pricing'],
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        Admin_Bulk::registerHooks();
        Admin_Campaigns::registerHooks();
        Admin_History::registerHooks();
        Admin_Reports::registerHooks();
        Admin_Dashboard::registerHooks();
    }

    public static function menu(): void
    {
        $main = self::PAGES['wcpm'];
        add_menu_page(
            $main[0],
            __('عملیات محصول', 'woo-product-operations'),
            $main[1],
            'wcpm',
            [Admin_Dashboard::class, 'render'],
            'dashicons-chart-line',
            56
        );
        foreach (self::PAGES as $slug => [$title, $cap]) {
            if ($slug === 'wcpm') {
                continue;
            }
            add_submenu_page('wcpm', $title, $title, $cap, $slug, self::renderer($slug));
        }
    }

    /**
     * @return callable
     */
    private static function renderer(string $slug): callable
    {
        return match ($slug) {
            'wcpm-bulk' => [Admin_Bulk::class, 'render'],
            'wcpm-campaigns' => [Admin_Campaigns::class, 'render'],
            'wcpm-history' => [Admin_History::class, 'render'],
            'wcpm-reports' => [Admin_Reports::class, 'render'],
            default => [Admin_Dashboard::class, 'render'],
        };
    }

    public static function assets(string $hook): void
    {
        if (!str_contains($hook, 'wcpm')) {
            return;
        }
        wp_enqueue_style('wcpm-admin', WCPM_URL . 'assets/admin.css', [], WCPM_VERSION);
        wp_enqueue_script('wcpm-admin', WCPM_URL . 'assets/admin.js', [], WCPM_VERSION, true);
        wp_localize_script('wcpm-admin', 'WCPM_ADMIN', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'searchNonce' => wp_create_nonce('wcpm_product_search'),
            'statusNonce' => wp_create_nonce('wcpm_operation_status'),
            'confirmStop' => __('این عملیات کمپین را متوقف/پایان می‌دهد و تلاش می‌کند قیمت‌های اعمال‌شده را فقط در صورت عدم تغییر جدید بازگرداند. مطمئن هستید؟', 'woo-product-operations'),
            'searchPlaceholder' => __('شماره، SKU یا نام محصول را وارد کنید…', 'woo-product-operations'),
            'noResults' => __('محصولی پیدا نشد.', 'woo-product-operations'),
            'addLabel' => __('افزودن', 'woo-product-operations'),
        ]);
    }

    public static function requireCap(string $capability): void
    {
        if (!current_user_can($capability)) {
            wp_die(
                esc_html__('شما اجازه دسترسی به این بخش را ندارید.', 'woo-product-operations'),
                esc_html__('دسترسی غیرمجاز', 'woo-product-operations'),
                ['response' => 403]
            );
        }
    }

    /**
     * Enforces both dedicated capability and a valid nonce for POST handlers.
     */
    public static function guardPost(string $capability, string $action): void
    {
        self::requireCap($capability);
        check_admin_referer($action, self::NONCE);
    }

    public static function flash(string $type, string $message): void
    {
        $type = in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info';
        $safe = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($message) : strip_tags($message);
        set_transient('wcpm_notice_' . get_current_user_id(), [
            'type' => $type,
            'message' => mb_substr($safe, 0, 1000, 'UTF-8'),
        ], 120);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function redirect(string $page, array $args = []): void
    {
        $args = array_merge(['page' => $page], $args);
        $url = add_query_arg($args, admin_url('admin.php'));
        if (defined('WCPM_TESTING') && WCPM_TESTING) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only control-flow signal; never rendered to clients.
            throw new \RuntimeException('WCPM_REDIRECT:' . $url);
        }
        wp_safe_redirect($url);
        exit;
    }

    public static function renderNotices(): void
    {
        $key = 'wcpm_notice_' . get_current_user_id();
        $notice = get_transient($key);
        if (!is_array($notice) || empty($notice['message'])) {
            return;
        }
        delete_transient($key);
        $type = in_array((string) ($notice['type'] ?? ''), ['success', 'error', 'warning', 'info'], true) ? (string) $notice['type'] : 'info';
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html((string) $notice['message']) . '</p></div>';
    }

    public static function nonceField(string $action): void
    {
        wp_nonce_field($action, self::NONCE);
    }

    /**
     * Collects product IDs from checkbox arrays and the comma/space-separated
     * quick-selection textarea. Only positive integer IDs are kept.
     *
     * @param array<string, mixed> $source
     * @return array<int, int>
     */
    public static function collectProductIds(array $source): array
    {
        $raw = [];
        $list = $source['product_ids'] ?? [];
        if (is_array($list)) {
            foreach (array_slice($list, 0, 2000) as $value) {
                if (is_scalar($value)) {
                    $raw[] = (string) wp_unslash((string) $value);
                }
            }
        }
        $text = isset($source['product_ids_raw']) && is_scalar($source['product_ids_raw'])
            ? (string) wp_unslash((string) $source['product_ids_raw'])
            : '';
        if ($text !== '') {
            $parts = preg_split('/[\s,،;]+/u', $text) ?: [];
            foreach (array_slice($parts, 0, 2000) as $part) {
                $raw[] = (string) $part;
            }
        }
        $ids = [];
        foreach ($raw as $value) {
            $value = trim($value);
            if ($value === '' || !preg_match('/^\d+$/', $value)) {
                continue;
            }
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        return array_map('intval', array_keys($ids));
    }

    /**
     * Collects product IDs from checkboxes/textarea and, when the
     * "select all matching filter" option is enabled, from the active
     * product-list filter (search, type, category).
     *
     * @param array<string, mixed> $source
     * @return array<int, int>
     */
    public static function collectSelectedIds(array $source): array
    {
        $ids = self::collectProductIds($source);
        if (empty($source['select_all_filtered'])) {
            return $ids;
        }
        $filtered = Products::idsForFilters([
            'search' => self::scalarInput($source, 'filter_s'),
            'type' => self::scalarInput($source, 'filter_type', 'all'),
            'cat' => self::scalarInput($source, 'filter_cat', '0'),
        ], Products::MAX_SELECTION + 1);
        return array_values(array_unique(array_merge($ids, $filtered)));
    }

    /**
     * Renders a product category dropdown for the product-list filter bar.
     */
    public static function categoryDropdown(int $selected = 0, string $name = 'cat', string $id = 'wcpm-filter-cat'): void
    {
        $terms = [];
        if (function_exists('get_terms')) {
            $raw = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 500]);
            if (is_array($raw)) {
                $terms = $raw;
            }
        }
        echo '<label for="' . esc_attr($id) . '">' . esc_html__('دسته‌بندی', 'woo-product-operations') . '</label> ';
        echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '">';
        echo '<option value="0">' . esc_html__('همه دسته‌ها', 'woo-product-operations') . '</option>';
        foreach ($terms as $term) {
            if (!is_object($term) || !isset($term->term_id, $term->name)) {
                continue;
            }
            echo '<option value="' . esc_attr((string) (int) $term->term_id) . '"' . selected($selected, (int) $term->term_id, false) . '>' . esc_html((string) $term->name) . '</option>';
        }
        echo '</select> ';
    }

    /**
     * Hidden filter values plus the "select all matching filter" checkbox
     * rendered inside the bulk/campaign POST forms.
     */
    public static function filterSelectionFields(string $search, string $type, int $cat): void
    {
        echo '<input type="hidden" name="filter_s" value="' . esc_attr($search) . '">';
        echo '<input type="hidden" name="filter_type" value="' . esc_attr($type) . '">';
        echo '<input type="hidden" name="filter_cat" value="' . esc_attr((string) $cat) . '">';
        echo '<p class="wcpm-filter-all"><label><input type="checkbox" name="select_all_filtered" value="1"> ' . esc_html__('همه محصولات مطابق فیلتر فعلی انتخاب شوند (حداکثر ۵۰۰ محصول؛ محصول متغیر به همه تنوع‌ها اعمال می‌شود)', 'woo-product-operations') . '</label></p>';
    }

    /**
     * Returns an error message when the current user may not apply the
     * requested percent decrease (cap configured in settings; administrators
     * with the restore capability are never capped).
     *
     * @param array<string, mixed> $ruleInput
     */
    public static function percentCapError(array $ruleInput): ?string
    {
        if (current_user_can(self::CAP_RESTORE)) {
            return null;
        }
        $mode = isset($ruleInput['mode']) && is_scalar($ruleInput['mode']) ? (string) $ruleInput['mode'] : '';
        if ($mode !== 'percent_decrease') {
            return null;
        }
        $cap = (float) get_option(Install::OPTION_MAX_PERCENT, '0');
        $amount = isset($ruleInput['amount']) && is_scalar($ruleInput['amount']) ? (float) $ruleInput['amount'] : 0.0;
        if ($cap > 0 && $amount > $cap) {
            return sprintf(
                /* translators: %s: allowed percent value. */
                __('سقف کاهش درصدی مجاز برای نقش شما %s٪ است؛ برای این تغییر با مدیر فروشگاه هماهنگ کنید.', 'woo-product-operations'),
                rtrim(rtrim(number_format($cap, 2, '.', ''), '0'), '.')
            );
        }
        return null;
    }

    /**
     * Converts Latin digits to Persian digits for display.
     */
    public static function faDigits(string $text): string
    {
        return strtr($text, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ]);
    }

    /**
     * Formats a price value with the store currency, thousand separators and
     * Persian digits for display only (stored/CSV values stay raw).
     *
     * @param mixed $raw
     */
    public static function money($raw): string
    {
        if ($raw === null || $raw === '' || !is_scalar($raw) || !is_numeric((string) $raw)) {
            return '—';
        }
        $amount = (float) $raw;
        if (function_exists('wc_price')) {
            $formatted = html_entity_decode(wp_strip_all_tags((string) wc_price($amount)), ENT_QUOTES, 'UTF-8');
            $formatted = trim(preg_replace('/\s+/u', ' ', $formatted) ?? $formatted);
        } else {
            $decimals = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
            $formatted = number_format($amount, $decimals, '.', ',');
        }
        return self::faDigits($formatted);
    }

    /**
     * Reads the shared rule inputs from a request array.
     *
     * @param array<string, mixed> $source
     * @return array{field:string, mode:string, amount:mixed}
     */
    public static function ruleFromRequest(array $source): array
    {
        $field = isset($source['rule_field']) && is_scalar($source['rule_field'])
            ? sanitize_key((string) wp_unslash((string) $source['rule_field']))
            : '';
        $mode = isset($source['rule_mode']) && is_scalar($source['rule_mode'])
            ? sanitize_key((string) wp_unslash((string) $source['rule_mode']))
            : '';
        $amount = isset($source['rule_amount']) && is_scalar($source['rule_amount'])
            ? trim((string) wp_unslash((string) $source['rule_amount']))
            : '';
        return ['field' => $field, 'mode' => $mode, 'amount' => $amount];
    }

    /**
     * Reads a scalar request field safely (slashed WP input aware).
     *
     * @param array<string, mixed> $source
     */
    public static function scalarInput(array $source, string $key, string $default = ''): string
    {
        if (!isset($source[$key]) || !is_scalar($source[$key])) {
            return $default;
        }
        return (string) wp_unslash((string) $source[$key]);
    }

    public static function badge(string $label, string $tone = 'neutral'): string
    {
        $tones = ['neutral', 'success', 'warning', 'error', 'info', 'muted'];
        $tone = in_array($tone, $tones, true) ? $tone : 'neutral';
        return '<span class="wcpm-badge wcpm-badge-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
    }

    public static function pageHeader(string $title, string $description = ''): void
    {
        echo '<div class="wcpm-header"><h1>' . esc_html($title) . '</h1>';
        if ($description !== '') {
            echo '<p class="wcpm-sub">' . esc_html($description) . '</p>';
        }
        echo '</div>';
    }

    public static function statCard(string $label, string $value, string $hint = ''): void
    {
        echo '<div class="wcpm-card"><span class="wcpm-card-label">' . esc_html($label) . '</span><strong class="wcpm-card-value">' . esc_html(self::faDigits($value)) . '</strong>';
        if ($hint !== '') {
            echo '<span class="wcpm-card-hint">' . esc_html($hint) . '</span>';
        }
        echo '</div>';
    }

    public static function operationBadge(string $status): string
    {
        $tone = match ($status) {
            'completed' => 'success',
            'partial', 'needs_review' => 'warning',
            'failed' => 'error',
            'running', 'pending' => 'info',
            'canceled', 'paused' => 'muted',
            default => 'neutral',
        };
        return self::badge(Operations::statusLabel($status), $tone);
    }

    public static function campaignBadge(string $status): string
    {
        $tone = match ($status) {
            'completed' => 'success',
            'running', 'scheduled' => 'info',
            'needs_review', 'paused' => 'warning',
            'failed' => 'error',
            'canceled' => 'muted',
            default => 'neutral',
        };
        return self::badge(Campaigns::statusLabel($status), $tone);
    }

    public static function itemBadge(string $status): string
    {
        $tone = match ($status) {
            'applied', 'restored' => 'success',
            'pending' => 'info',
            'skipped' => 'muted',
            'conflict', 'needs_review' => 'warning',
            'failed' => 'error',
            default => 'neutral',
        };
        $label = $status === 'needs_review'
            ? __('نیازمند بازبینی', 'woo-product-operations')
            : Operations::itemStatusLabel($status);
        return self::badge($label, $tone);
    }

    public static function statusSeverityRow(string $severity): string
    {
        $tone = match ($severity) {
            'error' => 'error',
            'warning' => 'warning',
            default => 'info',
        };
        return self::badge($severity, $tone);
    }

    /**
     * Renders a compact event table for the dashboard/reports pages.
     *
     * @param array<int, object> $events
     */
    public static function renderEventTable(array $events): void
    {
        if ($events === []) {
            echo '<p class="wcpm-muted">' . esc_html__('رخدادی ثبت نشده است.', 'woo-product-operations') . '</p>';
            return;
        }
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th>' . esc_html__('زمان (UTC)', 'woo-product-operations') . '</th><th>' . esc_html__('شدت', 'woo-product-operations') . '</th><th>' . esc_html__('رخداد', 'woo-product-operations') . '</th><th>' . esc_html__('پیام', 'woo-product-operations') . '</th><th>' . esc_html__('مرجع', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($events as $event) {
            $refs = [];
            if ((int) ($event->operation_id ?? 0) > 0) {
                $refs[] = __('عملیات', 'woo-product-operations') . ' #' . (int) $event->operation_id;
            }
            if ((int) ($event->campaign_id ?? 0) > 0) {
                $refs[] = __('کمپین', 'woo-product-operations') . ' #' . (int) $event->campaign_id;
            }
            echo '<tr>';
            echo '<td dir="ltr">' . esc_html(Schedule::formatForStore((string) $event->created_at)) . '</td>';
            echo '<td>' . wp_kses_post(self::statusSeverityRow((string) $event->severity)) . '</td>';
            echo '<td><code>' . esc_html((string) $event->event) . '</code></td>';
            echo '<td>' . esc_html((string) ($event->message ?? '')) . '</td>';
            echo '<td>' . esc_html($refs !== [] ? implode(' · ', $refs) : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function renderPagination(int $paged, int $totalPages, int $total, array $args, string $pageParam = 'paged'): void
    {
        if ($totalPages <= 1) {
            return;
        }
        /* translators: %d: total number of items. */
        echo '<div class="tablenav"><div class="tablenav-pages"><span class="displaying-num">' . esc_html(self::faDigits(sprintf(__('%d مورد', 'woo-product-operations'), $total))) . '</span> ';
        echo wp_kses_post((string) paginate_links([
            'base' => add_query_arg(array_merge($args, [$pageParam => '%#%']), admin_url('admin.php')),
            'format' => '',
            'current' => $paged,
            'total' => $totalPages,
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
        ]));
        echo '</div></div>';
    }

    /**
     * Renders a paginated product selector table (with checkboxes) for the bulk
     * and campaign pages. Only simple and variable products are listed.
     *
     * @param array{items:array<int, array<string, mixed>>, total:int, pages:int, page:int} $result
     */
    public static function renderProductPicker(array $result, string $pageSlug, string $filterSearch, string $filterType, int $filterCat = 0): void
    {
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th class="check-column"><input type="checkbox" data-wcpm-check-all aria-label="' . esc_attr__('انتخاب همه', 'woo-product-operations') . '"></th>';
        echo '<th>' . esc_html__('محصول', 'woo-product-operations') . '</th><th>' . esc_html__('نوع', 'woo-product-operations') . '</th><th>' . esc_html__('قیمت عادی', 'woo-product-operations') . '</th><th>' . esc_html__('قیمت فروش', 'woo-product-operations') . '</th><th>' . esc_html__('تنوع‌ها', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        if ($result['items'] === []) {
            echo '<tr><td colspan="6" class="wcpm-muted">' . esc_html__('محصولی با این فیلتر پیدا نشد.', 'woo-product-operations') . '</td></tr>';
        }
        $decimals = Products::priceDecimals();
        foreach ($result['items'] as $item) {
            $id = (int) ($item['id'] ?? 0);
            $type = (string) ($item['type'] ?? '');
            $typeLabel = $type === 'variable' ? __('متغیر', 'woo-product-operations') : __('ساده', 'woo-product-operations');
            echo '<tr>';
            echo '<th scope="row" class="check-column"><input type="checkbox" name="product_ids[]" data-wcpm-row-check value="' . esc_attr((string) $id) . '" aria-label="' . esc_attr(sprintf(/* translators: 1: product name, 2: product ID. */ __('انتخاب محصول %1$s (#%2$d)', 'woo-product-operations'), (string) ($item['name'] ?? ''), $id)) . '"></th>';
            echo '<td><strong>' . esc_html((string) ($item['name'] ?? '')) . '</strong><br><small>#' . esc_html((string) $id) . ((string) ($item['sku'] ?? '') !== '' ? ' · ' . esc_html__('SKU:', 'woo-product-operations') . ' ' . esc_html((string) $item['sku']) : '') . '</small></td>';
            echo '<td>' . esc_html($typeLabel) . ($type === 'variable' ? '<br><small>' . esc_html__('همه تنوع‌ها اعمال می‌شوند', 'woo-product-operations') . '</small>' : '') . '</td>';
            echo '<td>' . esc_html(self::money(Pricing::normalizePrice((string) ($item['regular_price'] ?? ''), $decimals))) . '</td>';
            echo '<td>' . esc_html(self::money(Pricing::normalizePrice((string) ($item['sale_price'] ?? ''), $decimals))) . '</td>';
            echo '<td>' . esc_html(self::faDigits((string) (int) ($item['variations'] ?? 0))) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        $pageArgs = [
            'page' => $pageSlug,
            's' => $filterSearch,
            'type' => $filterType,
        ];
        if ($filterCat > 0) {
            $pageArgs['cat'] = $filterCat;
        }
        self::renderPagination($result['page'], $result['pages'], $result['total'], $pageArgs);
    }

    /**
     * Renders the pricing rule fields shared by bulk pricing and campaigns.
     */
    public static function renderRuleFields(string $prefix = ''): void
    {
        $namePrefix = $prefix === '' ? '' : $prefix . '_';
        echo '<div class="wcpm-form-grid">';
        echo '<p><label for="' . esc_attr($namePrefix . 'rule_field') . '"><strong>' . esc_html__('نوع قیمت', 'woo-product-operations') . '</strong></label><br>';
        echo '<select id="' . esc_attr($namePrefix . 'rule_field') . '" name="' . esc_attr($namePrefix . 'rule_field') . '">';
        echo '<option value="regular_price">' . esc_html__('قیمت عادی', 'woo-product-operations') . '</option>';
        echo '<option value="sale_price">' . esc_html__('قیمت فروش', 'woo-product-operations') . '</option>';
        echo '</select></p>';
        echo '<p><label for="' . esc_attr($namePrefix . 'rule_mode') . '"><strong>' . esc_html__('روش', 'woo-product-operations') . '</strong></label><br>';
        echo '<select id="' . esc_attr($namePrefix . 'rule_mode') . '" name="' . esc_attr($namePrefix . 'rule_mode') . '">';
        foreach (Pricing::MODES as $mode) {
            echo '<option value="' . esc_attr($mode) . '">' . esc_html(Pricing::modeLabel($mode)) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label for="' . esc_attr($namePrefix . 'rule_amount') . '"><strong>' . esc_html__('مقدار (درصد یا مبلغ)', 'woo-product-operations') . '</strong></label><br>';
        echo '<input id="' . esc_attr($namePrefix . 'rule_amount') . '" name="' . esc_attr($namePrefix . 'rule_amount') . '" type="number" min="0" step="0.0001" required class="regular-text" dir="ltr"></p>';
        echo '</div>';
    }

    /**
     * Renders the AJAX product quick-search box. Selected IDs are added to the
     * shared `product_ids_raw` textarea inside the same form.
     *
     * @param array<int, int> $selectedIds
     */
    public static function renderQuickSearch(array $selectedIds): void
    {
        $idsText = implode(',', array_map('intval', $selectedIds));
        echo '<div class="wcpm-quick-search"><label for="wcpm-product-search"><strong>' . esc_html__('جست‌وجوی سریع محصول (نام، SKU یا شناسه)', 'woo-product-operations') . '</strong></label>';
        echo '<input type="search" id="wcpm-product-search" data-wcpm-search placeholder="' . esc_attr__('نام، SKU یا شناسه محصول…', 'woo-product-operations') . '" autocomplete="off">';
        echo '<div class="wcpm-search-results" data-wcpm-search-results hidden></div>';
        echo '<label for="wcpm-selected-ids"><strong>' . esc_html__('شناسه‌های انتخابی (با ویرگول جدا شوند؛ محصول متغیر به همه تنوع‌ها اعمال می‌شود)', 'woo-product-operations') . '</strong></label>';
        echo '<textarea id="wcpm-selected-ids" name="product_ids_raw" rows="2" class="large-text" dir="ltr">' . esc_textarea($idsText) . '</textarea>';
        echo '<p class="wcpm-muted">' . esc_html__('می‌توانید از جدول محصولات نیز تیک بزنید؛ شناسه‌های هر دو روش با هم ترکیب می‌شوند (حداکثر ۵۰۰ محصول).', 'woo-product-operations') . '</p></div>';
    }
}
