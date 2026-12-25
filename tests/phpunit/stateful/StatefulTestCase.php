<?php
declare(strict_types=1);

namespace WCPM\Tests\Stateful;

use PHPUnit\Framework\TestCase;
use WCPM\Install;
use WCPM\Plugin;

/**
 * Plain PHPUnit base for stateful tests involving DDL (legacy table creation,
 * uninstall assertions, multi-chunk migration). Each test runs against the
 * dedicated stateful test database and resets all plugin and legacy fixture
 * tables at start-up/tear-down; it never relies on transaction rollback.
 */
abstract class StatefulTestCase extends TestCase
{
    protected const LEGACY_TABLES = [
        'price_history', 'campaigns', 'campaign_products', 'batches', 'batch_items',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetWorld();
        update_option('timezone_string', 'UTC');
        Install::activate();
    }

    protected function tearDown(): void
    {
        $this->resetWorld();
        $this->resetLegacy();
        parent::tearDown();
    }

    protected function resetWorld(): void
    {
        global $wpdb;
        foreach (Plugin::TABLES as $table) {
            $wpdb->query('DROP TABLE IF EXISTS ' . Plugin::table($table));
        }
        $this->dropLegacyTables();
        foreach (['wcpm_', '_transient_wcpm_', '_transient_timeout_wcpm_', '_site_transient_wcpm_', '_site_transient_timeout_wcpm_', 'wctbp_', '_transient_wctbp_', '_transient_timeout_wctbp_', 'osh_'] as $prefix) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            ));
        }
        foreach (['_wcpm_', '_wctbp_', '_osh_'] as $prefix) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            ));
        }
        update_option('active_plugins', []);
        $this->resetLegacy();
        wp_cache_flush();
    }

    protected function resetLegacy(): void
    {
        foreach (['wcpm_process_operation', 'wcpm_campaign_start', 'wcpm_campaign_end', 'wcpm_campaign_catchup', 'wcpm_recover', 'osh_process_task', 'osh_publish_job'] as $hook) {
            wp_clear_scheduled_hook($hook);
        }
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], 'wcpm');
            as_unschedule_all_actions('', [], 'wctbp');
            as_unschedule_all_actions('', [], 'osh-legacy');
        }
        wp_set_current_user(0);
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
    }

    protected function dropLegacyTables(): void
    {
        global $wpdb;
        foreach (self::LEGACY_TABLES as $name) {
            $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'osh_' . $name);
        }
    }

    /**
     * Creates the exact legacy OmniSeller Hub tables touched by the WCPM
     * migration wizard (subset columns per upstream schema 1.16.1).
     */
    protected function createLegacyTables(): void
    {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix . 'osh_';
        $statements = [
            "CREATE TABLE {$p}campaigns (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                name varchar(190) NOT NULL,
                description text NULL,
                start_at datetime NOT NULL,
                end_at datetime NOT NULL,
                type varchar(20) NOT NULL DEFAULT 'percent',
                amount decimal(18,2) NOT NULL DEFAULT 0,
                round_to int(11) NOT NULL DEFAULT 1000,
                channels varchar(190) NOT NULL DEFAULT 'woocommerce',
                category_id bigint(20) unsigned NOT NULL DEFAULT 0,
                category_ids varchar(190) NOT NULL DEFAULT '',
                show_label tinyint(1) NOT NULL DEFAULT 1,
                show_strikethrough tinyint(1) NOT NULL DEFAULT 1,
                status varchar(20) NOT NULL DEFAULT 'DRAFT',
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY (id), KEY status (status)
            ) {$charset}",
            "CREATE TABLE {$p}campaign_products (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                campaign_id bigint(20) unsigned NOT NULL,
                product_id bigint(20) unsigned NOT NULL,
                variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (id), UNIQUE KEY campaign_item (campaign_id, product_id, variation_id), KEY product_id (product_id)
            ) {$charset}",
            "CREATE TABLE {$p}batches (
                id varchar(40) NOT NULL,
                type varchar(40) NOT NULL,
                status varchar(20) NOT NULL DEFAULT 'pending',
                total int(11) NOT NULL DEFAULT 0,
                success int(11) NOT NULL DEFAULT 0,
                failed int(11) NOT NULL DEFAULT 0,
                message text NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                correlation_id varchar(64) NOT NULL DEFAULT '',
                actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (id), KEY status (status), KEY correlation_id (correlation_id), KEY created_at (created_at)
            ) {$charset}",
            "CREATE TABLE {$p}batch_items (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                batch_id varchar(40) NOT NULL,
                product_id bigint(20) unsigned NOT NULL,
                variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
                new_price decimal(18,2) NOT NULL DEFAULT 0,
                status varchar(20) NOT NULL DEFAULT 'pending',
                error text NULL,
                attempts int(11) NOT NULL DEFAULT 0,
                next_attempt_at datetime NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY (id), UNIQUE KEY batch_item (batch_id, product_id, variation_id), KEY batch_status (batch_id, status)
            ) {$charset}",
            "CREATE TABLE {$p}price_history (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                batch_id varchar(48) NOT NULL,
                created_at datetime NOT NULL,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                channel_key varchar(64) NOT NULL DEFAULT 'woocommerce',
                rule_id bigint(20) unsigned NOT NULL DEFAULT 0,
                product_id bigint(20) unsigned NOT NULL,
                variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
                old_price decimal(18,2) NOT NULL DEFAULT 0,
                new_price decimal(18,2) NOT NULL DEFAULT 0,
                status varchar(20) NOT NULL DEFAULT 'applied',
                PRIMARY KEY (id), KEY batch_id (batch_id), KEY product_id (product_id), KEY campaign_lookup (rule_id, batch_id, status), KEY created_at (created_at)
            ) {$charset}",
        ];
        foreach ($statements as $sql) {
            $wpdb->query($sql);
            $this->assertEmpty($wpdb->last_error, 'legacy table DDL failed: ' . $wpdb->last_error);
        }
    }

    protected function makeProduct(string $name, string $regular = '100000', string $sale = ''): int
    {
        $product = new \WC_Product_Simple();
        $product->set_name($name);
        $product->set_status('publish');
        $product->set_regular_price($regular);
        $product->set_sale_price($sale);
        $id = (int) $product->save();
        $this->assertGreaterThan(0, $id);
        return $id;
    }

    protected function makeVariableProduct(string $name, string $regularOne = '120000'): array
    {
        $parent = new \WC_Product_Variable();
        $parent->set_name($name);
        $parent->set_status('publish');
        $attribute = new \WC_Product_Attribute();
        $attribute->set_name('Size');
        $attribute->set_options(['S', 'M']);
        $attribute->set_visible(true);
        $attribute->set_variation(true);
        $parent->set_attributes([$attribute]);
        $parentId = (int) $parent->save();
        $this->assertGreaterThan(0, $parentId);
        $variationIds = [];
        foreach ([['s', $regularOne], ['m', (string) ((int) $regularOne + 10000)]] as [$slug, $price]) {
            $variation = new \WC_Product_Variation();
            $variation->set_parent_id($parentId);
            $variation->set_attributes(['size' => $slug]);
            $variation->set_regular_price($price);
            $variation->set_status('publish');
            $variationId = (int) $variation->save();
            $this->assertGreaterThan(0, $variationId);
            $variationIds[] = $variationId;
        }
        \WC_Product_Variable::sync($parentId);
        return ['parent' => $parentId, 'variations' => $variationIds];
    }

    protected function price(int $productId, int $variationId = 0): array
    {
        $product = wc_get_product($variationId > 0 ? $variationId : $productId);
        $this->assertInstanceOf(\WC_Product::class, $product);
        return [
            'regular_price' => (string) $product->get_regular_price('edit'),
            'sale_price' => (string) $product->get_sale_price('edit'),
        ];
    }

    /** @return array<string, string> */
    protected function legacySnapshot(): array
    {
        global $wpdb;
        $snap = [];
        foreach (self::LEGACY_TABLES as $name) {
            $table = $wpdb->prefix . 'osh_' . $name;
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if (!$exists) {
                continue;
            }
            $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY 1 ASC", ARRAY_A) ?: [];
            $snap[$name] = hash('sha256', (string) wp_json_encode($rows));
        }
        foreach (['osh_db_version', 'osh_keep_me'] as $option) {
            $snap['option:' . $option] = (string) get_option($option, '');
        }
        return $snap;
    }
}
