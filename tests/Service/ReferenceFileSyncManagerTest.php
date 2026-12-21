<?php

namespace App\Tests\Service;

use App\Entity\ConfigWorker;
use App\Entity\OperatingSystem;
use App\Entity\ReferenceFile;
use App\Entity\WorkerFile;
use App\Repository\ConfigWorkerRepository;
use App\Repository\IsoRepository;
use App\Repository\OperatingSystemRepository;
use App\Repository\ReferenceFileRepository;
use App\Repository\UserRepository;
use App\Service\ReferenceFileManager;
use App\Service\ReferenceFileSyncManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Repository\Exception\RepositoryNotFoundException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests de la matrice fichiers × workers du plan de synchronisation nocturne :
 * sélection de source, worker hors-ligne, fallback front, missing_everywhere
 * et dry-run sans dispatch.
 */
class ReferenceFileSyncManagerTest extends TestCase
{
    private string $workDirectory;

    protected function setUp(): void
    {
        $this->workDirectory = sys_get_temp_dir().'/remotelabz-sync-test-'.uniqid('', true);
        mkdir($this->workDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->workDirectory)) {
            foreach (glob($this->workDirectory.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->workDirectory);
        }
    }

    private function createWorker(string $ip): ConfigWorker
    {
        $worker = new ConfigWorker();
        $worker->setIPv4($ip);
        $worker->setAvailable(true);

        return $worker;
    }

    /**
     * @param array<int, array> $inventories indexé par IP : liste de fichiers par clé qemu/iso/lxc
     */
    private function createHttpClient(array $inventories, array $unreachable = []): ClientInterface
    {
        $handler = function (string $method, string $url) use ($inventories, $unreachable) {
            $host = parse_url($url, \PHP_URL_HOST);
            if (in_array($host, $unreachable, true)) {
                throw new ConnectException('connection refused', new Request('GET', $url));
            }
            if (!isset($inventories[$host])) {
                throw new ConnectException('no inventory for '.$host, new Request('GET', $url));
            }

            return new Response(200, [], json_encode(['IP' => $host] + $inventories[$host]));
        };

        // ClientInterface expose get() via __call : double minimal.
        return new class($handler) implements ClientInterface {
            public function __construct(private \Closure $handler)
            {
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
                return ($this->handler)($method, $arguments[0] ?? '');
            }
        };
    }

    private function createOperatingSystem(string $filename): OperatingSystem
    {
        $operatingSystem = new OperatingSystem();
        $operatingSystem->setName('Test OS');
        $operatingSystem->setImageFilename($filename);

        return $operatingSystem;
    }

    private function createManager(
        ReferenceFileRepository&MockObject $referenceFileRepository,
        ConfigWorkerRepository&MockObject $configWorkerRepository,
        OperatingSystemRepository&MockObject $operatingSystemRepository,
        ClientInterface $httpClient,
        ReferenceFileManager&MockObject $referenceFileManager
    ): ReferenceFileSyncManager {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('flush');
        $isoRepository = $this->createMock(IsoRepository::class);
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('findByRole')->willReturn([]);

        return new ReferenceFileSyncManager(
            $entityManager,
            $referenceFileRepository,
            $configWorkerRepository,
            $operatingSystemRepository,
            $isoRepository,
            $referenceFileManager,
            $userRepository,
            new NullLogger(),
            $httpClient,
            $this->workDirectory.'/lock.test.lock',
            $this->workDirectory,
            8081,
            5
        );
    }

    public function testWorkerToWorkerCopyWhenAnotherWorkerHasFile(): void
    {
        $worker1 = $this->createWorker('10.0.0.1');
        $worker2 = $this->createWorker('10.0.0.2');
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');
        $reference->setSizeBytes(1024);

        // Le fichier est référencé par un OS QEMU : la reconciliation le garde.
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $operatingSystemRepository->method('findAll')->willReturn([$this->createOperatingSystem('image.qcow2')]);

        // image.qcow2 présent sur 10.0.0.1, absent de 10.0.0.2.
        $httpClient = $this->createHttpClient([
            '10.0.0.1' => ['qemu' => ['image.qcow2'], 'iso' => [], 'lxc' => []],
            '10.0.0.2' => ['qemu' => [], 'iso' => [], 'lxc' => []],
        ]);

        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findActive')->willReturn([$reference]);
        $referenceFileRepository->method('findOneByTypeAndFilename')->with(ReferenceFile::TYPE_IMAGE, 'image.qcow2')->willReturn($reference);

        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $configWorkerRepository->method('findAll')->willReturn([$worker1, $worker2]);

        $referenceFileManager = $this->createMock(ReferenceFileManager::class);
        $referenceFileManager->expects($this->once())
            ->method('markPresentInInventory')
            ->with($reference, $worker1);
        $referenceFileManager->expects($this->once())
            ->method('dispatchWorkerCopy')
            ->with($reference, $worker1, $worker2);
        $referenceFileManager->expects($this->never())->method('dispatchFrontCopy');
        $referenceFileManager->method('getStagingPath')->willReturn(null);
        $referenceFileManager->method('deleteOrphanUploads')->willReturn(0);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $workerFileRepository = $this->createMock(\App\Repository\WorkerFileRepository::class);
        $workerFile = new WorkerFile();
        $workerFile->setStatus(WorkerFile::STATUS_COPIED);
        $workerFileRepository->method('findOneByReferenceAndWorker')->willReturn($workerFile);
        $entityManager->method('getRepository')->willReturnCallback(function (string $class) use ($workerFileRepository) {
            if (WorkerFile::class === $class) {
                return $workerFileRepository;
            }
            throw new RepositoryNotFoundException($class);
        });
        $entityManager->method('flush');

        $referenceFileManager2 = $referenceFileManager;
        $manager = new ReferenceFileSyncManager(
            $entityManager,
            $referenceFileRepository,
            $configWorkerRepository,
            $operatingSystemRepository,
            $this->createMock(IsoRepository::class),
            $referenceFileManager2,
            $this->createMock(UserRepository::class),
            new NullLogger(),
            $httpClient,
            $this->workDirectory.'/lock.test.lock',
            $this->workDirectory,
            8081,
            5
        );

        $exitCode = $manager->run(['purge' => true]);

        $this->assertSame(ReferenceFileSyncManager::EXIT_OK, $exitCode);
    }

    public function testOfflineWorkerIgnoredWithoutCopy(): void
    {
        $worker1 = $this->createWorker('10.0.0.1');
        $worker2 = $this->createWorker('10.0.0.2');
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');

        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $operatingSystemRepository->method('findAll')->willReturn([$this->createOperatingSystem('image.qcow2')]);

        // 10.0.0.2 est injoignable : aucun dispatch vers ce worker.
        $httpClient = $this->createHttpClient(
            ['10.0.0.1' => ['qemu' => ['image.qcow2'], 'iso' => [], 'lxc' => []]],
            ['10.0.0.2']
        );

        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findActive')->willReturn([$reference]);
        $referenceFileRepository->method('findOneByTypeAndFilename')->with(ReferenceFile::TYPE_IMAGE, 'image.qcow2')->willReturn($reference);

        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $configWorkerRepository->method('findAll')->willReturn([$worker1, $worker2]);

        $referenceFileManager = $this->createMock(ReferenceFileManager::class);
        $referenceFileManager->expects($this->never())->method('dispatchWorkerCopy');
        $referenceFileManager->expects($this->never())->method('dispatchFrontCopy');
        $referenceFileManager->method('getStagingPath')->willReturn(null);
        $referenceFileManager->method('deleteOrphanUploads')->willReturn(0);

        $manager = $this->createManager($referenceFileRepository, $configWorkerRepository, $operatingSystemRepository, $httpClient, $referenceFileManager);

        $exitCode = $manager->run(['purge' => true]);

        $this->assertSame(ReferenceFileSyncManager::EXIT_OK, $exitCode);
    }

    public function testFrontFallbackWhenNoWorkerHasFile(): void
    {
        $worker1 = $this->createWorker('10.0.0.1');
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');

        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $operatingSystemRepository->method('findAll')->willReturn([$this->createOperatingSystem('image.qcow2')]);

        // Aucun worker ne possède le fichier.
        $httpClient = $this->createHttpClient([
            '10.0.0.1' => ['qemu' => [], 'iso' => [], 'lxc' => []],
        ]);

        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findActive')->willReturn([$reference]);
        $referenceFileRepository->method('findOneByTypeAndFilename')->with(ReferenceFile::TYPE_IMAGE, 'image.qcow2')->willReturn($reference);

        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $configWorkerRepository->method('findAll')->willReturn([$worker1]);

        // Le fichier est encore présent dans le staging front : fallback COPYFROMFRONT.
        $stagingFile = $this->workDirectory.'/image.qcow2';
        file_put_contents($stagingFile, 'data');

        $referenceFileManager = $this->createMock(ReferenceFileManager::class);
        $referenceFileManager->expects($this->once())
            ->method('dispatchFrontCopy')
            ->with($reference, $worker1);
        $referenceFileManager->expects($this->never())->method('dispatchWorkerCopy');
        $referenceFileManager->method('getStagingPath')->willReturnCallback(function (string $type, string $filename) use ($stagingFile) {
            return ReferenceFile::TYPE_IMAGE === $type && 'image.qcow2' === $filename ? $stagingFile : null;
        });
        $referenceFileManager->method('deleteOrphanUploads')->willReturn(0);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $workerFileRepository = $this->createMock(\App\Repository\WorkerFileRepository::class);
        $workerFile = new WorkerFile();
        $workerFile->setStatus(WorkerFile::STATUS_COPIED);
        $workerFileRepository->method('findOneByReferenceAndWorker')->willReturn($workerFile);
        $entityManager->method('getRepository')->willReturnCallback(function (string $class) use ($workerFileRepository) {
            if (WorkerFile::class === $class) {
                return $workerFileRepository;
            }
            throw new RepositoryNotFoundException($class);
        });
        $entityManager->method('flush');

        $manager = new ReferenceFileSyncManager(
            $entityManager,
            $referenceFileRepository,
            $configWorkerRepository,
            $operatingSystemRepository,
            $this->createMock(IsoRepository::class),
            $referenceFileManager,
            $this->createMock(UserRepository::class),
            new NullLogger(),
            $httpClient,
            $this->workDirectory.'/lock.test.lock',
            $this->workDirectory,
            8081,
            5
        );

        $exitCode = $manager->run(['purge' => true]);

        $this->assertSame(ReferenceFileSyncManager::EXIT_OK, $exitCode);
    }

    public function testMissingEverywhereReturnsWarningsAndMarksReference(): void
    {
        $worker1 = $this->createWorker('10.0.0.1');
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'lost.qcow2', 'rev-1');

        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $operatingSystemRepository->method('findAll')->willReturn([$this->createOperatingSystem('lost.qcow2')]);

        $httpClient = $this->createHttpClient([
            '10.0.0.1' => ['qemu' => [], 'iso' => [], 'lxc' => []],
        ]);

        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findActive')->willReturn([$reference]);
        $referenceFileRepository->method('findOneByTypeAndFilename')->with(ReferenceFile::TYPE_IMAGE, 'lost.qcow2')->willReturn($reference);

        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $configWorkerRepository->method('findAll')->willReturn([$worker1]);

        // Ni worker, ni staging front : le fichier est perdu partout.
        $referenceFileManager = $this->createMock(ReferenceFileManager::class);
        $referenceFileManager->expects($this->never())->method('dispatchWorkerCopy');
        $referenceFileManager->expects($this->never())->method('dispatchFrontCopy');
        $referenceFileManager->method('getStagingPath')->willReturn(null);
        $referenceFileManager->method('deleteOrphanUploads')->willReturn(0);

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('findByRole')->willReturn([]);

        $manager = $this->createManager($referenceFileRepository, $configWorkerRepository, $operatingSystemRepository, $httpClient, $referenceFileManager);

        $exitCode = $manager->run(['purge' => true]);

        $this->assertSame(ReferenceFileSyncManager::EXIT_WARNINGS, $exitCode);
        $this->assertSame(ReferenceFile::STATUS_MISSING, $reference->getStatus());
    }

    public function testDryRunDoesNotDispatchNorModify(): void
    {
        $worker1 = $this->createWorker('10.0.0.1');
        $worker2 = $this->createWorker('10.0.0.2');
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');

        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $operatingSystemRepository->method('findAll')->willReturn([$this->createOperatingSystem('image.qcow2')]);

        $httpClient = $this->createHttpClient([
            '10.0.0.1' => ['qemu' => ['image.qcow2'], 'iso' => [], 'lxc' => []],
            '10.0.0.2' => ['qemu' => [], 'iso' => [], 'lxc' => []],
        ]);

        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findActive')->willReturn([$reference]);
        $referenceFileRepository->method('findOneByTypeAndFilename')->with(ReferenceFile::TYPE_IMAGE, 'image.qcow2')->willReturn($reference);

        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $configWorkerRepository->method('findAll')->willReturn([$worker1, $worker2]);

        $referenceFileManager = $this->createMock(ReferenceFileManager::class);
        // Aucun effet de bord en dry-run : ni marquage d'inventaire, ni
        // dispatch, ni purge, ni nettoyage d'orphelins.
        $referenceFileManager->expects($this->never())->method('markPresentInInventory');
        $referenceFileManager->expects($this->never())->method('dispatchWorkerCopy');
        $referenceFileManager->expects($this->never())->method('dispatchFrontCopy');
        $referenceFileManager->expects($this->never())->method('tryPurgeFrontFile');
        $referenceFileManager->expects($this->never())->method('deleteOrphanUploads');
        $referenceFileManager->method('getStagingPath')->willReturn(null);

        $manager = $this->createManager($referenceFileRepository, $configWorkerRepository, $operatingSystemRepository, $httpClient, $referenceFileManager);

        $exitCode = $manager->run([
            'dryRun' => true,
            'purge' => true,
        ]);

        $this->assertSame(ReferenceFileSyncManager::EXIT_OK, $exitCode);
    }

    public function testLockPreventsConcurrentRuns(): void
    {
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $operatingSystemRepository->method('findAll')->willReturn([]);
        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findActive')->willReturn([]);
        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $configWorkerRepository->method('findAll')->willReturn([]);
        $httpClient = $this->createHttpClient([]);
        $referenceFileManager = $this->createMock(ReferenceFileManager::class);

        $executed = false;
        $referenceFileManager->method('deleteOrphanUploads')->willReturnCallback(function () use (&$executed) {
            $executed = true;

            return 0;
        });

        $manager = $this->createManager($referenceFileRepository, $configWorkerRepository, $operatingSystemRepository, $httpClient, $referenceFileManager);

        // Un autre run (ex. le service permanent) détient déjà le verrou :
        // le run manuel doit être refusé sans exécution (retour 0).
        $lockHandle = fopen($this->workDirectory.'/lock.test.lock', 'c');
        flock($lockHandle, \LOCK_EX);

        try {
            $exitCode = $manager->run(['purge' => true]);
        } finally {
            flock($lockHandle, \LOCK_UN);
            fclose($lockHandle);
        }

        $this->assertSame(ReferenceFileSyncManager::EXIT_OK, $exitCode);
        $this->assertFalse($executed, 'Le run doit être refusé quand le verrou est déjà détenu');
    }
}
