<?php

namespace App\MessageHandler;

use Psr\Log\LoggerInterface;
use Remotelabz\Message\Message\InstanceStateMessage;
use Remotelabz\Message\Message\InstanceActionMessage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use App\Repository\LabInstanceRepository;
use App\Repository\DeviceInstanceRepository;
use App\Entity\DeviceInstance;
use App\Repository\DeviceRepository;
use App\Repository\UserRepository;
use App\Repository\OperatingSystemRepository;
use App\Service\Instance\InstanceManager;
use App\Service\Instance\DeviceInfoCache;
use App\Service\Instance\DeviceErrorMailService;
use App\Service\ReferenceFileManager;
use App\Service\SharedLabSecurityManager;
use App\Service\Worker\LabPlacementCache;
use App\Controller\OperatingSystemController;
//To redirect to a route
//use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use App\Service\NotificationService;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class InstanceStateMessageHandler
{
    private DeviceInstanceRepository $deviceInstanceRepository;
    private EntityManagerInterface $entityManager;
    private LoggerInterface $logger;
    private LabInstanceRepository $labInstanceRepository;
    private OperatingSystemRepository $operatingSystemRepository;
    private InstanceManager $instanceManager;
    private DeviceRepository $deviceRepository;
    private string $rootDirectory;
    private NotificationService $notificationService;
    private ManagerRegistry $managerRegistry;
    private UserRepository $userRepository;
    private LabPlacementCache $placementCache;
    private SharedLabSecurityManager $securityManager;
    private DeviceInfoCache $deviceInfoCache;
    private DeviceErrorMailService $deviceErrorMailService;
    private ReferenceFileManager $referenceFileManager;

    public function __construct(
        DeviceInstanceRepository $deviceInstanceRepository,
        LabInstanceRepository $labInstanceRepository,
        OperatingSystemRepository $operatingSystemRepository,
        EntityManagerInterface $entityManager,
        InstanceManager $instanceManager,
        LoggerInterface $logger,
        DeviceRepository $deviceRepository,
        string $rootDirectory,
        NotificationService $notificationService,
        ManagerRegistry $managerRegistry,
        UserRepository $userRepository,
        LabPlacementCache $placementCache,
        SharedLabSecurityManager $securityManager,
        DeviceInfoCache $deviceInfoCache,
        DeviceErrorMailService $deviceErrorMailService,
        ReferenceFileManager $referenceFileManager
    ) {
        $this->deviceInstanceRepository = $deviceInstanceRepository;
        $this->labInstanceRepository = $labInstanceRepository;
        $this->operatingSystemRepository=$operatingSystemRepository;
        $this->instanceManager = $instanceManager;
        $this->entityManager = $entityManager;
        $this->logger = $logger;
        $this->rootDirectory = $rootDirectory;
        $this->deviceRepository = $deviceRepository;
        $this->notificationService = $notificationService;
        $this->managerRegistry = $managerRegistry;
        $this->userRepository = $userRepository;
        $this->placementCache = $placementCache;
        $this->securityManager = $securityManager;
        $this->deviceInfoCache = $deviceInfoCache;
        $this->deviceErrorMailService = $deviceErrorMailService;
        $this->referenceFileManager = $referenceFileManager;
    }

    /**
     * Get user IDs from instance (returns array for group instances, single element array for user instances)
     * 
     * For user instances: returns [userId]
     * For group instances: returns [ownerId, admin1Id, admin2Id, ...]
     */
    private function getUserIdFromInstance($instance): array
    {
        $this->logger->debug('[InstanceStateMessageHandler:getUserIdFromInstance]::Try to determine the user(s) of instance '.$instance->getUuid());

        if (!$instance) {
            return [];
        }

        try {
            $userIds = [];

            // Hidden device: only the lab author is notified. The other lab
            // users must not even know that the device exists.
            if ($instance instanceof DeviceInstance && $this->isHiddenDeviceInstance($instance)) {
                $author = $instance->getLabInstance()?->getLab()?->getAuthor();
                if ($author) {
                    $this->logger->debug('[InstanceStateMessageHandler:getUserIdFromInstance]::Instance '.$instance->getUuid().' belongs to a hidden device; notifying only the lab author '.$author->getId());
                    return [(string) $author->getId()];
                }
                return [];
            }

            // Check if instance is owned by a group
            if (method_exists($instance, 'getGroup')) {
                $group = $instance->getGroup();
                if (!is_null($group)) {
                    $this->logger->debug('[InstanceStateMessageHandler:getUserIdFromInstance]::Instance '.$instance->getUuid().' is owned by group '.$group->getId());
                    
                    // Get the group owner
                    $owner = $group->getOwner();
                    if ($owner) {
                        $userIds[] = (string) $owner->getId();
                        $this->logger->debug('[InstanceStateMessageHandler:getUserIdFromInstance]::Added owner user ID: '.$owner->getId());
                    }
                    
                    // Get all group admins
                    $admins = $group->getAdmins();
                    foreach ($admins as $adminGroupUser) {
                        $admin = $adminGroupUser->getUser();
                        $adminId = (string) $admin->getId();
                        // Avoid duplicates (in case owner is also admin)
                        if (!in_array($adminId, $userIds)) {
                            $userIds[] = $adminId;
                            $this->logger->debug('[InstanceStateMessageHandler:getUserIdFromInstance]::Added admin user ID: '.$adminId);
                        }
                    }
                    
                    if (!empty($userIds)) {
                        $this->logger->debug('[InstanceStateMessageHandler:getUserIdFromInstance]::Found '.count($userIds).' users for group instance: '.implode(', ', $userIds));
                        return $userIds;
                    }
                }
            }
            
            // Check if instance has a direct user (non-group instance)
            if (method_exists($instance, 'getUser')) {
                $user = $instance->getUser();
                if (!is_null($user)) {
                    $userId = (string) $user->getId();
                    $this->logger->debug('[InstanceStateMessageHandler:getUserIdFromInstance]::User of instance '.$instance->getUuid().' found. User Id : '.$userId);
                    return [$userId];
                }
            }
            
            // Check if it's a DeviceInstance that belongs to a LabInstance
            /*if (method_exists($instance, 'getDeviceInstance')) {
                $deviceInstance = $instance->getDeviceInstance();
                if ($deviceInstance) {
                    // Recursively call this method for the lab instance
                    return $this->getUserIdFromInstance($deviceInstance);
                }
            }*/
            
        } catch (\Exception $e) {
            $this->logger->warning('Could not determine user ID(s) from instance: ' . $e->getMessage());
        }

        return [];
    }

    /**
     * A DeviceInstance is "hidden" when it runs a hidden device.
     */
    private function isHiddenDeviceInstance(DeviceInstance $deviceInstance): bool
    {
        $device = $deviceInstance->getDevice();

        return null !== $device && $device->getHidden();
    }


    public function __invoke(InstanceStateMessage $message)
    {
        $uuid=null;
        $lab = null;
        $device = null;
        $instance = null;
        $userIds = [];

        // Ajout pour éviter le message SQLSTATE[HY000]: General error: 2006 MySQL server has gone away
        if (!$this->entityManager->isOpen()) {
            $this->entityManager = $this->managerRegistry->resetManager();
            $this->logger->warning("Entity Manager is closed. Reset manager registry");
        }
        $connection = $this->entityManager->getConnection();

        if ($connection->isConnected()) {
            $connection->close();
        } 
        //////       
            $connected_user_id=$this->userRepository->findByRole("%ROLE_SUPER_ADMINISTRATOR%");
            /*if (!empty($connected_user_id)) {
                foreach($connected_user_id as $user)
                    $this->logger->debug("[InstanceStateMessageHandler:__invoke]::SuperAdmin ".$user->getId());
            }
            else {
                $this->logger->debug("[InstanceStateMessageHandler:__invoke]::Aucun SuperAdmin");
            }*/
        try {      
            $this->logger->info("Received InstanceState message :", [
                'uuid' => $message->getUuid(),
                'type' => $message->getType(),
                'state_message' => $message->getState()
                ]);
            $options=$message->getOptions();

            // Problem with instance because when it's an error during exporting, the uuid is a compose value and not only the uuid of the instance.
            // So if it's an error, in all case, we have to return, from the worker
            // the uuid in the first place of the first string.
            if (!is_null($message)) {
                $this->logger->debug("[InstanceStateMessageHandler:__invoke]::Message is not null; uuid:".$message->getUuid());
                $uuid=$message->getUuid();
            }
            //else 
            // $this->logger->debug("[InstanceStateMessageHandler:__invoke]::Message is null:");

            // Becarefull : in case of ACTION_COPY2WORKER_DEV, the instance has no uuid
            
            if ($message->getType() === InstanceStateMessage::TYPE_LAB)
                $instance = $this->labInstanceRepository->findOneBy(['uuid' => $uuid]);
            else if ($message->getType() === InstanceStateMessage::TYPE_DEVICE)
                $instance = $this->deviceInstanceRepository->findOneBy(['uuid' => $uuid]);

            if (!is_null($instance)) {
                $userIds = $this->getUserIdFromInstance($instance);
                $this->logger->debug("[InstanceStateMessageHandler:__invoke]::User id of the instance is ",$userIds);
            }

            // L'IP mise en cache n'est plus fiable des que l'instance n'est plus
            // en marche : on l'oublie (arret, suppression, erreur, redemarrage).
            if ($instance instanceof DeviceInstance
                && in_array($message->getState(), [
                    InstanceStateMessage::STATE_STOPPED,
                    InstanceStateMessage::STATE_DELETED,
                    InstanceStateMessage::STATE_ERROR,
                    InstanceStateMessage::STATE_STARTING,
                    InstanceStateMessage::STATE_STOPPING,
                    InstanceStateMessage::STATE_RESET,
                    InstanceStateMessage::STATE_RESETTING,
                ], true)
            ) {
                $this->deviceInfoCache->forget($instance->getUuid());
            }

            // The lab instance reached its final state on the worker: stop reserving
            // its memory in the placement cache.
            if (!is_null($instance)
                && $message->getType() === InstanceStateMessage::TYPE_LAB
                && in_array($message->getState(), [
                    InstanceStateMessage::STATE_CREATED,
                    InstanceStateMessage::STATE_DELETED,
                    InstanceStateMessage::STATE_ERROR,
                ], true)
            ) {
                $this->placementCache->remove($instance->getUuid());
            }
            if (!is_null($options)) {
                $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Options received :', $options);
                if (key_exists('user_id',$options))
                    $userIds=array($options['user_id']);
            }

            // The options may carry an explicit user_id: re-apply the hidden
            // device rule so it cannot bypass the restriction above.
            if (!is_null($instance) && $instance instanceof DeviceInstance && $this->isHiddenDeviceInstance($instance)) {
                $userIds = $this->getUserIdFromInstance($instance);
            }

            // if an error happened, set device instance in its previous state
            if ($message->getState() === InstanceStateMessage::STATE_ERROR) {
                $this->logger->debug("[InstanceStateMessageHandler:__invoke]::Error state received from instance uuid ". $message->getUuid());
                

                $errorActionState = $options['state'] ?? null;
                $isFileCopyError = in_array($errorActionState, [
                    InstanceActionMessage::ACTION_COPY2WORKER_DEV,
                    InstanceActionMessage::ACTION_COPYFROMFRONT,
                ], true);

                // Add user notification (works without session!). Les erreurs
                // de copie de fichier n'ont pas d'instance associée : elles
                // sont notifiées plus bas par notifyFileCopyError() (utilisateur
                // initiateur ou repli administrateurs), ce qui évite l'appel
                // générique avec une liste d'utilisateurs vide.
                if (!$isFileCopyError) {
                    $errorMessage = 'An error occurred with instance ' . $uuid;
                    if (isset($options['error_message'])) {
                        $errorMessage .= ': ' . $options['error_message'];
                    }
                    $this->notificationService->error($userIds, $errorMessage, $uuid, $options ?? []);
                }

                // Alert the platform contact address (CONTACT_MAIL) when a
                // device instance fails on its worker.
                if ($message->getType() === InstanceStateMessage::TYPE_DEVICE && $instance instanceof DeviceInstance) {
                    $this->deviceErrorMailService->sendDeviceErrorNotification($instance, $options ?? []);
                }

                if (!is_null($options) && !empty($options)) {
                    $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Show options of error message received : ', $options);
                    $actionState = $options['state'] ?? null;

                    if ( $actionState === InstanceActionMessage::ACTION_RENAMEOS ) {
                        $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Cancel renameOS');
                        $this->notificationService->warning(
                            $userIds,
                            'Failed to rename operating system. Changes have been reverted.',
                            $uuid
                        );
                        if (!empty($options['old_name']) && !empty($options['new_name'])) {
                            $this->cancel_renameos($message->getUuid(),$options['old_name'],$options['new_name']);
                        }
                    }
                    if ( $actionState === InstanceActionMessage::ACTION_EXPORT_DEV ) {
                        $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Cancel exported');
                         $this->notificationService->error(
                            $userIds,
                            'Export failed. The operation has been cancelled.',
                            $uuid
                        );

                        $new_device_exported = !empty($options['newDevice_id'])
                            ? $this->deviceRepository->findOneBy(['id' => $options['newDevice_id']])
                            : null;
                        if (!is_null($new_device_exported)) {
                            try {
                                $labs = $new_device_exported->getLabs();
                                if (count($labs) > 0){
                                    $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Device exists in labs '.$new_device_exported->getName());
                                    for ($i = 0; $i < count($labs); $i++) {
                                        $lab = $labs[$i];
                                        $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Cancel exported from lab: '.$lab->getName());
                                        $devices= $lab->getDevices();
                                        $this->logger->debug('[InstanceStateMessageHandler:__invoke]::'.count($devices) .' devices found in the lab');
                                        for ($j = 0; $j < count($devices); $j++) {
                                            $device = $devices[$j];
                                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Cancel exported device in labs; Delete device: '.$device->getName());
                                            $os=$device->getOperatingSystem();
                                            $this->entityManager->remove($device);
                                            if ($os && $os->getName() != "Natif" && $os->getName() != "Service" ) {
                                                $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Cancel exported OS in labs; Delete OS: '.$os->getImageFilename());
                                                $this->entityManager->remove($os);
                                            }
                                        }
                                        $this->entityManager->remove($lab);
                                    }
                                }
                                else {
                                    $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Device doesn\'t exist in labs');
                                    $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Cancel exported device; Delete device: '.$new_device_exported->getName());
                                    $this->entityManager->remove($new_device_exported);
                                    $new_os_exported = $new_device_exported->getOperatingSystem();
                                    if ($new_os_exported && $new_os_exported->getName() != "Natif" && $new_os_exported->getName() != "Service" ) {
                                        $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Cancel exported device; Delete OS: '.$new_os_exported->getImageFilename());
                                        $this->entityManager->remove($new_os_exported);
                                    }
                                }
                                $this->entityManager->flush();
                            } catch (\Exception $e) {
                                $this->logger->error('[InstanceStateMessageHandler:__invoke]::Error while removing devices and OS during export cancel: '.$e->getMessage());
                                $this->notificationService->error(
                                    $userIds,
                                    'Error cleaning up after failed export: ' . $e->getMessage(),
                                    $uuid
                                );
                            }
                        }
                    }
                    if ( $actionState === InstanceActionMessage::ACTION_COPY2WORKER_DEV ) {
                        // Échec d'une copie worker -> worker (synchro nocturne).
                        $this->referenceFileManager->markError(
                            isset($options['reference_id']) ? (int) $options['reference_id'] : null,
                            $options['revision'] ?? null,
                            $options['file_type'] ?? null,
                            $options['filename'] ?? $message->getUuid(),
                            $options['worker_dest_ip'] ?? null,
                            $options['error'] ?? $options['error_message'] ?? null
                        );
                        $errorMessage='Error when try to copy '.$message->getUuid().' image to worker '.($options['worker_dest_ip'] ?? 'unknown');
                        $this->logger->debug('[InstanceStateMessageHandler:__invoke]::'.$errorMessage);
                        $this->notifyFileCopyError($userIds, $errorMessage, $uuid, $options);
                    }
                    if ( $actionState === InstanceActionMessage::ACTION_COPYFROMFRONT ) {
                        // Échec d'une copie front -> worker.
                        $this->referenceFileManager->markError(
                            isset($options['reference_id']) ? (int) $options['reference_id'] : null,
                            $options['revision'] ?? null,
                            $options['file_type'] ?? null,
                            $options['filename'] ?? $message->getUuid(),
                            $options['worker_ip'] ?? null,
                            $options['error'] ?? $options['error_message'] ?? null,
                            'front'
                        );
                        $errorMessage='Error when worker '.($options['worker_ip'] ?? 'unknown').' try to copy '.$message->getUuid();
                        $this->logger->debug('[InstanceStateMessageHandler:__invoke]::'.$errorMessage);
                        $this->notifyFileCopyError($userIds, $errorMessage, $uuid, $options);
                    }
                }
                if (!is_null($instance)) {
                    $this->logger->debug("[InstanceStateMessageHandler:__invoke]::Instance not null and Error received from : ". $message->getUuid() ." message with state ".$message->getState()." and instance state :".$instance->getState());
                    switch ($instance->getState()) {
                        case InstanceStateMessage::STATE_STARTING:
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Instance in error after '.$instance->getState());
                            $instance->setState(InstanceStateMessage::STATE_ERROR);
                            $this->notificationService->warning($userIds, 'Instance failed to start and has been stopped.', $uuid);
                            break;

                        case InstanceStateMessage::STATE_STOPPING:
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Instance in error after  '.$instance->getState());
                            $instance->setState(InstanceStateMessage::STATE_STARTED);
                            $this->notificationService->warning($userIds, 'Instance failed to stop.', $uuid);
                            break;
                        
                        case InstanceStateMessage::STATE_RESETTING:
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Instance in error after  '.$instance->getState());
                            $instance->setState(InstanceStateMessage::STATE_STOPPED);
                            $this->notificationService->warning($userIds, 'Instance failed to reset.', $uuid);
                            break;

                        case InstanceStateMessage::STATE_CREATING:
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Instance in error after  '.$instance->getState());
                            $instance->setState(InstanceStateMessage::STATE_DELETED);
                            $this->notificationService->error($userIds, 'Instance creation failed.', $uuid);
                            break;

                        case InstanceStateMessage::STATE_CREATED:
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Instance in error after  '.$instance->getState());
                            $instance->setState(InstanceStateMessage::STATE_DELETED);
                            break;

                        case InstanceStateMessage::STATE_DELETING:
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Instance in error after  '.$instance->getState());
                            $instance->setState(InstanceStateMessage::STATE_CREATED);
                            $this->notificationService->warning($userIds, 'Instance deletion failed.', $uuid);
                            break;

                        case InstanceStateMessage::STATE_EXPORTING:
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Instance in error after  '.$instance->getState());
                            if ($message->getOptions()['error_code'] === 1) {//Device never started
                                $instance->setState(InstanceStateMessage::STATE_ERROR);
                                $this->notificationService->error($userIds, 'Export failed: Device never started.', $uuid);
                            }
                            else {
                                $instance->setState(InstanceStateMessage::STATE_DELETED);
                                $this->notificationService->error($userIds, 'Export failed.', $uuid);
                            }
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Error received during exporting, message options :',$message->getOptions());
                            break;

                        default:
                            $this->logger->debug('[InstanceStateMessageHandler:__invoke]::Default case; Instance in '.$instance->getState());
                            $instance->setState($message->getState());
                    }
                    $this->entityManager->persist($instance);
                } else {
                    $this->logger->debug("[InstanceStateMessageHandler:__invoke]::Instance null and Error received from : ". $message->getUuid() ." ".$message->getState());
                }
                //$this->logger->debug("[InstanceStateMessageHandler:__invoke]::Test message : ". $message->getUuid() ." ".$message->getState());
            }
            else {
                $this->logger->debug("[InstanceStateMessageHandler:__invoke]::No error received from :". $message->getUuid() .", instance message state:".$message->getState());
                if (!is_null($instance)) {
                    //$this->logger->debug("[InstanceStateMessageHandler:__invoke]::InstanceStateMessageHandler Instance is not null");
                    $instance->setState($message->getState());
                    $this->entityManager->persist($instance);
                    $this->entityManager->flush();
                }

                switch ($message->getState()) {
                    case InstanceStateMessage::STATE_STOPPED:
                        $this->instanceManager->setStopped($instance);
                        $this->notificationService->success($userIds, 'Instance '.$uuid.' stopped successfully.', $uuid);
                    break;
                    
                    case InstanceStateMessage::STATE_STARTED:
                        //$this->logger->debug("[InstanceStateMessageHandler:__invoke]::Options received ",$options);

                        if (!isset($options["state"])) {
                            //$this->logger->debug("[InstanceStateMessageHandler:__invoke]::Not already running");
                            $this->notificationService->success($userIds, 'Instance '.$uuid.' started successfully.', $uuid);
                        }
                    break;

                    case InstanceStateMessage::STATE_EXPORTED:
                        $this->logger->debug("[InstanceStateMessageHandler:__invoke]::Instance state exported received");
                        $this->notificationService->success($userIds, 'Instance exported successfully.', $uuid);

                        $this->instanceManager->delete($instance->getLabInstance());
                        $options_exported=$message->getOptions();

                        // Plus de copie worker -> worker immédiate : l'OS exporté
                        // est enregistré dans le catalogue (origin=worker_export,
                        // source_worker_ip) et sera répliqué par le service de
                        // synchronisation nocturne.
                        $exportedHypervisor = strtolower($options_exported['hypervisor'] ?? '');
                        $exportedFilename = $options_exported['new_os_imagename'] ?? null;
                        if ($exportedFilename) {
                            $exportedType = (strpos($exportedHypervisor, 'lxc') !== false)
                                ? \App\Entity\ReferenceFile::TYPE_LXC
                                : \App\Entity\ReferenceFile::TYPE_IMAGE;
                            $this->referenceFileManager->registerWorkerExport(
                                $exportedType,
                                $exportedFilename,
                                $options_exported['workerIP'] ?? null
                            );
                        }

                    break;

                    case InstanceStateMessage::STATE_OS_DELETED:
                        $options_exported=$message->getOptions();
                        $this->logger->info(($options_exported['hypervisor'] ?? 'unknown')." image ".($options_exported['os_imagename'] ?? $uuid)." is deleted from worker ".($options_exported['workerIP'] ?? 'unknown'));
                        $this->referenceFileManager->markDeleted(
                            isset($options_exported['reference_id']) ? (int) $options_exported['reference_id'] : null,
                            $options_exported['revision'] ?? null,
                            $options_exported['file_type'] ?? \App\Entity\ReferenceFile::TYPE_IMAGE,
                            $options_exported['os_imagename'] ?? $uuid,
                            $options_exported['workerIP'] ?? null
                        );
                        $this->notificationService->success($userIds, 'OS image deleted from worker.', $uuid);
                    break;

                    case InstanceStateMessage::STATE_ISO_DELETED:
                        $options_exported=$message->getOptions();
                        $this->logger->info("ISO image ".($options_exported['iso_filename'] ?? $uuid)." is deleted from worker ".($options_exported['workerIP'] ?? 'unknown'));
                        $this->referenceFileManager->markDeleted(
                            isset($options_exported['reference_id']) ? (int) $options_exported['reference_id'] : null,
                            $options_exported['revision'] ?? null,
                            $options_exported['file_type'] ?? \App\Entity\ReferenceFile::TYPE_ISO,
                            $options_exported['iso_filename'] ?? $uuid,
                            $options_exported['workerIP'] ?? null
                        );
                        $this->notificationService->success($userIds, 'Old ISO image deleted from worker.', $uuid);
                    break;

                    case InstanceStateMessage::STATE_FILE_COPIED:
                        // Acquittement d'une copie front -> worker.
                        $options = $message->getOptions();
                        $this->logger->info(
                            "File copied from front to worker",
                            [
                                'worker_ip' => $options['worker_ip'] ?? 'unknown',
                                'local_path' => $options['local_path'] ?? 'unknown',
                                'user_id' => $options['user_id'] ?? 'unknown',
                            ]
                        );
                        $this->referenceFileManager->markCopied(
                            isset($options['reference_id']) ? (int) $options['reference_id'] : null,
                            $options['revision'] ?? null,
                            $options['file_type'] ?? null,
                            $options['filename'] ?? $uuid,
                            $options['worker_ip'] ?? null,
                            isset($options['size']) ? (int) $options['size'] : null,
                            $options['sha256'] ?? null,
                            'front'
                        );
                        // Notification utilisateur uniquement si la copie a été
                        // initiée par un utilisateur (user_id non nul).
                        if ($options['user_id'] ?? null) {
                            $this->notificationService->success($userIds, 'File copied successfully.', $uuid);
                        }
                    break;

                    case InstanceStateMessage::STATE_OS_COPIED:
                    case InstanceStateMessage::STATE_ISO_COPIED:
                        // Acquittement d'une copie worker -> worker (synchro
                        // nocturne) : mise à jour du catalogue uniquement, pas de
                        // notification utilisateur.
                        $options = $message->getOptions();
                        $this->logger->info(
                            $message->getState() === InstanceStateMessage::STATE_ISO_COPIED
                                ? 'ISO copied worker to worker'
                                : 'OS image copied worker to worker',
                            [
                                'worker_dest_ip' => $options['worker_dest_ip'] ?? 'unknown',
                                'filename' => $options['filename'] ?? $uuid,
                                'file_type' => $options['file_type'] ?? 'unknown',
                            ]
                        );
                        $this->referenceFileManager->markCopied(
                            isset($options['reference_id']) ? (int) $options['reference_id'] : null,
                            $options['revision'] ?? null,
                            $options['file_type'] ?? null,
                            $options['filename'] ?? $options['os_imagename'] ?? $uuid,
                            $options['worker_dest_ip'] ?? null,
                            isset($options['size']) ? (int) $options['size'] : null,
                            $options['sha256'] ?? null
                        );
                    break;

                    case InstanceStateMessage::STATE_DELETED:                
                        // L'instance peut avoir deja ete supprimee de la base
                        // (suppression directe quand aucun worker n'a ete
                        // assigne) : dans ce cas, le message DELETED du worker
                        // n'a plus rien a finaliser.
                        if ($message->getType() === InstanceStateMessage::TYPE_LAB && !is_null($instance)) {
                            $this->logger->debug("[InstanceStateMessageHandler:__invoke]::\"Deleted\" Instance state message is type Lab");
                            $lab=$instance->getLab();
                            $group=$instance->getGroup();
                            
                            $this->entityManager->remove($instance);
                            $this->entityManager->flush();

                            if (!is_null($group)) {
                                $group->removeLabInstance($instance);
                            }

                            try {
                                $this->securityManager->syncLabInstance($instance);
                            } catch (\Throwable $e) {
                                $this->logger->error('[InstanceStateMessageHandler:__invoke]::Could not sync the shared lab topology of lab '.$lab->getName().': '.$e->getMessage());
                            }

                            if (strstr($lab->getName(),"Sandbox_")) {
                                $this->logger->debug("[InstanceStateMessageHandler:__invoke]::\"Deleted\" Instance state message from Sandbox: ".$lab->getName());

                                foreach ($lab->getDevices() as $device) {
                                    
                                    // cascade so, no need to remove network interfaces
                                    /*foreach($device->getNetworkInterfaces() as $net_int) {
                                        $this->entityManager->remove($net_int);
                                    }*/

                                    $this->logger->debug("[InstanceStateMessageHandler:__invoke]::Delete device name: ".$device->getName());
                                    $this->entityManager->remove($device);
                                    //$this->entityManager->persist($device);
                                }
                                if (null !== $lab->getPictures()) {
                                
                                    foreach($lab->getPictures() as $picture) {
                                        $type = explode("image/",$picture->getType())[1];
                                        if(is_file($this->rootDirectory.'/assets/js/components/Editor2/images/pictures/lab'.$lab->getId().'-'.$picture->getName().'.'.$type)) {
                                            unlink($this->rootDirectory.'/assets/js/components/Editor2/images/pictures/lab'.$lab->getId().'-'.$picture->getName().'.'.$type);
                                        }
                                    }
                                }
                                $this->entityManager->remove($lab);
                            }
                            $this->notificationService->success($userIds, 'Lab instance '.$uuid.' deleted successfully.', $uuid);
                        }
                        break;
                        default:
                            // Look for the admin of the system
                            foreach ($connected_user_id as $user_id)
                                $this->notificationService->success($user_id, 'Instance '.$uuid." ".$message->getState().' successfully.',$uuid);
                }
            }
        
            $this->entityManager->flush();
        }
        catch (\Exception $e) {
            $this->logger->error("[InstanceStateMessageHandler:__invoke]::Error while processing message: " . $e->getMessage());
            
            // Try to notify user even if there was an error
            try {
                $userIds = $this->getUserIdFromInstance($instance);
                $this->notificationService->error(
                    $userIds,
                    'An unexpected error occurred: ' . $e->getMessage(),
                    $uuid ?? null
                );
            } catch (\Exception $notifError) {
                $this->logger->error('Failed to create error notification: ' . $notifError->getMessage());
            }
            
            
            if (!is_null($lab))
                $this->logger->error("[InstanceStateMessageHandler:__invoke]::Lab name:" . $lab->getName()." uuid:".$lab->getUuid());
            if (!is_null($device))
                $this->logger->error("[InstanceStateMessageHandler:__invoke]::Device name:" . $device->getName()." uuid:".$device->getUuid());
        }
    }

    /**
     * Notifie un échec de copie de fichier de référence.
     *
     * Si la copie a été initiée par un utilisateur (options.user_id non nul),
     * seul cet utilisateur est notifié. Pour une copie automatique (synchro
     * nocturne, rattrapage), pas de notification utilisateur : journalisation
     * + notification des administrateurs.
     */
    private function notifyFileCopyError(array $userIds, string $errorMessage, ?string $uuid, array $options): void
    {
        $notifiedUsers = array_filter($userIds, fn ($id) => null !== $id && '' !== $id);
        if ($notifiedUsers) {
            $this->notificationService->error($notifiedUsers, $errorMessage, $uuid);

            return;
        }

        $this->logger->warning('[InstanceStateMessageHandler:notifyFileCopyError]::Automatic file copy failed', [
            'error' => $errorMessage,
            'worker_ip' => $options['worker_ip'] ?? $options['worker_dest_ip'] ?? null,
            'filename' => $options['filename'] ?? $uuid,
        ]);

        $adminIds = [];
        foreach ($this->userRepository->findByRole('%ROLE_SUPER_ADMINISTRATOR%') as $admin) {
            $adminIds[] = $admin->getId();
        }
        if ($adminIds) {
            $this->notificationService->error($adminIds, $errorMessage, $uuid);
        }
    }

    public function cancel_renameos($id,$old_name,$new_name){
        $this->logger->debug("[InstanceStageMessageHandler:cancel_renameos]::Cancel rename OS id ".$id. "from name ".$old_name." to name ".$new_name);
        $operatingsystem = $this->operatingSystemRepository->find($id);
        $operatingsystem->setImageFilename($old_name);
        $this->entityManager->persist($operatingsystem);
        $this->entityManager->flush();
    }

}
