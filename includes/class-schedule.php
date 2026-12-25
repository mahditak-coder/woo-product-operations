<?php
/**
 * Pure timezone, scheduling and overlap helpers.
 *
 * All persisted schedule columns are UTC (`Y-m-d H:i:s`); user input is
 * interpreted in the store timezone and converted immediately.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Schedule
{
    public const FORMAT = 'Y-m-d H:i:s';

    /**
     * Converts a strict local datetime (`Y-m-d H:i:s`) in the given timezone
     * to UTC. Returns null for malformed or non-existent local times (DST gap).
     */
    public static function toUtc(string $local, \DateTimeZone $timezone): ?string
    {
        $local = trim($local);
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $local)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, $local, $timezone);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false) {
            return null;
        }
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return null;
        }
        if ($date->format(self::FORMAT) !== $local) {
            return null;
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }

    public static function fromUtc(string $utc, \DateTimeZone $timezone): string
    {
        try {
            $date = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        } catch (\Throwable $error) {
            return '';
        }
        return $date->setTimezone($timezone)->format(self::FORMAT);
    }

    public static function timestampUtc(string $utc): int
    {
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Throwable $error) {
            return 0;
        }
    }

    public static function overlaps(string $startA, string $endA, string $startB, string $endB): bool
    {
        return $startA < $endB && $startB < $endA;
    }

    public static function isValidTimezone(string $timezone): bool
    {
        if ($timezone === '') {
            return false;
        }
        return in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    /**
     * Turns a UTC datetime into the current store timezone for display.
     */
    public static function formatForStore(string $utc): string
    {
        $timezone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $formatted = self::fromUtc($utc, $timezone);
        return $formatted !== '' ? $formatted : $utc;
    }
}
