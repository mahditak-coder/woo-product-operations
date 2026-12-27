<?php
/**
 * Operations dashboard, limited settings (uninstall data policy) and the
 * explicit one-time read-only legacy migration wizard.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Dashboard
{
    public const PREFLIGHT_TRANSIENT = 'wcpm_migration_preflight_';
    private const PREFLIGHT_TTL = 1800;
    /**
     * @return array<string, string>
     */
    private static function stepLabels(): array
    {
        return [
            'campaigns' => __('کمپین‌ها', 'woo-product-operations'),
            'campaign_items' => __('اقلام کمپین', 'woo-product-operations'),
            'price_history' => __('تاریخچه قیمت', 'woo-product-operations'),
            'batches' => __('عملیات گروهی', 'woo-product-operations'),
            'batch_items' => __('اقلام عملیات گروهی', 'woo-product-operations'),
        ];
    }

    public static function registerHooks(): void
    {
        add_action('admin_post_wcpm_save_settings', [self::class, 'handleSaveSettings']);
        add_action('admin_post_wcpm_migration_preflight', [self::class, 'handleMigrationPreflight']);
        add_action('admin_post_wcpm_migration_run', [self::class, 'handleMigrationRun']);
    }

    public static function handleSaveSettings(): void
    {
        Admin::guardPost(Admin::CAP_RESTORE, 'wcpm_save_settings');
        $delete = !empty($_POST['delete_data_on_uninstall']) ? 'yes' : 'no';
        if ($delete === 'yes' && empty($_POST['confirm_delete'])) {
            Admin::flash('error', __('برای فعال‌کردن حذف داده در Uninstall باید کادر تأیید صریح را علامت بزنید.', 'woo-product-operations'));
            Admin::redirect('wcpm');
        }
        $previous = (string) get_option(Install::DELETE_OPTION, 'no');
        update_option(Install::DELETE_OPTION, $delete, false);
        $maxPercentRaw = trim(Admin::scalarInput($_POST, 'max_percent_decrease', '0'));
        $maxPercent = is_numeric($maxPercentRaw) ? (float) $maxPercentRaw : 0.0;
        $maxPercent = max(0.0, min(100.0, $maxPercent));
        $maxPercentStored = rtrim(rtrim(number_format($maxPercent, 2, '.', ''), '0'), '.');
        if ($maxPercentStored === '') {
            $maxPercentStored = '0';
        }
        update_option(Install::OPTION_MAX_PERCENT, $maxPercentStored, false);
        $retentionRaw = trim(Admin::scalarInput($_POST, 'retention_days', '0'));
        $retention = is_numeric($retentionRaw) ? (int) $retentionRaw : 0;
        $retention = max(0, min(3650, $retention));
        update_option(Install::OPTION_RETENTION_DAYS, (string) $retention, false);
        Events::log('settings_saved', $delete === 'yes'
            ? __('گزینه حذف داده این افزونه در Uninstall فعال شد.', 'woo-product-operations')
            : __('گزینه حذف داده این افزونه در Uninstall غیرفعال شد (حفظ داده پیش‌فرض).', 'woo-product-operations'), [
                'previous' => $previous,
                'current' => $delete,
                'max_percent_decrease' => $maxPercentStored,
                'retention_days' => $retention,
            ]);
        Admin::flash('success', $delete === 'yes'
            ? __('تنظیمات ذخیره شد: در Uninstall فقط داده‌های همین افزونه (wcpm_*) حذف می‌شوند و داده‌های افزونه قدیمی osh_* هرگز لمس نمی‌شوند.', 'woo-product-operations')
            : __('تنظیمات ذخیره شد: داده‌های این افزونه در Uninstall حفظ می‌شوند (پیش‌فرض امن).', 'woo-product-operations'));
        Admin::redirect('wcpm');
    }

    public static function handleMigrationPreflight(): void
    {
        Admin::guardPost(Admin::CAP_RESTORE, 'wcpm_migration_preflight');
        $report = Migration::preflight();
        set_transient(self::PREFLIGHT_TRANSIENT . get_current_user_id(), [
            'time' => time(),
            'can_run' => !empty($report['can_run']),
        ], self::PREFLIGHT_TTL);
        Events::log('migration_preflight', __('پیش‌بررسی فقط‌خواندنی مهاجرت داده قدیمی اجرا شد؛ داده‌های osh_* تغییر نکردند.', 'woo-product-operations'), [
            'tables' => $report['tables'] ?? [],
            'eligible_history' => (int) ($report['eligible_history'] ?? 0),
            'excluded_history' => (int) ($report['excluded_history'] ?? 0),
            'active_campaigns' => (int) ($report['active_campaigns'] ?? 0),
            'pending_batches' => (int) ($report['pending_batches'] ?? 0),
            'legacy_plugin_active' => !empty($report['legacy_plugin_active']),
        ]);
        if (!empty($report['legacy_plugin_active'])) {
            Admin::flash('error', __('پیش‌بررسی انجام شد، اما افزونه قدیمی OmniSeller Hub فعال است. پیش از مهاجرت آن را غیرفعال کنید (نه حذف).', 'woo-product-operations'));
            Admin::redirect('wcpm', ['migration_preflight' => '1']);
        }
        if (empty($report['can_run'])) {
            Admin::flash('warning', __('پیش‌بررسی انجام شد، اما جدول‌های داده قدیمی osh_* پیدا نشد؛ مهاجرتی لازم نیست.', 'woo-product-operations'));
            Admin::redirect('wcpm', ['migration_preflight' => '1']);
        }
        Admin::flash('success', sprintf(
            /* translators: 1: eligible history rows, 2: active campaigns, 3: pending batches. */
            __('پیش‌بررسی کامل شد: %1$d ردیف تاریخچه ووکامرس قابل کپی، %2$d کمپین فعال قدیمی (به‌صورت نیازمند بازبینی) و %3$d عملیات ناتمام (بدون ادامه خودکار). پیش از اجرا از پایگاه‌داده پشتیبان بگیرید.', 'woo-product-operations'),
            (int) ($report['eligible_history'] ?? 0),
            (int) ($report['active_campaigns'] ?? 0),
            (int) ($report['pending_batches'] ?? 0)
        ));
        Admin::redirect('wcpm', ['migration_preflight' => '1']);
    }

    public static function handleMigrationRun(): void
    {
        Admin::guardPost(Admin::CAP_RESTORE, 'wcpm_migration_run');
        if (empty($_POST['confirm_migration'])) {
            Admin::flash('error', __('برای اجرای مهاجرت باید تأیید صریح (پشتیبان‌گیری + غیرفعال‌بودن افزونه قدیمی) را علامت بزنید.', 'woo-product-operations'));
            Admin::redirect('wcpm');
        }
        $preflight = get_transient(self::PREFLIGHT_TRANSIENT . get_current_user_id());
        if (!is_array($preflight) || empty($preflight['time']) || (time() - (int) $preflight['time']) > self::PREFLIGHT_TTL) {
            Admin::flash('error', __('ابتدا «پیش‌بررسی مهاجرت» را اجرا کنید؛ اجرای مهاجرت بدون پیش‌بررسی تازه مجاز نیست.', 'woo-product-operations'));
            Admin::redirect('wcpm');
        }
        $result = Migration::run();
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('اجرای مهاجرت ناموفق بود.', 'woo-product-operations')));
            Admin::redirect('wcpm');
        }
        if (!empty($result['completed'])) {
            delete_transient(self::PREFLIGHT_TRANSIENT . get_current_user_id());
            Admin::flash('success', __('مهاجرت یک‌باره داده قدیمی تکمیل شد. عملیات ناتمام قدیمی به‌صورت تاریخی/نیازمند بازبینی منتقل شدند و ادامه خودکار ندارند؛ داده‌های osh_* بدون تغییر باقی مانده‌اند.', 'woo-product-operations'));
            Admin::redirect('wcpm', ['migration' => '1']);
        }
        $state = is_array($result['state'] ?? null) ? $result['state'] : Migration::state();
        Admin::flash('warning', sprintf(
            /* translators: %s: next migration step label. */
            __('یک دسته مهاجرت اجرا شد و مهاجرت هنوز کامل نیست؛ مرحله بعد: %s. برای ادامه دوباره «ادامه مهاجرت» را بزنید.', 'woo-product-operations'),
            self::nextOpenStepLabel($state)
        ));
        Admin::redirect('wcpm', ['migration' => '1']);
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function nextOpenStepLabel(array $state): string
    {
        $steps = is_array($state['steps'] ?? null) ? $state['steps'] : [];
        foreach (self::stepLabels() as $step => $label) {
            if (empty($steps[$step]['done'])) {
                return $label;
            }
        }
        return __('در حال نهایی‌سازی', 'woo-product-operations');
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PRICING);
        $operationCounts = Operations::dashboardCounts();
        $campaignCounts = Campaigns::dashboardCounts();
        $history = History::query([], 1, 1);
        $recentOperations = Operations::query([], 1, 10);
        $events = Events::recent(15);
        $canAdminister = current_user_can(Admin::CAP_RESTORE);

        echo '<div class="wrap wcpm-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('داشبورد عملیات محصول', 'woo-product-operations'),
            __('قیمت‌گذاری گروهی و کمپین‌های زمان‌بندی‌شده با پیش‌نمایش اجباری، اجرای دسته‌ای قابل ادامه، تاریخچه کامل و بازگردانی امن؛ کاملاً مستقل از پیام‌رسان‌ها.', 'woo-product-operations')
        );
        if (!Plugin::asAvailable()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Action Scheduler در دسترس نیست؛ عملیات گروهی/کمپین ایجاد نمی‌شود و هیچ پردازش سنگینی در درخواست عادی اجرا نمی‌شود. برای فعال‌سازی اجرای پس‌زمینه، زمان‌بند Action Scheduler را فعال کنید.', 'woo-product-operations') . '</p></div>';
        }
        if (!Plugin::wooActive()) {
            echo '<div class="notice notice-error"><p>' . esc_html__('WooCommerce فعال نیست؛ صفحات قابل مشاهده‌اند اما عملیات قیمت‌گذاری کار نمی‌کند.', 'woo-product-operations') . '</p></div>';
        }

        echo '<div class="wcpm-cards">';
        Admin::statCard(__('کل عملیات', 'woo-product-operations'), (string) $operationCounts['total']);
        Admin::statCard(__('عملیات فعال', 'woo-product-operations'), (string) $operationCounts['active'], __('در انتظار یا در حال اجرا', 'woo-product-operations'));
        Admin::statCard(__('نیازمند توجه', 'woo-product-operations'), (string) $operationCounts['failed'], __('ناموفق، نسبی یا نیازمند بازبینی', 'woo-product-operations'));
        Admin::statCard(__('تعارض قیمت', 'woo-product-operations'), (string) $operationCounts['conflicts'], __('هرگز بازنویسی نمی‌شود', 'woo-product-operations'));
        Admin::statCard(__('کل کمپین‌ها', 'woo-product-operations'), (string) $campaignCounts['total']);
        Admin::statCard(__('کمپین‌های زمان‌بندی‌شده', 'woo-product-operations'), (string) $campaignCounts['scheduled']);
        Admin::statCard(__('کمپین‌های در حال اجرا', 'woo-product-operations'), (string) $campaignCounts['running']);
        Admin::statCard(__('کمپین نیازمند بازبینی', 'woo-product-operations'), (string) $campaignCounts['needs_review']);
        Admin::statCard(__('ردیف‌های تاریخچه قیمت', 'woo-product-operations'), (string) (int) ($history['total'] ?? 0));
        echo '</div>';

        echo '<div class="wcpm-panel"><h2>' . esc_html__('دسترسی سریع', 'woo-product-operations') . '</h2><div class="wcpm-button-row">';
        echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=wcpm-bulk')) . '">' . esc_html__('قیمت‌گذاری گروهی', 'woo-product-operations') . '</a>';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=wcpm-campaigns')) . '">' . esc_html__('کمپین‌ها', 'woo-product-operations') . '</a>';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=wcpm-history')) . '">' . esc_html__('تاریخچه قیمت', 'woo-product-operations') . '</a>';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=wcpm-reports')) . '">' . esc_html__('گزارش عملیات', 'woo-product-operations') . '</a>';
        echo '</div></div>';

        echo '<div class="wcpm-panel"><h2>' . esc_html__('عملیات اخیر', 'woo-product-operations') . '</h2>';
        if (($recentOperations['items'] ?? []) === []) {
            echo '<p class="wcpm-muted">' . esc_html__('هنوز عملیاتی ثبت نشده است.', 'woo-product-operations') . '</p>';
        } else {
            echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr>';
            echo '<th>#</th><th>' . esc_html__('نوع', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('پیشرفت', 'woo-product-operations') . '</th><th>' . esc_html__('ناموفق/تعارض', 'woo-product-operations') . '</th><th>' . esc_html__('ایجاد (UTC)', 'woo-product-operations') . '</th><th>' . esc_html__('اقدام', 'woo-product-operations') . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($recentOperations['items'] as $operation) {
                $id = (int) $operation->id;
                echo '<tr>';
                echo '<td>' . esc_html((string) $id) . '</td>';
                echo '<td>' . esc_html(Operations::typeLabel((string) $operation->type)) . '</td>';
                echo '<td>' . wp_kses_post(Admin::operationBadge((string) $operation->status)) . '</td>';
                echo '<td><span dir="ltr">' . esc_html((string) (int) $operation->processed . ' / ' . (string) (int) $operation->total) . '</span></td>';
                echo '<td>' . esc_html(Admin::faDigits((string) (int) $operation->failed)) . '</td>';
                echo '<td dir="ltr">' . esc_html((string) $operation->created_at) . '</td>';
                echo '<td><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wcpm-reports&operation_id=' . $id)) . '">' . esc_html__('مشاهده', 'woo-product-operations') . '</a></td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';

        echo '<div class="wcpm-panel"><h2>' . esc_html__('رخدادهای اخیر', 'woo-product-operations') . '</h2>';
        Admin::renderEventTable($events);
        echo '</div>';

        if ($canAdminister) {
            self::renderSettings();
            self::renderMigration();
        } else {
            echo '<div class="wcpm-panel"><h2>' . esc_html__('تنظیمات و مهاجرت', 'woo-product-operations') . '</h2><p class="wcpm-muted">' . esc_html__('تغییر سیاست حذف داده و مهاجرت داده قدیمی فقط برای مدیر با قابلیت اختصاصی بازگردانی قیمت (Administrator) در دسترس است.', 'woo-product-operations') . '</p></div>';
        }
        echo '</div>';
    }

    private static function renderSettings(): void
    {
        $delete = (string) get_option(Install::DELETE_OPTION, 'no');
        echo '<section class="wcpm-panel"><h2>' . esc_html__('تنظیمات محدود این افزونه', 'woo-product-operations') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-form">';
        echo '<input type="hidden" name="action" value="wcpm_save_settings">';
        Admin::nonceField('wcpm_save_settings');
        echo '<p><label><input type="checkbox" name="delete_data_on_uninstall" value="1"' . checked($delete, 'yes', false) . '> ' . esc_html__('در صورت Uninstall، داده‌های همین افزونه (جدول‌ها، Optionها، Transientها و متاهای wcpm_) حذف شوند.', 'woo-product-operations') . '</label></p>';
        echo '<p><label class="wcpm-confirm-line"><input type="checkbox" name="confirm_delete" value="1"> ' . esc_html__('تأیید صریح می‌کنم که حذف داده در Uninstall فعال شود (پیش‌فرض: حفظ کامل داده).', 'woo-product-operations') . '</label></p>';
        $maxPercent = (string) get_option(Install::OPTION_MAX_PERCENT, '0');
        $retention = (string) get_option(Install::OPTION_RETENTION_DAYS, '0');
        echo '<p><label for="wcpm-max-percent"><strong>' . esc_html__('سقف کاهش درصدی برای نقش‌های غیرمدیر (٪؛ ۰ = بدون سقف)', 'woo-product-operations') . '</strong></label><br>';
        echo '<input type="number" id="wcpm-max-percent" name="max_percent_decrease" min="0" max="100" step="0.01" value="' . esc_attr($maxPercent === '' ? '0' : $maxPercent) . '" class="small-text" dir="ltr"></p>';
        echo '<p class="wcpm-muted">' . esc_html__('مدیر کل (دارای قابلیت بازگردانی قیمت) همیشه بدون سقف است؛ این محدودیت روی کارکنان با دسترسی قیمت‌گذاری یا کمپین اعمال می‌شود.', 'woo-product-operations') . '</p>';
        echo '<p><label for="wcpm-retention"><strong>' . esc_html__('نگهداری رویدادها و عملیات پایان‌یافته (روز؛ ۰ = نگهداری همیشگی)', 'woo-product-operations') . '</strong></label><br>';
        echo '<input type="number" id="wcpm-retention" name="retention_days" min="0" max="3650" step="1" value="' . esc_attr($retention === '' ? '0' : $retention) . '" class="small-text" dir="ltr"></p>';
        echo '<p class="wcpm-muted">' . esc_html__('پاک‌سازی روزانه به‌صورت خودکار انجام می‌شود. تاریخچه قیمت و کمپین‌ها هرگز خودکار حذف نمی‌شوند.', 'woo-product-operations') . '</p>';
        echo '<p class="wcpm-warning">' . esc_html__('در هر حالت، جدول‌ها/Optionها/متاهای افزونه قدیمی osh_* هرگز توسط این افزونه حذف یا تغییر نمی‌شوند. داده‌های افزونه هم‌خانواده دیگر نیز لمس نمی‌شوند.', 'woo-product-operations') . '</p>';
        echo '<p><button class="button button-primary" type="submit" data-confirm="' . esc_attr__('تنظیمات ذخیره شود؟', 'woo-product-operations') . '">' . esc_html__('ذخیره تنظیمات', 'woo-product-operations') . '</button></p>';
        echo '</form></section>';
    }

    private static function renderMigration(): void
    {
        $report = Migration::preflight();
        $state = is_array($report['migration'] ?? null) ? $report['migration'] : Migration::state();
        $status = (string) ($state['status'] ?? 'idle');
        $completed = $status === 'completed';
        $steps = is_array($state['steps'] ?? null) ? $state['steps'] : [];
        $tables = is_array($report['tables'] ?? null) ? $report['tables'] : [];

        echo '<section class="wcpm-panel" id="wcpm-migration"><h2>' . esc_html__('مهاجرت یک‌باره و فقط‌خواندنی داده قدیمی (osh_*)', 'woo-product-operations') . '</h2>';
        echo '<p class="wcpm-muted">' . esc_html__('این بخش فقط داده قدیمی را می‌خواند و هیچ ردیف یا جدول osh_* را تغییر نمی‌دهد و حذف نمی‌کند. تاریخچه قیمت ووکامرس، کمپین‌ها و عملیات گروهی قدیمی یک‌بار کپی می‌شوند؛ کمپین فعال و عملیات ناتمام قدیمی فقط برای بازبینی منتقل می‌شوند و خودکار ادامه نمی‌یابند. اجرای دوباره، داده تکراری نمی‌سازد.', 'woo-product-operations') . '</p>';
        if (!empty($report['legacy_plugin_active'])) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('افزونه قدیمی OmniSeller Hub فعال است. پیش از هر مهاجرت آن را غیرفعال کنید (نه حذف) تا دو موتور قیمت/کمپین هم‌زمان عمل نکنند.', 'woo-product-operations') . '</p></div>';
        }
        echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr><th>' . esc_html__('جدول قدیمی', 'woo-product-operations') . '</th><th>' . esc_html__('وجود', 'woo-product-operations') . '</th><th>' . esc_html__('تعداد ردیف', 'woo-product-operations') . '</th></tr></thead><tbody>';
        foreach ($tables as $name => $info) {
            echo '<tr><td><code>osh_' . esc_html((string) $name) . '</code></td>';
            echo '<td>' . esc_html(!empty($info['exists']) ? __('بله', 'woo-product-operations') : __('خیر', 'woo-product-operations')) . '</td>';
            echo '<td dir="ltr">' . esc_html((string) (int) ($info['count'] ?? 0)) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        $legacyDbVersion = (string) ($report['legacy_db_version'] ?? '');
        if ($legacyDbVersion === '') {
            $legacyDbVersion = '—';
        }
        echo '<p class="wcpm-meta">' . esc_html(sprintf(
            /* translators: 1: eligible history rows, 2: excluded non-WooCommerce history rows, 3: active legacy campaigns, 4: pending legacy batches, 5: legacy db version. */
            __('تاریخچه ووکامرس قابل کپی: %1$d · تاریخچه کانال‌های دیگر (منجمد): %2$d · کمپین فعال قدیمی: %3$d · عملیات ناتمام قدیمی: %4$d · نسخه DB قدیمی: %5$s', 'woo-product-operations'),
            (int) ($report['eligible_history'] ?? 0),
            (int) ($report['excluded_history'] ?? 0),
            (int) ($report['active_campaigns'] ?? 0),
            (int) ($report['pending_batches'] ?? 0),
            $legacyDbVersion
        )) . '</p>';
        echo '<p class="wcpm-meta">' . esc_html(sprintf(
            /* translators: %s: migration status. */
            __('وضعیت مهاجرت: %s', 'woo-product-operations'),
            $completed ? __('تکمیل‌شده', 'woo-product-operations') : ($status === 'running' ? __('در حال اجرا/ناتمام', 'woo-product-operations') : __('انجام‌نشده', 'woo-product-operations'))
        )) . '</p>';
        if ($steps !== []) {
            echo '<div class="wcpm-table-wrap"><table class="widefat striped wcpm-table"><thead><tr><th>' . esc_html__('مرحله', 'woo-product-operations') . '</th><th>' . esc_html__('وضعیت', 'woo-product-operations') . '</th><th>' . esc_html__('کپی‌شده', 'woo-product-operations') . '</th><th>' . esc_html__('ردشده', 'woo-product-operations') . '</th><th>' . esc_html__('ناموفق', 'woo-product-operations') . '</th></tr></thead><tbody>';
            foreach (self::stepLabels() as $step => $label) {
                $stepState = is_array($steps[$step] ?? null) ? $steps[$step] : [];
                echo '<tr><td>' . esc_html($label) . '</td>';
                echo '<td>' . esc_html(!empty($stepState['done']) ? __('انجام‌شده', 'woo-product-operations') : __('در انتظار', 'woo-product-operations')) . '</td>';
                echo '<td dir="ltr">' . esc_html((string) (int) ($stepState['imported'] ?? 0)) . '</td>';
                echo '<td dir="ltr">' . esc_html((string) (int) ($stepState['skipped'] ?? 0)) . '</td>';
                echo '<td dir="ltr">' . esc_html((string) (int) ($stepState['failed'] ?? 0)) . '</td></tr>';
                $notes = is_array($stepState['notes'] ?? null) ? $stepState['notes'] : [];
                if ($notes !== []) {
                    echo '<tr><td colspan="5"><small class="wcpm-error-text">' . esc_html(implode(' | ', array_slice($notes, 0, 10))) . '</small></td></tr>';
                }
            }
            echo '</tbody></table></div>';
        }
        echo '<div class="wcpm-button-row">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-inline-form">';
        echo '<input type="hidden" name="action" value="wcpm_migration_preflight">';
        Admin::nonceField('wcpm_migration_preflight');
        echo '<button class="button" type="submit">' . esc_html__('اجرای پیش‌بررسی فقط‌خواندنی', 'woo-product-operations') . '</button></form>';
        if (!$completed) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wcpm-inline-form">';
            echo '<input type="hidden" name="action" value="wcpm_migration_run">';
            Admin::nonceField('wcpm_migration_run');
            echo '<label class="wcpm-confirm-line"><input type="checkbox" name="confirm_migration" value="1" required> ' . esc_html__('پشتیبان کامل پایگاه‌داده گرفته‌ام و افزونه قدیمی غیرفعال است؛ مهاجرت/ادامه یک دسته اجرا شود.', 'woo-product-operations') . '</label> ';
            $runLabel = $status === 'running'
                ? __('ادامه مهاجرت (دسته بعدی)', 'woo-product-operations')
                : __('اجرای مهاجرت (دسته‌بندی‌شده)', 'woo-product-operations');
            echo '<button class="button button-primary" type="submit" data-confirm="' . esc_attr__('مهاجرت یک‌باره داده قدیمی اجرا/ادامه داده شود؟ داده‌های osh_* تغییر نمی‌کنند.', 'woo-product-operations') . '">' . esc_html($runLabel) . '</button></form>';
        }
        echo '</div></section>';
    }
}
