<?php
/**
 * Independent uninstall. Only this product's own data is ever touched, and
 * only when the explicit option `wcpm_delete_data_on_uninstall` is `yes`.
 * Legacy `osh_*` and sibling product `wctbp_*` data are never touched.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Uninstall
{
    public const CAPABILITIES = ['wcpm_manage_pricing', 'wcpm_manage_campaigns', 'wcpm_restore_prices'];

    public static function run(): void
    {
        if (is_multisite()) {
            $sites = function_exists('get_sites') ? get_sites(['fields' => 'ids', 'number' => 0]) : [];
            foreach ((array) $sites as $siteId) {
                switch_to_blog((int) $siteId);
                self::cleanupSite();
                restore_current_blog();
            }
            return;
        }
        self::cleanupSite();
    }

    private static function cleanupSite(): void
    {
        self::removeCapabilities();
        $delete = (string) get_option(Install::DELETE_OPTION, 'no');
        if ($delete !== 'yes') {
            return;
        }
        self::clearOwnSchedules();
        self::dropOwnTables();
        self::deleteOwnOptions();
        self::deleteOwnPostMeta();
        self::deleteOwnActionScheduler();
        delete_option(Install::DB_OPTION);
        delete_option(Install::DELETE_OPTION);
        delete_option(Migration::OPTION);
    }

    private static function removeCapabilities(): void
    {
        foreach (['administrator', 'shop_manager'] as $roleName) {
            $role = get_role($roleName);
            if (!$role) {
                continue;
            }
            foreach (self::CAPABILITIES as $cap) {
                if ($role->has_cap($cap)) {
                    $role->remove_cap($cap);
                }
            }
        }
    }

    private static function clearOwnSchedules(): void
    {
        Install::clearScheduledHooks();
    }

    private static function dropOwnTables(): void
    {
        global $wpdb;
        foreach (Plugin::TABLES as $name) {
            $table = Plugin::table($name);
            $wpdb->query("DROP TABLE IF EXISTS {$table}");
        }
    }

    private static function deleteOwnOptions(): void
    {
        global $wpdb;
        $prefixes = [
            'wcpm_',
            '_transient_wcpm_',
            '_transient_timeout_wcpm_',
            '_site_transient_wcpm_',
            '_site_transient_timeout_wcpm_',
        ];
        $names = [];
        foreach ($prefixes as $prefix) {
            $found = $wpdb->get_col($wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            )) ?: [];
            foreach ($found as $name) {
                $names[] = (string) $name;
            }
        }
        $names = array_values(array_unique($names));
        if ($names === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($names), '%s'));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name IN ({$placeholders})",
            ...$names
        ));
        foreach ($names as $name) {
            wp_cache_delete($name, 'options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    private static function deleteOwnPostMeta(): void
    {
        global $wpdb;
        $postIds = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like('_wcpm_') . '%'
        )) ?: [];
        if ($postIds === []) {
            return;
        }
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like('_wcpm_') . '%'
        ));
        foreach ($postIds as $postId) {
            wp_cache_delete((int) $postId, 'post_meta');
        }
    }

    private static function deleteOwnActionScheduler(): void
    {
        global $wpdb;
        $actions = $wpdb->prefix . 'actionscheduler_actions';
        $groups = $wpdb->prefix . 'actionscheduler_groups';
        $hasActions = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($actions)));
        $hasGroups = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($groups)));
        if (!$hasActions || !$hasGroups) {
            return;
        }
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$actions} WHERE group_id IN (SELECT group_id FROM {$groups} WHERE slug = %s)",
            'wcpm'
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$groups} WHERE slug = %s",
            'wcpm'
        ));
    }
}
