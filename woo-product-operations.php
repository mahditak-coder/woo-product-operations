<?php
/**
 * Plugin Name:       WooCommerce Product Operations Manager
 * Plugin URI:        https://github.com/mahditak-coder/woo-product-operations
 * Description:       قیمت‌گذاری گروهی و کمپین‌های زمان‌بندی‌شده محصولات ووکامرس با پیش‌نمایش، تاریخچه، بازگردانی امن و عملیات دسته‌ای قابل ادامه.
 * Version:           1.0.0
 * Requires at least: 7.2
 * Requires PHP:      8.1
 * WC requires at least: 11.3
 * WC tested up to:   11.3
 * Author:            Mahdi Tak
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       woo-product-operations
 * Domain Path:       /languages
 *
 * @package WCPM
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WCPM_VERSION', '1.0.0');
define('WCPM_DB_VERSION', '1.0.0');
define('WCPM_FILE', __FILE__);
define('WCPM_DIR', plugin_dir_path(__FILE__));
define('WCPM_URL', plugin_dir_url(__FILE__));
define('WCPM_BASENAME', plugin_basename(__FILE__));
define('WCPM_TEXT_DOMAIN', 'woo-product-operations');
define('WCPM_AS_GROUP', 'wcpm');

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'WCPM\\', 5) !== 0) {
        return;
    }
    $name = substr($class, 5);
    $file = WCPM_DIR . 'includes/class-' . strtolower(str_replace('_', '-', $name)) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, ['WCPM\\Install', 'activate']);
register_deactivation_hook(__FILE__, ['WCPM\\Install', 'deactivate']);

add_action('before_woocommerce_init', static function (): void {
    if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', static function (): void {
    \WCPM\Plugin::boot();
}, 20);

add_action('init', static function (): void {
    load_plugin_textdomain(WCPM_TEXT_DOMAIN, false, dirname(WCPM_BASENAME) . '/languages');
}, 1);
