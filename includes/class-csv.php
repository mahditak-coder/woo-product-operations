<?php
/**
 * Safe CSV builder with spreadsheet formula-injection protection.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Csv
{
    /**
     * Neutralizes cells that a spreadsheet could interpret as formulas.
     */
    public static function safeCell($value): string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return '';
        }
        $text = (string) $value;
        $text = str_replace("\0", '', $text);
        if ($text === '') {
            return '';
        }
        $first = $text[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $text;
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            return "'" . $text;
        }
        return $text;
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     */
    public static function build(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }
        $safeHeaders = array_map([self::class, 'safeCell'], $headers);
        fputcsv($handle, $safeHeaders, ',', '"', '');
        foreach ($rows as $row) {
            $safeRow = array_map([self::class, 'safeCell'], array_values($row));
            fputcsv($handle, $safeRow, ',', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return is_string($csv) ? $csv : '';
    }
}
