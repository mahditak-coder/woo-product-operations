<?php
/**
 * Pure Jalali (Solar Hijri) calendar helpers and mixed date parsing.
 *
 * Accepts both Gregorian (`YYYY-MM-DD HH:MM[:SS]`) and Jalali
 * (`YYYY/MM/DD HH:MM[:SS]`) local inputs, Persian/Arabic digits included,
 * and converts them through the store timezone with the same strict
 * validation used by Schedule.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Jalali
{
    /**
     * Converts Persian/Arabic-Indic digits to Latin digits.
     */
    public static function normalizeDigits(string $text): string
    {
        static $map = null;
        if ($map === null) {
            $map = [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                '٫' => '.', '،' => ',', ' ' => ' ',
            ];
        }
        return strtr($text, $map);
    }

    /**
     * Gregorian date to Jalali date.
     *
     * @return array{0:int, 1:int, 2:int}
     */
    public static function gregorianToJalali(int $gy, int $gm, int $gd): array
    {
        $gDaysInMonth = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = $gm > 2 ? $gy + 1 : $gy;
        $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100)
            + intdiv($gy2 + 399, 400) + $gd + $gDaysInMonth[$gm - 1];
        $jy = -1595 + (33 * intdiv($days, 12053));
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }
        return [$jy, $jm, $jd];
    }

    /**
     * Jalali date to Gregorian date.
     *
     * @return array{0:int, 1:int, 2:int}
     */
    public static function jalaliToGregorian(int $jy, int $jm, int $jd): array
    {
        $jy += 1595;
        $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4)
            + $jd + ($jm < 7 ? (($jm - 1) * 31) : ((($jm - 7) * 30) + 186));
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $days--;
            $gy += 100 * intdiv($days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $leap = ($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0;
        $monthDays = [0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gm = 1;
        while ($gm <= 12 && $gd > $monthDays[$gm]) {
            $gd -= $monthDays[$gm];
            $gm++;
        }
        return [$gy, $gm, $gd];
    }

    public static function isValidJalali(int $jy, int $jm, int $jd): bool
    {
        if ($jy < 1000 || $jy > 1700 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) {
            return false;
        }
        [$gy, $gm, $gd] = self::jalaliToGregorian($jy, $jm, $jd);
        if (!checkdate($gm, $gd, $gy)) {
            return false;
        }
        [$ry, $rm, $rd] = self::gregorianToJalali($gy, $gm, $gd);
        return $ry === $jy && $rm === $jm && $rd === $jd;
    }

    /**
     * Normalizes a raw local date-time into `Y-m-d H:i:s` text (no timezone
     * conversion). Accepts Gregorian or Jalali dates with Persian digits.
     */
    public static function normalizeLocalText(string $input): ?string
    {
        $text = trim(self::normalizeDigits($input));
        if ($text === '') {
            return null;
        }
        $text = str_replace('T', ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        if (!preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2}) (\d{1,2}):(\d{2})(?::(\d{2}))?$/', $text, $m)) {
            return null;
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $hour = (int) $m[4];
        $minute = (int) $m[5];
        $second = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        if ($year < 1700) {
            if (!self::isValidJalali($year, $month, $day)) {
                return null;
            }
            [$year, $month, $day] = self::jalaliToGregorian($year, $month, $day);
        }
        if (!checkdate($month, $day, $year)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }

    /**
     * Parses a raw local date-time (Gregorian or Jalali) in the given timezone
     * and returns the UTC `Y-m-d H:i:s` value, or null when invalid.
     */
    public static function parseLocal(string $input, \DateTimeZone $timezone): ?string
    {
        $normalized = self::normalizeLocalText($input);
        if ($normalized === null) {
            return null;
        }
        return Schedule::toUtc($normalized, $timezone);
    }

    /**
     * Normalizes a date-only input (`YYYY-MM-DD` or Jalali `YYYY/MM/DD`,
     * Persian digits allowed) into a Gregorian `Y-m-d` string, or null.
     */
    public static function normalizeDateInput(string $input): ?string
    {
        $text = trim(self::normalizeDigits($input));
        if ($text === '') {
            return null;
        }
        if (!preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})$/', $text, $m)) {
            return null;
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        if ($year < 1700) {
            if (!self::isValidJalali($year, $month, $day)) {
                return null;
            }
            [$year, $month, $day] = self::jalaliToGregorian($year, $month, $day);
        }
        if (!checkdate($month, $day, $year)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Converts a stored UTC datetime to the store timezone and returns a
     * Jalali display string (`YYYY/MM/DD HH:MM`). Returns '' when invalid.
     */
    public static function formatUtc(string $utc, ?\DateTimeZone $timezone = null): string
    {
        $timezone = $timezone ?? (function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC'));
        $local = Schedule::fromUtc($utc, $timezone);
        if ($local === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/', $local, $m)) {
            return '';
        }
        [$jy, $jm, $jd] = self::gregorianToJalali((int) $m[1], (int) $m[2], (int) $m[3]);
        return sprintf('%04d/%02d/%02d %s:%s', $jy, $jm, $jd, $m[4], $m[5]);
    }
}
