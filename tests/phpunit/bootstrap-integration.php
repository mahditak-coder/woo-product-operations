<?php
/**
 * WordPress/WooCommerce integration test bootstrap.
 *
 * Runs against a disposable WordPress installation using wp-phpunit and a
 * database whose name contains test, qa, sandbox or ci. Credentials are read
 * from environment variables; nothing secret is committed.
 */

$root = dirname(__DIR__, 2);
$pluginFile = $root . '/woo-product-operations.php';

if (!defined('WCPM_TESTING')) {
    define('WCPM_TESTING', true);
}

$vendorDir = getenv('WCPM_VENDOR_DIR') ?: ($root . '/vendor');
$vendorDir = rtrim((string) $vendorDir, '/\\');
if (!is_readable($vendorDir . '/autoload.php')) {
    fwrite(STDERR, "Run `composer install` (or set WCPM_VENDOR_DIR) before running integration tests.\n");
    exit(2);
}
require_once $vendorDir . '/autoload.php';

$coreDir = (string) getenv('WCPM_TEST_WP_CORE_DIR');
if ($coreDir === '') {
    fwrite(STDERR, "Set WCPM_TEST_WP_CORE_DIR to a disposable WordPress directory containing WooCommerce.\n");
    exit(2);
}
$coreDir = rtrim($coreDir, '/\\');
$testsDir = getenv('WP_TESTS_DIR') ?: ($vendorDir . '/wp-phpunit/wp-phpunit');
$testsDir = rtrim((string) $testsDir, '/\\');

if (!is_readable($coreDir . '/wp-settings.php')) {
    fwrite(STDERR, "WordPress core was not found in {$coreDir}.\n");
    exit(2);
}
if (!is_readable($testsDir . '/includes/bootstrap.php')) {
    fwrite(STDERR, "WordPress test suite library was not found in {$testsDir}.\n");
    exit(2);
}

$dbName = (string) (getenv('WCPM_TEST_DB_NAME') ?: 'wcpm_phpunit_test');
if (!preg_match('/(test|qa|sandbox|ci)/i', $dbName)) {
    fwrite(STDERR, "Refusing to use database '{$dbName}': its name must contain test, qa, sandbox or ci.\n");
    exit(4);
}
$wcPluginFile = getenv('WCPM_TEST_WC_PLUGIN_FILE') ?: $coreDir . '/wp-content/plugins/woocommerce/woocommerce.php';
if (!is_readable($wcPluginFile)) {
    fwrite(STDERR, "WooCommerce was not found at {$wcPluginFile}. Set WCPM_TEST_WC_PLUGIN_FILE.\n");
    exit(2);
}

if (!defined('WP_TESTS_PHPUNIT_POLYFILLS_PATH') && is_dir($vendorDir . '/yoast/phpunit-polyfills')) {
    define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $vendorDir . '/yoast/phpunit-polyfills');
}

$configPath = rtrim(sys_get_temp_dir(), '/\\') . '/wcpm-wp-tests-config-' . md5($coreDir . '|' . $dbName) . '.php';
$config = "<?php\n"
    . "define('ABSPATH', " . var_export($coreDir . '/', true) . ");\n"
    . "define('WP_DEFAULT_THEME', 'default');\n"
    . "define('WP_DEBUG', true);\n"
    . "define('DB_NAME', " . var_export($dbName, true) . ");\n"
    . "define('DB_USER', " . var_export((string) (getenv('WCPM_TEST_DB_USER') ?: 'root'), true) . ");\n"
    . "define('DB_PASSWORD', " . var_export((string) (getenv('WCPM_TEST_DB_PASSWORD') ?: ''), true) . ");\n"
    . "define('DB_HOST', " . var_export((string) (getenv('WCPM_TEST_DB_HOST') ?: '127.0.0.1:3306'), true) . ");\n"
    . "define('DB_CHARSET', 'utf8mb4');\n"
    . "define('DB_COLLATE', '');\n"
    . "define('AUTH_KEY', 'wcpm-test-auth-key-not-for-production');\n"
    . "define('SECURE_AUTH_KEY', 'wcpm-test-secure-auth-key-not-for-production');\n"
    . "define('LOGGED_IN_KEY', 'wcpm-test-logged-in-key-not-for-production');\n"
    . "define('NONCE_KEY', 'wcpm-test-nonce-key-not-for-production');\n"
    . "define('AUTH_SALT', 'wcpm-test-auth-salt-not-for-production');\n"
    . "define('SECURE_AUTH_SALT', 'wcpm-test-secure-auth-salt-not-for-production');\n"
    . "define('LOGGED_IN_SALT', 'wcpm-test-logged-in-salt-not-for-production');\n"
    . "define('NONCE_SALT', 'wcpm-test-nonce-salt-not-for-production');\n"
    . "\$table_prefix = 'wptests_';\n"
    . "define('WP_TESTS_DOMAIN', 'example.org');\n"
    . "define('WP_TESTS_EMAIL', 'admin@example.org');\n"
    . "define('WP_TESTS_TITLE', 'WCPM Tests');\n"
    . "define('WP_PHP_BINARY', " . var_export(PHP_BINARY, true) . ");\n"
    . "define('WPLANG', '');\n";
if (file_put_contents($configPath, $config) === false) {
    fwrite(STDERR, "Could not write temporary wp-tests config.\n");
    exit(2);
}
putenv('WP_PHPUNIT__TESTS_CONFIG=' . $configPath);
putenv('WP_PHPUNIT__TABLE_PREFIX=wptests_');

require_once $testsDir . '/includes/functions.php';

tests_add_filter('muplugins_loaded', static function () use ($wcPluginFile, $pluginFile): void {
    if (!class_exists('WooCommerce')) {
        require_once $wcPluginFile;
    }
    require_once $pluginFile;
});

tests_add_filter('init', static function (): void {
    if (class_exists('WCPM\\Install')) {
        \WCPM\Install::activate();
    }
});

require $testsDir . '/includes/bootstrap.php';

require_once __DIR__ . '/integration/IntegrationTestCase.php';
