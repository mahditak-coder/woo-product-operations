<?php
/**
 * Versioned schema installation and upgrade checks.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Install
{
    public const DB_OPTION = 'wcpm_db_version';
    public const DELETE_OPTION = 'wcpm_delete_data_on_uninstall';
    public const OPTION_RETENTION_DAYS = 'wcpm_retention_days';
    public const OPTION_MAX_PERCENT = 'wcpm_max_percent_decrease';
    public const SCHEDULED_HOOKS = [
        'wcpm_process_operation',
        'wcpm_campaign_start',
        'wcpm_campaign_end',
        'wcpm_campaign_catchup',
        'wcpm_recover',
        'wcpm_cleanup',
    ];

    public static function activate(): void
    {
        self::createTables();
        self::seedDefaults();
        Plugin::addCaps();
        if (get_option(self::DELETE_OPTION, null) === null) {
            add_option(self::DELETE_OPTION, 'no', '', false);
        }
        update_option(self::DB_OPTION, WCPM_DB_VERSION, false);
        self::ensureRecurringScheduled();
    }

    public static function deactivate(): void
    {
        self::clearScheduledHooks();
    }

    /**
     * Clears every scheduled event belonging to this product in both
     * Action Scheduler (by group) and WP-Cron (by hook).
     */
    public static function clearScheduledHooks(): void
    {
        $group = defined('WCPM_AS_GROUP') ? WCPM_AS_GROUP : 'wcpm';
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], $group);
        }
        if (function_exists('_get_cron_array')) {
            $events = [];
            $crons = _get_cron_array();
            if (is_array($crons)) {
                foreach ($crons as $timestamp => $cron) {
                    if (!is_array($cron)) {
                        continue;
                    }
                    foreach (self::SCHEDULED_HOOKS as $hook) {
                        if (empty($cron[$hook]) || !is_array($cron[$hook])) {
                            continue;
                        }
                        foreach ($cron[$hook] as $event) {
                            $args = isset($event['args']) && is_array($event['args']) ? $event['args'] : [];
                            $events[] = [(int) $timestamp, $hook, $args];
                        }
                    }
                }
            }
            foreach ($events as [$timestamp, $hook, $args]) {
                wp_unschedule_event($timestamp, $hook, $args);
            }
        }
        foreach (self::SCHEDULED_HOOKS as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }

    public static function ensureRecurringScheduled(): void
    {
        if (!Plugin::asAvailable()) {
            return;
        }
        if (!as_has_scheduled_action('wcpm_recover', [], 'wcpm')) {
            as_schedule_recurring_action(time() + 60, 300, 'wcpm_recover', [], 'wcpm');
        }
        if (!as_has_scheduled_action('wcpm_campaign_catchup', [], 'wcpm')) {
            as_schedule_recurring_action(time() + 60, 300, 'wcpm_campaign_catchup', [], 'wcpm');
        }
        if (!as_has_scheduled_action('wcpm_cleanup', [], 'wcpm')) {
            as_schedule_recurring_action(time() + 120, 86400, 'wcpm_cleanup', [], 'wcpm');
        }
    }

    public static function maybeUpgrade(): void
    {
        $installed = (string) get_option(self::DB_OPTION, '');
        if ($installed === WCPM_DB_VERSION) {
            return;
        }
        if ($installed !== '' && version_compare($installed, WCPM_DB_VERSION, '>')) {
            return;
        }
        self::createTables();
        self::seedDefaults();
        Plugin::addCaps();
        update_option(self::DB_OPTION, WCPM_DB_VERSION, false);
    }

    public static function createTables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $campaigns = Plugin::table('campaigns');
        $campaignItems = Plugin::table('campaign_items');
        $operations = Plugin::table('operations');
        $operationItems = Plugin::table('operation_items');
        $history = Plugin::table('price_history');
        $events = Plugin::table('events');

        $sql = [];
        $sql[] = "CREATE TABLE {$campaigns} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(190) NOT NULL,
            description text NULL,
            status varchar(20) NOT NULL DEFAULT 'scheduled',
            starts_at_utc datetime NOT NULL,
            ends_at_utc datetime NOT NULL,
            store_timezone varchar(100) NOT NULL DEFAULT '',
            rule_json longtext NOT NULL,
            conflict_policy varchar(20) NOT NULL DEFAULT 'skip',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            finished_at datetime NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY status_starts (status, starts_at_utc),
            KEY status_ends (status, ends_at_utc)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$campaignItems} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            campaign_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            before_regular varchar(64) NULL,
            before_sale varchar(64) NULL,
            before_sale_from varchar(64) NULL,
            before_sale_to varchar(64) NULL,
            after_regular varchar(64) NULL,
            after_sale varchar(64) NULL,
            after_sale_from varchar(64) NULL,
            after_sale_to varchar(64) NULL,
            item_status varchar(20) NOT NULL DEFAULT 'pending',
            applied_at datetime NULL,
            restored_at datetime NULL,
            error text NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY campaign_target (campaign_id, product_id, variation_id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY target (product_id, variation_id),
            KEY campaign_status (campaign_id, item_status)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$operations} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(30) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            params_json longtext NULL,
            `cursor` bigint(20) unsigned NOT NULL DEFAULT 0,
            total bigint(20) unsigned NOT NULL DEFAULT 0,
            processed bigint(20) unsigned NOT NULL DEFAULT 0,
            failed bigint(20) unsigned NOT NULL DEFAULT 0,
            lease_owner varchar(64) NOT NULL DEFAULT '',
            lease_expires_at datetime NULL,
            scheduled_at datetime NULL,
            started_at datetime NULL,
            finished_at datetime NULL,
            error text NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY status_scheduled (status, scheduled_at),
            KEY type_status (type, status),
            KEY created_at (created_at)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$operationItems} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            operation_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            field varchar(30) NOT NULL DEFAULT 'regular_price',
            before_json longtext NULL,
            after_json longtext NULL,
            item_status varchar(20) NOT NULL DEFAULT 'pending',
            error text NULL,
            restore_of_id bigint(20) unsigned NULL DEFAULT NULL,
            applied_at datetime NULL,
            restored_at datetime NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY operation_target (operation_id, product_id, variation_id, field),
            UNIQUE KEY legacy_id (legacy_id),
            KEY target (product_id, variation_id),
            KEY op_status (operation_id, item_status)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$history} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            operation_id bigint(20) unsigned NULL DEFAULT NULL,
            campaign_id bigint(20) unsigned NULL DEFAULT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            field varchar(30) NOT NULL DEFAULT 'regular_price',
            old_value varchar(64) NULL,
            new_value varchar(64) NULL,
            changed_at datetime NOT NULL,
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source varchar(20) NOT NULL DEFAULT 'bulk',
            restore_of_id bigint(20) unsigned NULL DEFAULT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY target_changed (product_id, variation_id, changed_at),
            KEY operation_id (operation_id),
            KEY campaign_id (campaign_id),
            KEY source_changed (source, changed_at),
            KEY changed_at (changed_at)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            operation_id bigint(20) unsigned NULL DEFAULT NULL,
            campaign_id bigint(20) unsigned NULL DEFAULT NULL,
            severity varchar(20) NOT NULL DEFAULT 'info',
            event varchar(80) NOT NULL,
            message text NULL,
            context_json longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY operation_id (operation_id),
            KEY campaign_id (campaign_id)
        ) {$charset};";

        foreach ($sql as $statement) {
            dbDelta($statement);
        }
    }

    public static function seedDefaults(): void
    {
        if (get_option(self::DELETE_OPTION, null) === null) {
            add_option(self::DELETE_OPTION, 'no', '', false);
        }
        if (get_option(self::OPTION_RETENTION_DAYS, null) === null) {
            add_option(self::OPTION_RETENTION_DAYS, '0', '', false);
        }
        if (get_option(self::OPTION_MAX_PERCENT, null) === null) {
            add_option(self::OPTION_MAX_PERCENT, '0', '', false);
        }
    }
}
