<?php

namespace App\Tests\Service\Monitor;

use App\Repository\UserRepository;
use App\Service\Monitor\UploadConfigMonitor;
use App\Service\NotificationService;
use App\Service\UploadConfigChecker;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class UploadConfigMonitorTest extends TestCase
{
    private string $workDirectory;

    protected function setUp(): void
    {
        $this->workDirectory = sys_get_temp_dir().'/upmonitor-'.uniqid('', true);
        mkdir($this->workDirectory.'/state', 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->workDirectory)) {
            foreach (glob($this->workDirectory.'/state/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->workDirectory.'/state');
            @rmdir($this->workDirectory);
        }
    }

    /**
     * @param array<string, array> $reports rapport JSON indexé par hôte (host => rapport)
     *
     * @return array{client: ClientInterface, notification: NotificationService, monitor: UploadConfigMonitor, userRepo: UserRepository}
     */
    private function createMonitor(array $reports, array $admins = []): array
    {
        $client = $this->httpClientStub($reports);

        $notification = $this->createMock(NotificationService::class);
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('findByRole')->willReturn($admins);
        $checker = $this->createMock(UploadConfigChecker::class);

        $monitor = new UploadConfigMonitor(
            $client,
            $checker,
            $notification,
            $userRepo,
            new NullLogger(),
            $this->workDirectory.'/state',
            3600
        );

        return ['client' => $client, 'notification' => $notification, 'monitor' => $monitor, 'userRepo' => $userRepo];
    }

    /**
     * Double minimal de ClientInterface : get() via __call.
     *
     * @param array<string, array> $reports rapport par hôte
     */
    private function httpClientStub(array $reports): ClientInterface
    {
        return new class($reports) implements ClientInterface {
            /** @var array<string, array> */
            private array $reports;

            public function __construct(array $reports)
            {
                $this->reports = $reports;
            }

            public function send(\Psr\Http\Message\RequestInterface $request, array $options = []): \Psr\Http\Message\ResponseInterface
            {
                throw new \BadMethodCallException('not used in tests');
            }

            public function sendAsync(\Psr\Http\Message\RequestInterface $request, array $options = []): \GuzzleHttp\Promise\PromiseInterface
            {
                throw new \BadMethodCallException('not used in tests');
            }

            public function request(string $method, $uri, array $options = []): \Psr\Http\Message\ResponseInterface
            {
                throw new \BadMethodCallException('not used in tests');
            }

            public function requestAsync(string $method, $uri, array $options = []): \GuzzleHttp\Promise\PromiseInterface
            {
                throw new \BadMethodCallException('not used in tests');
            }

            public function getConfig(?string $option = null)
            {
                return null;
            }

            public function __call(string $method, array $arguments)
            {
                if ('get' !== $method) {
                    throw new \BadMethodCallException('unexpected call: '.$method);
                }
                $host = parse_url($arguments[0], \PHP_URL_HOST);
                if (!isset($this->reports[$host])) {
                    throw new ConnectException('unreachable', new Request('GET', $arguments[0]));
                }

                return new Response(200, [], json_encode($this->reports[$host]));
            }
        };
    }

    public function testWebSapiOkDoesNotNotify(): void
    {
        $admin = $this->createMock(\App\Entity\User::class);
        $admin->method('getId')->willReturn(1);
        $ok = [
            'status' => 'ok',
            'sapi' => 'apache2',
            'limits' => ['upload_max_filesize' => 21474836480, 'post_max_size' => 22548578304, 'max_input_time' => -1, 'max_execution_time' => 3600, 'effective_max_bytes' => 21474836480, 'effective_max' => '20 GB'],
            'filesystem' => [],
            'issues' => [],
        ];
        $env = $this->createMonitor(['127.0.0.1' => $ok], [$admin]);
        $env['notification']->expects($this->never())->method('error');

        $report = $env['monitor']->run();

        $this->assertSame('ok', $report['status']);
        $this->assertStringContainsString('web-sapi', $report['source']);
    }

    public function testWebSapiErrorNotifiesOnceThenThrottled(): void
    {
        $admin = $this->createMock(\App\Entity\User::class);
        $admin->method('getId')->willReturn(1);
        $error = [
            'status' => 'error',
            'sapi' => 'apache2',
            'limits' => ['upload_max_filesize' => 2097152, 'post_max_size' => 8388608, 'max_input_time' => 60, 'max_execution_time' => 30, 'effective_max_bytes' => 2097152, 'effective_max' => '2 MB'],
            'filesystem' => [],
            'issues' => [
                ['code' => 'upload_max_filesize_too_small', 'severity' => 'error', 'message' => 'x', 'fix' => 'y'],
            ],
        ];

        $env = $this->createMonitor(['127.0.0.1' => $error], [$admin]);
        $env['notification']->expects($this->once())->method('error');

        $report = $env['monitor']->run();
        $this->assertSame('error', $report['status']);

        // Deuxième run avec la même signature : anti-spam, pas de 2e alerte.
        $env2 = $this->createMonitor(['127.0.0.1' => $error], [$admin]);
        $env2['notification']->expects($this->never())->method('error');
        $env2['monitor']->run();
    }

    public function testUnreachableWebSapiFallsBackToLocalChecker(): void
    {
        $admin = $this->createMock(\App\Entity\User::class);
        $admin->method('getId')->willReturn(1);

        $localReport = [
            'status' => 'ok',
            'sapi' => 'cli',
            'limits' => ['upload_max_filesize' => 21474836480, 'post_max_size' => 22548578304, 'max_input_time' => -1, 'max_execution_time' => 3600, 'effective_max_bytes' => 21474836480, 'effective_max' => '20 GB'],
            'filesystem' => [],
            'issues' => [],
        ];
        $client = $this->httpClientStub([]); // aucun hôte joignable
        $notification = $this->createMock(NotificationService::class);
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('findByRole')->willReturn([$admin]);
        $checker = $this->createMock(UploadConfigChecker::class);
        $checker->method('check')->willReturn($localReport);

        $monitor = new UploadConfigMonitor(
            $client,
            $checker,
            $notification,
            $userRepo,
            new NullLogger(),
            $this->workDirectory.'/state',
            3600
        );

        $report = $monitor->run();

        $this->assertSame('warning', $report['status'], 'SAPI injoignable => warning minimal');
        $this->assertStringContainsString('local-cli', $report['source']);
        $this->assertContains('web_sapi_unreachable', array_map(fn ($i) => $i['code'], $report['issues']));
    }
}
