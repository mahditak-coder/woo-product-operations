<?php
/**
 * Scheduled campaigns admin page: preview/create with token, conflict and
 * anti-stacking visibility, explicit stop/end with confirmation.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Campaigns
{
    public const TRANSIENT_PREFIX = 'wcpm_campaign_preview_';
    private const PREVIEW_TTL = 300;

    public static function registerHooks(): void
    {
        add_action('admin_post_wcpm_preview_campaign', [self::class, 'handlePreview']);
        add_action('admin_post_wcpm_create_campaign', [self::class, 'handleCreate']);
        add_action('admin_post_wcpm_stop_campaign', [self::class, 'handleStop']);
    }

    public static function handlePreview(): void
    {
        Admin::guardPost(Admin::CAP_CAMPAIGNS, 'wcpm_preview_campaign');
        $ruleInput = Admin::ruleFromRequest($_POST);
        $capError = Admin::percentCapError($ruleInput);
        if ($capError !== null) {
            Admin::flash('error', $capError);
            Admin::redirect('wcpm-campaigns');
        }
        $startInput = Admin::scalarInput($_POST, 'starts_at');
        $startJalali = trim(Admin::scalarInput($_POST, 'starts_at_jalali'));
        if ($startJalali !== '') {
            $startInput = $startJalali;
        }
        $endInput = Admin::scalarInput($_POST, 'ends_at');
        $endJalali = trim(Admin::scalarInput($_POST, 'ends_at_jalali'));
        if ($endJalali !== '') {
            $endInput = $endJalali;
        }
        $ids = Admin::collectSelectedIds($_POST);
        if (count($ids) > Products::MAX_SELECTION) {
            Admin::flash('error', sprintf(
                /* translators: 1: selected product count, 2: maximum allowed selection. */
                __('تعداد محصولات انتخاب‌شده (%1$d) بیش از سقف مجاز (%2$d) است؛ فیلتر را محدودتر کنید یا انتخاب را به چند بخش تقسیم کنید.', 'woo-product-operations'),
                count($ids),
                Products::MAX_SELECTION
            ));
            Admin::redirect('wcpm-campaigns');
        }
        $preview = Campaigns::preview([
            'name' => sanitize_text_field(Admin::scalarInput($_POST, 'name')),
            'description' => sanitize_textarea_field(Admin::scalarInput($_POST, 'description')),
            'starts_at' => $startInput,
            'ends_at' => $endInput,
            'product_ids' => $ids,
            'rule' => $ruleInput,
        ]);
        if (empty($preview['ok'])) {
            Admin::flash('error', (string) ($preview['error'] ?? __('ساخت پیش‌نمایش کمپین ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm-campaigns');
        }
        set_transient(self::TRANSIENT_PREFIX . get_current_user_id(), [
            'token' => wp_generate_password(32, false, false),
            'preview' => $preview,
            'created_at' => time(),
        ], self::PREVIEW_TTL);
        if (!empty($preview['has_conflicts'])) {
            Admin::flash('warning', __('پیش‌نمایش کمپین آماده شد، اما تعارض دارد؛ تا رفع تعارض، ایجاد کمپین مجاز نیست.', 'woo-product-operations'));
        } elseif ((int) ($preview['pending_count'] ?? 0) === 0) {
            Admin::flash('warning', __('پیش‌نمایش کمپین آماده شد، اما هیچ مورد قابل اعمالی ندارد.', 'woo-product-operations'));
        } else {
            Admin::flash('success', __('پیش‌نمایش کمپین آماده شد؛ زمان‌ها، قاعده و اقلام را بررسی و سپس کمپین را زمان‌بندی کنید.', 'woo-product-operations'));
        }
        Admin::redirect('wcpm-campaigns', ['preview' => '1']);
    }

    public static function handleCreate(): void
    {
        Admin::guardPost(Admin::CAP_CAMPAIGNS, 'wcpm_create_campaign');
        $key = self::TRANSIENT_PREFIX . get_current_user_id();
        $stored = get_transient($key);
        $token = Admin::scalarInput($_POST, 'preview_token');
        if (!is_array($stored) || !isset($stored['preview']) || !is_array($stored['preview']) || empty($stored['token'])) {
            Admin::flash('error', __('پیش‌نمایش کمپین معتبر یا منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-product-operations'));
            Admin::redirect('wcpm-campaigns');
        }
        if ($token === '' || !hash_equals((string) $stored['token'], $token)) {
            Admin::flash('error', __('توکن پیش‌نمایش کمپین معتبر نیست.', 'woo-product-operations'));
            Admin::redirect('wcpm-campaigns');
        }
        if ((time() - (int) ($stored['created_at'] ?? 0)) > self::PREVIEW_TTL) {
            delete_transient($key);
            Admin::flash('error', __('پیش‌نمایش کمپین منقضی شده است؛ دوباره پیش‌نمایش بگیرید.', 'woo-product-operations'));
            Admin::redirect('wcpm-campaigns');
        }
        $result = Campaigns::createFromPreview($stored['preview'], get_current_user_id());
        delete_transient($key);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ایجاد کمپین ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm-campaigns');
        }
        $campaignId = (int) ($result['id'] ?? 0);
        Admin::flash('success', sprintf(
            /* translators: %d: campaign ID. */
            __('کمپین #%d با موفقیت زمان‌بندی شد؛ شروع و پایان به‌صورت خودکار طبق منطقه زمانی فروشگاه اجرا می‌شود.', 'woo-product-operations'),
            $campaignId
        ));
        Admin::redirect('wcpm-campaigns', ['view_campaign' => $campaignId]);
    }

    public static function handleStop(): void
    {
        Admin::guardPost(Admin::CAP_CAMPAIGNS, 'wcpm_stop_campaign');
        $campaignId = max(0, (int) Admin::scalarInput($_POST, 'campaign_id'));
        if (empty($_POST['confirm_stop'])) {
            Admin::flash('error', __('برای توقف/پایان کمپین باید کادر تأیید صریح را علامت بزنید.', 'woo-product-operations'));
            Admin::redirect('wcpm-campaigns');
        }
        $result = Campaigns::end($campaignId, true, get_current_user_id());
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('توقف کمپین ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm-campaigns', ['view_campaign' => $campaignId]);
        }
        $status = (string) ($result['status'] ?? '');
        if (!empty($result['operation_id'])) {
            Admin::flash('warning', sprintf(
                /* translators: 1: campaign ID, 2: operation ID. */
                __('توقف کمپین #%1$d آغاز شد؛ عملیات بازگردانی #%2$d فقط قیمت‌هایی را برمی‌گرداند که پس از کمپین تغییر نکرده باشند. اگر قیمت جدیدی ثبت شده باشد، مورد به‌عنوان تعارض نیازمند بازبینی می‌شود.', 'woo-product-operations'),
                $campaignId,
                (int) $result['operation_id']
            ));
        } elseif (!empty($result['ended'])) {
            Admin::flash('success', $status === 'canceled'
                ? __('کمپین لغو شد و هیچ قیمتی تغییر نکرد.', 'woo-product-operations')
                : __('کمپین پایان یافت؛ مورد اعمال‌شده‌ای برای بازگردانی وجود نداشت.', 'woo-product-operations'));
        } else {
            Admin::flash('info', __('وضعیت کمپین تغییر نکرد یا عملیات پایان آن از قبل در جریان است.', 'woo-product-operations'));
        }
        Admin::redirect('wcpm-campaigns', ['view_campaign' => $campaignId]);
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_CAMPAIGNS);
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
        $timezone = wp_timezone();
        $timezoneName = $timezone->getName();
        $nowLocal = Schedule::fromUtc(Plugin::nowUtc(), $timezone);

        echo '<div class="wrap wcpm-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('کمپین‌های زمان‌بندی‌شده', 'woo-product-operations'),
            __('کمپین با پیش‌نمایش اجباری ساخته می‌شود؛ زمان‌ها به منطقه زمانی فروشگاه تفسیر و به UTC ذخیره می‌شوند. کمپین‌ها روی یک محصول انباشته نمی‌شوند و پایان/توقف، قیمت‌های تغییرکرده را بازنویسی نمی‌کند.', 'woo-product-operations')
        );
        if (!Plugin::asAvailable()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Action Scheduler در دسترس نیست؛ زمان‌بندی کمپین غیرفعال است و هیچ پردازش سنگینی در درخواست عادی انجام نمی‌شود.', 'woo-product-operations') . '</p></div>';
        }
        echo '<p class="wcpm-meta">' . esc_html(sprintf(
            /* translators: 1: store timezone name, 2: current store local time. */
            __('منطقه زمانی فروشگاه: %1$s · زمان فعلی فروشگاه: %2$s', 'woo-product-operations'),
            $timezoneName,
            $nowLocal
        )) . '</p>';

        echo '<form method="get" class="wcpm-panel wcpm-filter-form"><input type="hidden" name="page" value="wcpm-campaigns">';
        echo '<h2>' . esc_html__('فیلتر محصولات برای انتخاب', 'woo-product-operations') . '</h2>';
        echo '<label for="wcpm-camp-s">' . esc_html__('جست‌وجو', 'woo-product-operations') . '</label> ';
        echo '<input type="search" id="wcpm-camp-s" name="s" value="' . esc_attr($search) . '"> ';
        echo '<label for="wcpm-camp-type">' . esc_html__('نوع', 'woo-product-operations') . '</label> ';
        echo '<select id="wcpm-camp-type" name="type"><option value="all"' . selected($type, 'all', false) . '>' . esc_html__('همه', 'woo-product-operations') . '</option><option value="simple"' . selected($type, 'simple', false) . '>' . esc_html__('ساده', 'woo-product-operations') . '</option><option value="variable"' . selected($type, 'variable', false) . '>' . esc_html__('متغیر', 'woo-product-operations') . '</option></select> ';
        Admin::categoryDropdown($cat);
        submit_button(__('اعمال فیلتر', 'woo-product-operations'), 'secondary', '', false);
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-panel wcpm-form">';
        echo '<input type="hidden" name="action" value="wcpm_preview_campaign">';
        Admin::nonceField('wcpm_preview_campaign');
        echo '<h2>' . esc_html__('ساخت کمپین جدید (ابتدا پیش‌نمایش)', 'woo-product-operations') . '</h2>';
        echo '<div class="wcpm-form-grid">';
        echo '<p><label for="wcpm-camp-name"><strong>' . esc_html__('نام کمپین', 'woo-product-operations') . '</strong></label><br>';
        echo '<input type="text" id="wcpm-camp-name" name="name" maxlength="190" required class="regular-text"></p>';
        echo '<p><label for="wcpm-camp-start"><strong>' . esc_html__('شروع (میلادی، به وقت فروشگاه)', 'woo-product-operations') . '</strong></label><br>';
        echo '<input type="datetime-local" id="wcpm-camp-start" name="starts_at" step="1" dir="ltr"></p>';
        echo '<p><label for="wcpm-camp-start-j"><strong>' . esc_html__('یا شروع شمسی (مثال: ۱۴۰۵/۱۰/۰۶ ۲۰:۳۰)', 'woo-product-operations') . '</strong></label><br>';
        echo '<input type="text" id="wcpm-camp-start-j" name="starts_at_jalali" placeholder="1405/10/06 20:30" class="regular-text" dir="ltr"></p>';
        echo '<p><label for="wcpm-camp-end"><strong>' . esc_html__('پایان (میلادی، به وقت فروشگاه)', 'woo-product-operations') . '</strong></label><br>';
        echo '<input type="datetime-local" id="wcpm-camp-end" name="ends_at" step="1" dir="ltr"></p>';
        echo '<p><label for="wcpm-camp-end-j"><strong>' . esc_html__('یا پایان شمسی (مثال: ۱۴۰۵/۱۰/۰۸ ۲۳:۵۹)', 'woo-product-operations') . '</strong></label><br>';
        echo '<input type="text" id="wcpm-camp-end-j" name="ends_at_jalali" placeholder="1405/10/08 23:59" class="regular-text" dir="ltr"></p>';
        echo '</div>';
        echo '<p class="wcpm-muted">' . esc_html__('اگر فیلد شمسی پر شود، تاریخ شمسی جای فیلد میلادی استفاده می‌شود. ارقام فارسی هم پذیرفته می‌شوند.', 'woo-product-operations') . '</p>';
        echo '<p><label for="wcpm-camp-desc"><strong>' . esc_html__('توضیح (اختیاری)', 'woo-product-operations') . '</strong></label><br>';
        echo '<textarea id="wcpm-camp-desc" name="description" rows="2" maxlength="2000" class="large-text"></textarea></p>';
        echo '<h3>' . esc_html__('قاعده قیمت کمپین', 'woo-product-operations') . '</h3>';
        Admin::renderRuleFields();
        echo '<h3>' . esc_html__('محصولات کمپین', 'woo-product-operations') . '</h3>';
        Admin::filterSelectionFields($search, $type, $cat);
        Admin::renderQuickSearch([]);
        Admin::renderProductPicker($list, 'wcpm-campaigns', $search, $type, $cat);
        echo '<p><button class="button button-primary" type="submit">' . esc_html__('ساخت پیش‌نمایش کمپین (بدون تغییر قیمت)', 'woo-product-operations') . '</button></p>';
        echo '</form>';

        $stored = get_transient(self::TRANSIENT_PREFIX . get_current_user_id());
        if (is_array($stored) && isset($stored['preview']) && is_array($stored['preview'])) {
            if ((time() - (int) ($stored['created_at'] ?? 0)) > self::PREVIEW_TTL) {
                delete_transient(self::TRANSIENT_PREFIX . get_current_user_id());
            } else {
                self::renderPreview($stored);
            }
        }

        $viewId = isset($_GET['view_campaign']) ? max(0, (int) $_GET['view_campaign']) : 0;
        if ($viewId > 0) {
            self::renderCampaignDetail($viewId);
        }

        $status = isset($_GET['status']) && is_scalar($_GET['status']) ? sanitize_key((string) $_GET['status']) : '';
        $statusFilter = in_array($status, Campaigns::STATUSES, true) ? $status : '';
        $listPage = isset($_GET['campaign_page']) ? max(1, (int) $_GET['campaign_page']) : 1;
        $result = Campaigns::query(['status' => $statusFilter], $listPage, 20);

        echo '<section class="wcpm-panel"><h2>' . esc_html__('فهرست کمپین‌ها', 'woo-product-operations') . '</h2>';
        echo '<form method="get" class="wcpm-filter-form"><input type="hidden" name="page" value="wcpm-campaigns">';
        echo '<input type="hidden" name="s" value="' . esc_attr($search) . '"><input type="hidden" name="type" value="' . esc_attr($type) . '">';
        echo '<label for="wcpm-camp-status">' . esc_html__('وضعیت', 'woo-product-operations') . '</label> ';
        echo '<select id="wcpm-camp-status" name="status"><option value="">' . esc_html__('همه وضعیت‌ها', 'woo-product-operations') . '</option>';
        foreach (Campaigns::STATUSES as $option) {
            echo '<option value="' . esc_attr($option) . '"' . selected($statusFilter, $option, false) . '>' . esc_html(Campaigns::statusLabel($option)) . '</option>';
        }
        echo '</select> ';
        submit_button(__('اعمال فیلتر', 'woo-product-operations'), 'secondary', '', false);
        echo '</form>';
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th>#</th><th>' . esc_html__('نام', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('قاعده', 'woo-product-operations') . '</th><th>' . esc_html__('شروع (فروشگاه)', 'woo-product-operations') . '</th><th>' . esc_html__('پایان (فروشگاه)', 'woo-product-operations') . '</th><th>' . esc_html__('اقدام‌ها', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        if ($result['items'] === []) {
            echo '<tr><td colspan="7" class="wcpm-muted">' . esc_html__('کمپینی ثبت نشده است.', 'woo-product-operations') . '</td></tr>';
        }
        foreach ($result['items'] as $campaign) {
            $id = (int) $campaign->id;
            $campaignStatus = (string) $campaign->status;
            $rule = Campaigns::campaignRule($campaign);
            echo '<tr>';
            echo '<td>' . esc_html((string) $id) . '</td>';
            echo '<td><a href="' . esc_url(admin_url('admin.php?page=wcpm-campaigns&view_campaign=' . $id)) . '"><strong>' . esc_html((string) $campaign->name) . '</strong></a>' . ((string) ($campaign->description ?? '') !== '' ? '<br><small>' . esc_html((string) $campaign->description) . '</small>' : '') . '</td>';
            echo '<td>' . wp_kses_post(Admin::campaignBadge($campaignStatus)) . '</td>';
            echo '<td>' . esc_html($rule !== null ? Pricing::ruleSummary($rule) : __('قاعده نامعتبر', 'woo-product-operations')) . '</td>';
            echo '<td><span dir="ltr">' . esc_html(Schedule::formatForStore((string) $campaign->starts_at_utc)) . '</span><br><small>' . esc_html__('شمسی:', 'woo-product-operations') . ' <span dir="ltr">' . esc_html(Admin::faDigits(Jalali::formatUtc((string) $campaign->starts_at_utc))) . '</span></small></td>';
            echo '<td><span dir="ltr">' . esc_html(Schedule::formatForStore((string) $campaign->ends_at_utc)) . '</span><br><small>' . esc_html__('شمسی:', 'woo-product-operations') . ' <span dir="ltr">' . esc_html(Admin::faDigits(Jalali::formatUtc((string) $campaign->ends_at_utc))) . '</span></small></td>';
            echo '<td class="wcpm-actions">';
            if (in_array($campaignStatus, Campaigns::ACTIVE_STATUSES, true)) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-inline-form">';
                echo '<input type="hidden" name="action" value="wcpm_stop_campaign">';
                echo '<input type="hidden" name="campaign_id" value="' . esc_attr((string) $id) . '">';
                Admin::nonceField('wcpm_stop_campaign');
                echo '<label class="wcpm-confirm-line"><input type="checkbox" name="confirm_stop" value="1" required> ' . esc_html__('تأیید توقف', 'woo-product-operations') . '</label> ';
                echo '<button class="button button-small wcpm-danger" type="submit" data-confirm="' . esc_attr__('کمپین متوقف/پایان داده شود؟ قیمت‌های بدون تغییر جدید بازگردانده می‌شوند.', 'woo-product-operations') . '">' . esc_html($campaignStatus === 'scheduled' ? __('لغو کمپین', 'woo-product-operations') : __('توقف/پایان', 'woo-product-operations')) . '</button></form>';
            } else {
                echo '—';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        Admin::renderPagination($result['page'], $result['pages'], $result['total'], [
            'page' => 'wcpm-campaigns',
            'status' => $statusFilter,
            's' => $search,
            'type' => $type,
        ], 'campaign_page');
        echo '</section>';
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $stored
     */
    private static function renderPreview(array $stored): void
    {
        $preview = $stored['preview'];
        $rule = is_array($preview['rule'] ?? null) ? $preview['rule'] : [];
        $items = is_array($preview['items'] ?? null) ? $preview['items'] : [];
        $hasConflicts = !empty($preview['has_conflicts']);
        $pending = (int) ($preview['pending_count'] ?? 0);
        echo '<section class="wcpm-panel wcpm-preview" id="wcpm-campaign-preview"><h2>' . esc_html__('پیش‌نمایش کمپین', 'woo-product-operations') . '</h2>';
        echo '<p class="wcpm-meta">' . esc_html(sprintf(
            /* translators: 1: campaign name, 2: rule summary, 3: start local, 4: end local, 5: timezone name. */
            __('نام: %1$s · قاعده: %2$s · شروع: %3$s تا %4$s (%5$s)', 'woo-product-operations'),
            (string) ($preview['name'] ?? ''),
            Pricing::ruleSummary($rule),
            (string) ($preview['starts_at_local'] ?? ''),
            (string) ($preview['ends_at_local'] ?? ''),
            (string) ($preview['store_timezone'] ?? '')
        )) . '</p>';
        echo '<p class="wcpm-meta"><small dir="ltr">UTC: ' . esc_html((string) ($preview['starts_at_utc'] ?? '')) . ' → ' . esc_html((string) ($preview['ends_at_utc'] ?? '')) . '</small></p>';
        $jalaliStart = Jalali::formatUtc((string) ($preview['starts_at_utc'] ?? ''));
        $jalaliEnd = Jalali::formatUtc((string) ($preview['ends_at_utc'] ?? ''));
        if ($jalaliStart !== '' && $jalaliEnd !== '') {
            echo '<p class="wcpm-meta">' . esc_html__('شمسی:', 'woo-product-operations') . ' <span dir="ltr">' . esc_html(Admin::faDigits($jalaliStart)) . ' ← ' . esc_html(Admin::faDigits($jalaliEnd)) . '</span></p>';
        }
        echo '<p>' . esc_html(Admin::faDigits(sprintf(
            /* translators: 1: pending count, 2: skipped count. */
            __('در انتظار اعمال: %1$d · ردشده: %2$d', 'woo-product-operations'),
            $pending,
            (int) ($preview['skipped_count'] ?? 0)
        ))) . '</p>';
        $skippedSelection = is_array($preview['skipped_selection'] ?? null) ? $preview['skipped_selection'] : [];
        if ($skippedSelection !== []) {
            $reasons = [];
            foreach (array_slice($skippedSelection, 0, 20) as $skip) {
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
        if ($hasConflicts) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('تعارض قیمت/کمپین شناسایی شد. ایجاد کمپین تا رفع تعارض و پیش‌نمایش مجدد مجاز نیست.', 'woo-product-operations') . '</p></div>';
        }
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-product-operations') . '</th><th>' . esc_html__('فیلد', 'woo-product-operations') . '</th><th>' . esc_html__('قبل', 'woo-product-operations') . '</th><th>' . esc_html__('بعد (کمپین)', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('پیام', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        foreach (array_slice($items, 0, 500) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = (int) ($item['product_id'] ?? 0);
            $variationId = (int) ($item['variation_id'] ?? 0);
            $field = (string) ($item['field'] ?? 'regular_price');
            $before = is_array($item['before'] ?? null) ? $item['before'] : [];
            $after = is_array($item['after'] ?? null) ? $item['after'] : [];
            $oldValue = (string) ($before[$field] ?? '');
            $newValue = (string) ($after[$field] ?? '');
            echo '<tr>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . esc_html(Pricing::fieldLabel($field)) . '</td>';
            echo '<td>' . esc_html(Admin::money($oldValue)) . '</td>';
            echo '<td><strong>' . esc_html(Admin::money($newValue)) . '</strong></td>';
            echo '<td>' . wp_kses_post(Admin::itemBadge((string) ($item['item_status'] ?? 'pending'))) . '</td>';
            echo '<td><small class="wcpm-error-text">' . esc_html((string) ($item['error'] ?? '')) . '</small></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if (!$hasConflicts && $pending > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-apply-form">';
            echo '<input type="hidden" name="action" value="wcpm_create_campaign">';
            echo '<input type="hidden" name="preview_token" value="' . esc_attr((string) $stored['token']) . '">';
            Admin::nonceField('wcpm_create_campaign');
            echo '<p><button class="button button-primary" type="submit" data-confirm="' . esc_attr__('کمپین با همین پیش‌نمایش زمان‌بندی شود؟', 'woo-product-operations') . '">' . esc_html__('تأیید و زمان‌بندی کمپین', 'woo-product-operations') . '</button></p>';
            echo '<p class="wcpm-muted">' . esc_html__('پیش‌نمایش تا ۵ دقیقه معتبر است. در زمان شروع، اگر قیمت محصولی تغییر کرده باشد یا عملیات فعالی روی آن باشد، آن مورد تعارض ثبت می‌شود و کمپین نیازمند بازبینی می‌گردد.', 'woo-product-operations') . '</p>';
            echo '</form>';
        } elseif (!$hasConflicts) {
            echo '<p class="wcpm-warning">' . esc_html__('مورد قابل اعمالی وجود ندارد؛ محصولات/قاعده یا بازه زمانی را تغییر دهید.', 'woo-product-operations') . '</p>';
        }
        echo '</section>';
    }

    private static function renderCampaignDetail(int $campaignId): void
    {
        $campaign = Campaigns::get($campaignId);
        if (!$campaign) {
            echo '<section class="wcpm-panel"><p class="wcpm-muted">' . esc_html__('کمپین انتخابی پیدا نشد.', 'woo-product-operations') . '</p></section>';
            return;
        }
        $rule = Campaigns::campaignRule($campaign);
        $items = Campaigns::items($campaignId);
        echo '<section class="wcpm-panel" id="wcpm-campaign-detail"><h2>' . esc_html(sprintf(
            /* translators: 1: campaign ID, 2: campaign name. */
            __('جزئیات کمپین #%1$d: %2$s', 'woo-product-operations'),
            $campaignId,
            (string) $campaign->name
        )) . '</h2>';
        echo '<p class="wcpm-meta">' . esc_html(sprintf(
            /* translators: 1: status label, 2: rule summary, 3: created UTC, 4: finished UTC. */
            __('وضعیت: %1$s · قاعده: %2$s · ایجاد (UTC): %3$s · پایان (UTC): %4$s', 'woo-product-operations'),
            Campaigns::statusLabel((string) $campaign->status),
            $rule !== null ? Pricing::ruleSummary($rule) : __('قاعده نامعتبر', 'woo-product-operations'),
            (string) $campaign->created_at,
            (string) ($campaign->finished_at ?? '—')
        )) . '</p>';
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('قبل (Regular / Sale)', 'woo-product-operations') . '</th><th>' . esc_html__('بعد (Regular / Sale)', 'woo-product-operations') . '</th><th>' . esc_html__('اعمال/بازگردانی (UTC)', 'woo-product-operations') . '</th><th>' . esc_html__('پیام', 'woo-product-operations') . '</th>';
        echo '</tr></thead><tbody>';
        if ($items === []) {
            echo '<tr><td colspan="6" class="wcpm-muted">' . esc_html__('قلمی برای این کمپین ثبت نشده است.', 'woo-product-operations') . '</td></tr>';
        }
        foreach (array_slice($items, 0, 500) as $item) {
            $productId = (int) $item->product_id;
            $variationId = (int) $item->variation_id;
            echo '<tr>';
            echo '<td><strong>' . esc_html(Products::label($productId, $variationId)) . '</strong><br><small dir="ltr">#' . esc_html((string) $productId) . ($variationId > 0 ? ' / #' . esc_html((string) $variationId) : '') . '</small></td>';
            echo '<td>' . wp_kses_post(Admin::itemBadge((string) $item->item_status)) . '</td>';
            echo '<td>' . esc_html(Admin::money((string) ($item->before_regular ?? ''))) . ' / ' . esc_html(Admin::money((string) ($item->before_sale ?? ''))) . '</td>';
            echo '<td>' . esc_html(Admin::money((string) ($item->after_regular ?? ''))) . ' / ' . esc_html(Admin::money((string) ($item->after_sale ?? ''))) . '</td>';
            echo '<td><small>' . esc_html__('اعمال:', 'woo-product-operations') . ' <span dir="ltr">' . esc_html((string) ($item->applied_at ?? '—')) . '</span><br>' . esc_html__('بازگردانی:', 'woo-product-operations') . ' <span dir="ltr">' . esc_html((string) ($item->restored_at ?? '—')) . '</span></small></td>';
            echo '<td><small class="wcpm-error-text">' . esc_html((string) ($item->error ?? '')) . '</small></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></section>';
    }
}
