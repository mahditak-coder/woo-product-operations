<?php
declare(strict_types=1);

namespace WCPM\Tests\Integration;

use WCPM\Admin_History;
use WCPM\Csv;
use WCPM\History;
use WCPM\Operations;

final class HistoryRestoreTest extends IntegrationTestCase
{
    public function testHistoryFiltersPaginationExportAndSafeCsv(): void
    {
        $admin = $this->makeAdminUser();
        $p1 = $this->makeProduct(['name' => 'ZebraHistory Alpha', 'regular_price' => '110000']);
        $p2 = $this->makeProduct(['name' => 'Other History Product', 'regular_price' => '400']);

        $r1 = History::log([
            'operation_id' => 11,
            'product_id' => $p1,
            'field' => 'regular_price',
            'old_value' => '=1+1',
            'new_value' => '110000',
            'changed_at' => '2026-01-10 10:00:00',
            'actor_id' => $admin,
            'source' => 'bulk',
        ]);
        $r2 = History::log([
            'campaign_id' => 5,
            'product_id' => $p1,
            'variation_id' => 0,
            'field' => 'sale_price',
            'old_value' => '90000',
            'new_value' => '80000',
            'changed_at' => '2026-01-11 10:00:00',
            'actor_id' => 0,
            'source' => 'campaign',
        ]);
        $r3 = History::log([
            'product_id' => $p2,
            'field' => 'regular_price',
            'old_value' => '500',
            'new_value' => '400',
            'changed_at' => '2026-02-01 10:00:00',
            'actor_id' => 999999,
            'source' => 'restore',
            'restore_of_id' => $r2,
        ]);
        $this->assertGreaterThan(0, $r1);
        $this->assertGreaterThan($r1, $r2);
        $this->assertGreaterThan($r2, $r3);
        $this->assertSame(0, History::log(['product_id' => 0, 'field' => 'regular_price']));
        $this->assertSame(0, History::log(['product_id' => $p1, 'field' => 'bogus']));
        $this->assertNotNull(History::find($r1));
        $this->assertNull(History::find(999999));

        $this->assertSame(3, $this->countHistory());
        $this->assertSame(2, History::query(['product_id' => $p1])['total']);
        $this->assertSame(2, History::query(['field' => 'regular_price'])['total']);
        $this->assertSame(1, History::query(['source' => 'campaign'])['total']);
        $this->assertSame(1, History::query(['actor_id' => $admin])['total']);
        $this->assertSame(1, History::query(['actor_id' => 999999])['total']);
        $this->assertSame(1, History::query(['actor_id' => '0'])['total']);
        $this->assertSame(1, History::query(['operation_id' => 11])['total']);
        $this->assertSame(1, History::query(['campaign_id' => 5])['total']);
        $this->assertSame(2, History::query(['date_from' => '2026-01-10 00:00:00', 'date_to' => '2026-01-11 23:59:59'])['total']);
        $this->assertSame(2, History::query(['search' => 'ZebraHistory'])['total']);
        $this->assertSame(2, History::query(['search' => (string) $p1])['total']);
        $this->assertSame(1, History::query(['search' => (string) $p2])['total']);
        $this->assertSame(0, History::query(['search' => 'NoSuchProductXYZ'])['total']);
        $this->assertSame(0, History::query(['product_id' => 999999])['total']);

        $pageOne = History::query([], 1, 2);
        $this->assertSame(3, $pageOne['total']);
        $this->assertSame(2, $pageOne['pages']);
        $this->assertCount(2, $pageOne['items']);
        $pageTwo = History::query([], 2, 2);
        $this->assertCount(1, $pageTwo['items']);
        $this->assertSame($r3, (int) $pageOne['items'][0]->id, 'newest changes first');

        $export = History::exportData(['product_id' => $p1], 100);
        $this->assertCount(2, $export['rows']);
        $this->assertFalse($export['truncated']);
        $this->assertContains('ZebraHistory Alpha', array_column($export['rows'], 5));
        $truncated = History::exportData([], 2);
        $this->assertTrue($truncated['truncated']);
        $this->assertCount(2, $truncated['rows']);

        $csv = Admin_History::buildExport(['product_id' => $p1]);
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString(',=1+1', $csv);
        $this->assertStringContainsString('قیمت عادی', $csv);
        $this->assertStringContainsString('کمپین', $csv);
        $this->assertSame(hash('sha256', Csv::build($export['headers'], $export['rows'])), hash('sha256', $csv));

        $this->assertSame('سیستم / زمان‌بند', History::actorLabel(0));
        $this->assertSame('کاربر #999999', History::actorLabel(999999));
        $user = get_userdata($admin);
        $this->assertSame((string) $user->display_name, History::actorLabel($admin));
        $this->assertSame('قیمت فروش', History::fieldLabel('sale_price'));
        $this->assertSame('بازگردانی', History::sourceLabel('restore'));
        $this->assertSame('مهاجرت از نسخه قدیمی', History::sourceLabel('legacy_import'));
    }

    private function countHistory(): int
    {
        return (int) (History::query([], 1, 100)['total']);
    }

    public function testRestorePlanAppliesWithPreviewAndLinksHistory(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '120000']);
        $historyId = History::log([
            'product_id' => $product,
            'field' => 'regular_price',
            'old_value' => '100000',
            'new_value' => '120000',
            'actor_id' => $admin,
            'source' => 'bulk',
        ]);

        $plan = Operations::buildRestorePlan([$historyId]);
        $this->assertTrue($plan['ok'], (string) ($plan['error'] ?? ''));
        $this->assertCount(1, $plan['items']);
        $this->assertSame('pending', $plan['items'][0]['item_status']);
        $this->assertSame('100000.00', $plan['items'][0]['after']['regular_price']);
        $this->assertSame($historyId, $plan['items'][0]['restore_of_id']);
        // Preview does not change the price.
        $this->assertSame('120000', $this->price($product)['regular_price']);

        $created = Operations::createFromRestorePlan($plan, $admin);
        $this->assertTrue($created['ok'], (string) ($created['error'] ?? ''));
        $opId = (int) $created['id'];
        $this->assertSame('restore', Operations::get($opId)->type);
        $this->assertSame('pending', Operations::get($opId)->status);
        $result = Operations::processChunk($opId, 'restore-worker', 10);
        $this->assertSame('completed', $result['status']);
        $this->assertSame('100000.00', $this->price($product)['regular_price']);
        $this->assertSame('restored', Operations::items($opId)[0]->item_status);

        $rows = History::query(['operation_id' => $opId], 1, 10);
        $this->assertSame(1, $rows['total']);
        $row = $rows['items'][0];
        $this->assertSame('restore', $row->source);
        $this->assertSame($historyId, (int) $row->restore_of_id);
        $this->assertSame($admin, (int) $row->actor_id);
        $this->assertSame('120000.00', $row->old_value);
        $this->assertSame('100000.00', $row->new_value);
        $this->assertSame(2, $this->countHistory());
    }

    public function testRestorePlanDetectsConflictDuplicatesAndInvalidTargets(): void
    {
        $product = $this->makeProduct(['regular_price' => '125000', 'sale_price' => '60000']);
        $hOlder = History::log([
            'product_id' => $product,
            'field' => 'regular_price',
            'old_value' => '100000',
            'new_value' => '110000',
            'source' => 'bulk',
        ]);
        $hNewer = History::log([
            'product_id' => $product,
            'field' => 'regular_price',
            'old_value' => '110000',
            'new_value' => '125000',
            'source' => 'bulk',
        ]);

        $stale = Operations::buildRestorePlan([$hOlder]);
        $this->assertTrue($stale['ok']);
        $this->assertSame('conflict', $stale['items'][0]['item_status']);
        $this->assertNotSame('', $stale['items'][0]['error']);
        $this->assertNull($stale['items'][0]['after']);

        $duplicate = Operations::buildRestorePlan([$hNewer, $hOlder]);
        $this->assertTrue($duplicate['ok']);
        $this->assertCount(1, $duplicate['items']);
        $this->assertSame('pending', $duplicate['items'][0]['item_status']);
        $this->assertNotEmpty($duplicate['notes'], 'second history row for the same target must be rejected as duplicate');

        // Invalid previous value (empty old sale price) is skipped, never applied.
        $hEmptySale = History::log([
            'product_id' => $product,
            'field' => 'sale_price',
            'old_value' => '',
            'new_value' => '60000',
            'source' => 'bulk',
        ]);
        $emptySale = Operations::buildRestorePlan([$hEmptySale]);
        $this->assertTrue($emptySale['ok']);
        $this->assertSame('skipped', $emptySale['items'][0]['item_status']);
        $this->assertNull($emptySale['items'][0]['after']);

        // Invalid previous sale price not below the current regular price is skipped.
        $wcProduct = wc_get_product($product);
        $wcProduct->set_regular_price('55000');
        $wcProduct->save();
        $hBadSale = History::log([
            'product_id' => $product,
            'field' => 'sale_price',
            'old_value' => '70000',
            'new_value' => '50000',
            'source' => 'bulk',
        ]);
        $wcProduct->set_sale_price('50000');
        $wcProduct->save();
        $badSale = Operations::buildRestorePlan([$hBadSale]);
        $this->assertTrue($badSale['ok']);
        $this->assertSame('skipped', $badSale['items'][0]['item_status']);
        $this->assertNull($badSale['items'][0]['after']);

        // Missing rows produce notes and an error when nothing is restorable.
        $missing = Operations::buildRestorePlan([999999]);
        $this->assertFalse($missing['ok']);
        $this->assertNotEmpty($missing['notes']);
        $this->assertFalse(Operations::buildRestorePlan([])['ok']);
        $this->assertFalse(Operations::buildRestorePlan(range(1, 101))['ok']);

        // Deleted/trashed products become failed items without price changes.
        $trashedProduct = $this->makeProduct(['regular_price' => '100000']);
        $hTrashed = History::log([
            'product_id' => $trashedProduct,
            'field' => 'regular_price',
            'old_value' => '80000',
            'new_value' => '100000',
            'source' => 'bulk',
        ]);
        wp_trash_post($trashedProduct);
        $trashedPlan = Operations::buildRestorePlan([$hTrashed]);
        $this->assertTrue($trashedPlan['ok']);
        $this->assertSame('failed', $trashedPlan['items'][0]['item_status']);
        $this->assertNull($trashedPlan['items'][0]['after']);
    }

    public function testRestoreDetectsConcurrentPriceChangeAtExecutionTime(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '120000']);
        $historyId = History::log([
            'product_id' => $product,
            'field' => 'regular_price',
            'old_value' => '100000',
            'new_value' => '120000',
            'source' => 'bulk',
        ]);
        $plan = Operations::buildRestorePlan([$historyId]);
        $this->assertSame('pending', $plan['items'][0]['item_status']);
        $opId = (int) Operations::createFromRestorePlan($plan, $admin)['id'];

        // Change the price after preview but before execution.
        $wcProduct = wc_get_product($product);
        $wcProduct->set_regular_price('130000');
        $wcProduct->save();

        $result = Operations::processChunk($opId, 'restore-worker', 10);
        $this->assertSame('needs_review', $result['status']);
        $this->assertSame('130000', $this->price($product)['regular_price']);
        $this->assertSame('conflict', Operations::items($opId)[0]->item_status);
        $this->assertSame(1, $this->countHistory(), 'no restore history row is logged for a conflict');
    }
}
