<?php
declare(strict_types=1);

namespace WCPM\Tests\Integration;

use WCPM\History;
use WCPM\Operations;
use WCPM\Plugin;

final class PricingFlowTest extends IntegrationTestCase
{
    public function testBulkPlanExpandsSimpleVariableAndSkipsInvalidTargets(): void
    {
        $simple = $this->makeProduct(['name' => 'Simple Bulk', 'regular_price' => '100000']);
        $variable = $this->makeVariableProduct('Variable Bulk');
        $trashed = $this->makeProduct(['name' => 'Trashed Bulk', 'regular_price' => '50000']);
        wp_trash_post($trashed);

        $plan = Operations::buildBulkPlan([$simple, $variable['parent'], $trashed, 999999], [
            'field' => 'regular_price',
            'mode' => 'percent_increase',
            'amount' => '10',
        ]);
        $this->assertTrue($plan['ok']);
        $this->assertCount(3, $plan['items']);
        $byTarget = [];
        foreach ($plan['items'] as $item) {
            $byTarget[$item['product_id'] . ':' . $item['variation_id']] = $item;
            $this->assertSame('pending', $item['item_status']);
        }
        $this->assertSame('110000.00', $byTarget[$simple . ':0']['after']['regular_price']);
        $this->assertSame('100000.00', $byTarget[$simple . ':0']['before']['regular_price']);
        $variationOne = $byTarget[$variable['parent'] . ':' . $variable['variations'][0]];
        $variationTwo = $byTarget[$variable['parent'] . ':' . $variable['variations'][1]];
        $this->assertSame('132000.00', $variationOne['after']['regular_price']);
        $this->assertSame('143000.00', $variationTwo['after']['regular_price']);
        $skippedIds = array_map(static fn (array $row): int => $row['id'], $plan['skipped']);
        $this->assertContains($trashed, $skippedIds);
        $this->assertContains(999999, $skippedIds);

        // Preview performs no writes.
        $this->assertSame('100000', $this->price($simple)['regular_price']);
        $this->assertSame(0, (int) (Operations::query()['total']));
        $this->assertSame(0, (int) (History::query()['total']));
    }

    public function testBulkPlanSkipsInvalidSaleRulesAndUnchangedPrices(): void
    {
        $product = $this->makeProduct(['regular_price' => '100000', 'sale_price' => '80000']);
        $tooHigh = Operations::buildBulkPlan([$product], [
            'field' => 'sale_price',
            'mode' => 'set',
            'amount' => '100000',
        ]);
        $this->assertTrue($tooHigh['ok']);
        $this->assertSame('skipped', $tooHigh['items'][0]['item_status']);
        $this->assertNotSame('', $tooHigh['items'][0]['error']);

        $noop = Operations::buildBulkPlan([$product], [
            'field' => 'regular_price',
            'mode' => 'set',
            'amount' => '100000',
        ]);
        $this->assertTrue($noop['ok']);
        $this->assertSame('skipped', $noop['items'][0]['item_status']);

        $bad = Operations::buildBulkPlan([$product], ['field' => 'nope', 'mode' => 'set', 'amount' => '1']);
        $this->assertFalse($bad['ok']);
        $empty = Operations::buildBulkPlan([], ['field' => 'regular_price', 'mode' => 'set', 'amount' => '1']);
        $this->assertFalse($empty['ok']);
    }

    public function testBulkOperationProcessesChunksAppliesPricesAndLogsHistory(): void
    {
        $admin = $this->makeAdminUser();
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[] = $this->makeProduct(['name' => 'Chunk Product ' . $i, 'regular_price' => (string) (100000 + $i)]);
        }
        $plan = Operations::buildBulkPlan($ids, [
            'field' => 'regular_price',
            'mode' => 'fixed_increase',
            'amount' => '5000',
        ]);
        $this->assertTrue($plan['ok']);
        $created = Operations::createFromBulkPlan($plan, $admin);
        $this->assertTrue($created['ok'], (string) ($created['error'] ?? ''));
        $opId = (int) $created['id'];
        $op = Operations::get($opId);
        $this->assertSame('pending', $op->status);
        $this->assertSame(5, (int) $op->total);
        $this->assertTrue(as_has_scheduled_action('wcpm_process_operation', [$opId], 'wcpm'));

        $first = Operations::processChunk($opId, 'worker-one', 2);
        $this->assertTrue($first['ok']);
        $this->assertTrue($first['acquired']);
        $this->assertSame(2, $first['processed']);
        $this->assertSame(3, $first['remaining']);
        $this->assertSame('running', $first['status']);
        $this->assertSame('105001.00', $this->price($ids[0])['regular_price']);
        $this->assertSame('105002.00', $this->price($ids[1])['regular_price']);
        $this->assertSame('100003', $this->price($ids[2])['regular_price']);

        // A different worker cannot acquire while the lease is held; after cleanup it can.
        $second = Operations::processChunk($opId, 'worker-two', 2);
        $this->assertSame(2, $second['processed']);
        $this->assertSame(1, $second['remaining']);
        $final = Operations::processChunk($opId, 'worker-three', 2);
        $this->assertSame(0, $final['remaining']);
        $this->assertSame('completed', $final['status']);

        $finalOp = Operations::get($opId);
        $this->assertSame('completed', $finalOp->status);
        $this->assertSame(5, (int) $finalOp->processed);
        $this->assertSame(0, (int) $finalOp->failed);
        $this->assertNotEmpty($finalOp->finished_at);
        foreach ($ids as $i => $id) {
            $this->assertSame((string) (105000 + $i + 1) . '.00', $this->price($id)['regular_price']);
        }

        $hist = History::query(['operation_id' => $opId], 1, 50);
        $this->assertSame(5, $hist['total']);
        foreach ($hist['items'] as $row) {
            $this->assertSame('bulk', $row->source);
            $this->assertSame($admin, (int) $row->actor_id);
            $this->assertSame('regular_price', $row->field);
        }
        $counts = Operations::counts($opId);
        $this->assertSame(5, $counts['applied']);
        $this->assertSame(0, $counts['pending']);
        $this->assertSame(1, (int) (Operations::query(['type' => 'bulk_price', 'status' => 'completed'])['total']));
    }

    public function testStalePreviewConflictsWithoutOverwritingNewPrice(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $plan = Operations::buildBulkPlan([$product], [
            'field' => 'regular_price',
            'mode' => 'percent_increase',
            'amount' => '10',
        ]);
        $created = Operations::createFromBulkPlan($plan, $admin);
        $opId = (int) $created['id'];

        // A manager changes the price after the preview but before the chunk runs.
        $wcProduct = wc_get_product($product);
        $wcProduct->set_regular_price('105000');
        $wcProduct->save();

        $result = Operations::processChunk($opId, 'conflict-worker', 10);
        $this->assertSame(0, $result['remaining']);
        $this->assertSame('needs_review', $result['status']);
        $this->assertSame('105000', $this->price($product)['regular_price']);
        $this->assertSame(0, (int) (History::query(['operation_id' => $opId])['total']));
        $items = Operations::items($opId);
        $this->assertSame('conflict', $items[0]->item_status);
        $this->assertNotSame('', (string) $items[0]->error);
    }

    public function testLeaseIsRespectedAndExpiredLeaseCanBeRecovered(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $plan = Operations::buildBulkPlan([$product], ['field' => 'regular_price', 'mode' => 'set', 'amount' => '90000']);
        $opId = (int) Operations::createFromBulkPlan($plan, $admin)['id'];

        $future = gmdate('Y-m-d H:i:s', time() + 600);
        $wpdb->update(
            Plugin::table('operations'),
            ['status' => 'running', 'lease_owner' => 'other-worker', 'lease_expires_at' => $future, 'updated_at' => gmdate('Y-m-d H:i:s')],
            ['id' => $opId],
            ['%s', '%s', '%s', '%s'],
            ['%d']
        );
        $blocked = Operations::processChunk($opId, 'worker-b', 10);
        $this->assertTrue($blocked['ok']);
        $this->assertFalse($blocked['acquired']);
        $this->assertSame(0, $blocked['processed']);
        $this->assertSame('100000', $this->price($product)['regular_price']);

        // Make the operation stale and recover it; recovery only reschedules.
        as_unschedule_all_actions('wcpm_process_operation', [$opId], 'wcpm');
        $stale = gmdate('Y-m-d H:i:s', time() - 600);
        $wpdb->update(
            Plugin::table('operations'),
            ['lease_owner' => '', 'lease_expires_at' => $stale, 'updated_at' => $stale],
            ['id' => $opId],
            ['%s', '%s', '%s'],
            ['%d']
        );
        Operations::recover();
        $recovered = Operations::get($opId);
        $this->assertSame('pending', $recovered->status);
        $this->assertSame('', $recovered->lease_owner);
        $this->assertTrue(as_has_scheduled_action('wcpm_process_operation', [$opId], 'wcpm'));
        $this->assertSame(0, (int) (History::query(['operation_id' => $opId])['total']), 'recovery must not process inline');

        // Expired lease is claimable by another worker.
        $wpdb->update(
            Plugin::table('operations'),
            ['status' => 'running', 'lease_owner' => 'dead-worker', 'lease_expires_at' => $stale],
            ['id' => $opId],
            ['%s', '%s', '%s'],
            ['%d']
        );
        $afterExpiry = Operations::processChunk($opId, 'fresh-worker', 10);
        $this->assertTrue($afterExpiry['acquired']);
        $this->assertSame('completed', $afterExpiry['status']);
        $this->assertSame('90000.00', $this->price($product)['regular_price']);
    }
}
