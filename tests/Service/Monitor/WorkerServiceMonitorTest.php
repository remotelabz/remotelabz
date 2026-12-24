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

    public function testStopSurfacesRemoteSudoPasswordError(): void
    {
        $monitor = new class (
            '8081',
            '192.0.2.1',
            '',
            '',
            'remotelabz-worker',
            'unused',
            $this->createMock(LabInstanceRepository::class),
            null,
            '1'
        ) extends WorkerServiceMonitor {
            public ?string $lastCommand = null;

            public function ssh($host, $port, $username, $password, $publicKeyFile, $privateKeyFile)
            {
                return fopen('php://memory', 'r'); // connexion « authentifiée » simulée
            }

            public function executeRemoteCommand($connection, $command)
            {
                $this->lastCommand = $command;
                throw new \Exception('Remote command failed with exit code 1: sudo: a password is required');
            }
        };

        $this->assertFalse($monitor->stop());

        // La commande distante doit utiliser sudo -n (échec net, pas de TTY)
        $this->assertSame('sudo -n systemctl stop remotelabz-worker', $monitor->lastCommand);

        // L'erreur distante est remontée via getLastError() pour le flash admin
        $this->assertStringContainsString('sudo: a password is required', $monitor->getLastError());
    }

    public function testStartSucceedsOnlyWhenHealthcheckReportsServiceStarted(): void
    {
        $labRepository = $this->createMock(LabInstanceRepository::class);
        $labRepository->method('findBy')->willReturn([]);

        $monitor = new class (
            '8081',
            '192.0.2.1',
            '',
            '',
            'remotelabz-worker',
            'unused',
            $labRepository,
            null,
            '1'
        ) extends WorkerServiceMonitor {
            public function ssh($host, $port, $username, $password, $publicKeyFile, $privateKeyFile)
            {
                return fopen('php://memory', 'r');
            }

            public function executeRemoteCommand($connection, $command)
            {
                return true;
            }

            public function isStarted(): array
            {
                return ['power' => true, 'error_code' => 0, 'service' => true];
            }
        };

        $this->assertTrue($monitor->start());
        $this->assertSame('', $monitor->getLastError());
    }

    public function testStartFailsWhenHealthcheckRemainsUnhealthyAfterRestart(): void
    {
        $monitor = new class (
            '8081',
            '192.0.2.1',
            '',
            '',
            'remotelabz-worker',
            'unused',
            $this->createMock(LabInstanceRepository::class),
            null,
            '1'
        ) extends WorkerServiceMonitor {
            protected $healthCheckAttempts = 1;
            protected $healthCheckDelayMs = 0;

            public function ssh($host, $port, $username, $password, $publicKeyFile, $privateKeyFile)
            {
                return fopen('php://memory', 'r');
            }

            public function executeRemoteCommand($connection, $command)
            {
                return true;
            }

            public function isStarted(): array
            {
                return ['power' => false, 'error_code' => 1, 'service' => 'HTTP 500 Internal Server Error'];
            }
        };

        $this->assertFalse($monitor->start());
        $this->assertStringContainsString('HTTP 500 Internal Server Error', $monitor->getLastError());
    }
}
