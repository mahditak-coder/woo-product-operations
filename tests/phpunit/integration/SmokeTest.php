<?php
declare(strict_types=1);

namespace WCPM\Tests\Integration;

use PHPUnit\Framework\TestCase;
use WCPM\Install;
use WCPM\Plugin;

final class SmokeTest extends TestCase
{
    public function testPluginBootsOnRealWooCommerce(): void
    {
        global $wpdb;
        $this->assertTrue(class_exists('WooCommerce'));
        $this->assertTrue(class_exists(Plugin::class));
        $this->assertSame('1.0.0', (string) get_option(Install::DB_OPTION));
        foreach (Plugin::TABLES as $name) {
            $table = Plugin::table($name);
            $this->assertSame($table, (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))));
        }
        $this->assertTrue(function_exists('wc_get_product'));
        $this->assertTrue(Plugin::asAvailable(), 'Action Scheduler functions should be available with WooCommerce');
        $this->assertTrue((bool) $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM {$wpdb->prefix}wcpm_operations WHERE Key_name = %s",
            'status_scheduled'
        )));
        $this->assertTrue((bool) $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM {$wpdb->prefix}wcpm_price_history WHERE Key_name = %s",
            'target_changed'
        )));
        $this->assertTrue((bool) $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM {$wpdb->prefix}wcpm_operation_items WHERE Key_name = %s",
            'op_status'
        )));
    }
}
