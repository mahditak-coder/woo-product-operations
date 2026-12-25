<?php
declare(strict_types=1);

namespace WCPM\Tests\Integration;

use WCPM\Install;
use WCPM\Plugin;

abstract class IntegrationTestCase extends \WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $this->resetPluginState();
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        update_option('timezone_string', 'UTC');
    }

    public function tear_down(): void
    {
        $this->resetPluginState();
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        parent::tear_down();
    }

    protected function resetPluginState(): void
    {
        global $wpdb;
        foreach (Plugin::TABLES as $name) {
            $wpdb->query('DELETE FROM ' . Plugin::table($name));
        }
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], 'wcpm');
        }
        foreach (Install::SCHEDULED_HOOKS as $hook) {
            wp_clear_scheduled_hook($hook);
        }
        foreach (['wcpm_bulk_preview_', 'wcpm_campaign_preview_', 'wcpm_restore_preview_', 'wcpm_migration_preflight_', 'wcpm_notice_'] as $prefix) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                $wpdb->esc_like('_transient_' . $prefix) . '%',
                $wpdb->esc_like('_transient_timeout_' . $prefix) . '%'
            ));
        }
    }

    /** @param array<string, mixed> $data */
    protected function makeProduct(array $data = []): int
    {
        $product = new \WC_Product_Simple();
        $product->set_name((string) ($data['name'] ?? 'Test Product ' . wp_generate_password(6, false)));
        $product->set_status((string) ($data['status'] ?? 'publish'));
        $regular = (string) ($data['regular_price'] ?? '150000');
        $sale = (string) ($data['sale_price'] ?? '');
        $product->set_regular_price($regular);
        $product->set_sale_price($sale);
        if (!empty($data['sku'])) {
            $product->set_sku((string) $data['sku']);
        }
        $id = (int) $product->save();
        $this->assertGreaterThan(0, $id);
        return $id;
    }

    /**
     * Creates a variable product with two variations.
     *
     * @param array<int, array{regular_price:string, sale_price?:string}> $variations
     * @return array{parent:int, variations:array<int, int>}
     */
    protected function makeVariableProduct(string $name, array $variations = []): array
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

        if ($variations === []) {
            $variations = [
                ['regular_price' => '120000', 'sale_price' => ''],
                ['regular_price' => '130000', 'sale_price' => '110000'],
            ];
        }
        $variationIds = [];
        foreach ($variations as $index => $data) {
            $variation = new \WC_Product_Variation();
            $variation->set_parent_id($parentId);
            $variation->set_attributes(['size' => $index === 0 ? 's' : 'm']);
            $variation->set_regular_price((string) $data['regular_price']);
            $variation->set_sale_price((string) ($data['sale_price'] ?? ''));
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

    protected function makeAdminUser(): int
    {
        $userId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($userId);
        return (int) $userId;
    }

    protected function makeShopManager(): int
    {
        $userId = self::factory()->user->create(['role' => 'shop_manager']);
        wp_set_current_user($userId);
        return (int) $userId;
    }

    protected function syncRequest(): void
    {
        $_REQUEST = array_merge($_GET, $_POST);
    }

    protected function withAjax(callable $callback): void
    {
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', static function (): callable {
            return static function ($message = '', $title = '', $args = []): void {
                $message = is_wp_error($message) ? $message->get_error_message() : (is_scalar($message) ? (string) $message : '0');
                $code = isset($args['response']) ? (int) $args['response'] : 0;
                throw new \WPDieException($message, $code);
            };
        });
        try {
            $callback();
        } finally {
            remove_filter('wp_doing_ajax', '__return_true');
            remove_all_filters('wp_die_ajax_handler');
        }
    }

    /** @return array<string, mixed> */
    protected function runAjax(callable $callback): array
    {
        $output = '';
        ob_start();
        try {
            $this->withAjax($callback);
        } catch (\WPDieException $e) {
            // wp_send_json() terminates through wp_die(); expected.
        } finally {
            $output = (string) ob_get_clean();
        }
        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, 'AJAX response was not JSON: ' . $output);
        return $decoded;
    }

    protected function captureRedirect(callable $callback): string
    {
        $this->syncRequest();
        try {
            $callback();
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'WCPM_REDIRECT:')) {
                return substr($e->getMessage(), strlen('WCPM_REDIRECT:'));
            }
            throw $e;
        }
        $this->fail('Expected an admin redirect, but handler returned normally.');
    }

    protected function captureCsv(callable $callback): string
    {
        $this->syncRequest();
        try {
            $callback();
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'WCPM_CSV:')) {
                return substr($e->getMessage(), strlen('WCPM_CSV:'));
            }
            throw $e;
        }
        $this->fail('Expected a CSV export marker, but handler returned normally.');
    }

    protected function expectWpDie(callable $callback, ?int $expectedCode = null): void
    {
        $this->syncRequest();
        try {
            $callback();
        } catch (\WPDieException $e) {
            if ($expectedCode !== null) {
                $this->assertSame($expectedCode, (int) $e->getCode());
            }
            return;
        }
        $this->fail('Expected wp_die() to stop the request.');
    }

    /** @return array<string, string> */
    protected function redirectQuery(string $url): array
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        parse_str($query, $args);
        return array_map('strval', array_filter($args, 'is_scalar'));
    }

    protected function clearPost(): void
    {
        $_POST = [];
        $_REQUEST = [];
    }
}
