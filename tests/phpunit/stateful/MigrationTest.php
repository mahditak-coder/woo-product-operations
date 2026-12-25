<?php
declare(strict_types=1);

namespace WCPM\Tests\Stateful;

use WCPM\Campaigns;
use WCPM\History;
use WCPM\Migration;
use WCPM\Operations;
use WCPM\Plugin;
use WCPM\Schedule;

final class MigrationTest extends StatefulTestCase
{
    public function testPreflightAndRunAreBlockedWhileLegacyPluginIsActive(): void
    {
        $this->createLegacyTables();
        update_option('osh_db_version', '1.14.0', false);
        $this->assertFalse(Migration::legacyPluginActive());
        update_option('active_plugins', ['omniseller-hub/omniseller-hub.php'], true);

        $preflight = Migration::preflight();
        $this->assertTrue($preflight['legacy_plugin_active']);
        $this->assertFalse($preflight['can_run']);
        $this->assertSame('1.14.0', $preflight['legacy_db_version']);
        $begin = Migration::begin();
        $this->assertFalse($begin['ok']);
        $this->assertStringContainsString('OmniSeller Hub', (string) ($begin['error'] ?? ''));
        $run = Migration::run();
        $this->assertFalse($run['ok'] ?? false);
        $this->assertSame('idle', Migration::state()['status']);
        $this->assertSame(0, (int) (History::query()['total']));
    }

    public function testPreflightIsReadOnlyAndReportsCountsWithoutRunningAnything(): void
    {
        $this->seedLegacyFixture();
        $before = $this->legacySnapshot();
        $preflight = Migration::preflight();
        $this->assertFalse($preflight['legacy_plugin_active']);
        $this->assertTrue($preflight['can_run']);
        $this->assertSame(122, $preflight['tables']['price_history']['count']);
        $this->assertSame(120, $preflight['eligible_history']);
        $this->assertSame(2, $preflight['excluded_history']);
        $this->assertSame(2, $preflight['active_campaigns']);
        $this->assertSame(2, $preflight['pending_batches']);
        $this->assertSame($before, $this->legacySnapshot());
        $this->assertSame('idle', $preflight['migration']['status']);
        $this->assertStringNotContainsString('secret', (string) wp_json_encode($preflight));
        $this->assertSame(0, (int) (History::query()['total']));
        $this->assertSame(0, (int) (Operations::query()['total']));
        $this->assertSame(0, (int) (Campaigns::query()['total']));
    }

    public function testChunkedIdempotentMigrationPreservesLegacyAndNeverResumesUnfinishedWork(): void
    {
        global $wpdb;
        update_option('timezone_string', 'Asia/Tehran');
        $this->seedLegacyFixture();
        $p1 = $this->makeProduct('محصول ساده مهاجرت', '100000');
        $variable = $this->makeVariableProduct('محصول متغیر مهاجرت', '200000');
        $this->populateLegacyTargets($p1, $variable);
        $before = $this->legacySnapshot();

        $first = Migration::run();
        $this->assertTrue($first['ok'] ?? false, (string) ($first['error'] ?? ''));
        $this->assertFalse($first['completed'] ?? false, '120 history rows must take more than one chunked run');
        $stateMid = Migration::state();
        $this->assertSame('running', $stateMid['status']);
        $this->assertSame(100, (int) $stateMid['steps']['price_history']['processed']);
        $this->assertSame(100, (int) $stateMid['steps']['price_history']['imported']);
        $this->assertSame(100, (int) $stateMid['steps']['price_history']['after_id']);
        $this->assertFalse((bool) $stateMid['steps']['price_history']['done']);
        $this->assertSame(100, (int) (History::query()['total']));
        $this->assertSame($before, $this->legacySnapshot(), 'preflight/chunk must not modify osh_* data');

        $second = Migration::run();
        $this->assertTrue($second['ok'] ?? false, (string) ($second['error'] ?? ''));
        $this->assertTrue($second['completed'] ?? false, 'continuation must finish the migration');
        $state = Migration::state();
        $this->assertSame('completed', $state['status']);
        $this->assertNotEmpty($state['started_at']);
        $this->assertNotEmpty($state['finished_at']);
        foreach (['price_history', 'campaigns', 'campaign_items', 'batches', 'batch_items'] as $step) {
            $this->assertTrue((bool) $state['steps'][$step]['done'], 'step not done: ' . $step);
        }

        // Legacy tables/options are byte-for-byte untouched.
        $this->assertSame($before, $this->legacySnapshot());
        $legacyCampaign = $wpdb->get_row('SELECT * FROM ' . $wpdb->prefix . 'osh_campaigns WHERE id = 1');
        $this->assertSame('ACTIVE', $legacyCampaign->status);
        $legacyBatch = $wpdb->get_row("SELECT * FROM {$wpdb->prefix}osh_batches WHERE id = 'batch-running'");
        $this->assertSame('running', $legacyBatch->status);

        // Price history: only woocommerce/empty channel rows imported, with stable legacy_id.
        $historyTable = Plugin::table('price_history');
        $this->assertSame(120, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$historyTable} WHERE source = 'legacy_import'"));
        $this->assertSame(120, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$historyTable} WHERE legacy_id LIKE 'osh_price_history:%'"));
        $this->assertSame(0, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$historyTable} WHERE legacy_id IN ('osh_price_history:101','osh_price_history:102')"));
        $this->assertSame(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$historyTable} WHERE legacy_id = 'osh_price_history:1'"));
        $row1 = $wpdb->get_row("SELECT * FROM {$historyTable} WHERE legacy_id = 'osh_price_history:1'");
        $this->assertSame('regular_price', $row1->field, 'legacy row without rule_id is regular price');
        $this->assertSame('100000.00', $row1->old_value);
        $this->assertSame('110000.00', $row1->new_value);
        $this->assertSame('legacy_import', $row1->source);
        $this->assertSame('2026-01-10 06:30:00', $row1->changed_at, 'legacy local 10:00 Asia/Tehran => 06:30 UTC');
        $this->assertNull($row1->operation_id);
        $this->assertNull($row1->campaign_id);
        $saleRow = $wpdb->get_row("SELECT * FROM {$historyTable} WHERE legacy_id = 'osh_price_history:2'");
        $this->assertSame('sale_price', $saleRow->field, 'rule_id > 0 maps to sale campaign history');
        $this->assertSame(1, (int) $saleRow->campaign_id, 'rule_id maps to imported campaign');

        // Campaigns: active/scheduled become needs_review and are never auto-scheduled.
        $campaignTable = Plugin::table('campaigns');
        $this->assertSame(4, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignTable} WHERE legacy_id LIKE 'osh_campaign:%'"));
        $c1 = $wpdb->get_row("SELECT * FROM {$campaignTable} WHERE legacy_id = 'osh_campaign:1'");
        $c2 = $wpdb->get_row("SELECT * FROM {$campaignTable} WHERE legacy_id = 'osh_campaign:2'");
        $c3 = $wpdb->get_row("SELECT * FROM {$campaignTable} WHERE legacy_id = 'osh_campaign:3'");
        $c4 = $wpdb->get_row("SELECT * FROM {$campaignTable} WHERE legacy_id = 'osh_campaign:4'");
        $this->assertSame('needs_review', $c1->status);
        $this->assertSame('needs_review', $c4->status);
        $this->assertSame('completed', $c2->status);
        $this->assertNotEmpty($c2->finished_at);
        $this->assertSame('canceled', $c3->status);
        $this->assertNotEmpty($c3->finished_at, 'canceled is a terminal status');
        $this->assertSame('2026-02-01 06:30:00', $c1->starts_at_utc, 'legacy local start converted to UTC');
        $this->assertSame('2026-02-10 06:30:00', $c1->ends_at_utc);
        $c1Rule = json_decode((string) $c1->rule_json, true);
        $this->assertSame('sale_price', $c1Rule['rule']['field'] ?? '');
        $this->assertSame('percent_decrease', $c1Rule['rule']['mode'] ?? '');
        $this->assertSame(10.0, (float) ($c1Rule['rule']['amount'] ?? 0));
        $this->assertSame('Asia/Tehran', $c1->store_timezone);
        $this->assertSame(0, (int) $c1->created_by, 'legacy campaign has no mapped actor; system actor 0');
        $this->assertFalse(as_has_scheduled_action('wcpm_campaign_start', [(int) $c1->id], 'wcpm'));
        $this->assertFalse(as_has_scheduled_action('wcpm_campaign_end', [(int) $c1->id], 'wcpm'));
        $this->assertFalse(as_has_scheduled_action('wcpm_campaign_start', [(int) $c4->id], 'wcpm'));

        // Campaign items: active legacy => needs_review with current price snapshot, historical => skipped.
        $ciTable = Plugin::table('campaign_items');
        $this->assertSame(3, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$ciTable} WHERE legacy_id LIKE 'osh_campaign_product:%'"));
        $activeItem = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$ciTable} WHERE campaign_id = %d AND product_id = %d AND variation_id = 0", (int) $c1->id, $p1));
        $this->assertNotNull($activeItem);
        $this->assertSame('needs_review', $activeItem->item_status);
        $this->assertSame('100000.00', $activeItem->before_regular);
        $this->assertSame('100000.00', $activeItem->after_regular, 'no automatic mutation; base snapshot equals current price');
        $this->assertNotEmpty($activeItem->error);
        $activeVariation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$ciTable} WHERE campaign_id = %d AND product_id = %d AND variation_id = %d", (int) $c4->id, $variable['parent'], $variable['variations'][0]));
        $this->assertNotNull($activeVariation);
        $this->assertSame('needs_review', $activeVariation->item_status);
        $this->assertSame('200000.00', $activeVariation->before_regular);
        $historyItem = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$ciTable} WHERE campaign_id = %d AND product_id = %d", (int) $c2->id, $p1));
        $this->assertSame('skipped', $historyItem->item_status);
        $missing = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$ciTable} WHERE legacy_id = %s", 'osh_campaign_product:99'));
        $this->assertNull($missing);

        // Batches: finished org operations imported as history, unfinished as needs_review with no pending schedule.
        $opsTable = Plugin::table('operations');
        $this->assertSame(2, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$opsTable} WHERE legacy_id LIKE 'osh_batch:%'"));
        $opDone = $wpdb->get_row("SELECT * FROM {$opsTable} WHERE legacy_id = 'osh_batch:batch-done'");
        $opRunning = $wpdb->get_row("SELECT * FROM {$opsTable} WHERE legacy_id = 'osh_batch:batch-running'");
        $opOther = $wpdb->get_row("SELECT * FROM {$opsTable} WHERE legacy_id = 'osh_batch:batch-telegram'");
        $this->assertSame('completed', $opDone->status);
        $this->assertSame('needs_review', $opRunning->status);
        $this->assertNotEmpty($opRunning->error);
        $this->assertNull($opOther, 'non-price legacy batch is out of scope');
        $this->assertFalse(as_has_scheduled_action('wcpm_process_operation', [(int) $opRunning->id], 'wcpm'));
        $this->assertFalse(as_has_scheduled_action('wcpm_process_operation', [(int) $opDone->id], 'wcpm'));
        $this->assertSame(0, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$opsTable} WHERE legacy_id LIKE 'osh_batch:%' AND status = 'pending'"));
        $this->assertSame('', (string) $opRunning->lease_owner);
        $opParams = json_decode((string) $opRunning->params_json, true);
        $this->assertSame('batch-running', $opParams['legacy']['batch_id'] ?? '');

        // Batch items: historical records only; unfinished item is skipped, never queued.
        $oiTable = Plugin::table('operation_items');
        $this->assertSame(3, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$oiTable} WHERE legacy_id LIKE 'osh_batch_item:%'"));
        $itemApplied = $wpdb->get_row("SELECT * FROM {$oiTable} WHERE legacy_id = 'osh_batch_item:1'");
        $itemPending = $wpdb->get_row("SELECT * FROM {$oiTable} WHERE legacy_id = 'osh_batch_item:2'");
        $itemFailed = $wpdb->get_row("SELECT * FROM {$oiTable} WHERE legacy_id = 'osh_batch_item:3'");
        $this->assertSame('applied', $itemApplied->item_status);
        $this->assertSame('skipped', $itemPending->item_status);
        $this->assertSame('failed', $itemFailed->item_status);
        $this->assertSame('100000.00', $itemApplied->before_json !== null ? json_decode((string) $itemApplied->before_json, true)['regular_price'] : null);
        $this->assertSame('110000.00', json_decode((string) $itemApplied->after_json, true)['regular_price']);
        $this->assertNotEmpty($itemPending->error);

        // Prices are not touched by migration of historical price data.
        $this->assertSame('100000', $this->price($p1)['regular_price']);
        $this->assertSame('200000', $this->price($variable['parent'], $variable['variations'][0])['regular_price']);

        // Summary and idempotent rerun.
        $this->assertSame(120, (int) ($state['summary']['price_history']['imported'] ?? 0));
        $this->assertSame(4, (int) ($state['summary']['campaigns']['imported'] ?? 0));
        $this->assertSame(3, (int) ($state['summary']['campaign_items']['imported'] ?? 0));
        $this->assertSame(2, (int) ($state['summary']['batches']['imported'] ?? 0));
        $this->assertSame(3, (int) ($state['summary']['batch_items']['imported'] ?? 0));
        $historyCount = (int) (History::query([], 1, 100)['total']);
        $rerun = Migration::run();
        $this->assertTrue($rerun['ok'] ?? false);
        $this->assertTrue($rerun['completed'] ?? false);
        $this->assertSame($historyCount, (int) (History::query([], 1, 100)['total']));
        $this->assertSame(4, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignTable} WHERE legacy_id LIKE 'osh_campaign:%'"));
        $this->assertSame(2, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$opsTable} WHERE legacy_id LIKE 'osh_batch:%'"));
        $this->assertSame($before, $this->legacySnapshot());

        // End option never contains secrets or legacy ciphertext.
        $rawState = (string) get_option(Migration::OPTION, '');
        $this->assertStringNotContainsString('secret-legacy-token', $rawState);
    }

    public function testMissingLegacyTablesYieldEmptySummaryAndSafeCompletion(): void
    {
        $preflight = Migration::preflight();
        $this->assertFalse($preflight['can_run']);
        $this->assertSame(0, (int) $preflight['eligible_history']);
        foreach (['price_history', 'campaigns', 'campaign_products', 'batches', 'batch_items'] as $name) {
            $this->assertFalse($preflight['tables'][$name]['exists']);
        }
        // Explicit run still completes safely with zero imports and no tables created for legacy.
        $run = Migration::run();
        $this->assertTrue($run['ok'] ?? false, (string) ($run['error'] ?? ''));
        $this->assertTrue($run['completed'] ?? false);
        $this->assertSame('completed', Migration::state()['status']);
        $this->assertFalse(Migration::tableExists('price_history'));
        $this->assertSame(0, (int) (History::query()['total']));
    }

    private function seedLegacyFixture(): void
    {
        global $wpdb;
        $this->createLegacyTables();
        update_option('osh_db_version', '1.14.0', false);
        update_option('osh_keep_me', 'legacy-value', false);

        // 120 eligible price history rows (100 woocommerce, 20 empty channel),
        // plus 2 excluded channel rows (telegram, market).
        $history = $wpdb->prefix . 'osh_price_history';
        for ($i = 1; $i <= 122; $i++) {
            $channel = 'woocommerce';
            if ($i > 120) {
                $channel = '';
            }
            if ($i === 101) {
                $channel = 'telegram';
            }
            if ($i === 102) {
                $channel = 'market';
            }
            $rule = $i === 2 ? 1 : 0;
            $batch = $i === 1 ? 'batch-done' : 'batch-running';
            $created = $i === 1 ? '2026-01-10 10:00:00' : '2026-01-11 10:00:00';
            $wpdb->insert($history, [
                'id' => $i,
                'batch_id' => $batch,
                'created_at' => $created,
                'user_id' => $i === 1 ? 7 : 0,
                'channel_key' => $channel,
                'rule_id' => $rule,
                'product_id' => 1,
                'variation_id' => 0,
                'old_price' => '100000.00',
                'new_price' => '110000.00',
                'status' => 'applied',
            ], ['%d', '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%s']);
        }

        // Legacy campaigns.
        $campaigns = $wpdb->prefix . 'osh_campaigns';
        $campaignRows = [
            [1, 'کمپین فعال قدیمی', 'ACTIVE', '2026-02-01 10:00:00', '2026-02-10 10:00:00', 'percent', 10, '2026-01-20 09:00:00'],
            [2, 'کمپین تمام‌شده قدیمی', 'COMPLETED', '2026-01-01 10:00:00', '2026-01-05 10:00:00', 'fixed', 5000, '2025-12-30 09:00:00'],
            [3, 'کمپین پیش‌نویس قدیمی', 'DRAFT', '2026-03-01 10:00:00', '2026-03-05 10:00:00', 'set', 90000, '2026-02-20 09:00:00'],
            [4, 'کمپین زمان‌بندی قدیمی', 'SCHEDULED', '2026-04-01 10:00:00', '2026-04-05 10:00:00', 'percent', -5, '2026-03-20 09:00:00'],
        ];
        foreach ($campaignRows as [$id, $name, $status, $start, $end, $type, $amount, $created]) {
            $wpdb->insert($campaigns, [
                'id' => $id,
                'name' => $name,
                'description' => 'legacy-campaign-secret-description',
                'start_at' => $start,
                'end_at' => $end,
                'type' => $type,
                'amount' => $amount,
                'round_to' => 1000,
                'channels' => 'woocommerce,telegram',
                'category_id' => 0,
                'category_ids' => '1,2',
                'status' => $status,
                'created_at' => $created,
                'updated_at' => $created,
            ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s']);
        }

        // Legacy batch rows: one completed, one unfinished (running), one Telegram-only.
        $batches = $wpdb->prefix . 'osh_batches';
        $batchRows = [
            ['batch-done', 'price', 'done', 2, 2, 0, '', '2026-01-09 10:00:00', '2026-01-09 10:05:00', 7],
            ['batch-running', 'price_update', 'running', 13, 1, 1, 'legacy batch partial message', '2026-01-10 10:00:00', '2026-01-10 10:05:00', 0],
            ['batch-telegram', 'telegram_sync', 'pending', 3, 0, 0, '', '2026-01-10 10:00:00', '2026-01-10 10:00:00', 0],
        ];
        foreach ($batchRows as [$id, $type, $status, $total, $success, $failed, $message, $created, $updated, $actor]) {
            $wpdb->insert($batches, [
                'id' => $id,
                'type' => $type,
                'status' => $status,
                'total' => $total,
                'success' => $success,
                'failed' => $failed,
                'message' => $message,
                'created_at' => $created,
                'updated_at' => $updated,
                'correlation_id' => 'corr-' . $id,
                'actor_id' => $actor,
            ], ['%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d']);
        }
    }

    /**
     * Adds rows needing real product IDs for snapshots/lookups.
     *
     * @param array{parent:int, variations:array<int, int>} $variable
     */
    private function populateLegacyTargets(int $simpleId, array $variable): void
    {
        global $wpdb;
        // Legacy history row #1/#2 references product 1; update to the real product.
        $wpdb->update($wpdb->prefix . 'osh_price_history', ['product_id' => $simpleId], ['id' => 1], ['%d'], ['%d']);
        $wpdb->update($wpdb->prefix . 'osh_price_history', ['product_id' => $simpleId], ['id' => 2], ['%d'], ['%d']);

        $cp = $wpdb->prefix . 'osh_campaign_products';
        $wpdb->insert($cp, ['id' => 1, 'campaign_id' => 1, 'product_id' => $simpleId, 'variation_id' => 0], ['%d', '%d', '%d', '%d']);
        $wpdb->insert($cp, ['id' => 2, 'campaign_id' => 4, 'product_id' => $variable['parent'], 'variation_id' => $variable['variations'][0]], ['%d', '%d', '%d', '%d']);
        $wpdb->insert($cp, ['id' => 3, 'campaign_id' => 2, 'product_id' => $simpleId, 'variation_id' => 0], ['%d', '%d', '%d', '%d']);

        $bi = $wpdb->prefix . 'osh_batch_items';
        $wpdb->insert($bi, [
            'id' => 1, 'batch_id' => 'batch-done', 'product_id' => $simpleId, 'variation_id' => 0,
            'new_price' => '110000.00', 'status' => 'applied', 'error' => null, 'attempts' => 1,
            'next_attempt_at' => null, 'updated_at' => '2026-01-09 10:05:00',
        ], ['%d', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s']);
        $wpdb->insert($bi, [
            'id' => 2, 'batch_id' => 'batch-running', 'product_id' => $simpleId, 'variation_id' => 0,
            'new_price' => '95000.00', 'status' => 'pending', 'error' => null, 'attempts' => 0,
            'next_attempt_at' => null, 'updated_at' => '2026-01-10 10:05:00',
        ], ['%d', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s']);
        $wpdb->insert($bi, [
            'id' => 3, 'batch_id' => 'batch-running', 'product_id' => $variable['parent'], 'variation_id' => $variable['variations'][1],
            'new_price' => '150000.00', 'status' => 'error', 'error' => '<script>boom</script>legacy failed', 'attempts' => 2,
            'next_attempt_at' => null, 'updated_at' => '2026-01-10 10:05:00',
        ], ['%d', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s']);
    }
}
