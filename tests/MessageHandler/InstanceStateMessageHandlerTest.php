<?php

namespace App\Tests\MessageHandler;

use App\MessageHandler\InstanceStateMessageHandler;
use App\Repository\DeviceInstanceRepository;
use App\Repository\DeviceRepository;
use App\Repository\LabInstanceRepository;
use App\Repository\OperatingSystemRepository;
use App\Repository\UserRepository;
use App\Service\Instance\DeviceErrorMailService;
use App\Service\Instance\DeviceInfoCache;
use App\Service\Instance\InstanceManager;
use App\Service\NotificationService;
use App\Service\ReferenceFileManager;
use App\Service\SharedLabSecurityManager;
use App\Service\Worker\LabPlacementCache;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Remotelabz\Message\Message\InstanceActionMessage;
use Remotelabz\Message\Message\InstanceStateMessage;

/**
 * Tests de non-régression du handler sur les acquittements de fichiers de
 * référence, avec options partielles (absence de revision, de filename, etc.).
 */
class InstanceStateMessageHandlerTest extends TestCase
{
    private EntityManagerInterface $entityManager;
    private DeviceInstanceRepository $deviceInstanceRepository;
    private LabInstanceRepository $labInstanceRepository;
    private NotificationService $notificationService;
    private ReferenceFileManager $referenceFileManager;
    private UserRepository $userRepository;

    private function createHandler(): InstanceStateMessageHandler
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $connection = $this->createMock(Connection::class);
        $connection->method('isConnected')->willReturn(false);
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->method('getConnection')->willReturn($connection);

        $this->deviceInstanceRepository = $this->createMock(DeviceInstanceRepository::class);
        $this->deviceInstanceRepository->method('findOneBy')->willReturn(null);
        $this->labInstanceRepository = $this->createMock(LabInstanceRepository::class);
        $this->labInstanceRepository->method('findOneBy')->willReturn(null);

        $this->notificationService = $this->createMock(NotificationService::class);
        $this->referenceFileManager = $this->createMock(ReferenceFileManager::class);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->userRepository->method('findByRole')->willReturn([]);

        return new InstanceStateMessageHandler(
            $this->deviceInstanceRepository,
            $this->labInstanceRepository,
            $this->createMock(OperatingSystemRepository::class),
            $this->entityManager,
            $this->createMock(InstanceManager::class),
            new NullLogger(),
            $this->createMock(DeviceRepository::class),
            sys_get_temp_dir(),
            $this->notificationService,
            $this->createMock(ManagerRegistry::class),
            $this->userRepository,
            $this->createMock(LabPlacementCache::class),
            $this->createSharedLabSecurityManager(),
            $this->createMock(DeviceInfoCache::class),
            $this->createMock(DeviceErrorMailService::class),
            $this->referenceFileManager
        );
    }

    /**
     * SharedLabSecurityManager est final : on l'instancie réellement avec des
     * dépendances mockées (inutilisée par ces tests de fichiers).
     */
    private function createSharedLabSecurityManager(): SharedLabSecurityManager
    {
        return new SharedLabSecurityManager(
            $this->createMock(\App\Repository\LabShareRepository::class),
            $this->createMock(LabInstanceRepository::class),
            $this->createMock(\App\Repository\ConfigWorkerRepository::class),
            $this->createMock(\Symfony\Component\Messenger\MessageBusInterface::class),
            new NullLogger()
        );
    }

    public function testFileCopiedNotifiesUserWhenUserIdPresent(): void
    {
        $handler = $this->createHandler();

        $this->referenceFileManager->expects($this->once())
            ->method('markCopied')
            ->with(3, 'rev-1', 'image', 'image.qcow2', '10.0.0.1', 1024, null, 'front');
        $this->notificationService->expects($this->once())
            ->method('success');

        $message = new InstanceStateMessage(
            InstanceStateMessage::TYPE_DEVICE,
            'uuid-123',
            InstanceStateMessage::STATE_FILE_COPIED,
            [
                'reference_id' => 3,
                'revision' => 'rev-1',
                'file_type' => 'image',
                'filename' => 'image.qcow2',
                'worker_ip' => '10.0.0.1',
                'user_id' => '7',
                'size' => 1024,
            ]
        );

        $handler($message);
    }

    public function testFileCopiedWithoutUserIdDoesNotNotify(): void
    {
        $handler = $this->createHandler();

        $this->referenceFileManager->expects($this->once())
            ->method('markCopied')
            ->with(3, null, 'image', 'image.qcow2', '10.0.0.1', null, null, 'front');
        // Copie automatique (pas d'user_id) : pas de notification utilisateur.
        $this->notificationService->expects($this->never())->method('success');

        $message = new InstanceStateMessage(
            InstanceStateMessage::TYPE_DEVICE,
            'uuid-123',
            InstanceStateMessage::STATE_FILE_COPIED,
            [
                'reference_id' => 3,
                'file_type' => 'image',
                'filename' => 'image.qcow2',
                'worker_ip' => '10.0.0.1',
            ]
        );

        $handler($message);
    }

    public function testOsCopiedWorkerToWorkerOnlyUpdatesCatalog(): void
    {
        $handler = $this->createHandler();

        $this->referenceFileManager->expects($this->once())
            ->method('markCopied')
            ->with(4, 'rev-2', 'image', 'image.qcow2', '10.0.0.2', null, null, null);
        $this->notificationService->expects($this->never())->method('success');

        $message = new InstanceStateMessage(
            InstanceStateMessage::TYPE_DEVICE,
            'uuid-456',
            InstanceStateMessage::STATE_OS_COPIED,
            [
                'reference_id' => 4,
                'revision' => 'rev-2',
                'file_type' => 'image',
                'filename' => 'image.qcow2',
                'worker_dest_ip' => '10.0.0.2',
            ]
        );

        $handler($message);
    }

    public function testIsoCopiedWithPartialOptionsFallsBackToUuid(): void
    {
        $handler = $this->createHandler();

        // Options partielles : sans filename/os_imagename, le uuid est utilisé.
        $this->referenceFileManager->expects($this->once())
            ->method('markCopied')
            ->with(null, null, null, 'uuid-789', null, null, null, null);

        $message = new InstanceStateMessage(
            InstanceStateMessage::TYPE_DEVICE,
            'uuid-789',
            InstanceStateMessage::STATE_ISO_COPIED,
            null
        );

        $handler($message);
    }

    public function testErrorCopyFromFrontWithPartialOptionsMarksError(): void
    {
        $handler = $this->createHandler();

        $this->referenceFileManager->expects($this->once())
            ->method('markError')
            ->with(null, null, null, 'uuid-101', '10.0.0.1', null, 'front');

        // Pas d'utilisateur concerné (copie automatique) : pas de notification
        // générique avec une liste d'utilisateurs vide (qui déclenchait le
        // warning NotificationService), et la recherche d'administrateurs
        // (userRepository) ne trouve personne ici.
        $this->notificationService->expects($this->never())->method('error');

        $message = new InstanceStateMessage(
            InstanceStateMessage::TYPE_DEVICE,
            'uuid-101',
            InstanceStateMessage::STATE_ERROR,
            [
                'state' => InstanceActionMessage::ACTION_COPYFROMFRONT,
                'worker_ip' => '10.0.0.1',
            ]
        );

        $handler($message);
    }

    public function testErrorCopy2WorkerDevWithPartialOptionsMarksError(): void
    {
        $handler = $this->createHandler();

        $this->referenceFileManager->expects($this->once())
            ->method('markError')
            ->with(9, 'rev-9', 'iso', 'debian.iso', '10.0.0.3', 'rsync failed', null);

        // Erreur de copie de fichier sans user_id : pas de notification
        // générique avec une liste vide (warning NotificationService).
        $this->notificationService->expects($this->never())->method('error');

        $message = new InstanceStateMessage(
            InstanceStateMessage::TYPE_DEVICE,
            'uuid-202',
            InstanceStateMessage::STATE_ERROR,
            [
                'state' => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                'reference_id' => 9,
                'revision' => 'rev-9',
                'file_type' => 'iso',
                'filename' => 'debian.iso',
                'worker_dest_ip' => '10.0.0.3',
                'error' => 'rsync failed',
            ]
        );

        $handler($message);
    }

    public function testErrorCopy2WorkerDevNotifiesInitiatingUserDirectly(): void
    {
        $handler = $this->createHandler();

        $this->referenceFileManager->expects($this->once())
            ->method('markError')
            ->with(9, 'rev-9', 'lxc', 'ubuntu', '10.0.0.3', 'not enough free space', null);

        $this->notificationService->expects($this->once())
            ->method('error')
            ->with(
                ['42'],
                'Error when try to copy uuid-204 image to worker 10.0.0.3',
                'uuid-204'
            );

        $message = new InstanceStateMessage(
            InstanceStateMessage::TYPE_DEVICE,
            'uuid-204',
            InstanceStateMessage::STATE_ERROR,
            [
                'state' => InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                'reference_id' => 9,
                'revision' => 'rev-9',
                'file_type' => 'lxc',
                'filename' => 'ubuntu',
                'worker_dest_ip' => '10.0.0.3',
                'user_id' => '42',
                'error' => 'not enough free space',
            ]
        );

        $handler($message);
    }

    public function testOsDeletedWithPartialOptionsMarksDeleted(): void
    {
        $handler = $this->createHandler();

        // Options partielles : fallbacks sur l'uuid et le type image.
        $this->referenceFileManager->expects($this->once())
            ->method('markDeleted')
            ->with(null, null, 'image', 'uuid-303', null);
        $this->notificationService->expects($this->once())->method('success');

        $message = new InstanceStateMessage(
            InstanceStateMessage::TYPE_DEVICE,
            'uuid-303',
            InstanceStateMessage::STATE_OS_DELETED,
            null
        );

        $handler($message);
    }
}
