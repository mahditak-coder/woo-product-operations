<?php
/**
 * Uninstall entry point for WooCommerce Product Operations Manager.
 *
 * Never loads or touches the legacy OmniSeller Hub or the other product.
 *
 * @package WCPM
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$wcpm_dir = __DIR__ . '/includes/';
foreach (['class-plugin.php', 'class-install.php', 'class-migration.php', 'class-uninstall.php'] as $wcpm_file) {
    if (is_readable($wcpm_dir . $wcpm_file)) {
        require_once $wcpm_dir . $wcpm_file;
    }
}
if (class_exists('\\WCPM\\Uninstall')) {
    \WCPM\Uninstall::run();
}
