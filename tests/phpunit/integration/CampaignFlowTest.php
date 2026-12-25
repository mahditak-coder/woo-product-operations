<?php
declare(strict_types=1);

namespace WCPM\Tests\Integration;

use WCPM\Campaigns;
use WCPM\History;
use WCPM\Operations;
use WCPM\Plugin;
use WCPM\Schedule;

final class CampaignFlowTest extends IntegrationTestCase
{
    protected function tearDown(): void
    {
        update_option('timezone_string', 'UTC');
        parent::tear_down();
    }

    /**
     * @param array<int, int> $productIds
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function input(string $name, array $productIds, array $rule, int $startOffset = 0, int $endOffset = 7200): array
    {
        return [
            'name' => $name,
            'description' => 'توضیح کمپین تست',
            'starts_at' => gmdate('Y-m-d H:i:s', time() + $startOffset),
            'ends_at' => gmdate('Y-m-d H:i:s', time() + $endOffset),
            'product_ids' => $productIds,
            'rule' => $rule,
        ];
    }

    public function testPreviewValidatesInputsAndConvertsStoreTimezone(): void
    {
        $product = $this->makeProduct(['regular_price' => '100000']);
        $rule = ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10'];

        $this->assertFalse(Campaigns::preview(array_merge($this->input('', [$product], $rule), ['name' => '']))['ok']);
        $this->assertFalse(Campaigns::preview(array_merge($this->input('x', [$product], $rule), ['starts_at' => 'bad-date']))['ok']);
        $this->assertFalse(Campaigns::preview($this->input('x', [$product], $rule, -7200, -3600))['ok'], 'end in past');
        $this->assertFalse(Campaigns::preview($this->input('x', [$product], $rule, 7200, 3600))['ok'], 'start after end');
        $this->assertFalse(Campaigns::preview($this->input('x', [], $rule))['ok']);
        $this->assertFalse(Campaigns::preview($this->input('x', [$product], ['field' => 'bad', 'mode' => 'set', 'amount' => 1]))['ok']);

        update_option('timezone_string', 'Asia/Tehran');
        $timezone = wp_timezone();
        $this->assertSame('Asia/Tehran', $timezone->getName());
        $startLocal = Schedule::fromUtc(gmdate('Y-m-d H:i:s', time() + 3600), $timezone);
        $endLocal = Schedule::fromUtc(gmdate('Y-m-d H:i:s', time() + 7200), $timezone);
        $preview = Campaigns::preview(array_merge($this->input('Timezone Campaign', [$product], $rule), [
            'starts_at' => $startLocal,
            'ends_at' => $endLocal,
        ]));
        $this->assertTrue($preview['ok'], (string) ($preview['error'] ?? ''));
        $this->assertSame('Asia/Tehran', $preview['store_timezone']);
        $this->assertSame(Schedule::toUtc($startLocal, $timezone), $preview['starts_at_utc']);
        $this->assertSame(Schedule::toUtc($endLocal, $timezone), $preview['ends_at_utc']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $preview['starts_at_utc']);
        $this->assertSame(1, $preview['pending_count']);
        $this->assertSame('110000.00', $preview['items'][0]['after']['regular_price']);
        $this->assertSame('100000.00', $preview['items'][0]['before']['regular_price']);
        $this->assertFalse($preview['has_conflicts']);
    }

    public function testCampaignPreviewCreateAntiStackingAndCancelScheduled(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $rule = ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10'];

        $preview = Campaigns::preview($this->input('First Campaign', [$product], $rule, 0, 7200));
        $this->assertTrue($preview['ok']);
        $created = Campaigns::createFromPreview($preview, $admin);
        $this->assertTrue($created['ok'], (string) ($created['error'] ?? ''));
        $campaignId = (int) $created['id'];
        $campaign = Campaigns::get($campaignId);
        $this->assertSame('scheduled', $campaign->status);
        $this->assertSame($admin, (int) $campaign->created_by);
        $this->assertTrue(as_has_scheduled_action('wcpm_campaign_start', [$campaignId], 'wcpm'));
        $this->assertTrue(as_has_scheduled_action('wcpm_campaign_end', [$campaignId], 'wcpm'));
        $this->assertSame(0, (int) (Operations::query()['total']), 'creating campaign must not change prices inline');

        // Re-creating the same preview after a campaign exists must be rejected by the creation-time recheck.
        $duplicate = Campaigns::createFromPreview($preview, $admin);
        $this->assertFalse($duplicate['ok']);

        // Overlapping campaign on the same product is flagged and refused.
        $overlap = Campaigns::preview($this->input('Overlap Campaign', [$product], $rule, 1800, 9000));
        $this->assertTrue($overlap['ok']);
        $this->assertTrue($overlap['has_conflicts']);
        $this->assertSame(0, $overlap['pending_count']);
        $conflictItem = null;
        foreach ($overlap['items'] as $item) {
            if (($item['item_status'] ?? '') === 'conflict') {
                $conflictItem = $item;
            }
        }
        $this->assertNotNull($conflictItem);
        $this->assertStringContainsString((string) $campaignId, (string) $conflictItem['error']);
        $refused = Campaigns::createFromPreview($overlap, $admin);
        $this->assertFalse($refused['ok']);

        // Bulk pricing also respects the non-terminal campaign lock.
        $bulk = Operations::buildBulkPlan([$product], ['field' => 'regular_price', 'mode' => 'set', 'amount' => '99000']);
        $this->assertTrue($bulk['ok']);
        $this->assertSame('conflict', $bulk['items'][0]['item_status']);
        $this->assertStringContainsString((string) $campaignId, (string) $bulk['items'][0]['error']);

        // A campaign on a different product is accepted (non-terminal campaigns block only their own targets).
        $otherProduct = $this->makeProduct(['regular_price' => '120000']);
        $later = Campaigns::preview($this->input('Later Campaign', [$otherProduct], $rule, 8000, 15000));
        $this->assertTrue($later['ok']);
        $this->assertFalse($later['has_conflicts']);
        $laterCreated = Campaigns::createFromPreview($later, $admin);
        $this->assertTrue($laterCreated['ok'], (string) ($laterCreated['error'] ?? ''));
        $laterId = (int) $laterCreated['id'];

        // Cancelling a scheduled campaign does not touch prices and unschedules its actions.
        $stopped = Campaigns::end($laterId, true, $admin);
        $this->assertTrue($stopped['ok']);
        $this->assertSame('canceled', $stopped['status']);
        $this->assertFalse(as_has_scheduled_action('wcpm_campaign_start', [$laterId], 'wcpm'));
        $this->assertFalse(as_has_scheduled_action('wcpm_campaign_end', [$laterId], 'wcpm'));
        $this->assertSame('100000', $this->price($product)['regular_price']);
        $this->assertSame(0, (int) (History::query()['total']));
        $this->assertSame('scheduled', Campaigns::get($campaignId)->status);
        $this->assertSame(1, Campaigns::dashboardCounts()['scheduled']);
        $this->assertSame(1, Campaigns::query(['status' => 'canceled'])['total']);
        $this->assertCount(1, Campaigns::items($campaignId));
        $this->assertCount(1, Campaigns::items($laterId));
    }

    public function testCampaignLifecycleAppliesAndRestoresWithHistory(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $rule = ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10'];
        $preview = Campaigns::preview($this->input('Lifecycle Campaign', [$product], $rule, 0, 7200));
        $this->assertTrue($preview['ok']);
        $campaignId = (int) Campaigns::createFromPreview($preview, $admin)['id'];

        $start = Campaigns::start($campaignId);
        $this->assertTrue($start['ok'], (string) ($start['error'] ?? ''));
        $this->assertTrue($start['started']);
        $applyOp = (int) $start['operation_id'];
        $this->assertSame('running', Campaigns::get($campaignId)->status);
        $this->assertSame('campaign_apply', Operations::get($applyOp)->type);
        // Starting twice is idempotent and does not create a second operation.
        $again = Campaigns::start($campaignId);
        $this->assertFalse($again['started']);
        $this->assertSame(1, (int) (Operations::query(['type' => 'campaign_apply'])['total']));

        $applied = Operations::processChunk($applyOp, 'campaign-worker', 10);
        $this->assertSame('completed', $applied['status']);
        $this->assertSame('110000.00', $this->price($product)['regular_price']);
        $this->assertSame('running', Campaigns::get($campaignId)->status);
        $campaignItems = Campaigns::items($campaignId);
        $this->assertSame('applied', $campaignItems[0]->item_status);
        $this->assertNotEmpty($campaignItems[0]->applied_at);
        $history = History::query(['campaign_id' => $campaignId], 1, 10);
        $this->assertSame(1, $history['total']);
        $this->assertSame('campaign', $history['items'][0]->source);
        $this->assertSame(0, (int) $history['items'][0]->actor_id);
        $this->assertSame('100000.00', $history['items'][0]->old_value);
        $this->assertSame('110000.00', $history['items'][0]->new_value);

        $ending = Campaigns::end($campaignId, true, $admin);
        $this->assertTrue($ending['ok'], (string) ($ending['error'] ?? ''));
        $this->assertTrue($ending['ended']);
        $this->assertSame('paused', $ending['status']);
        $endOp = (int) $ending['operation_id'];
        $this->assertSame('campaign_end', Operations::get($endOp)->type);
        // Ending again while end operation is active is idempotent.
        $secondEnd = Campaigns::end($campaignId, true, $admin);
        $this->assertTrue($secondEnd['ok']);
        $this->assertFalse($secondEnd['ended']);

        $restored = Operations::processChunk($endOp, 'end-worker', 10);
        $this->assertSame('completed', $restored['status']);
        $this->assertSame('100000.00', $this->price($product)['regular_price']);
        $this->assertSame('completed', Campaigns::get($campaignId)->status);
        $this->assertNotEmpty(Campaigns::get($campaignId)->finished_at);
        $campaignItems = Campaigns::items($campaignId);
        $this->assertSame('restored', $campaignItems[0]->item_status);
        $this->assertNotEmpty($campaignItems[0]->restored_at);
        $history = History::query(['campaign_id' => $campaignId], 1, 10);
        $this->assertSame(2, $history['total']);
        $this->assertSame('restore', $history['items'][0]->source);
        $this->assertSame($admin, (int) $history['items'][0]->actor_id);
        $this->assertSame('110000.00', $history['items'][0]->old_value);
        $this->assertSame('100000.00', $history['items'][0]->new_value);
        $this->assertSame('completed', Operations::get($endOp)->status);
        $this->assertSame('campaign_end', Operations::get($endOp)->type);
    }

    public function testCampaignEndPreservesNewerManualPriceAsConflict(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $rule = ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10'];
        $preview = Campaigns::preview($this->input('Conflict End Campaign', [$product], $rule, 0, 7200));
        $campaignId = (int) Campaigns::createFromPreview($preview, $admin)['id'];
        $applyOp = (int) Campaigns::start($campaignId)['operation_id'];
        Operations::processChunk($applyOp, 'apply-worker', 10);
        $this->assertSame('110000.00', $this->price($product)['regular_price']);

        $wcProduct = wc_get_product($product);
        $wcProduct->set_regular_price('115000');
        $wcProduct->save();

        $end = Campaigns::end($campaignId, false, 0);
        $this->assertTrue($end['ok']);
        $endOp = (int) $end['operation_id'];
        $result = Operations::processChunk($endOp, 'end-worker', 10);
        $this->assertSame('needs_review', $result['status']);
        $this->assertSame('115000', $this->price($product)['regular_price']);
        $this->assertSame('needs_review', Campaigns::get($campaignId)->status);
        $this->assertSame('conflict', Campaigns::items($campaignId)[0]->item_status);
        $this->assertSame(1, (int) (History::query(['campaign_id' => $campaignId])['total']));
    }

    public function testCampaignStartConflictMovesToNeedsReviewWithoutOverwrite(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $rule = ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10'];
        $preview = Campaigns::preview($this->input('Start Conflict Campaign', [$product], $rule, 0, 7200));
        $campaignId = (int) Campaigns::createFromPreview($preview, $admin)['id'];

        $wcProduct = wc_get_product($product);
        $wcProduct->set_regular_price('108000');
        $wcProduct->save();

        $start = Campaigns::start($campaignId);
        $this->assertTrue($start['ok']);
        $result = Operations::processChunk((int) $start['operation_id'], 'start-worker', 10);
        $this->assertSame('needs_review', $result['status']);
        $this->assertSame('108000', $this->price($product)['regular_price']);
        $this->assertSame('needs_review', Campaigns::get($campaignId)->status);
        $this->assertSame('conflict', Campaigns::items($campaignId)[0]->item_status);
        $this->assertSame(0, (int) (History::query(['campaign_id' => $campaignId])['total']));

        // Explicit manual acknowledgement closes a campaign with nothing applied (no price rewrite).
        $stop = Campaigns::end($campaignId, true, $admin);
        $this->assertTrue($stop['ok']);
        $this->assertSame('canceled', $stop['status']);
        $this->assertSame('108000', $this->price($product)['regular_price']);
    }

    public function testCatchUpStartsDueCampaignsAndExpiresMissedOnes(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $p1 = $this->makeProduct(['regular_price' => '100000']);
        $p2 = $this->makeProduct(['regular_price' => '200000']);
        $rule = ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10'];

        $due = Campaigns::preview($this->input('Due Campaign', [$p1], $rule, 0, 7200));
        $dueId = (int) Campaigns::createFromPreview($due, $admin)['id'];
        $missed = Campaigns::preview($this->input('Missed Campaign', [$p2], $rule, 0, 7200));
        $missedId = (int) Campaigns::createFromPreview($missed, $admin)['id'];

        $pastStart = gmdate('Y-m-d H:i:s', time() - 120);
        $pastEnd = gmdate('Y-m-d H:i:s', time() - 60);
        $futureEnd = gmdate('Y-m-d H:i:s', time() + 3600);
        $wpdb->update(
            Plugin::table('campaigns'),
            ['starts_at_utc' => $pastStart, 'ends_at_utc' => $futureEnd],
            ['id' => $dueId],
            ['%s', '%s'],
            ['%d']
        );
        $wpdb->update(
            Plugin::table('campaigns'),
            ['starts_at_utc' => gmdate('Y-m-d H:i:s', time() - 7200), 'ends_at_utc' => $pastEnd],
            ['id' => $missedId],
            ['%s', '%s'],
            ['%d']
        );

        Campaigns::catchUp();
        $dueAfter = Campaigns::get($dueId);
        $this->assertSame('running', $dueAfter->status);
        $this->assertSame('completed', Campaigns::get($missedId)->status);
        $this->assertNotEmpty(Campaigns::get($missedId)->finished_at);
        $this->assertSame('200000', $this->price($p2)['regular_price']);
        $this->assertSame(0, (int) (History::query(['campaign_id' => $missedId])['total']));

        $applyOps = Operations::query(['type' => 'campaign_apply', 'status' => 'pending']);
        $this->assertSame(1, $applyOps['total']);
        $opId = (int) $applyOps['items'][0]->id;
        Operations::processChunk($opId, 'catchup-worker', 10);
        $this->assertSame('110000.00', $this->price($p1)['regular_price']);

        // Catch-up also ends a running campaign whose end time passed.
        $wpdb->update(
            Plugin::table('campaigns'),
            ['ends_at_utc' => $pastEnd],
            ['id' => $dueId],
            ['%s'],
            ['%d']
        );
        Campaigns::catchUp();
        $this->assertSame('paused', Campaigns::get($dueId)->status);
        $endOps = Operations::query(['type' => 'campaign_end', 'status' => 'pending']);
        $this->assertSame(1, $endOps['total']);
        Operations::processChunk((int) $endOps['items'][0]->id, 'catchup-end-worker', 10);
        $this->assertSame('completed', Campaigns::get($dueId)->status);
        $this->assertSame('100000.00', $this->price($p1)['regular_price']);
    }
}
