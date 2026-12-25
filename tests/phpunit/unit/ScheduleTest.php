<?php
declare(strict_types=1);

namespace WCPM\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCPM\Schedule;

final class ScheduleTest extends TestCase
{
    public function testToUtcConvertsStoreLocalTime(): void
    {
        $tehran = new \DateTimeZone('Asia/Tehran');
        $this->assertSame('2026-12-25 06:30:00', Schedule::toUtc('2026-12-25 10:00:00', $tehran));
        $utc = new \DateTimeZone('UTC');
        $this->assertSame('2026-12-25 10:00:00', Schedule::toUtc('2026-12-25 10:00:00', $utc));
        $berlin = new \DateTimeZone('Europe/Berlin');
        $this->assertSame('2026-01-15 09:30:00', Schedule::toUtc('2026-01-15 10:30:00', $berlin));
        $this->assertSame('2026-07-15 08:30:00', Schedule::toUtc('2026-07-15 10:30:00', $berlin));
    }

    public function testToUtcRejectsMalformedAndDstGapTimes(): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');
        $this->assertNull(Schedule::toUtc('2026-03-29 02:30:00', $berlin), 'non-existent local time in DST spring gap must be rejected');
        $this->assertNull(Schedule::toUtc('2026-13-01 10:00:00', $berlin));
        $this->assertNull(Schedule::toUtc('2026-02-30 10:00:00', $berlin));
        $this->assertNull(Schedule::toUtc('2026-01-01T10:00:00', $berlin));
        $this->assertNull(Schedule::toUtc('not a date', $berlin));
        $this->assertNull(Schedule::toUtc('', $berlin));
        $this->assertNull(Schedule::toUtc('2026-01-01 24:00:00', $berlin));
    }

    public function testFromUtcAndTimestampAndOverlap(): void
    {
        $tehran = new \DateTimeZone('Asia/Tehran');
        $this->assertSame('2026-12-25 10:00:00', Schedule::fromUtc('2026-12-25 06:30:00', $tehran));
        $this->assertSame('', Schedule::fromUtc('invalid', $tehran));
        $this->assertSame(1798180200, Schedule::timestampUtc('2026-12-25 06:30:00'));
        $this->assertSame(0, Schedule::timestampUtc('invalid'));
        $this->assertTrue(Schedule::overlaps('2026-01-01 10:00:00', '2026-01-01 12:00:00', '2026-01-01 11:00:00', '2026-01-01 13:00:00'));
        $this->assertTrue(Schedule::overlaps('2026-01-01 10:00:00', '2026-01-01 12:00:00', '2026-01-01 09:00:00', '2026-01-01 10:30:00'));
        $this->assertFalse(Schedule::overlaps('2026-01-01 10:00:00', '2026-01-01 12:00:00', '2026-01-01 12:00:00', '2026-01-01 13:00:00'));
        $this->assertFalse(Schedule::overlaps('2026-01-01 10:00:00', '2026-01-01 12:00:00', '2026-01-01 13:00:00', '2026-01-01 14:00:00'));
    }

    public function testTimezoneValidationAndStoreFormatting(): void
    {
        $this->assertTrue(Schedule::isValidTimezone('Asia/Tehran'));
        $this->assertTrue(Schedule::isValidTimezone('UTC'));
        $this->assertFalse(Schedule::isValidTimezone(''));
        $this->assertFalse(Schedule::isValidTimezone('Mars/Olympus'));
        $this->assertSame('2026-12-25 10:00:00', Schedule::formatForStore('2026-12-25 10:00:00'));
        $this->assertSame('raw-value', Schedule::formatForStore('raw-value'));
    }
}
