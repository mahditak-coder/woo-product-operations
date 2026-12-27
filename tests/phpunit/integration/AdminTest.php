<?php
declare(strict_types=1);

namespace WCPM\Tests\Integration;

use WCPM\Admin;
use WCPM\Admin_Bulk;
use WCPM\Admin_Campaigns;
use WCPM\Admin_Dashboard;
use WCPM\Admin_History;
use WCPM\Admin_Reports;
use WCPM\Campaigns;
use WCPM\Events;
use WCPM\History;
use WCPM\Migration;
use WCPM\Operations;
use WCPM\Plugin;
use WCPM\Schedule;

final class AdminTest extends IntegrationTestCase
{
    /** @return array<int, array{0:string, 1:array{0:class-string, 1:string}, 2:string}> */
    private function guardedPostHandlers(): array
    {
        return [
            ['wcpm_preview_bulk', [Admin_Bulk::class, 'handlePreview'], Admin::CAP_PRICING],
            ['wcpm_apply_bulk', [Admin_Bulk::class, 'handleApply'], Admin::CAP_PRICING],
            ['wcpm_preview_campaign', [Admin_Campaigns::class, 'handlePreview'], Admin::CAP_CAMPAIGNS],
            ['wcpm_create_campaign', [Admin_Campaigns::class, 'handleCreate'], Admin::CAP_CAMPAIGNS],
            ['wcpm_stop_campaign', [Admin_Campaigns::class, 'handleStop'], Admin::CAP_CAMPAIGNS],
            ['wcpm_restore_preview', [Admin_History::class, 'handleRestorePreview'], Admin::CAP_RESTORE],
            ['wcpm_restore_apply', [Admin_History::class, 'handleRestoreApply'], Admin::CAP_RESTORE],
            ['wcpm_export_history', [Admin_History::class, 'handleExport'], Admin::CAP_PRICING],
            ['wcpm_export_operations', [Admin_Reports::class, 'handleExport'], Admin::CAP_PRICING],
            ['wcpm_restore_operation', [Admin_Reports::class, 'handleRestoreOperation'], Admin::CAP_RESTORE],
            ['wcpm_save_settings', [Admin_Dashboard::class, 'handleSaveSettings'], Admin::CAP_RESTORE],
            ['wcpm_migration_preflight', [Admin_Dashboard::class, 'handleMigrationPreflight'], Admin::CAP_RESTORE],
            ['wcpm_migration_run', [Admin_Dashboard::class, 'handleMigrationRun'], Admin::CAP_RESTORE],
        ];
    }

    public function testAdminHooksCapabilitiesAndPostGuardRejectAnonymousAndMissingNonce(): void
    {
        $adminRole = get_role('administrator');
        $managerRole = get_role('shop_manager');
        $this->assertTrue($adminRole->has_cap(Admin::CAP_PRICING));
        $this->assertTrue($adminRole->has_cap(Admin::CAP_CAMPAIGNS));
        $this->assertTrue($adminRole->has_cap(Admin::CAP_RESTORE));
        $this->assertTrue($managerRole->has_cap(Admin::CAP_PRICING));
        $this->assertTrue($managerRole->has_cap(Admin::CAP_CAMPAIGNS));
        $this->assertFalse($managerRole->has_cap(Admin::CAP_RESTORE));

        Admin::register();
        $handlers = $this->guardedPostHandlers();
        foreach ($handlers as [$action, $callback]) {
            $this->assertNotFalse(has_action('admin_post_' . $action, $callback), 'missing admin_post hook for ' . $action);
        }
        $this->assertNotFalse(has_action('wp_ajax_wcpm_product_search', [Admin_Bulk::class, 'ajaxProductSearch']));
        $this->assertNotFalse(has_action('wp_ajax_wcpm_operation_status', [Admin_Reports::class, 'ajaxOperationStatus']));

        // Anonymous: rejected even with a valid nonce.
        wp_set_current_user(0);
        foreach ($handlers as [$action, $callback]) {
            $_POST = ['_wcpm_nonce' => wp_create_nonce($action)];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }

        // Subscriber: no capability.
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        foreach ($handlers as [$action, $callback]) {
            $_POST = ['_wcpm_nonce' => wp_create_nonce($action)];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }

        // Shop manager: pricing/campaign handlers pass guard but restore-only handlers are denied.
        $manager = $this->makeShopManager();
        foreach ($handlers as [$action, $callback, $cap]) {
            if ($cap === Admin::CAP_RESTORE) {
                $_POST = ['_wcpm_nonce' => wp_create_nonce($action)];
                $this->expectWpDie(static function () use ($callback): void {
                    call_user_func($callback);
                }, 403);
            }
        }
        $_POST = ['_wcpm_nonce' => wp_create_nonce('wcpm_preview_bulk')];
        $this->syncRequest();
        Admin::guardPost(Admin::CAP_PRICING, 'wcpm_preview_bulk');
        $this->assertSame($manager, get_current_user_id());
        $_POST = ['_wcpm_nonce' => wp_create_nonce('wcpm_preview_campaign')];
        $this->syncRequest();
        Admin::guardPost(Admin::CAP_CAMPAIGNS, 'wcpm_preview_campaign');

        // Administrator: missing/wrong nonce denied; exact nonce passes.
        $admin = $this->makeAdminUser();
        foreach ($handlers as [$action, $callback]) {
            $_POST = [];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
            $_POST = ['_wcpm_nonce' => wp_create_nonce('wrong_action')];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }
        $_POST = ['_wcpm_nonce' => wp_create_nonce('wcpm_save_settings')];
        $this->syncRequest();
        Admin::guardPost(Admin::CAP_RESTORE, 'wcpm_save_settings');
        $this->assertSame($admin, get_current_user_id());

        // requireCap denies subscribers with 403.
        wp_set_current_user($subscriber);
        $this->expectWpDie(static function (): void {
            Admin::requireCap(Admin::CAP_PRICING);
        }, 403);
    }

    public function testMenuRegistersFivePagesWithDedicatedCapabilitiesAndAssetsLocalizeNonces(): void
    {
        $admin = $this->makeAdminUser();
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        global $menu, $submenu, $_registered_pages;
        $menu = [];
        $submenu = [];
        $_registered_pages = [];
        Admin::menu();
        $slugs = [];
        foreach ((array) $menu as $item) {
            if (isset($item[2]) && str_starts_with((string) $item[2], 'wcpm')) {
                $slugs[(string) $item[2]] = [(string) $item[0], (string) $item[1]];
            }
        }
        $this->assertArrayHasKey('wcpm', $slugs);
        $this->assertSame(Admin::CAP_PRICING, $slugs['wcpm'][1]);
        $subSlugs = [];
        foreach ((array) ($submenu['wcpm'] ?? []) as $item) {
            $subSlugs[(string) $item[2]] = [(string) $item[0], (string) $item[1]];
        }
        $this->assertSame(Admin::CAP_PRICING, $subSlugs['wcpm-bulk'][1]);
        $this->assertSame(Admin::CAP_CAMPAIGNS, $subSlugs['wcpm-campaigns'][1]);
        $this->assertSame(Admin::CAP_PRICING, $subSlugs['wcpm-history'][1]);
        $this->assertSame(Admin::CAP_PRICING, $subSlugs['wcpm-reports'][1]);
        $this->assertCount(5, $subSlugs);
        $this->assertSame(Admin::CAP_PRICING, $subSlugs['wcpm'][1]);

        wp_set_current_user($admin);
        Admin::assets('toplevel_page_wcpm');
        $this->assertTrue(wp_style_is('wcpm-admin', 'enqueued'));
        $this->assertTrue(wp_script_is('wcpm-admin', 'enqueued'));
        $data = (string) wp_scripts()->get_data('wcpm-admin', 'data');
        $this->assertStringContainsString('WCPM_ADMIN', $data);
        $this->assertStringContainsString('searchNonce', $data);
        $this->assertStringContainsString('statusNonce', $data);
        $this->assertStringContainsString('ajaxUrl', $data);
        $this->assertStringNotContainsString('secret', $data);
    }

    public function testAjaxProductSearchRequiresNonceAndCapabilityAndReturnsMinimalFields(): void
    {
        $product = $this->makeProduct(['name' => 'کالای جست‌وجوی ادمین', 'regular_price' => '33000', 'sku' => 'SKU-ADM-1']);
        Admin::register();

        wp_set_current_user(0);
        $_REQUEST = ['term' => 'SKU-ADM-1'];
        $this->expectWpDie(function (): void {
            $this->withAjax(static function (): void {
                Admin_Bulk::ajaxProductSearch();
            });
        }, 403);
        $_REQUEST = ['nonce' => wp_create_nonce('wcpm_product_search'), 'term' => 'SKU-ADM-1'];
        $anonymous = $this->runAjax(static function (): void {
            Admin_Bulk::ajaxProductSearch();
        });
        $this->assertFalse($anonymous['success'] ?? true);

        $this->makeAdminUser();
        $_REQUEST = ['nonce' => wp_create_nonce('wcpm_product_search'), 'term' => 'SKU-ADM-1'];
        $response = $this->runAjax(static function (): void {
            Admin_Bulk::ajaxProductSearch();
        });
        $this->assertTrue($response['success'] ?? false);
        $items = $response['data']['items'] ?? [];
        $found = null;
        foreach ($items as $item) {
            if ((int) $item['id'] === $product) {
                $found = $item;
            }
        }
        $this->assertNotNull($found);
        $this->assertSame('کالای جست‌وجوی ادمین', $found['title']);
        $this->assertSame('simple', $found['type']);
        $keys = array_keys($found);
        sort($keys);
        $this->assertSame(['id', 'price', 'regular_price', 'sale_price', 'title', 'type'], $keys);

        $_REQUEST = ['nonce' => wp_create_nonce('wcpm_product_search'), 'term' => ''];
        $empty = $this->runAjax(static function (): void {
            Admin_Bulk::ajaxProductSearch();
        });
        $this->assertTrue($empty['success'] ?? false);
        $this->assertSame([], $empty['data']['items'] ?? null);

        // A subscriber with a valid nonce is denied.
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        $_REQUEST = ['nonce' => wp_create_nonce('wcpm_product_search'), 'term' => 'SKU-ADM-1'];
        $denied = $this->runAjax(static function (): void {
            Admin_Bulk::ajaxProductSearch();
        });
        $this->assertFalse($denied['success'] ?? true);

        // Invalid nonce fails before anything else.
        $this->makeAdminUser();
        $_REQUEST = ['nonce' => 'invalid', 'term' => 'SKU-ADM-1'];
        $this->expectWpDie(function (): void {
            $this->withAjax(static function (): void {
                Admin_Bulk::ajaxProductSearch();
            });
        }, 403);
    }

    public function testBulkAdminFlowRequiresPreviewTokenAndCreatesBackgroundOperation(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $previewNonce = wp_create_nonce('wcpm_preview_bulk');
        $_POST = [
            '_wcpm_nonce' => $previewNonce,
            'product_ids' => [(string) $product, 'not-a-number', '0'],
            'product_ids_raw' => (string) $product,
            'rule_field' => 'regular_price',
            'rule_mode' => 'percent_increase',
            'rule_amount' => '10',
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Bulk::handlePreview();
        });
        $query = $this->redirectQuery($url);
        $this->assertSame('wcpm-bulk', $query['page'] ?? '');
        $this->assertSame('1', $query['preview'] ?? '');
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertSame('success', $notice['type']);
        $stored = get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin);
        $this->assertIsArray($stored);
        $this->assertNotEmpty($stored['token']);
        $this->assertSame(1, count($stored['plan']['items']));
        $this->assertSame('100000', $this->price($product)['regular_price'], 'preview must not change price');
        $this->assertSame(0, (int) (Operations::query()['total']));

        $applyNonce = wp_create_nonce('wcpm_apply_bulk');
        $_POST = ['_wcpm_nonce' => $applyNonce, 'preview_token' => 'wrong-token'];
        $wrong = $this->captureRedirect(static function (): void {
            Admin_Bulk::handleApply();
        });
        $this->assertSame('wcpm-bulk', $this->redirectQuery($wrong)['page'] ?? '');
        $this->assertSame(0, (int) (Operations::query()['total']));
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertSame('error', $notice['type']);

        $_POST = ['_wcpm_nonce' => $applyNonce, 'preview_token' => $stored['token']];
        $applied = $this->captureRedirect(static function (): void {
            Admin_Bulk::handleApply();
        });
        $applyQuery = $this->redirectQuery($applied);
        $this->assertSame('wcpm-reports', $applyQuery['page'] ?? '');
        $opId = (int) ($applyQuery['operation_id'] ?? 0);
        $this->assertGreaterThan(0, $opId);
        $this->assertFalse(get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin));
        $this->assertSame('pending', Operations::get($opId)->status);
        $this->assertTrue(as_has_scheduled_action('wcpm_process_operation', [$opId], 'wcpm'));
        $this->assertSame('100000', $this->price($product)['regular_price'], 'apply must queue, not process inline');
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertSame('success', $notice['type']);
        $this->assertStringContainsString((string) $opId, $notice['message']);

        // Expired preview is rejected and deleted without creating an operation.
        $_POST = [
            '_wcpm_nonce' => $previewNonce,
            'product_ids' => [(string) $product],
            'rule_field' => 'regular_price',
            'rule_mode' => 'percent_increase',
            'rule_amount' => '5',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Bulk::handlePreview();
        });
        $expired = get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin);
        $expired['created_at'] = time() - 400;
        set_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin, $expired, 300);
        $_POST = ['_wcpm_nonce' => $applyNonce, 'preview_token' => $expired['token']];
        $expiredUrl = $this->captureRedirect(static function (): void {
            Admin_Bulk::handleApply();
        });
        $this->assertSame('wcpm-bulk', $this->redirectQuery($expiredUrl)['page'] ?? '');
        $this->assertFalse(get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin));
        $this->assertSame(1, (int) (Operations::query()['total']));

        // No-op preview produces zero pending items and cannot be applied.
        $_POST = [
            '_wcpm_nonce' => $previewNonce,
            'product_ids' => [(string) $product],
            'rule_field' => 'regular_price',
            'rule_mode' => 'set',
            'rule_amount' => '100000',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Bulk::handlePreview();
        });
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertSame('warning', $notice['type']);
        $noop = get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin);
        $this->assertSame('skipped', $noop['plan']['items'][0]['item_status']);
        $_POST = ['_wcpm_nonce' => $applyNonce, 'preview_token' => $noop['token']];
        $this->captureRedirect(static function (): void {
            Admin_Bulk::handleApply();
        });
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertSame('error', $notice['type']);
        $this->assertFalse(get_transient(Admin_Bulk::TRANSIENT_PREFIX . $admin));
        $this->assertSame(1, (int) (Operations::query()['total']));
        $this->assertSame(1, (int) $this->price($product)['regular_price'] === 100000 ? 1 : 0);

        // Invalid rule/preview path redirects with an error and stores no preview.
        $_POST = [
            '_wcpm_nonce' => $previewNonce,
            'product_ids' => [(string) $product],
            'rule_field' => 'bogus',
            'rule_mode' => 'set',
            'rule_amount' => '100',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Bulk::handlePreview();
        });
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin)['type']);
    }

    public function testCampaignAdminFlowPreviewCreateConflictAndConfirmedStop(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '100000']);
        $other = $this->makeProduct(['regular_price' => '50000']);
        $starts = gmdate('Y-m-d H:i:s', time() + 3600);
        $ends = gmdate('Y-m-d H:i:s', time() + 7200);
        $previewNonce = wp_create_nonce('wcpm_preview_campaign');
        $base = [
            '_wcpm_nonce' => $previewNonce,
            'name' => 'کمپین ادمین تست',
            'description' => 'توضیح تست',
            'starts_at' => $starts,
            'ends_at' => $ends,
            'product_ids_raw' => (string) $product,
            'rule_field' => 'regular_price',
            'rule_mode' => 'percent_increase',
            'rule_amount' => '10',
        ];
        $_POST = $base;
        $url = $this->captureRedirect(static function (): void {
            Admin_Campaigns::handlePreview();
        });
        $query = $this->redirectQuery($url);
        $this->assertSame('wcpm-campaigns', $query['page'] ?? '');
        $this->assertSame('1', $query['preview'] ?? '');
        $stored = get_transient(Admin_Campaigns::TRANSIENT_PREFIX . $admin);
        $this->assertIsArray($stored);
        $this->assertSame('success', get_transient('wcpm_notice_' . $admin)['type']);
        $this->assertSame(0, (int) (Campaigns::query()['total']), 'preview creates no campaign');

        $createNonce = wp_create_nonce('wcpm_create_campaign');
        $_POST = ['_wcpm_nonce' => $createNonce, 'preview_token' => 'wrong'];
        $wrong = $this->captureRedirect(static function (): void {
            Admin_Campaigns::handleCreate();
        });
        $this->assertSame('wcpm-campaigns', $this->redirectQuery($wrong)['page'] ?? '');
        $this->assertSame(0, (int) (Campaigns::query()['total']));

        $_POST = ['_wcpm_nonce' => $createNonce, 'preview_token' => $stored['token']];
        $createdUrl = $this->captureRedirect(static function (): void {
            Admin_Campaigns::handleCreate();
        });
        $createdQuery = $this->redirectQuery($createdUrl);
        $this->assertSame('wcpm-campaigns', $createdQuery['page'] ?? '');
        $campaignId = (int) ($createdQuery['view_campaign'] ?? 0);
        $this->assertGreaterThan(0, $campaignId);
        $this->assertFalse(get_transient(Admin_Campaigns::TRANSIENT_PREFIX . $admin));
        $campaign = Campaigns::get($campaignId);
        $this->assertSame('scheduled', $campaign->status);
        $this->assertSame($admin, (int) $campaign->created_by);
        $this->assertTrue(as_has_scheduled_action('wcpm_campaign_start', [$campaignId], 'wcpm'));
        $this->assertSame('100000', $this->price($product)['regular_price']);

        // Replaying the consumed preview token is rejected.
        $_POST = ['_wcpm_nonce' => $createNonce, 'preview_token' => $stored['token']];
        $this->captureRedirect(static function (): void {
            Admin_Campaigns::handleCreate();
        });
        $this->assertSame(1, (int) (Campaigns::query()['total']));

        // Overlapping preview is flagged, and create is refused at handler level.
        $_POST = $base;
        $this->captureRedirect(static function (): void {
            Admin_Campaigns::handlePreview();
        });
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertSame('warning', $notice['type']);
        $overlap = get_transient(Admin_Campaigns::TRANSIENT_PREFIX . $admin);
        $this->assertTrue($overlap['preview']['has_conflicts']);
        $_POST = ['_wcpm_nonce' => $createNonce, 'preview_token' => $overlap['token']];
        $this->captureRedirect(static function (): void {
            Admin_Campaigns::handleCreate();
        });
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin)['type']);
        $this->assertSame(1, (int) (Campaigns::query()['total']));

        // Stop requires explicit confirmation.
        $stopNonce = wp_create_nonce('wcpm_stop_campaign');
        $_POST = ['_wcpm_nonce' => $stopNonce, 'campaign_id' => (string) $campaignId];
        $this->captureRedirect(static function (): void {
            Admin_Campaigns::handleStop();
        });
        $this->assertSame('scheduled', Campaigns::get($campaignId)->status);
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin)['type']);

        // Confirmed stop cancels a scheduled campaign without price changes.
        $_POST = ['_wcpm_nonce' => $stopNonce, 'campaign_id' => (string) $campaignId, 'confirm_stop' => '1'];
        $stopUrl = $this->captureRedirect(static function (): void {
            Admin_Campaigns::handleStop();
        });
        $this->assertSame($campaignId, (int) ($this->redirectQuery($stopUrl)['view_campaign'] ?? 0));
        $this->assertSame('canceled', Campaigns::get($campaignId)->status);
        $this->assertSame('success', get_transient('wcpm_notice_' . $admin)['type']);
        $this->assertSame('100000', $this->price($product)['regular_price']);

        // Running campaign with applied price: confirmed stop creates an end/restore operation.
        $_POST = array_merge($base, [
            'product_ids_raw' => (string) $other,
            'name' => 'کمپین در حال اجرا',
            'starts_at' => gmdate('Y-m-d H:i:s', time() - 60),
        ]);
        $this->captureRedirect(static function (): void {
            Admin_Campaigns::handlePreview();
        });
        $runningPreview = get_transient(Admin_Campaigns::TRANSIENT_PREFIX . $admin);
        $_POST = ['_wcpm_nonce' => $createNonce, 'preview_token' => $runningPreview['token']];
        $runningUrl = $this->captureRedirect(static function (): void {
            Admin_Campaigns::handleCreate();
        });
        $runningId = (int) ($this->redirectQuery($runningUrl)['view_campaign'] ?? 0);
        $start = Campaigns::start($runningId);
        $this->assertTrue($start['ok']);
        Operations::processChunk((int) $start['operation_id'], 'admin-worker', 10);
        $this->assertSame('55000.00', $this->price($other)['regular_price']);
        $_POST = ['_wcpm_nonce' => $stopNonce, 'campaign_id' => (string) $runningId, 'confirm_stop' => '1'];
        $this->captureRedirect(static function (): void {
            Admin_Campaigns::handleStop();
        });
        $this->assertSame('paused', Campaigns::get($runningId)->status);
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertSame('warning', $notice['type']);
        $endOps = Operations::query(['type' => 'campaign_end', 'status' => 'pending']);
        $this->assertSame(1, $endOps['total']);
        $endOpId = (int) $endOps['items'][0]->id;
        $this->assertStringContainsString((string) $endOpId, $notice['message']);
        Operations::processChunk($endOpId, 'admin-worker', 10);
        $this->assertSame('completed', Campaigns::get($runningId)->status);
        $this->assertSame('50000.00', $this->price($other)['regular_price']);
    }

    public function testHistoryAdminFiltersExportAndPreviewedRestoreFlow(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['regular_price' => '120000']);
        $restorable = History::log([
            'product_id' => $product,
            'field' => 'regular_price',
            'old_value' => '100000',
            'new_value' => '120000',
            'actor_id' => $admin,
            'source' => 'bulk',
        ]);
        $conflict = History::log([
            'product_id' => $product,
            'field' => 'sale_price',
            'old_value' => '50000',
            'new_value' => '70000',
            'actor_id' => $admin,
            'source' => 'bulk',
        ]);
        $this->assertGreaterThan(0, $restorable);
        $this->assertGreaterThan($restorable, $conflict);

        // Raw/filter normalization: dates converted from store timezone to UTC, invalid values dropped.
        update_option('timezone_string', 'Asia/Tehran');
        $raw = Admin_History::rawFilters([
            'search' => '  <b>عبارت</b>  ',
            'product_id' => '5',
            'field' => 'bogus',
            'source' => 'campaign',
            'actor_id' => 'abc',
            'operation_id' => '-3',
            'campaign_id' => '9',
            'date_from' => '2026-01-10',
            'date_to' => '2026-02-30',
            'extra' => ['array' => 'ignored'],
        ]);
        $this->assertSame('عبارت', $raw['search']);
        $this->assertSame('5', $raw['product_id']);
        $this->assertSame('', $raw['field']);
        $this->assertSame('campaign', $raw['source']);
        $this->assertSame('', $raw['actor_id']);
        $this->assertSame('', $raw['operation_id']);
        $this->assertSame('9', $raw['campaign_id']);
        $this->assertSame('2026-01-10', $raw['date_from']);
        $this->assertSame('', $raw['date_to']);
        $filters = Admin_History::filtersFromRequest([
            'search' => 'عبارت',
            'product_id' => '5',
            'field' => 'sale_price',
            'source' => 'restore',
            'actor_id' => '0',
            'operation_id' => '3',
            'campaign_id' => '4',
            'date_from' => '2026-01-10',
            'date_to' => '2026-01-11',
        ]);
        $this->assertSame('2026-01-09 20:30:00', $filters['date_from']);
        $this->assertSame('2026-01-11 20:29:59', $filters['date_to']);
        $this->assertSame(5, $filters['product_id']);
        $this->assertSame('sale_price', $filters['field']);
        $this->assertSame('restore', $filters['source']);
        $this->assertSame(0, $filters['actor_id']);
        $this->assertSame(3, $filters['operation_id']);
        $this->assertSame(4, $filters['campaign_id']);
        update_option('timezone_string', 'UTC');

        // CSV export handler uses pricing capability (not restore) and logs an event.
        $_POST = [
            '_wcpm_nonce' => wp_create_nonce('wcpm_export_history'),
            'product_id' => (string) $product,
            'field' => 'regular_price',
            'source' => 'bulk',
            'search' => '',
            'date_from' => '',
            'date_to' => '',
        ];
        $filename = $this->captureCsv(static function (): void {
            Admin_History::handleExport();
        });
        $this->assertMatchesRegularExpression('/^wcpm-price-history-\d{8}-\d{6}\.csv$/', $filename);
        $events = Events::recent(5);
        $this->assertSame('history_exported', $events[0]->event);
        $csv = Admin_History::buildExport(['product_id' => $product, 'field' => 'regular_price']);
        $this->assertStringContainsString('100000', $csv);
        $this->assertStringContainsString('120000', $csv);

        // Restore preview is denied for shop manager (restore capability is Administrator-only).
        $this->makeShopManager();
        $_POST = ['_wcpm_nonce' => wp_create_nonce('wcpm_restore_preview'), 'history_ids' => [(string) $restorable]];
        $this->expectWpDie(static function (): void {
            Admin_History::handleRestorePreview();
        }, 403);

        $admin2 = $this->makeAdminUser();
        $previewNonce = wp_create_nonce('wcpm_restore_preview');
        $_POST = ['_wcpm_nonce' => $previewNonce, 'history_ids' => [(string) $restorable, (string) $conflict]];
        $previewUrl = $this->captureRedirect(static function (): void {
            Admin_History::handleRestorePreview();
        });
        $previewQuery = $this->redirectQuery($previewUrl);
        $this->assertSame('wcpm-history', $previewQuery['page'] ?? '');
        $this->assertSame('1', $previewQuery['restore'] ?? '');
        $stored = get_transient(Admin_History::RESTORE_PREFIX . $admin2);
        $this->assertIsArray($stored);
        $notice = get_transient('wcpm_notice_' . $admin2);
        $this->assertSame('warning', $notice['type']);
        $this->assertStringContainsString('1', $notice['message']);
        $this->assertSame('120000', $this->price($product)['regular_price'], 'preview must not restore yet');

        $applyNonce = wp_create_nonce('wcpm_restore_apply');
        $_POST = ['_wcpm_nonce' => $applyNonce, 'preview_token' => 'wrong'];
        $this->captureRedirect(static function (): void {
            Admin_History::handleRestoreApply();
        });
        $this->assertSame(0, (int) (Operations::query(['type' => 'restore'])['total']));
        $this->assertSame(2, (int) (History::query(['product_id' => $product])['total']));

        $_POST = ['_wcpm_nonce' => $applyNonce, 'preview_token' => $stored['token']];
        $applyUrl = $this->captureRedirect(static function (): void {
            Admin_History::handleRestoreApply();
        });
        $applyQuery = $this->redirectQuery($applyUrl);
        $this->assertSame('wcpm-reports', $applyQuery['page'] ?? '');
        $opId = (int) ($applyQuery['operation_id'] ?? 0);
        $this->assertGreaterThan(0, $opId);
        $this->assertFalse(get_transient(Admin_History::RESTORE_PREFIX . $admin2));
        $op = Operations::get($opId);
        $this->assertSame('restore', $op->type);
        $this->assertSame('pending', $op->status);
        $this->assertTrue(as_has_scheduled_action('wcpm_process_operation', [$opId], 'wcpm'));
        $result = Operations::processChunk($opId, 'restore-worker', 10);
        $this->assertSame('partial', $result['status'], 'one restored item plus one conflict item is partial');
        $this->assertSame('100000.00', $this->price($product)['regular_price']);
        $restoreRows = History::query(['operation_id' => $opId], 1, 10);
        $this->assertSame(1, $restoreRows['total']);
        $this->assertSame($restorable, (int) $restoreRows['items'][0]->restore_of_id);
        $this->assertSame('restore', $restoreRows['items'][0]->source);
        $this->assertSame($admin2, (int) $restoreRows['items'][0]->actor_id);

        // All-conflict preview cannot be applied (no pending items).
        $wc = wc_get_product($product);
        $wc->set_regular_price('100000');
        $wc->save();
        $conflictOnly = History::log([
            'product_id' => $product,
            'field' => 'sale_price',
            'old_value' => '60000',
            'new_value' => '70000',
            'source' => 'bulk',
        ]);
        $_POST = ['_wcpm_nonce' => $previewNonce, 'history_ids' => [(string) $conflictOnly]];
        $this->captureRedirect(static function (): void {
            Admin_History::handleRestorePreview();
        });
        $allConflict = get_transient(Admin_History::RESTORE_PREFIX . $admin2);
        $this->assertSame('conflict', $allConflict['plan']['items'][0]['item_status']);
        $opsBefore = (int) (Operations::query()['total']);
        $_POST = ['_wcpm_nonce' => $applyNonce, 'preview_token' => $allConflict['token']];
        $this->captureRedirect(static function (): void {
            Admin_History::handleRestoreApply();
        });
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin2)['type']);
        $this->assertFalse(get_transient(Admin_History::RESTORE_PREFIX . $admin2));
        $this->assertSame($opsBefore, (int) (Operations::query()['total']));

        // Empty selection is rejected at preview time.
        $_POST = ['_wcpm_nonce' => $previewNonce, 'history_ids' => []];
        $this->captureRedirect(static function (): void {
            Admin_History::handleRestorePreview();
        });
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin2)['type']);
        $this->assertFalse(get_transient(Admin_History::RESTORE_PREFIX . $admin2));
    }

    public function testReportsAdminExportAjaxStatusAndDetail(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['name' => 'محصول گزارش ادمین', 'regular_price' => '100000']);
        $op = Operations::createOperation('bulk_price', [[
            'product_id' => $product,
            'field' => 'regular_price',
            'before' => ['regular_price' => '100000', 'sale_price' => '', 'sale_from' => '', 'sale_to' => ''],
            'after' => null,
            'item_status' => 'skipped',
            'error' => "=cmd|' /C calc'!A0 <script>alert(1)</script>",
        ]], ['rule' => ['field' => 'regular_price', 'mode' => 'set', 'amount' => 100000]], $admin);
        $this->assertTrue($op['ok']);
        $opId = (int) $op['id'];

        $export = Admin_Reports::buildExport([]);
        $this->assertCount(14, $export['headers']);
        $row = null;
        foreach ($export['rows'] as $candidate) {
            if ((int) $candidate[0] === $opId) {
                $row = $candidate;
            }
        }
        $this->assertNotNull($row);
        $this->assertSame('قیمت‌گذاری گروهی', $row[1]);
        $this->assertSame('تکمیل‌شده', $row[2]);
        $this->assertSame(1, $row[3]);
        $this->assertSame(1, $row[5]);

        $items = Admin_Reports::buildExport(['operation_id' => $opId]);
        $this->assertCount(1, $items['rows']);
        $this->assertSame('محصول گزارش ادمین', $items['rows'][0][2]);
        $this->assertSame("=cmd|' /C calc'!A0", $items['rows'][0][9]);
        $csv = \WCPM\Csv::build($items['headers'], $items['rows']);
        $this->assertStringContainsString("'=cmd", $csv);
        $this->assertStringNotContainsString(",=cmd", $csv);
        $filtered = Admin_Reports::buildExport(['operation_id' => $opId, 'item_status' => 'failed']);
        $this->assertSame([], $filtered['rows']);

        $exportNonce = wp_create_nonce('wcpm_export_operations');
        $_POST = ['_wcpm_nonce' => $exportNonce];
        $summaryFile = $this->captureCsv(static function (): void {
            Admin_Reports::handleExport();
        });
        $this->assertMatchesRegularExpression('/^wcpm-operations-\d{8}-\d{6}\.csv$/', $summaryFile);
        $_POST = ['_wcpm_nonce' => $exportNonce, 'operation_id' => (string) $opId];
        $itemsFile = $this->captureCsv(static function (): void {
            Admin_Reports::handleExport();
        });
        $this->assertMatchesRegularExpression('/^wcpm-operation-items-' . $opId . '-\d{8}-\d{6}\.csv$/', $itemsFile);
        $events = Events::recent(5);
        $this->assertSame('operations_exported', $events[0]->event);
        $_POST = ['_wcpm_nonce' => $exportNonce, 'operation_id' => '999999'];
        $missing = $this->captureRedirect(static function (): void {
            Admin_Reports::handleExport();
        });
        $this->assertSame('wcpm-reports', $this->redirectQuery($missing)['page'] ?? '');
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin)['type']);

        // Pending operation for AJAX status polling.
        $pendingId = (int) Operations::createFromBulkPlan(
            Operations::buildBulkPlan([$product], ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10']),
            $admin
        )['id'];
        $statusNonce = wp_create_nonce('wcpm_operation_status');
        $_REQUEST = ['nonce' => $statusNonce, 'operation_id' => (string) $pendingId];
        $response = $this->runAjax(static function (): void {
            Admin_Reports::ajaxOperationStatus();
        });
        $this->assertTrue($response['success'] ?? false);
        $data = $response['data'] ?? [];
        $keys = array_keys($data);
        sort($keys);
        $this->assertSame([
            'counts', 'error', 'failed', 'finished_at', 'id', 'pending', 'processed', 'status',
            'status_label', 'terminal', 'total', 'type', 'type_label', 'updated_at',
        ], $keys);
        $this->assertSame($pendingId, $data['id']);
        $this->assertSame('pending', $data['status']);
        $this->assertFalse($data['terminal']);
        $this->assertSame(1, $data['pending']);
        $this->assertSame(1, $data['total']);
        $this->assertArrayHasKey('pending', $data['counts']);
        $this->assertArrayNotHasKey('params_json', $data);
        $this->assertArrayNotHasKey('lease_owner', $data);

        Operations::processChunk($pendingId, 'poll-worker', 10);
        $_REQUEST = ['nonce' => $statusNonce, 'operation_id' => (string) $pendingId];
        $done = $this->runAjax(static function (): void {
            Admin_Reports::ajaxOperationStatus();
        });
        $this->assertTrue($done['success'] ?? false);
        $this->assertSame('completed', $done['data']['status']);
        $this->assertTrue($done['data']['terminal']);
        $this->assertSame(1, $done['data']['processed']);
        $this->assertSame(0, $done['data']['pending']);
        $this->assertNotEmpty($done['data']['finished_at']);

        $_REQUEST = ['nonce' => $statusNonce, 'operation_id' => '0'];
        $bad = $this->runAjax(static function (): void {
            Admin_Reports::ajaxOperationStatus();
        });
        $this->assertFalse($bad['success'] ?? true);
        $_REQUEST = ['nonce' => $statusNonce, 'operation_id' => '999999'];
        $notFound = $this->runAjax(static function (): void {
            Admin_Reports::ajaxOperationStatus();
        });
        $this->assertFalse($notFound['success'] ?? true);

        // Nonce and capability enforcement.
        $_REQUEST = ['operation_id' => (string) $pendingId, 'nonce' => 'invalid'];
        $this->expectWpDie(function (): void {
            $this->withAjax(static function (): void {
                Admin_Reports::ajaxOperationStatus();
            });
        }, 403);
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        $_REQUEST = ['operation_id' => (string) $pendingId, 'nonce' => wp_create_nonce('wcpm_operation_status')];
        $denied = $this->runAjax(static function (): void {
            Admin_Reports::ajaxOperationStatus();
        });
        $this->assertFalse($denied['success'] ?? true);

        // Detail render works and is escaped.
        $this->makeAdminUser();
        $_GET = ['page' => 'wcpm-reports', 'operation_id' => (string) $opId, 'item_status' => 'skipped'];
        ob_start();
        Admin_Reports::render();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('جزئیات عملیات', $html);
        $this->assertStringContainsString('عملیات #' . $opId, $html);
        $this->assertStringContainsString('محصول گزارش ادمین', $html);
        $this->assertStringContainsString('&#039; /C calc&#039;!A0', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    public function testSettingsAndMigrationDashboardHandlersEnforceConfirmationAndFreshPreflight(): void
    {
        $admin = $this->makeAdminUser();
        $saveNonce = wp_create_nonce('wcpm_save_settings');

        // Default is keep data.
        $this->assertSame('no', (string) get_option(\WCPM\Install::DELETE_OPTION, 'no'));
        $_POST = ['_wcpm_nonce' => $saveNonce];
        $url = $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleSaveSettings();
        });
        $this->assertSame('wcpm', $this->redirectQuery($url)['page'] ?? '');
        $this->assertSame('no', (string) get_option(\WCPM\Install::DELETE_OPTION));
        $this->assertSame('success', get_transient('wcpm_notice_' . $admin)['type']);
        $this->assertSame('settings_saved', Events::recent(1)[0]->event);

        // Enabling deletion requires explicit confirmation.
        $_POST = ['_wcpm_nonce' => $saveNonce, 'delete_data_on_uninstall' => '1'];
        $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleSaveSettings();
        });
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin)['type']);
        $this->assertSame('no', (string) get_option(\WCPM\Install::DELETE_OPTION));

        $_POST = ['_wcpm_nonce' => $saveNonce, 'delete_data_on_uninstall' => '1', 'confirm_delete' => '1'];
        $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleSaveSettings();
        });
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertSame('success', $notice['type']);
        $this->assertStringContainsString('osh_', $notice['message']);
        $this->assertSame('yes', (string) get_option(\WCPM\Install::DELETE_OPTION));

        // Shop manager cannot change settings or run migration (restore cap required).
        $this->makeShopManager();
        $_POST = ['_wcpm_nonce' => wp_create_nonce('wcpm_migration_preflight')];
        $this->expectWpDie(static function (): void {
            Admin_Dashboard::handleMigrationPreflight();
        }, 403);

        $admin2 = $this->makeAdminUser();
        $preflightNonce = wp_create_nonce('wcpm_migration_preflight');
        $runNonce = wp_create_nonce('wcpm_migration_run');

        // Run without preflight is refused.
        $_POST = ['_wcpm_nonce' => $runNonce, 'confirm_migration' => '1'];
        $noPreflight = $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleMigrationRun();
        });
        $this->assertSame('wcpm', $this->redirectQuery($noPreflight)['page'] ?? '');
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin2)['type']);
        $this->assertSame('idle', Migration::state()['status']);

        // Preflight is read-only and stores a fresh temporary gate.
        $_POST = ['_wcpm_nonce' => $preflightNonce];
        $preflightUrl = $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleMigrationPreflight();
        });
        $preflightQuery = $this->redirectQuery($preflightUrl);
        $this->assertSame('wcpm', $preflightQuery['page'] ?? '');
        $this->assertSame('1', $preflightQuery['migration_preflight'] ?? '');
        $gate = get_transient(Admin_Dashboard::PREFLIGHT_TRANSIENT . $admin2);
        $this->assertIsArray($gate);
        $this->assertFalse($gate['can_run']);
        $this->assertSame('warning', get_transient('wcpm_notice_' . $admin2)['type']);
        $this->assertSame('migration_preflight', Events::recent(1)[0]->event);
        $this->assertSame('idle', Migration::state()['status']);

        // Missing explicit confirmation is refused.
        $_POST = ['_wcpm_nonce' => $runNonce];
        $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleMigrationRun();
        });
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin2)['type']);
        $this->assertSame('idle', Migration::state()['status']);

        // Stale preflight gate is refused.
        $gate['time'] = time() - 4000;
        set_transient(Admin_Dashboard::PREFLIGHT_TRANSIENT . $admin2, $gate, 1800);
        $_POST = ['_wcpm_nonce' => $runNonce, 'confirm_migration' => '1'];
        $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleMigrationRun();
        });
        $this->assertSame('error', get_transient('wcpm_notice_' . $admin2)['type']);
        $this->assertSame('idle', Migration::state()['status']);

        // Fresh preflight + explicit confirmation executes migration (no legacy tables => completes safely).
        $_POST = ['_wcpm_nonce' => $preflightNonce];
        $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleMigrationPreflight();
        });
        $_POST = ['_wcpm_nonce' => $runNonce, 'confirm_migration' => '1'];
        $migratedUrl = $this->captureRedirect(static function (): void {
            Admin_Dashboard::handleMigrationRun();
        });
        $migratedQuery = $this->redirectQuery($migratedUrl);
        $this->assertSame('wcpm', $migratedQuery['page'] ?? '');
        $this->assertSame('1', $migratedQuery['migration'] ?? '');
        $this->assertSame('completed', Migration::state()['status']);
        $this->assertSame('success', get_transient('wcpm_notice_' . $admin2)['type']);
        $this->assertFalse(get_transient(Admin_Dashboard::PREFLIGHT_TRANSIENT . $admin2));
        $this->assertSame('migration_completed', Events::recent(1)[0]->event);
    }

    public function testAllAdminPagesRenderWithoutErrorsAndEscapeRequestInput(): void
    {
        $admin = $this->makeAdminUser();
        $product = $this->makeProduct(['name' => 'محصول رندر ادمین', 'regular_price' => '100000']);
        $historyId = History::log([
            'product_id' => $product,
            'field' => 'regular_price',
            'old_value' => '90000',
            'new_value' => '100000',
            'actor_id' => $admin,
            'source' => 'bulk',
        ]);
        $plan = Operations::buildBulkPlan([$product], ['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '10']);
        $opId = (int) Operations::createFromBulkPlan($plan, $admin)['id'];
        $xss = '"><script>alert("x")</script>';
        $_GET = ['page' => 'wcpm', 'search' => $xss, 'migration_preflight' => '1'];
        $dashboard = $this->renderPage([Admin_Dashboard::class, 'render']);
        $this->assertStringContainsString('داشبورد عملیات محصول', $dashboard);
        $this->assertStringContainsString('مهاجرت یک‌باره', $dashboard);
        $this->assertStringNotContainsString('<script>alert("x")</script>', $dashboard);

        $_GET = ['page' => 'wcpm-bulk', 's' => $xss, 'type' => 'simple'];
        $bulkXss = $this->renderPage([Admin_Bulk::class, 'render']);
        $this->assertStringContainsString('قیمت‌گذاری گروهی', $bulkXss);
        $this->assertStringNotContainsString('<script>alert("x")</script>', $bulkXss);
        $this->assertStringContainsString('&quot;&gt;', $bulkXss);
        $_GET = ['page' => 'wcpm-bulk', 's' => 'رندر', 'type' => 'simple'];
        $bulk = $this->renderPage([Admin_Bulk::class, 'render']);
        $this->assertStringContainsString('محصول رندر ادمین', $bulk);

        $_GET = ['page' => 'wcpm-campaigns', 's' => '', 'type' => 'all'];
        $campaigns = $this->renderPage([Admin_Campaigns::class, 'render']);
        $this->assertStringContainsString('کمپین‌های زمان‌بندی‌شده', $campaigns);
        $this->assertStringContainsString('ساخت کمپین جدید', $campaigns);

        $_GET = ['page' => 'wcpm-history', 'search' => $xss, 'product_id' => (string) $product];
        $historyXss = $this->renderPage([Admin_History::class, 'render']);
        $this->assertStringContainsString('تاریخچه قیمت', $historyXss);
        $this->assertStringNotContainsString('<script>alert("x")</script>', $historyXss);
        $this->assertStringContainsString('&quot;&gt;', $historyXss);
        $_GET = ['page' => 'wcpm-history', 'search' => 'رندر', 'product_id' => (string) $product];
        $history = $this->renderPage([Admin_History::class, 'render']);
        $this->assertStringContainsString('محصول رندر ادمین', $history);
        $this->assertStringContainsString('100000', $history);

        $_GET = ['page' => 'wcpm-history', 'restore' => '1'];
        set_transient(Admin_History::RESTORE_PREFIX . $admin, [
            'token' => wp_generate_password(32, false, false),
            'plan' => Operations::buildRestorePlan([$historyId]),
            'created_at' => time(),
        ], 300);
        $restoreHtml = $this->renderPage([Admin_History::class, 'render']);
        $this->assertStringContainsString('پیش‌نمایش بازگردانی امن', $restoreHtml);
        delete_transient(Admin_History::RESTORE_PREFIX . $admin);

        $_GET = ['page' => 'wcpm-reports'];
        $reports = $this->renderPage([Admin_Reports::class, 'render']);
        $this->assertStringContainsString('گزارش عملیات', $reports);
        $this->assertStringContainsString((string) $opId, $reports);

        $_GET = ['page' => 'wcpm-reports', 'operation_id' => (string) $opId];
        $detail = $this->renderPage([Admin_Reports::class, 'render']);
        $this->assertStringContainsString('جزئیات عملیات', $detail);
        $this->assertStringContainsString('اقلام عملیات', $detail);

        // Subscribers cannot render restricted pages.
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        foreach ([
            [Admin_Dashboard::class, 'render'],
            [Admin_Bulk::class, 'render'],
            [Admin_Campaigns::class, 'render'],
            [Admin_History::class, 'render'],
            [Admin_Reports::class, 'render'],
        ] as $callback) {
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }
    }

    /** @return array<int, int> */
    private function renderPage(callable $callback): string
    {
        ob_start();
        try {
            $callback();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function testAdminInputHelpersFlashAndNotices(): void
    {
        $admin = $this->makeAdminUser();
        $ids = Admin::collectProductIds([
            'product_ids' => ['5', '5', 'abc', '-1', '0', '7'],
            'product_ids_raw' => '5, 8،9;10 7 ' . str_repeat('x', 20),
        ]);
        $this->assertSame([5, 7, 8, 9, 10], $ids);
        $rule = Admin::ruleFromRequest([
            'rule_field' => 'regular_price',
            'rule_mode' => 'percent_increase',
            'rule_amount' => ' 12.5 ',
        ]);
        $this->assertSame(['field' => 'regular_price', 'mode' => 'percent_increase', 'amount' => '12.5'], $rule);
        $this->assertSame('', Admin::ruleFromRequest(['rule_field' => ['x']])['field']);
        $this->assertSame('fallback', Admin::scalarInput(['a' => ['array']], 'a', 'fallback'));
        $this->assertSame('value', Admin::scalarInput(['a' => 'value'], 'a'));

        Admin::flash('bogus', '<b>پیام</b><script>x</script>');
        $notice = get_transient('wcpm_notice_' . $admin);
        $this->assertSame('info', $notice['type']);
        $this->assertStringNotContainsString('<script', $notice['message']);
        ob_start();
        Admin::renderNotices();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('notice-info', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertFalse(get_transient('wcpm_notice_' . $admin));

        $this->assertSame('x', Admin::scalarInput(['k' => 'x'], 'k'));
        $_GET = ['operation_id' => '42', 'product_id' => '999', 'item_status' => 'applied', 'type' => 'bad', 'status' => 'completed'];
        $filters = Admin_Reports::filtersFromRequest($_GET);
        $this->assertSame(['status' => 'completed', 'operation_id' => 42, 'item_status' => 'applied'], $filters);
    }
}
