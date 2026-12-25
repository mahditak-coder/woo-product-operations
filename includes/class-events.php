<?php
/**
 * Operation/campaign event journal (never stores secrets).
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Events
{
    /**
     * @param array<string, mixed> $context
     */
    public static function log(
        string $event,
        string $message,
        array $context = [],
        ?int $operationId = null,
        ?int $campaignId = null,
        string $severity = 'info'
    ): void {
        global $wpdb;
        $severity = in_array($severity, ['info', 'warning', 'error'], true) ? $severity : 'info';
        $safeMessage = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($message) : strip_tags($message);
        if (function_exists('mb_substr')) {
            $safeMessage = mb_substr($safeMessage, 0, 500, 'UTF-8');
        } else {
            $safeMessage = substr($safeMessage, 0, 500);
        }
        $wpdb->insert(
            Plugin::table('events'),
            [
                'operation_id' => $operationId,
                'campaign_id' => $campaignId,
                'severity' => $severity,
                'event' => substr($event, 0, 80),
                'message' => $safeMessage,
                'context_json' => $context === [] ? null : wp_json_encode($context),
                'created_at' => Plugin::nowUtc(),
            ],
            ['%d', '%d', '%s', '%s', '%s', '%s', '%s']
        );
    }

    /**
     * @return array<int, object>
     */
    public static function forOperation(int $operationId, int $limit = 50): array
    {
        global $wpdb;
        $limit = max(1, min(200, $limit));
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('events') . ' WHERE operation_id = %d ORDER BY id DESC LIMIT %d',
            $operationId,
            $limit
        )) ?: [];
    }

    /**
     * @return array<int, object>
     */
    public static function recent(int $limit = 50): array
    {
        global $wpdb;
        $limit = max(1, min(200, $limit));
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('events') . ' ORDER BY id DESC LIMIT %d',
            $limit
        )) ?: [];
    }
}
