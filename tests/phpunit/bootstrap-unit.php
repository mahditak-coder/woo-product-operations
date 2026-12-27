<?php
/**
 * Pure unit test bootstrap (no WordPress runtime required).
 */

if (!defined('WCPM_TESTING')) {
    define('WCPM_TESTING', true);
}
if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__, 2) . '/tests/phpunit/');
}
$root = dirname(__DIR__, 2);
$vendorDir = getenv('WCPM_VENDOR_DIR') ?: ($root . '/vendor');
$vendorDir = rtrim((string) $vendorDir, '/\\');
if (!is_readable($vendorDir . '/autoload.php')) {
    fwrite(STDERR, "Run `composer install` (or set WCPM_VENDOR_DIR) before running unit tests.\n");
    exit(2);
}
require_once $vendorDir . '/autoload.php';

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string { return $text; }
}
if (!function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_attr__')) {
    function esc_attr__(string $text, string $domain = 'default'): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('wp_timezone')) {
    function wp_timezone(): DateTimeZone { return new DateTimeZone('UTC'); }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, int $flags = 0, int $depth = 512) { return json_encode($data, $flags, $depth); }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $remove_breaks = false): string
    {
        $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text) ?? $text;
        $text = strip_tags($text);
        if ($remove_breaks) {
            $text = preg_replace('/[\r\n\t ]+/', ' ', $text) ?? $text;
        }
        return trim($text);
    }
}

require_once $root . '/includes/class-pricing.php';
require_once $root . '/includes/class-schedule.php';
require_once $root . '/includes/class-csv.php';
require_once $root . '/includes/class-jalali.php';
