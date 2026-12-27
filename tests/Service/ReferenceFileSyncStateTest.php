<?php

namespace App\Tests\Service;

use App\Service\ReferenceFileSyncState;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ReferenceFileSyncStateTest extends TestCase
{
    private string $workDirectory;

    protected function setUp(): void
    {
        $this->workDirectory = sys_get_temp_dir().'/remotelabz-sync-state-test-'.uniqid('', true);
        mkdir($this->workDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workDirectory.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->workDirectory);
    }

    public function testFailureDoesNotMarkDayAsSuccessfulAndIsJournaled(): void
    {
        $state = new ReferenceFileSyncState($this->workDirectory, new NullLogger());
        $startedAt = new \DateTimeImmutable('2026-12-27 01:00:00', new \DateTimeZone('UTC'));
        $finishedAt = new \DateTimeImmutable('2026-12-27 01:02:00', new \DateTimeZone('UTC'));

        $state->recordRunResult(
            '2026-12-27',
            $startedAt,
            $finishedAt,
            2,
            ReferenceFileSyncState::STATUS_ERROR,
            ['copies_failed' => ['image/foo -> 10.0.0.2']],
            'Boom'
        );

        $current = $state->getState();
        $this->assertNull($current['last_success_date']);
        $this->assertNull($current['last_success_at']);
        $this->assertSame('error', $current['last_status']);
        $this->assertSame(2, $current['last_exit_code']);
        $this->assertSame('2026-12-27T01:02:00+00:00', $current['last_attempt_at']);
        $this->assertSame('Boom', $current['last_message']);

        $history = $state->getHistory();
        $this->assertCount(1, $history);
        $this->assertSame('error', $history[0]['status']);
        $this->assertSame(120, $history[0]['duration_seconds']);
        $this->assertSame('Boom', $history[0]['error']);
    }

    public function testSuccessRecordsDateAndKeepsHistoryNewestFirst(): void
    {
        $state = new ReferenceFileSyncState($this->workDirectory, new NullLogger());
        $startedAt = new \DateTimeImmutable('2026-12-27 01:00:00', new \DateTimeZone('UTC'));
        $finishedAt = new \DateTimeImmutable('2026-12-27 01:00:30', new \DateTimeZone('UTC'));
        $state->recordRunResult('2026-12-27', $startedAt, $finishedAt, 2, ReferenceFileSyncState::STATUS_ERROR, null, 'failed');
        $state->recordRunResult('2026-12-27', $startedAt->modify('+3 hours'), $finishedAt->modify('+3 hours'), 0, ReferenceFileSyncState::STATUS_SUCCESS, ['copies_ok' => 4], null);

        $current = $state->getState();
        $this->assertSame('2026-12-27', $current['last_success_date']);
        $this->assertSame('success', $current['last_status']);
        $this->assertNull($current['last_message']);

        $history = $state->getHistory();
        $this->assertCount(2, $history);
        $this->assertSame('success', $history[0]['status']);
        $this->assertSame('error', $history[1]['status']);
    }
}
