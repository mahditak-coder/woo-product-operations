<?php
/**
 * Runtime coordinator for WooCommerce Product Operations Manager.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Plugin
{
    public const TABLES = ['campaigns', 'campaign_items', 'operations', 'operation_items', 'price_history', 'events'];

    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        // Schema/default/capability upgrades do not depend on WooCommerce being active.
        Install::maybeUpgrade();

        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', static function (): void {
                if (current_user_can('activate_plugins')) {
                    echo '<div class="notice notice-error"><p>' . esc_html__('افزونه WooCommerce Product Operations Manager برای کار به ووکامرس فعال نیاز دارد.', 'woo-product-operations') . '</p></div>';
                }
            });
            return;
        }

        Hooks::register();
        if (self::asAvailable()) {
            Install::ensureRecurringScheduled();
        }

        if (is_admin()) {
            Admin::register();
        }
    }

    public static function table(string $name): string
    {
        global $wpdb;
        if (!in_array($name, self::TABLES, true)) {
            throw new \InvalidArgumentException('Unknown WCPM table.');
        }
        return $wpdb->prefix . 'wcpm_' . $name;
    }

    public static function wooActive(): bool
    {
        return class_exists('WooCommerce') && function_exists('wc_get_product');
    }

    public static function asAvailable(): bool
    {
        return function_exists('as_enqueue_async_action')
            && function_exists('as_schedule_single_action')
            && function_exists('as_has_scheduled_action')
            && function_exists('as_unschedule_all_actions');
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function addCaps(): void
    {
        self::grantCaps('administrator', ['wcpm_manage_pricing', 'wcpm_manage_campaigns', 'wcpm_restore_prices']);
        self::grantCaps('shop_manager', ['wcpm_manage_pricing', 'wcpm_manage_campaigns']);
    }

    /** @param array<int, string> $caps */
    private static function grantCaps(string $roleName, array $caps): void
    {
        $role = get_role($roleName);
        if (!$role) {
            return;
        }
        foreach ($caps as $cap) {
            if (!$role->has_cap($cap)) {
                $role->add_cap($cap);
            }
        }
    }
}
