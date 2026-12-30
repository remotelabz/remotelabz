<?php

namespace App\Tests\Service;

use App\Entity\ConfigWorker;
use App\Entity\Iso;
use App\Entity\OperatingSystem;
use App\Entity\ReferenceFile;
use App\Entity\WorkerFile;
use App\Repository\ConfigWorkerRepository;
use App\Repository\IsoRepository;
use App\Repository\OperatingSystemRepository;
use App\Repository\ReferenceFileRepository;
use App\Repository\WorkerFileRepository;
use App\Service\ReferenceFileManager;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Remotelabz\Message\Message\InstanceActionMessage;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Security;

class ReferenceFileManagerTest extends TestCase
{
    private string $imageDirectory;
    private string $isoDirectory;

    protected function setUp(): void
    {
        $this->imageDirectory = sys_get_temp_dir().'/remotelabz-test-images-'.uniqid('', true);
        $this->isoDirectory = sys_get_temp_dir().'/remotelabz-test-iso-'.uniqid('', true);
        mkdir($this->imageDirectory, 0777, true);
        mkdir($this->isoDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->imageDirectory, $this->isoDirectory] as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }
    }

    private function createManager(
        EntityManagerInterface&MockObject $entityManager,
        ReferenceFileRepository&MockObject $referenceFileRepository,
        WorkerFileRepository&MockObject $workerFileRepository,
        ConfigWorkerRepository&MockObject $configWorkerRepository,
        OperatingSystemRepository&MockObject $operatingSystemRepository,
        IsoRepository&MockObject $isoRepository
    ): ReferenceFileManager {
        $bus = $this->createMock(MessageBusInterface::class);
        $security = $this->createMock(Security::class);
        $httpClient = $this->createMock(ClientInterface::class);

        return new ReferenceFileManager(
            $entityManager,
            $referenceFileRepository,
            $workerFileRepository,
            $configWorkerRepository,
            $operatingSystemRepository,
            $isoRepository,
            $bus,
            new NullLogger(),
            $security,
            $httpClient,
            $this->imageDirectory,
            $this->isoDirectory
        );
    }

    private function createWorker(string $ip): ConfigWorker
    {
        $worker = new ConfigWorker();
        $worker->setIPv4($ip);
        $worker->setAvailable(true);

        return $worker;
    }

    private function createWorkerFile(ReferenceFile $reference, ConfigWorker $worker, string $status, ?string $source = null): WorkerFile
    {
        $workerFile = new WorkerFile();
        $workerFile->setReferenceFile($reference);
        $workerFile->setWorker($worker);
        $workerFile->setStatus($status);
        if (null !== $source) {
            $workerFile->setSource($source);
        }

        return $workerFile;
    }

    private function createOperatingSystem(string $filename): OperatingSystem
    {
        $operatingSystem = new OperatingSystem();
        $operatingSystem->setImageFilename($filename);

        return $operatingSystem;
    }

    public function testPurgeRefusedWithoutCopiedWorker(): void
    {
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');
        $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTING);
        $worker = $this->createWorker('10.0.0.1');
        $workerFile = $this->createWorkerFile($reference, $worker, WorkerFile::STATUS_PENDING, 'front');
        $reference->addWorkerFile($workerFile);

        file_put_contents($this->imageDirectory.'/image.qcow2', 'data');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $workerFileRepository = $this->createMock(WorkerFileRepository::class);
        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $isoRepository = $this->createMock(IsoRepository::class);

        $referenceFileRepository->method('find')->with($reference->getId())->willReturn($reference);
        $workerFileRepository->method('findByReference')->with($reference)->willReturn([$workerFile]);
        $operatingSystemRepository->method('findOneBy')->with(['imageFilename' => 'image.qcow2'])->willReturn($this->createOperatingSystem('image.qcow2'));

        $manager = $this->createManager($entityManager, $referenceFileRepository, $workerFileRepository, $configWorkerRepository, $operatingSystemRepository, $isoRepository);

        $this->assertFalse($manager->tryPurgeFrontFile($reference));
        $this->assertFileExists($this->imageDirectory.'/image.qcow2');
        $this->assertNull($reference->getFrontPurgedAt());
    }

    public function testPurgeAllowedWhenAllTargetedWorkersCopied(): void
    {
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');
        $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTING);
        $worker1 = $this->createWorker('10.0.0.1');
        $worker2 = $this->createWorker('10.0.0.2');
        $workerFile1 = $this->createWorkerFile($reference, $worker1, WorkerFile::STATUS_COPIED, 'front');
        $workerFile2 = $this->createWorkerFile($reference, $worker2, WorkerFile::STATUS_COPIED, 'front');
        $reference->addWorkerFile($workerFile1);
        $reference->addWorkerFile($workerFile2);

        file_put_contents($this->imageDirectory.'/image.qcow2', 'data');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $workerFileRepository = $this->createMock(WorkerFileRepository::class);
        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $isoRepository = $this->createMock(IsoRepository::class);

        $referenceFileRepository->method('find')->with($reference->getId())->willReturn($reference);
        $workerFileRepository->method('findByReference')->with($reference)->willReturn([$workerFile1, $workerFile2]);
        $operatingSystemRepository->method('findOneBy')->with(['imageFilename' => 'image.qcow2'])->willReturn($this->createOperatingSystem('image.qcow2'));

        $manager = $this->createManager($entityManager, $referenceFileRepository, $workerFileRepository, $configWorkerRepository, $operatingSystemRepository, $isoRepository);

        $this->assertTrue($manager->tryPurgeFrontFile($reference));
        $this->assertFileDoesNotExist($this->imageDirectory.'/image.qcow2');
        $this->assertNotNull($reference->getFrontPurgedAt());
        $this->assertSame(ReferenceFile::STATUS_FRONT_PURGED, $reference->getStatus());
    }

    public function testPurgeRefusedWhenWorkerInError(): void
    {
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');
        $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTING);
        $worker1 = $this->createWorker('10.0.0.1');
        $worker2 = $this->createWorker('10.0.0.2');
        $workerFile1 = $this->createWorkerFile($reference, $worker1, WorkerFile::STATUS_COPIED, 'front');
        $workerFile2 = $this->createWorkerFile($reference, $worker2, WorkerFile::STATUS_ERROR, 'front');
        $reference->addWorkerFile($workerFile1);
        $reference->addWorkerFile($workerFile2);

        file_put_contents($this->imageDirectory.'/image.qcow2', 'data');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $workerFileRepository = $this->createMock(WorkerFileRepository::class);
        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $isoRepository = $this->createMock(IsoRepository::class);

        $referenceFileRepository->method('find')->with($reference->getId())->willReturn($reference);
        $workerFileRepository->method('findByReference')->with($reference)->willReturn([$workerFile1, $workerFile2]);
        $operatingSystemRepository->method('findOneBy')->with(['imageFilename' => 'image.qcow2'])->willReturn($this->createOperatingSystem('image.qcow2'));

        $manager = $this->createManager($entityManager, $referenceFileRepository, $workerFileRepository, $configWorkerRepository, $operatingSystemRepository, $isoRepository);

        $this->assertFalse($manager->tryPurgeFrontFile($reference));
        $this->assertFileExists($this->imageDirectory.'/image.qcow2');
        $this->assertNull($reference->getFrontPurgedAt());
    }

    public function testStaleRevisionAcknowledgementIgnored(): void
    {
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-2');
        $worker = $this->createWorker('10.0.0.1');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $workerFileRepository = $this->createMock(WorkerFileRepository::class);
        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $isoRepository = $this->createMock(IsoRepository::class);

        $referenceFileRepository->method('find')->with(7)->willReturn($reference);
        $workerFileRepository->expects($this->never())->method('findOneByReferenceAndWorker');
        $configWorkerRepository->expects($this->never())->method('findOneBy');

        $manager = $this->createManager($entityManager, $referenceFileRepository, $workerFileRepository, $configWorkerRepository, $operatingSystemRepository, $isoRepository);

        // La révision acquittée (rev-1) est plus ancienne que la révision
        // courante (rev-2) : l'acquittement doit être ignoré.
        $result = $manager->markCopied(7, 'rev-1', ReferenceFile::TYPE_IMAGE, 'image.qcow2', '10.0.0.1', null, null, 'front');

        $this->assertNull($result);
    }

    public function testAdminCatalogReferenceTracksExistingFrontFile(): void
    {
        file_put_contents($this->imageDirectory.'/image.qcow2', 'image-data');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())
            ->method('persist')
            ->with($this->isInstanceOf(ReferenceFile::class));
        $entityManager->expects($this->once())->method('flush');
        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findOneByTypeAndFilename')
            ->with(ReferenceFile::TYPE_IMAGE, 'image.qcow2')
            ->willReturn(null);

        $manager = $this->createManager(
            $entityManager,
            $referenceFileRepository,
            $this->createMock(WorkerFileRepository::class),
            $this->createMock(ConfigWorkerRepository::class),
            $this->createMock(OperatingSystemRepository::class),
            $this->createMock(IsoRepository::class)
        );

        $reference = $manager->ensureCatalogReference(ReferenceFile::TYPE_IMAGE, 'image.qcow2');

        $this->assertSame(ReferenceFile::ORIGIN_UPLOAD_FRONT, $reference->getOrigin());
        $this->assertSame(ReferenceFile::STATUS_STAGED, $reference->getStatus());
        $this->assertSame(strlen('image-data'), $reference->getSizeBytes());
    }

    public function testAdminCatalogReferenceMarksFrontPurgedFileAsMissingUntilInventory(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())
            ->method('persist')
            ->with($this->isInstanceOf(ReferenceFile::class));
        $entityManager->expects($this->once())->method('flush');
        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findOneByTypeAndFilename')
            ->with(ReferenceFile::TYPE_LXC, 'ubuntu')
            ->willReturn(null);

        $manager = $this->createManager(
            $entityManager,
            $referenceFileRepository,
            $this->createMock(WorkerFileRepository::class),
            $this->createMock(ConfigWorkerRepository::class),
            $this->createMock(OperatingSystemRepository::class),
            $this->createMock(IsoRepository::class)
        );

        $reference = $manager->ensureCatalogReference(ReferenceFile::TYPE_LXC, 'ubuntu');

        $this->assertSame(ReferenceFile::ORIGIN_LXC_BASE, $reference->getOrigin());
        $this->assertSame(ReferenceFile::STATUS_MISSING, $reference->getStatus());
        $this->assertNotNull($reference->getFrontPurgedAt());
    }

    public function testDispatchWorkerCopyIncludesInitiatingUserAndCopyStartTimestamp(): void
    {
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');
        $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTED);
        $source = $this->createWorker('10.0.0.1');
        $target = $this->createWorker('10.0.0.2');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->atLeastOnce())->method('persist');
        $entityManager->expects($this->once())->method('flush');

        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $workerFileRepository = $this->createMock(WorkerFileRepository::class);
        $workerFileRepository->method('findOneByReferenceAndWorker')
            ->with($reference, $target)
            ->willReturn(null);
        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $isoRepository = $this->createMock(IsoRepository::class);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (InstanceActionMessage $message, array $stamps) use ($source, $target) {
                $this->assertSame(InstanceActionMessage::ACTION_COPY2WORKER_DEV, $message->getAction());
                $content = json_decode($message->getContent(), true);
                $this->assertSame('42', $content['user_id']);
                $this->assertSame($target->getIPv4(), $content['Worker_Dest_IP']);
                $this->assertSame('image.qcow2', $content['os_imagename']);
                $this->assertCount(1, $stamps);
                $this->assertInstanceOf(AmqpStamp::class, $stamps[0]);

                return new \Symfony\Component\Messenger\Envelope($message, $stamps);
            });

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn(null);

        $manager = new ReferenceFileManager(
            $entityManager,
            $referenceFileRepository,
            $workerFileRepository,
            $configWorkerRepository,
            $operatingSystemRepository,
            $isoRepository,
            $bus,
            new NullLogger(),
            $security,
            $this->createMock(ClientInterface::class),
            $this->imageDirectory,
            $this->isoDirectory
        );

        $workerFile = $manager->dispatchWorkerCopy($reference, $source, $target, '42');

        $this->assertSame(WorkerFile::STATUS_COPYING, $workerFile->getStatus());
        $this->assertSame('worker:10.0.0.1', $workerFile->getSource());
        $this->assertNotNull($workerFile->getLastVerifiedAt());
    }

    public function testMarkErrorFallsBackToSingleCopyingWorkerWhenWorkerIpMissing(): void
    {
        $reference = new ReferenceFile(ReferenceFile::TYPE_LXC, 'ubuntu', 'rev-1');
        $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTING);
        $worker = $this->createWorker('192.168.11.133');
        $workerFile = $this->createWorkerFile($reference, $worker, WorkerFile::STATUS_COPYING, 'worker:10.0.0.1');
        $reference->addWorkerFile($workerFile);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('persist')->with($workerFile);
        $entityManager->expects($this->once())->method('flush');

        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $referenceFileRepository->method('findOneByTypeAndFilename')
            ->with(ReferenceFile::TYPE_LXC, 'ubuntu')
            ->willReturn($reference);
        $workerFileRepository = $this->createMock(WorkerFileRepository::class);
        $workerFileRepository->method('findByReference')
            ->with($reference)
            ->willReturn([$workerFile]);
        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $isoRepository = $this->createMock(IsoRepository::class);

        $manager = $this->createManager(
            $entityManager,
            $referenceFileRepository,
            $workerFileRepository,
            $configWorkerRepository,
            $operatingSystemRepository,
            $isoRepository
        );

        $result = $manager->markError(null, null, ReferenceFile::TYPE_LXC, 'ubuntu', null, 'copy failed');

        $this->assertSame($reference, $result);
        $this->assertSame(WorkerFile::STATUS_ERROR, $workerFile->getStatus());
        $this->assertSame('copy failed', $workerFile->getLastError());
        $this->assertNotNull($workerFile->getLastVerifiedAt());
    }

    public function testIsCopyStaleUsesStartTimestamp(): void
    {
        $reference = new ReferenceFile(ReferenceFile::TYPE_IMAGE, 'image.qcow2', 'rev-1');
        $worker = $this->createWorker('10.0.0.1');
        $workerFile = $this->createWorkerFile($reference, $worker, WorkerFile::STATUS_COPYING);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $manager = $this->createManager(
            $entityManager,
            $this->createMock(ReferenceFileRepository::class),
            $this->createMock(WorkerFileRepository::class),
            $this->createMock(ConfigWorkerRepository::class),
            $this->createMock(OperatingSystemRepository::class),
            $this->createMock(IsoRepository::class)
        );

        $this->assertTrue($manager->isCopyStale($workerFile));

        $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
        $this->assertFalse($manager->isCopyStale($workerFile));

        $workerFile->setLastVerifiedAt(new \DateTimeImmutable('-601 seconds'));
        $this->assertTrue($manager->isCopyStale($workerFile));

        $workerFile->setStatus(WorkerFile::STATUS_ERROR);
        $this->assertFalse($manager->isCopyStale($workerFile));
    }

    public function testDeletionPropagatedEvenIfFrontFilePurged(): void
    {
        $reference = new ReferenceFile(ReferenceFile::TYPE_ISO, 'debian.iso', 'rev-1');
        $reference->setStatus(ReferenceFile::STATUS_FRONT_PURGED);
        $reference->setFrontPurgedAt(new \DateTimeImmutable('-1 hour'));
        // Pas de fichier front : le staging a déjà été purgé après distribution.
        $this->assertFileDoesNotExist($this->isoDirectory.'/debian.iso');

        $worker1 = $this->createWorker('10.0.0.1');
        $worker2 = $this->createWorker('10.0.0.2');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $referenceFileRepository = $this->createMock(ReferenceFileRepository::class);
        $workerFileRepository = $this->createMock(WorkerFileRepository::class);
        $configWorkerRepository = $this->createMock(ConfigWorkerRepository::class);
        $operatingSystemRepository = $this->createMock(OperatingSystemRepository::class);
        $isoRepository = $this->createMock(IsoRepository::class);

        $referenceFileRepository->method('findOneByTypeAndFilename')->with(ReferenceFile::TYPE_ISO, 'debian.iso')->willReturn($reference);
        $configWorkerRepository->method('findAll')->willReturn([$worker1, $worker2]);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->exactly(2))
            ->method('dispatch')
            ->willReturnCallback(function (InstanceActionMessage $message, array $stamps) {
                $this->assertSame(InstanceActionMessage::ACTION_DELETEISO, $message->getAction());
                $this->assertCount(1, $stamps);
                $this->assertInstanceOf(AmqpStamp::class, $stamps[0]);

                return new \Symfony\Component\Messenger\Envelope($message, $stamps);
            });

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn(null);

        $manager = new ReferenceFileManager(
            $entityManager,
            $referenceFileRepository,
            $workerFileRepository,
            $configWorkerRepository,
            $operatingSystemRepository,
            $isoRepository,
            $bus,
            new NullLogger(),
            $security,
            $this->createMock(ClientInterface::class),
            $this->imageDirectory,
            $this->isoDirectory
        );

        $manager->registerDeletion(ReferenceFile::TYPE_ISO, 'debian.iso');

        $this->assertSame(ReferenceFile::STATUS_DELETED, $reference->getStatus());
    }
}
