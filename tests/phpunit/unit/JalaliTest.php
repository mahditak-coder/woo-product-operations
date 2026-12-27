<?php
declare(strict_types=1);

namespace WCPM\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCPM\Jalali;

final class JalaliTest extends TestCase
{
    public function testGregorianToJalaliKnownDates(): void
    {
        $this->assertSame([1405, 10, 6], Jalali::gregorianToJalali(2026, 12, 27));
        $this->assertSame([1403, 12, 30], Jalali::gregorianToJalali(2025, 3, 20), '1403 is a leap year');
        $this->assertSame([1404, 1, 1], Jalali::gregorianToJalali(2025, 3, 21));
        $this->assertSame([1399, 12, 30], Jalali::gregorianToJalali(2021, 3, 20));
        $this->assertSame([1400, 1, 1], Jalali::gregorianToJalali(2021, 3, 21));
        $this->assertSame([1357, 11, 22], Jalali::gregorianToJalali(1979, 2, 11));
        $this->assertSame([1402, 7, 1], Jalali::gregorianToJalali(2023, 9, 23));
    }

    public function testRoundTripForManyConsecutiveDays(): void
    {
        $date = new \DateTimeImmutable('2024-01-01', new \DateTimeZone('UTC'));
        for ($i = 0; $i < 1200; $i++) {
            $g = $date->format('Y-m-d');
            [$gy, $gm, $gd] = array_map('intval', explode('-', $g));
            [$jy, $jm, $jd] = Jalali::gregorianToJalali($gy, $gm, $gd);
            $this->assertTrue(Jalali::isValidJalali($jy, $jm, $jd), $g);
            [$ry, $rm, $rd] = Jalali::jalaliToGregorian($jy, $jm, $jd);
            $this->assertSame([$gy, $gm, $gd], [$ry, $rm, $rd], $g);
            $date = $date->modify('+1 day');
        }
    }

    public function testIsValidJalaliRejectsInvalidDates(): void
    {
        $this->assertTrue(Jalali::isValidJalali(1405, 10, 6));
        $this->assertTrue(Jalali::isValidJalali(1403, 12, 30), 'leap year day 30');
        $this->assertFalse(Jalali::isValidJalali(1404, 12, 30), 'non-leap year has 29 days in month 12');
        $this->assertFalse(Jalali::isValidJalali(1405, 7, 31), 'month 7 has 30 days');
        $this->assertFalse(Jalali::isValidJalali(1405, 13, 1));
        $this->assertFalse(Jalali::isValidJalali(1405, 0, 1));
        $this->assertFalse(Jalali::isValidJalali(900, 1, 1));
    }

    public function testNormalizeLocalTextAcceptsBothCalendarsAndPersianDigits(): void
    {
        $this->assertSame('2026-12-27 20:30:00', Jalali::normalizeLocalText('2026-12-27 20:30'));
        $this->assertSame('2026-12-27 20:30:00', Jalali::normalizeLocalText('2026-12-27T20:30:00'));
        $this->assertSame('2026-12-27 20:30:00', Jalali::normalizeLocalText('1405/10/06 20:30'));
        $this->assertSame('2026-12-27 20:30:00', Jalali::normalizeLocalText('۱۴۰۵/۱۰/۰۶ ۲۰:۳۰'));
        $this->assertSame('2026-12-27 20:30:00', Jalali::normalizeLocalText('1405-10-06 20:30:00'));
        $this->assertSame('2025-03-20 00:00:00', Jalali::normalizeLocalText('1403/12/30 00:00'));
        $this->assertNull(Jalali::normalizeLocalText(''));
        $this->assertNull(Jalali::normalizeLocalText('1405/10/06'));
        $this->assertNull(Jalali::normalizeLocalText('1405/13/01 10:00'));
        $this->assertNull(Jalali::normalizeLocalText('2026-02-30 10:00'));
        $this->assertNull(Jalali::normalizeLocalText('1405/10/06 25:00'));
        $this->assertNull(Jalali::normalizeLocalText('not a date'));
    }

    public function testParseLocalUsesStoreTimezoneAndRejectsDstGap(): void
    {
        $tehran = new \DateTimeZone('Asia/Tehran');
        $this->assertSame('2026-12-27 17:00:00', Jalali::parseLocal('1405/10/06 20:30', $tehran));
        $this->assertSame('2026-12-27 17:00:00', Jalali::parseLocal('2026-12-27 20:30', $tehran));
        $berlin = new \DateTimeZone('Europe/Berlin');
        $this->assertNull(Jalali::parseLocal('2026-03-29 02:30', $berlin), 'DST gap must be rejected');
        $this->assertSame('2026-03-29 00:30:00', Jalali::parseLocal('1405/01/09 01:30', $berlin), 'Jalali time in a valid local hour converts');
    }

    public function testNormalizeDateInputHandlesGregorianAndJalali(): void
    {
        $this->assertSame('2026-12-27', Jalali::normalizeDateInput('2026-12-27'));
        $this->assertSame('2026-12-27', Jalali::normalizeDateInput('1405/10/06'));
        $this->assertSame('2026-12-27', Jalali::normalizeDateInput('۱۴۰۵/۱۰/۰۶'));
        $this->assertSame('2025-03-20', Jalali::normalizeDateInput('1403/12/30'));
        $this->assertNull(Jalali::normalizeDateInput('1404/12/30'));
        $this->assertNull(Jalali::normalizeDateInput('2026-02-30'));
        $this->assertNull(Jalali::normalizeDateInput(''));
        $this->assertNull(Jalali::normalizeDateInput('2026-12-27 10:00'));
    }

    public function testFormatUtcReturnsJalaliInStoreTimezone(): void
    {
        $tehran = new \DateTimeZone('Asia/Tehran');
        $this->assertSame('1405/10/06 20:30', Jalali::formatUtc('2026-12-27 17:00:00', $tehran));
        $this->assertSame('1403/12/30 00:00', Jalali::formatUtc('2025-03-19 20:30:00', $tehran));
        $this->assertSame('', Jalali::formatUtc('invalid', $tehran));
    }

    public function testNormalizeDigitsConvertsPersianAndArabicDigits(): void
    {
        $this->assertSame('0123456789', Jalali::normalizeDigits('۰۱۲۳۴۵۶۷۸۹'));
        $this->assertSame('0123456789', Jalali::normalizeDigits('٠١٢٣٤٥٦٧٨٩'));
        $this->assertSame('1405/10/06', Jalali::normalizeDigits('۱۴۰۵/۱۰/۰۶'));
    }
}
