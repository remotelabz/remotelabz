<?php

namespace App\Tests\Service;

use App\Service\ReferenceFileSyncSchedule;
use PHPUnit\Framework\TestCase;

class ReferenceFileSyncScheduleTest extends TestCase
{
    private function utc(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    public function testNoRunDuringDaytimeEvenIfMissed(): void
    {
        $now = $this->utc('2026-12-27 11:07:00');
        $this->assertFalse(ReferenceFileSyncSchedule::isRunDue($now, null, '2026-12-26'));
        $this->assertSame(
            '2026-12-28 01:00:00',
            ReferenceFileSyncSchedule::nextActionTime($now, null, '2026-12-26')->format('Y-m-d H:i:s')
        );
    }

    public function testNoRunBeforeFirstSlotEvening(): void
    {
        $now = $this->utc('2026-12-27 22:00:00');
        $this->assertFalse(ReferenceFileSyncSchedule::isRunDue($now, null, '2026-12-26'));
        $this->assertSame(
            '2026-12-28 01:00:00',
            ReferenceFileSyncSchedule::nextActionTime($now, null, '2026-12-26')->format('Y-m-d H:i:s')
        );
    }

    public function testRunDueAtFirstSlot(): void
    {
        $now = $this->utc('2026-12-27 01:00:00');
        $this->assertTrue(ReferenceFileSyncSchedule::isRunDue($now, $this->utc('2026-12-26 01:05:00'), '2026-12-26'));
        $this->assertSame(
            '2026-12-27 01:00:00',
            ReferenceFileSyncSchedule::nextActionTime($now, $this->utc('2026-12-26 01:05:00'), '2026-12-26')->format('Y-m-d H:i:s')
        );
    }

    public function testFailedFirstSlotRetriesAtSecondSlot(): void
    {
        $now = $this->utc('2026-12-27 02:30:00');
        $lastAttempt = $this->utc('2026-12-27 01:15:00');
        $this->assertFalse(ReferenceFileSyncSchedule::isRunDue($now, $lastAttempt, '2026-12-26'));
        $this->assertSame(
            '2026-12-27 04:00:00',
            ReferenceFileSyncSchedule::nextActionTime($now, $lastAttempt, '2026-12-26')->format('Y-m-d H:i:s')
        );

        $secondSlot = $this->utc('2026-12-27 04:00:00');
        $this->assertTrue(ReferenceFileSyncSchedule::isRunDue($secondSlot, $lastAttempt, '2026-12-26'));
    }

    public function testSuccessStopsRetriesForTheDay(): void
    {
        $now = $this->utc('2026-12-27 02:00:00');
        $this->assertFalse(ReferenceFileSyncSchedule::isRunDue($now, $this->utc('2026-12-27 01:05:00'), '2026-12-27'));
        $this->assertSame(
            '2026-12-28 01:00:00',
            ReferenceFileSyncSchedule::nextActionTime($now, $this->utc('2026-12-27 01:05:00'), '2026-12-27')->format('Y-m-d H:i:s')
        );
    }

    public function testStartupCatchUpInsideWindow(): void
    {
        $now = $this->utc('2026-12-27 05:30:00');
        $this->assertTrue(ReferenceFileSyncSchedule::isRunDue($now, $this->utc('2026-12-26 01:05:00'), '2026-12-26'));
        $this->assertSame(
            '2026-12-27 05:30:00',
            ReferenceFileSyncSchedule::nextActionTime($now, $this->utc('2026-12-26 01:05:00'), '2026-12-26')->format('Y-m-d H:i:s')
        );
    }

    public function testNoCatchUpAfterClosingWindow(): void
    {
        $now = $this->utc('2026-12-27 06:05:00');
        $this->assertTrue(ReferenceFileSyncSchedule::isBlocked($now));
        $this->assertFalse(ReferenceFileSyncSchedule::isRunDue($now, null, '2026-12-26'));
        $this->assertSame(
            '2026-12-28 01:00:00',
            ReferenceFileSyncSchedule::nextActionTime($now, null, '2026-12-26')->format('Y-m-d H:i:s')
        );
    }
}
