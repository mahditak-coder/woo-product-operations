<?php
/**
 * Bulk pricing admin page: product selection, preview with token, apply and
 * AJAX product quick search.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Bulk
{
    public const TRANSIENT_PREFIX = 'wcpm_bulk_preview_';
    private const PREVIEW_TTL = 300;

    public static function registerHooks(): void
    {
        add_action('admin_post_wcpm_preview_bulk', [self::class, 'handlePreview']);
        add_action('admin_post_wcpm_apply_bulk', [self::class, 'handleApply']);
        add_action('wp_ajax_wcpm_product_search', [self::class, 'ajaxProductSearch']);
    }

    public static function handlePreview(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcpm_preview_bulk');
        $ruleInput = Admin::ruleFromRequest($_POST);
        $capError = Admin::percentCapError($ruleInput);
        if ($capError !== null) {
            Admin::flash('error', $capError);
            Admin::redirect('wcpm-bulk');
        }
        $ids = Admin::collectSelectedIds($_POST);
        if (count($ids) > Products::MAX_SELECTION) {
            Admin::flash('error', sprintf(
                /* translators: 1: selected product count, 2: maximum allowed selection. */
                __('تعداد محصولات انتخاب‌شده (%1$d) بیش از سقف مجاز (%2$d) است؛ فیلتر را محدودتر کنید یا انتخاب را به چند بخش تقسیم کنید.', 'woo-product-operations'),
                count($ids),
                Products::MAX_SELECTION
            ));
            Admin::redirect('wcpm-bulk');
        }
        $plan = Operations::buildBulkPlan($ids, $ruleInput);
        if (empty($plan['ok'])) {
            Admin::flash('error', (string) ($plan['error'] ?? __('ساخت پیش‌نمایش ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm-bulk');
        }
        $preview = [
            'token' => wp_generate_password(32, false, false),
            'plan' => $plan,
            'created_at' => time(),
        ];
        set_transient(self::TRANSIENT_PREFIX . get_current_user_id(), $preview, self::PREVIEW_TTL);
        $pending = 0;
        $conflicts = 0;
        foreach ((array) ($plan['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['item_status'] ?? '') === 'pending') {
                $pending++;
            } elseif (($item['item_status'] ?? '') === 'conflict') {
                $conflicts++;
            }
        }
        if ($pending === 0) {
            Admin::flash('warning', __('پیش‌نمایش آماده شد، اما هیچ مورد قابل اعمالی وجود ندارد؛ وضعیت‌ها و خطاها را بررسی کنید.', 'woo-product-operations'));
        } elseif ($conflicts > 0) {
            Admin::flash('warning', sprintf(
                /* translators: %d: conflict count. */
                __('پیش‌نمایش آماده شد؛ %d مورد تعارض دارد و اعمال نمی‌شود.', 'woo-product-operations'),
                $conflicts
            ));
        } else {
            Admin::flash('success', __('پیش‌نمایش کامل آماده شد؛ پیش از اعمال، مقادیر قبل/بعد را بررسی کنید.', 'woo-product-operations'));
        }
        Admin::redirect('wcpm-bulk', ['preview' => '1']);
    }

    public static function handleApply(): void
    {
        Admin::guardPost(Admin::CAP_PRICING, 'wcpm_apply_bulk');
        $key = self::TRANSIENT_PREFIX . get_current_user_id();
        $preview = get_transient($key);
        $token = Admin::scalarInput($_POST, 'preview_token');
        if (!is_array($preview) || !isset($preview['plan']) || !is_array($preview['plan']) || empty($preview['token'])) {
            Admin::flash('error', __('پیش‌نمایش معتبر یا منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-product-operations'));
            Admin::redirect('wcpm-bulk');
        }
        if ($token === '' || !hash_equals((string) $preview['token'], $token)) {
            Admin::flash('error', __('توکن پیش‌نمایش معتبر نیست؛ دوباره پیش‌نمایش بگیرید.', 'woo-product-operations'));
            Admin::redirect('wcpm-bulk');
        }
        if ((time() - (int) ($preview['created_at'] ?? 0)) > self::PREVIEW_TTL) {
            delete_transient($key);
            Admin::flash('error', __('پیش‌نمایش منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-product-operations'));
            Admin::redirect('wcpm-bulk');
        }
        $plan = $preview['plan'];
        $pending = 0;
        $terminal = 0;
        foreach ((array) ($plan['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['item_status'] ?? '') === 'pending') {
                $pending++;
            } elseif (in_array((string) ($item['item_status'] ?? ''), ['skipped', 'conflict', 'failed'], true)) {
                $terminal++;
            }
        }
        if ($pending === 0) {
            delete_transient($key);
            Admin::flash('error', __('هیچ مورد قابل اعمالی در پیش‌نمایش وجود ندارد؛ عملیاتی ایجاد نشد.', 'woo-product-operations'));
            Admin::redirect('wcpm-bulk');
        }
        $result = Operations::createFromBulkPlan($plan, get_current_user_id());
        delete_transient($key);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ایجاد عملیات ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm-bulk');
        }
        $operationId = (int) ($result['id'] ?? 0);
        $message = sprintf(
            /* translators: 1: operation ID, 2: pending count, 3: skipped/conflict count. */
            __('عملیات قیمت‌گذاری گروهی #%1$d ایجاد شد و در پس‌زمینه به‌صورت دسته‌ای اجرا می‌شود (%2$d مورد در انتظار، %3$d مورد رد/متعارض).', 'woo-product-operations'),
            $operationId,
            $pending,
            $terminal
        );
        Admin::flash($terminal > 0 ? 'warning' : 'success', $message);
        Admin::redirect('wcpm-reports', ['operation_id' => $operationId]);
    }

    public static function ajaxProductSearch(): void
    {
        check_ajax_referer('wcpm_product_search', 'nonce');
        if (!current_user_can(Admin::CAP_PRICING)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست.', 'woo-product-operations')], 403);
        }
        $term = trim(sanitize_text_field(Admin::scalarInput($_REQUEST, 'term')));
        if ($term === '' || mb_strlen($term) > 100) {
            wp_send_json_success(['items' => []]);
        }
        $items = [];
        foreach (Products::search($term, 20) as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'type' => (string) $row['type'],
                'price' => (string) $row['price'],
                'regular_price' => (string) $row['regular_price'],
                'sale_price' => (string) $row['sale_price'],
            ];
        }
        wp_send_json_success(['items' => $items]);
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PRICING);
        $search = isset($_GET['s']) && is_scalar($_GET['s']) ? trim(sanitize_text_field(wp_unslash((string) $_GET['s']))) : '';
        if (mb_strlen($search) > 100) {
            $search = mb_substr($search, 0, 100, 'UTF-8');
        }
        $type = isset($_GET['type']) && is_scalar($_GET['type']) ? sanitize_key((string) $_GET['type']) : 'all';
        if (!in_array($type, ['all', 'simple', 'variable'], true)) {
            $type = 'all';
        }
        $cat = isset($_GET['cat']) ? max(0, (int) $_GET['cat']) : 0;
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $list = Products::listForAdmin(['search' => $search, 'type' => $type, 'cat' => $cat], $paged, 20);

        echo '<div class="wrap wcpm-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('قیمت‌گذاری گروهی', 'woo-product-operations'),
            __('محصولات ساده و متغیر را انتخاب کنید، پیش‌نمایش کامل بگیرید و سپس عملیات دسته‌ای را در پس‌زمینه اجرا کنید. هیچ تغییری بدون پیش‌نمایش اعمال نمی‌شود.', 'woo-product-operations')
        );
        if (!Plugin::asAvailable()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('زمان‌بند Action Scheduler در دسترس نیست؛ پیش‌نمایش کار می‌کند اما ایجاد عملیات برای جلوگیری از پردازش سنگین در درخواست عادی غیرفعال است.', 'woo-product-operations') . '</p></div>';
        }
        echo '<section class="wcpm-panel"><h2>' . esc_html__('مرحله ۱: انتخاب محصولات', 'woo-product-operations') . '</h2>';
        echo '<form method="get" class="wcpm-filter-form"><input type="hidden" name="page" value="wcpm-bulk">';
        echo '<label for="wcpm-bulk-s">' . esc_html__('جست‌وجو', 'woo-product-operations') . '</label> ';
        echo '<input type="search" id="wcpm-bulk-s" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('نام، SKU یا شناسه محصول', 'woo-product-operations') . '"> ';
        echo '<label for="wcpm-bulk-type">' . esc_html__('نوع', 'woo-product-operations') . '</label> ';
        echo '<select id="wcpm-bulk-type" name="type">';
        echo '<option value="all"' . selected($type, 'all', false) . '>' . esc_html__('همه', 'woo-product-operations') . '</option>';
        echo '<option value="simple"' . selected($type, 'simple', false) . '>' . esc_html__('ساده', 'woo-product-operations') . '</option>';
        echo '<option value="variable"' . selected($type, 'variable', false) . '>' . esc_html__('متغیر', 'woo-product-operations') . '</option>';
        echo '</select> ';
        Admin::categoryDropdown($cat);
        submit_button(__('فیلتر', 'woo-product-operations'), 'secondary', '', false);
        echo '</form></section>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-panel wcpm-form" data-wcpm-bulk-form>';
        echo '<input type="hidden" name="action" value="wcpm_preview_bulk">';
        Admin::nonceField('wcpm_preview_bulk');
        echo '<h2>' . esc_html__('مرحله ۲: انتخاب و قاعده قیمت‌گذاری', 'woo-product-operations') . '</h2>';
        Admin::filterSelectionFields($search, $type, $cat);
        Admin::renderQuickSearch([]);
        Admin::renderProductPicker($list, 'wcpm-bulk', $search, $type, $cat);
        echo '<h3>' . esc_html__('قاعده قیمت‌گذاری', 'woo-product-operations') . '</h3>';
        Admin::renderRuleFields();
        echo '<p class="wcpm-muted">' . esc_html__('قیمت‌ها با دقت ارز فروشگاه گرد می‌شوند. کاهش/افزایش درصدی روی مقدار فعلی همان فیلد اعمال می‌شود؛ «تنظیم مقدار ثابت» مقدار را جایگزین می‌کند. قیمت فروش باید کمتر از قیمت عادی باشد.', 'woo-product-operations') . '</p>';
        echo '<p><button class="button button-primary" type="submit">' . esc_html__('ساخت پیش‌نمایش (بدون تغییر قیمت)', 'woo-product-operations') . '</button></p>';
        echo '</form>';

        $preview = get_transient(self::TRANSIENT_PREFIX . get_current_user_id());
        if (is_array($preview) && isset($preview['plan']) && is_array($preview['plan'])) {
            if ((time() - (int) ($preview['created_at'] ?? 0)) > self::PREVIEW_TTL) {
                delete_transient(self::TRANSIENT_PREFIX . get_current_user_id());
            } else {
                self::renderPreview($preview);
            }
        }
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $preview
     */
    private static function renderPreview(array $preview): void
    {
        $plan = $preview['plan'];
        $rule = is_array($plan['rule'] ?? null) ? $plan['rule'] : [];
        $field = (string) ($rule['field'] ?? 'regular_price');
        $items = is_array($plan['items'] ?? null) ? $plan['items'] : [];
        $pending = 0;
        $conflict = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($items as $item) {
            $status = is_array($item) ? (string) ($item['item_status'] ?? '') : '';
            if ($status === 'pending') {
                $pending++;
            } elseif ($status === 'conflict') {
                $conflict++;
            } elseif ($status === 'skipped') {
                $skipped++;
            } elseif ($status === 'failed') {
                $failed++;
            }
        }
        echo '<section class="wcpm-panel wcpm-preview" id="wcpm-bulk-preview"><h2>' . esc_html__('پیش‌نمایش کامل عملیات', 'woo-product-operations') . '</h2>';
        echo '<p class="wcpm-meta">' . esc_html(sprintf(
            /* translators: 1: rule summary, 2: pending count, 3: skipped count, 4: conflict count, 5: failed count. */
            __('قاعده: %1$s · در انتظار اعمال: %2$d · ردشده: %3$d · تعارض: %4$d · ناموفق: %5$d', 'woo-product-operations'),
            Pricing::ruleSummary($rule),
            $pending,
            $skipped,
            $conflict,
            $failed
        )) . '</p>';
        $selectedSkipped = is_array($plan['skipped'] ?? null) ? $plan['skipped'] : [];
        if ($selectedSkipped !== []) {
            $reasons = [];
            foreach (array_slice($selectedSkipped, 0, 20) as $skip) {
                if (is_array($skip)) {
                    $reasons[] = sprintf(
                        /* translators: 1: selected ID, 2: reason. */
                        __('#%1$d: %2$s', 'woo-product-operations'),
                        (int) ($skip['id'] ?? 0),
                        (string) ($skip['reason'] ?? '')
                    );
                }
            }
            echo '<p class="wcpm-warning">' . esc_html__('انتخاب‌های ردشده: ', 'woo-product-operations') . esc_html(implode(' | ', $reasons)) . '</p>';
        }
        if ($conflict > 0) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('موارد متعارض هرگز بازنویسی نمی‌شوند و در عملیات به‌عنوان تعارض ثبت می‌شوند؛ برای بررسی علت، ستون خطا را ببینید.', 'woo-product-operations') . '</p></div>';
        }
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-product-operations') . '</th><th>' . esc_html__('فیلد', 'woo-product-operations') . '</th><th>' . esc_html__('قبل', 'woo-product-operations') . '</th><th>' . esc_html__('بعد', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('پیام', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        foreach (array_slice($items, 0, 500) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            $variationId = (int) ($item['variation_id'] ?? 0);
            $itemField = (string) ($item['field'] ?? $field);
            $before = is_array($item['before'] ?? null) ? $item['before'] : [];
            $after = is_array($item['after'] ?? null) ? $item['after'] : [];
            $oldValue = (string) ($before[$itemField] ?? '');
            $newValue = (string) ($after[$itemField] ?? '');
            echo '<tr>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . esc_html(Pricing::fieldLabel($itemField)) . '</td>';
            echo '<td>' . esc_html(Admin::money($oldValue)) . '</td>';
            echo '<td><strong>' . esc_html(Admin::money($newValue)) . '</strong></td>';
            echo '<td>' . wp_kses_post(Admin::itemBadge((string) ($item['item_status'] ?? 'pending'))) . '</td>';
            echo '<td><small class="wcpm-error-text">' . esc_html((string) ($item['error'] ?? '')) . '</small></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if ($pending > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-apply-form">';
            echo '<input type="hidden" name="action" value="wcpm_apply_bulk">';
            echo '<input type="hidden" name="preview_token" value="' . esc_attr((string) $preview['token']) . '">';
            Admin::nonceField('wcpm_apply_bulk');
            echo '<p><button class="button button-primary" type="submit" data-confirm="' . esc_attr__('عملیات گروهی قیمت‌گذاری با همین پیش‌نمایش در پس‌زمینه اجرا شود؟', 'woo-product-operations') . '">' . esc_html__('تأیید و اجرای عملیات گروهی', 'woo-product-operations') . '</button></p>';
            echo '<p class="wcpm-muted">' . esc_html__('پیش‌نمایش تا ۵ دقیقه معتبر است. اگر قیمت محصولی تا زمان اجرا تغییر کند، آن مورد به‌عنوان تعارض ثبت و بدون بازنویسی رد می‌شود.', 'woo-product-operations') . '</p>';
            echo '</form>';
        } else {
            echo '<p class="wcpm-warning">' . esc_html__('موردی برای اعمال وجود ندارد؛ پیش‌نمایش جدید با انتخاب یا قاعده دیگر بگیرید.', 'woo-product-operations') . '</p>';
        }
        echo '</section>';
    }
}
