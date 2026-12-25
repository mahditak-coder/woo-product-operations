<?php
declare(strict_types=1);

namespace WCPM\Tests\Stateful;

use WCPM\Admin;
use WCPM\Campaigns;
use WCPM\Events;
use WCPM\History;
use WCPM\Install;
use WCPM\Migration;
use WCPM\Operations;
use WCPM\Plugin;
use WCPM\Uninstall;

final class UninstallTest extends StatefulTestCase
{
    private function createSiblingTable(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wctbp_dummy';
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$table} (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, label varchar(190) NOT NULL DEFAULT '', PRIMARY KEY (id))");
        $wpdb->insert($table, ['label' => 'sibling-owned'], ['%s']);
    }

    private function dropSiblingTable(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'wctbp_dummy');
    }

    /** @return array<string, mixed> */
    private function seedOwnData(): array
    {
        global $wpdb;
        $admin = wp_insert_user([
            'user_login' => 'wcpm_admin_' . strtolower(wp_generate_password(8, false)),
            'user_pass' => wp_generate_password(16),
            'user_email' => 'wcpm-admin-' . strtolower(wp_generate_password(8, false)) . '@example.test',
            'role' => 'administrator',
        ]);
        $this->assertIsInt($admin);
        wp_set_current_user($admin);
        $productId = $this->makeProduct('محصول حذف افزونه', '100000');

        // Real core operations/campaign/history/event rows.
        $plan = Operations::buildBulkPlan([$productId], ['field' => 'regular_price', 'mode' => 'set', 'amount' => '100000']);
        $this->assertTrue($plan['ok']);
        $createdOp = Operations::createFromBulkPlan($plan, $admin);
        $this->assertTrue($createdOp['ok']);
        $opId = (int) $createdOp['id'];
        $this->assertGreaterThan(0, $opId);
        $campaignPreview = Campaigns::preview([
            'name' => 'کمپین حذف افزونه',
            'description' => 'fixture',
            'starts_at' => gmdate('Y-m-d H:i:s', time() + 3600),
            'ends_at' => gmdate('Y-m-d H:i:s', time() + 7200),
            'product_ids' => [$productId],
            'rule' => ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '5'],
        ]);
        $this->assertTrue($campaignPreview['ok']);
        $campaignId = (int) Campaigns::createFromPreview($campaignPreview, $admin)['id'];
        $this->assertGreaterThan(0, $campaignId);
        $historyId = History::log([
            'product_id' => $productId,
            'field' => 'regular_price',
            'old_value' => '90000.00',
            'new_value' => '100000.00',
            'actor_id' => $admin,
            'source' => 'bulk',
        ]);
        $this->assertGreaterThan(0, $historyId);
        Events::log('uninstall_probe', 'probe message', ['probe' => 1]);

        // Options, transients, post meta.
        update_option('wcpm_custom_extra', 'should-delete', false);
        update_option(Migration::OPTION, (string) wp_json_encode(['status' => 'completed']), false);
        set_transient('wcpm_notice_' . $admin, ['type' => 'info', 'message' => 'x'], 120);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            '_transient_wcpm_cache_probe',
            'x'
        ));
        update_post_meta($productId, '_wcpm_probe', 'owned-meta');
        update_post_meta($productId, '_wctbp_probe', 'sibling-meta');
        update_post_meta($productId, '_osh_probe', 'legacy-meta');

        // Schedules: WP-Cron own + legacy + sibling, and Action Scheduler groups.
        wp_schedule_single_event(time() + 3600, 'wcpm_recover');
        wp_schedule_single_event(time() + 3600, 'wctbp_process_job', [99]);
        wp_schedule_single_event(time() + 3600, 'osh_process_task');
        $ownAction = as_schedule_single_action(time() + 3600, 'wcpm_process_operation', [$opId + 500], 'wcpm');
        $siblingAction = as_schedule_single_action(time() + 3600, 'wctbp_process_job', [123], 'wctbp');
        $this->assertIsInt($ownAction);
        $this->assertIsInt($siblingAction);

        // Legacy + sibling ownership fixtures.
        $this->createLegacyTables();
        update_option('osh_db_version', '1.14.0', false);
        update_option('osh_keep_me', 'legacy-value', false);
        update_option('wctbp_custom_extra', 'sibling-option', false);
        $wpdb->insert($wpdb->prefix . 'osh_campaigns', [
            'id' => 1,
            'name' => 'کمپین قدیمی',
            'description' => null,
            'start_at' => '2026-01-01 00:00:00',
            'end_at' => '2026-01-02 00:00:00',
            'type' => 'percent',
            'amount' => 10,
            'round_to' => 1000,
            'channels' => 'woocommerce',
            'status' => 'COMPLETED',
            'created_at' => '2025-12-31 00:00:00',
            'updated_at' => '2026-01-02 00:00:00',
        ], ['%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s']);
        $this->createSiblingTable();
        return ['admin' => $admin, 'product' => $productId, 'op' => $opId, 'campaign' => $campaignId, 'own_action' => $ownAction, 'sibling_action' => $siblingAction];
    }

    private function actionExists(int $actionId): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'actionscheduler_actions WHERE action_id = %d',
            $actionId
        )) > 0;
    }

    private function groupExists(string $slug): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'actionscheduler_groups WHERE slug = %s',
            $slug
        )) > 0;
    }

    private function groupActionCount(string $slug): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'actionscheduler_actions a INNER JOIN ' . $wpdb->prefix . 'actionscheduler_groups g ON g.group_id = a.group_id WHERE g.slug = %s',
            $slug
        ));
    }

    private function assertSiblingAndLegacyUntouched(int $productId, int $siblingAction): void
    {
        global $wpdb;
        $legacyCampaigns = $wpdb->prefix . 'osh_campaigns';
        $this->assertSame($legacyCampaigns, (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($legacyCampaigns))));
        $this->assertSame(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$legacyCampaigns}"));
        $this->assertSame('1.14.0', (string) get_option('osh_db_version'));
        $this->assertSame('legacy-value', (string) get_option('osh_keep_me'));
        $this->assertSame('legacy-meta', (string) get_post_meta($productId, '_osh_probe', true));
        $this->assertNotFalse(wp_next_scheduled('osh_process_task'));

        $siblingTable = $wpdb->prefix . 'wctbp_dummy';
        $this->assertSame($siblingTable, (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($siblingTable))));
        $this->assertSame(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$siblingTable}"));
        $this->assertSame('sibling-option', (string) get_option('wctbp_custom_extra'));
        $this->assertSame('sibling-meta', (string) get_post_meta($productId, '_wctbp_probe', true));
        $this->assertNotFalse(wp_next_scheduled('wctbp_process_job', [99]));
        $this->assertTrue($this->actionExists($siblingAction));
        $this->assertTrue($this->groupExists('wctbp'));
        $this->assertGreaterThanOrEqual(1, $this->groupActionCount('wctbp'));
    }

    public function testKeepModeRemovesOnlyCapabilitiesAndKeepsAllOwnData(): void
    {
        global $wpdb;
        try {
            $seeded = $this->seedOwnData();
            update_option(Install::DELETE_OPTION, 'no');
            $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_PRICING));
            $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_CAMPAIGNS));
            $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_RESTORE));
            $this->assertTrue(get_role('shop_manager')->has_cap(Admin::CAP_PRICING));
            $this->assertTrue(get_role('shop_manager')->has_cap(Admin::CAP_CAMPAIGNS));
            $this->assertFalse(get_role('shop_manager')->has_cap(Admin::CAP_RESTORE));

            Uninstall::run();

            foreach (['administrator', 'shop_manager'] as $roleName) {
                foreach (Uninstall::CAPABILITIES as $cap) {
                    $this->assertFalse(get_role($roleName)->has_cap($cap), "{$roleName} still has {$cap}");
                }
            }
            foreach (Plugin::TABLES as $name) {
                $table = Plugin::table($name);
                $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
                $this->assertSame($table, (string) $found, 'keep mode must keep own table ' . $name);
            }
            $this->assertNotNull(Operations::get($seeded['op']));
            $this->assertNotNull(Campaigns::get($seeded['campaign']));
            $this->assertSame(1, (int) (History::query()['total']));
            $this->assertNotEmpty(Events::recent());
            $this->assertSame(WCPM_DB_VERSION, (string) get_option(Install::DB_OPTION));
            $this->assertSame('no', (string) get_option(Install::DELETE_OPTION));
            $this->assertSame('should-delete', (string) get_option('wcpm_custom_extra'));
            $this->assertSame('owned-meta', (string) get_post_meta($seeded['product'], '_wcpm_probe', true));
            $this->assertIsArray(get_transient('wcpm_notice_' . $seeded['admin']));
            $this->assertNotFalse(wp_next_scheduled('wcpm_recover'));
            $this->assertTrue($this->actionExists($seeded['own_action']));
            $this->assertSiblingAndLegacyUntouched($seeded['product'], $seeded['sibling_action']);
        } finally {
            $this->dropSiblingTable();
        }
    }

    public function testDeleteModeDropsOnlyThisProductsDataAndNeverLegacyOrSibling(): void
    {
        global $wpdb;
        try {
            $seeded = $this->seedOwnData();
            update_option(Install::DELETE_OPTION, 'yes');
            $this->assertNotFalse(wp_next_scheduled('wcpm_recover'));
            $this->assertTrue($this->actionExists($seeded['own_action']));
            $this->assertTrue($this->groupExists('wcpm'));

            Uninstall::run();

            foreach (Plugin::TABLES as $name) {
                $table = Plugin::table($name);
                $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
                $this->assertNull($found, 'delete mode must drop own table ' . $name);
            }
            $this->assertSame('', (string) get_option(Install::DB_OPTION));
            $this->assertSame('', (string) get_option(Install::DELETE_OPTION));
            $this->assertFalse(get_option(Migration::OPTION, false));
            $this->assertFalse(get_option('wcpm_custom_extra', false));
            $this->assertFalse(get_option('_transient_wcpm_cache_probe', false));
            $this->assertFalse(get_transient('wcpm_notice_' . $seeded['admin']));
            $this->assertSame('', (string) get_post_meta($seeded['product'], '_wcpm_probe', true));
            foreach (['administrator', 'shop_manager'] as $roleName) {
                foreach (Uninstall::CAPABILITIES as $cap) {
                    $this->assertFalse(get_role($roleName)->has_cap($cap));
                }
            }
            $this->assertFalse(wp_next_scheduled('wcpm_recover'));
            $this->assertFalse($this->actionExists($seeded['own_action']));
            $this->assertFalse($this->groupExists('wcpm'));
            $this->assertSame(0, $this->groupActionCount('wcpm'));
            $this->assertSiblingAndLegacyUntouched($seeded['product'], $seeded['sibling_action']);
        } finally {
            $this->dropSiblingTable();
        }
    }

    public function testActivationSeedsSafeDefaultsAndCapabilities(): void
    {
        $this->assertSame('no', (string) get_option(Install::DELETE_OPTION));
        $this->assertSame(WCPM_DB_VERSION, (string) get_option(Install::DB_OPTION));
        $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_PRICING));
        $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_CAMPAIGNS));
        $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_RESTORE));
        $this->assertTrue(get_role('shop_manager')->has_cap(Admin::CAP_PRICING));
        $this->assertTrue(get_role('shop_manager')->has_cap(Admin::CAP_CAMPAIGNS));
        $this->assertFalse(get_role('shop_manager')->has_cap(Admin::CAP_RESTORE));
        $this->assertTrue(Plugin::asAvailable());
        $this->assertTrue(as_has_scheduled_action('wcpm_recover', [], 'wcpm'));
        $this->assertTrue(as_has_scheduled_action('wcpm_campaign_catchup', [], 'wcpm'));
    }
}
