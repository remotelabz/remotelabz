<?php

namespace App\Tests\Service\Monitor;

use App\Repository\LabInstanceRepository;
use App\Service\Monitor\WorkerServiceMonitor;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class WorkerServiceMonitorTest extends TestCase
{
    public function testStartFailureIsLoggedAsErrorAndDoesNotReportSuccess(): void
    {
        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };

        $monitor = new WorkerServiceMonitor(
            '8081',
            '127.0.0.1',
            '/nonexistent/public.key',
            '/nonexistent/private.key',
            'remotelabz-worker',
            'unused',
            $this->createMock(LabInstanceRepository::class),
            $logger,
            '1'
        );

        $this->assertFalse($monitor->start());

        $messages = array_column($logger->records, 'message');
        $this->assertEmpty(array_filter(
            $messages,
            static fn (string $message) => str_contains($message, 'Service started with ssh')
                || str_contains($message, 'service started with ssh')
        ));
        $this->assertNotEmpty(array_filter(
            $logger->records,
            static fn (array $record) => $record['level'] === 'error'
                && str_contains($record['message'], 'Error to start remotelabz-worker service')
        ));
    }
}
