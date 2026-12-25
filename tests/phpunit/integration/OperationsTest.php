<?php
declare(strict_types=1);

namespace WCPM\Tests\Integration;

use WCPM\Operations;

final class OperationsTest extends IntegrationTestCase
{
    public function testCreateOperationValidationAndDuplicateCollapse(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $badType = Operations::createOperation('delete_everything', [], [], $admin);
        $this->assertFalse($badType['ok']);
        $empty = Operations::createOperation('bulk_price', [], [], $admin);
        $this->assertFalse($empty['ok']);
        $badItems = Operations::createOperation('bulk_price', [['product_id' => 0], ['product_id' => $product, 'field' => 'bogus']], [], $admin);
        $this->assertFalse($badItems['ok']);
        $missingSnapshot = Operations::createOperation('bulk_price', [[
            'product_id' => $product,
            'field' => 'regular_price',
            'item_status' => 'pending',
            'before' => null,
            'after' => null,
        ]], [], $admin);
        $this->assertTrue($missingSnapshot['ok']);
        $items = Operations::items((int) $missingSnapshot['id']);
        $this->assertCount(1, $items);
        $this->assertSame('failed', $items[0]->item_status);
        $this->assertSame('failed', Operations::get((int) $missingSnapshot['id'])->status);

        $duplicate = Operations::createOperation('bulk_price', [
            ['product_id' => $product, 'field' => 'regular_price', 'item_status' => 'skipped', 'error' => '<b>skip</b>'],
            ['product_id' => $product, 'field' => 'regular_price', 'item_status' => 'skipped', 'error' => 'second'],
        ], [], $admin);
        $this->assertTrue($duplicate['ok']);
        $dupItems = Operations::items((int) $duplicate['id']);
        $this->assertCount(1, $dupItems);
        $this->assertSame('skip', $dupItems[0]->error);
    }

    public function testFinalizeStatusesAndReportingQueries(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $base = [
            'product_id' => $product,
            'field' => 'regular_price',
            'before' => ['regular_price' => '100000', 'sale_price' => '', 'sale_from' => '', 'sale_to' => ''],
            'after' => ['regular_price' => '90000', 'sale_price' => '', 'sale_from' => '', 'sale_to' => ''],
        ];

        $skipped = Operations::createOperation('bulk_price', [$base + ['item_status' => 'skipped', 'error' => 'noop']], [], $admin);
        $this->assertSame('completed', Operations::get((int) $skipped['id'])->status);
        $failed = Operations::createOperation('bulk_price', [$base + ['item_status' => 'failed', 'error' => 'boom']], [], $admin);
        $this->assertSame('failed', Operations::get((int) $failed['id'])->status);
        $conflict = Operations::createOperation('bulk_price', [$base + ['item_status' => 'conflict', 'error' => 'conflict']], [], $admin);
        $this->assertSame('needs_review', Operations::get((int) $conflict['id'])->status);
        $other = $this->makeProduct(['regular_price' => '120000']);
        $mixed = Operations::createOperation('bulk_price', [
            $base + ['item_status' => 'conflict', 'error' => 'conflict'],
            array_merge($base, ['product_id' => $other, 'item_status' => 'failed', 'error' => 'boom']),
        ], [], $admin);
        $this->assertSame('failed', Operations::get((int) $mixed['id'])->status);

        $this->assertSame(4, Operations::dashboardCounts()['total']);
        $this->assertSame(0, Operations::dashboardCounts()['active']);
        $this->assertSame(3, Operations::dashboardCounts()['failed']);
        $this->assertSame(2, Operations::dashboardCounts()['conflicts']);
        $list = Operations::query(['status' => 'failed'], 1, 1);
        $this->assertSame(2, $list['total']);
        $this->assertSame(2, $list['pages']);
        $this->assertCount(1, $list['items']);

        $json = Operations::query(['type' => 'bulk_price', 'status' => 'completed']);
        $this->assertSame(1, $json['total']);
        $page = Operations::query([], 2, 2);
        $this->assertSame(4, $page['total']);
        $this->assertSame(2, $page['page']);
        $this->assertCount(2, $page['items']);
    }

    public function testOperationHelpersNeverLeakMarkupAndDecodeSnapshotsSafely(): void
    {
        $this->assertSame('a c', Operations::cleanError("<script>x</script>a   <b>c</b>"));
        $this->assertSame(500, strlen(Operations::cleanError(str_repeat('x', 900))));
        $snapshot = Operations::decodeSnapshot('{"regular_price":"100","sale_price":null,"sale_from":"2026-01-01 00:00:00","sale_to":5,"extra":"drop"}');
        $this->assertSame([
            'regular_price' => '100',
            'sale_price' => '',
            'sale_from' => '2026-01-01 00:00:00',
            'sale_to' => '5',
        ], $snapshot);
        $this->assertNull(Operations::decodeSnapshot(null));
        $this->assertNull(Operations::decodeSnapshot('not-json'));
        $this->assertSame([], Operations::decodeParams('[]'));
        $this->assertSame('قیمت‌گذاری گروهی', Operations::typeLabel('bulk_price'));
        $this->assertSame('در حال اجرا', Operations::statusLabel('running'));
        $this->assertSame('تعارض', Operations::itemStatusLabel('conflict'));
        $this->assertSame('unknown', Operations::statusLabel('unknown'));
    }
}
