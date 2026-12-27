<?php
/**
 * Product hook registration.
 *
 * Only this product's dedicated Action Scheduler hooks (group `wcpm`) are
 * registered. No legacy `osh_*` hooks and no messaging hooks are touched.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Hooks
{
    public static function register(): void
    {
        add_action('wcpm_process_operation', [Operations::class, 'handleAction'], 10, 1);
        add_action('wcpm_campaign_start', [Campaigns::class, 'handleStartAction'], 10, 1);
        add_action('wcpm_campaign_end', [Campaigns::class, 'handleEndAction'], 10, 1);
        add_action('wcpm_campaign_catchup', [Campaigns::class, 'catchUp'], 10, 0);
        add_action('wcpm_recover', [Operations::class, 'recover'], 10, 0);
        add_action('wcpm_cleanup', [Operations::class, 'cleanup'], 10, 0);
    }
}
