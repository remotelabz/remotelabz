<?php

namespace App\Service;

use App\Entity\ConfigWorker;
use App\Entity\ReferenceFile;
use App\Entity\WorkerFile;
use App\Repository\ConfigWorkerRepository;
use App\Repository\IsoRepository;
use App\Repository\OperatingSystemRepository;
use App\Repository\ReferenceFileRepository;
use App\Repository\WorkerFileRepository;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;
use Remotelabz\Message\Message\InstanceActionMessage;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Security;

/**
 * Catalogue et distribution des fichiers de référence (images QEMU, ISO, templates LXC).
 *
 * Le front n'est qu'une zone de staging : il distribue les nouveaux fichiers aux
 * workers disponibles, suit les acquittements dans worker_file, puis ne purge le
 * fichier local qu'après confirmation d'au moins une copie et lorsque tous les
 * workers ciblés par la distribution initiale ont confirmé.
 */
class ReferenceFileManager
{
    public const ALLOWED_TYPES = [
        ReferenceFile::TYPE_IMAGE,
        ReferenceFile::TYPE_ISO,
        ReferenceFile::TYPE_LXC,
    ];

    private EntityManagerInterface $entityManager;
    private ReferenceFileRepository $referenceFileRepository;
    private WorkerFileRepository $workerFileRepository;
    private ConfigWorkerRepository $configWorkerRepository;
    private OperatingSystemRepository $operatingSystemRepository;
    private IsoRepository $isoRepository;
    private MessageBusInterface $bus;
    private LoggerInterface $logger;
    private Security $security;
    private ClientInterface $httpClient;
    private string $imageDirectory;
    private string $isoDirectory;
    private int $workerPort;
    private int $workerHttpTimeout;

    public function __construct(
        EntityManagerInterface $entityManager,
        ReferenceFileRepository $referenceFileRepository,
        WorkerFileRepository $workerFileRepository,
        ConfigWorkerRepository $configWorkerRepository,
        OperatingSystemRepository $operatingSystemRepository,
        IsoRepository $isoRepository,
        MessageBusInterface $bus,
        LoggerInterface $logger,
        Security $security,
        ClientInterface $httpClient,
        string $imageDirectory,
        string $isoDirectory,
        int $workerPort = 8081,
        int $workerHttpTimeout = 5
    ) {
        $this->entityManager = $entityManager;
        $this->referenceFileRepository = $referenceFileRepository;
        $this->workerFileRepository = $workerFileRepository;
        $this->configWorkerRepository = $configWorkerRepository;
        $this->operatingSystemRepository = $operatingSystemRepository;
        $this->isoRepository = $isoRepository;
        $this->bus = $bus;
        $this->logger = $logger;
        $this->security = $security;
        $this->httpClient = $httpClient;
        $this->imageDirectory = rtrim($imageDirectory, '/');
        $this->isoDirectory = rtrim($isoDirectory, '/');
        $this->workerPort = $workerPort;
        $this->workerHttpTimeout = $workerHttpTimeout;
    }

    public static function isValidFilename(string $filename): bool
    {
        if ('' === $filename || strlen($filename) > 255) {
            return false;
        }

        if (basename($filename) !== $filename) {
            return false;
        }

        if (str_contains($filename, '..')) {
            return false;
        }

        if (str_starts_with($filename, '.')) {
            return false;
        }

        return 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $filename);
    }

    public function assertValidFilename(string $filename): void
    {
        if (!self::isValidFilename($filename)) {
            throw new \InvalidArgumentException(sprintf('Invalid reference filename "%s".', $filename));
        }
    }

    public function getStagingPath(string $type, string $filename): ?string
    {
        $this->assertValidFilename($filename);

        switch ($type) {
            case ReferenceFile::TYPE_IMAGE:
                return $this->imageDirectory.'/'.$filename;
            case ReferenceFile::TYPE_ISO:
                return $this->isoDirectory.'/'.$filename;
            default:
                return null;
        }
    }

    public function getStagingDirectory(string $type): ?string
    {
        switch ($type) {
            case ReferenceFile::TYPE_IMAGE:
                return $this->imageDirectory;
            case ReferenceFile::TYPE_ISO:
                return $this->isoDirectory;
            default:
                return null;
        }
    }

    public function getCurrentUserId(): ?string
    {
        $user = $this->security->getUser();
        if (null === $user) {
            return null;
        }

        if (method_exists($user, 'getId')) {
            return (string) $user->getId();
        }

        return null;
    }

    /**
     * Enregistre (ou remplace) un fichier uploadé dans la zone de staging front.
     */
    public function registerUploadedFile(string $type, string $filename, ?string $sha256 = null): ReferenceFile
    {
        $this->assertValidFilename($filename);

        if (!in_array($type, [ReferenceFile::TYPE_IMAGE, ReferenceFile::TYPE_ISO], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported uploaded file type "%s".', $type));
        }

        $stagingPath = $this->getStagingPath($type, $filename);
        $size = (is_string($stagingPath) && is_file($stagingPath)) ? filesize($stagingPath) : null;
        if (false === $size) {
            $size = null;
        }

        $reference = $this->referenceFileRepository->findOneByTypeAndFilename($type, $filename);
        if (null === $reference) {
            $reference = new ReferenceFile($type, $filename, $this->generateRevision());
            $this->entityManager->persist($reference);
        } else {
            $reference->setRevision($this->generateRevision());
            $reference->setFrontPurgedAt(null);
            $reference->setStatus(ReferenceFile::STATUS_STAGED);
            // Une révision change : les copies précédentes ne sont plus valides.
            foreach ($reference->getWorkerFiles() as $workerFile) {
                $workerFile->setStatus(WorkerFile::STATUS_PENDING);
                $workerFile->setSource(null);
                $workerFile->setLastError(null);
            }
        }

        $reference->setOrigin(ReferenceFile::ORIGIN_UPLOAD_FRONT);
        $reference->setSourceWorkerIp(null);
        $reference->setSizeBytes($size);
        if (null !== $sha256 && '' !== $sha256) {
            $reference->setSha256($sha256);
        }
        $reference->touchUpdatedAt();
        $this->entityManager->flush();

        $this->logger->info('[ReferenceFileManager:registerUploadedFile]::Reference file registered', [
            'reference_id' => $reference->getId(),
            'type' => $type,
            'filename' => $filename,
            'revision' => $reference->getRevision(),
            'size' => $size,
        ]);

        return $reference;
    }

    /**
     * Ensures that an entity-backed file is represented in the sync catalogue.
     * This is used by the admin inventory page when a file has not yet been
     * reconciled by the nightly service.
     */
    public function ensureCatalogReference(string $type, string $filename): ReferenceFile
    {
        $this->assertValidFilename($filename);
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported file type "%s".', $type));
        }

        $reference = $this->referenceFileRepository->findOneByTypeAndFilename($type, $filename);
        if (null !== $reference) {
            return $reference;
        }

        $reference = new ReferenceFile($type, $filename, $this->generateRevision());
        $stagingPath = $this->getStagingPath($type, $filename);
        if (null !== $stagingPath && is_file($stagingPath)) {
            $reference->setOrigin(ReferenceFile::ORIGIN_UPLOAD_FRONT);
            $reference->setSizeBytes(filesize($stagingPath) ?: null);
            $reference->setStatus(ReferenceFile::STATUS_STAGED);
        } else {
            $reference->setOrigin(ReferenceFile::TYPE_LXC === $type
                ? ReferenceFile::ORIGIN_LXC_BASE
                : ReferenceFile::ORIGIN_WORKER_EXPORT);
            $reference->setFrontPurgedAt(new \DateTimeImmutable());
            $reference->setStatus(ReferenceFile::STATUS_MISSING);
        }

        $this->entityManager->persist($reference);
        $this->entityManager->flush();

        return $reference;
    }

    /**
     * Distribue un fichier depuis le front vers les workers disponibles et joignables.
     *
     * @return int nombre de workers ciblés
     */
    public function dispatchInitialDistribution(ReferenceFile $reference, ?string $userId = null): int
    {
        $workers = $this->configWorkerRepository->findAll();
        $targets = [];

        foreach ($workers as $worker) {
            if (!$worker->getAvailable()) {
                continue;
            }
            if (!$this->isWorkerReachable($worker)) {
                $this->logger->info('[ReferenceFileManager:dispatchInitialDistribution]::Worker unavailable, skipped', [
                    'worker' => $worker->getIPv4(),
                    'reference_id' => $reference->getId(),
                ]);
                continue;
            }
            $targets[] = $worker;
        }

        if (empty($targets)) {
            $reference->setStatus(ReferenceFile::STATUS_STAGED);
            $reference->touchUpdatedAt();
            $this->entityManager->flush();
            $this->logger->warning('[ReferenceFileManager:dispatchInitialDistribution]::No reachable worker, file kept on front', [
                'reference_id' => $reference->getId(),
                'filename' => $reference->getFilename(),
            ]);

            return 0;
        }

        $dispatched = 0;
        foreach ($targets as $worker) {
            $workerFile = $this->ensureWorkerFile($reference, $worker, 'front');
            $workerFile->setStatus(WorkerFile::STATUS_COPYING);
            $workerFile->setSource('front');
            $workerFile->setLastError(null);
            $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
            $workerFile->incrementAttempts();
            $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTING);
            $this->entityManager->persist($workerFile);
        }
        $reference->touchUpdatedAt();
        $this->entityManager->flush();

        foreach ($targets as $worker) {
            try {
                $this->dispatchCopyFromFront($reference, $worker, $userId);
                ++$dispatched;
            } catch (\Throwable $e) {
                $workerFile = $this->workerFileRepository->findOneByReferenceAndWorker($reference, $worker);
                if (null !== $workerFile) {
                    $workerFile->setStatus(WorkerFile::STATUS_ERROR);
                    $workerFile->setLastError('dispatch failed: '.$e->getMessage());
                }
                $this->logger->error('[ReferenceFileManager:dispatchInitialDistribution]::Dispatch failed', [
                    'reference_id' => $reference->getId(),
                    'worker' => $worker->getIPv4(),
                    'error' => $e->getMessage(),
                ]);
                $this->entityManager->flush();
            }
        }

        return $dispatched;
    }

    /**
     * Dispatch ponctuel front -> worker (fallback utilisé par la synchro nocturne).
     */
    public function dispatchFrontCopy(ReferenceFile $reference, ConfigWorker $worker, ?string $userId = null): WorkerFile
    {
        $workerFile = $this->ensureWorkerFile($reference, $worker, 'front');
        $workerFile->setStatus(WorkerFile::STATUS_COPYING);
        $workerFile->setSource('front');
        $workerFile->setLastError(null);
        $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
        $workerFile->incrementAttempts();
        $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTING);
        $reference->touchUpdatedAt();
        $this->entityManager->persist($workerFile);
        $this->entityManager->flush();

        $this->dispatchCopyFromFront($reference, $worker, $userId);

        return $workerFile;
    }

    /**
     * Dispatch d'une copie worker -> worker (utilisé uniquement par la synchro nocturne).
     */
    public function dispatchWorkerCopy(ReferenceFile $reference, ConfigWorker $source, ConfigWorker $target, ?string $userId = null): WorkerFile
    {
        $workerFile = $this->ensureWorkerFile($reference, $target, 'worker:'.$source->getIPv4());
        $workerFile->setStatus(WorkerFile::STATUS_COPYING);
        $workerFile->setSource('worker:'.$source->getIPv4());
        $workerFile->setLastError(null);
        $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
        $workerFile->incrementAttempts();
        $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTING);
        $reference->touchUpdatedAt();
        $this->entityManager->persist($workerFile);
        $this->entityManager->flush();

        $hypervisor = $this->hypervisorForType($reference->getFileType());
        $content = [
            'Worker_Dest_IP' => $target->getIPv4(),
            'os_imagename' => $reference->getFilename(),
            'hypervisor' => $hypervisor,
            'file_type' => $reference->getFileType(),
            'filename' => $reference->getFilename(),
            'reference_id' => $reference->getId(),
            'revision' => $reference->getRevision(),
        ];
        $resolvedUserId = $userId ?? $this->getCurrentUserId();
        if (null !== $resolvedUserId && '' !== $resolvedUserId) {
            $content['user_id'] = $resolvedUserId;
        }
        if (null !== $reference->getSizeBytes()) {
            $content['expected_size'] = $reference->getSizeBytes();
        }
        if (null !== $reference->getSha256()) {
            $content['sha256'] = $reference->getSha256();
        }

        $this->logger->info('[ReferenceFileManager:dispatchWorkerCopy]::Dispatch worker copy', [
            'reference_id' => $reference->getId(),
            'filename' => $reference->getFilename(),
            'source' => $source->getIPv4(),
            'target' => $target->getIPv4(),
            'type' => $reference->getFileType(),
        ]);

        $this->bus->dispatch(
            new InstanceActionMessage(json_encode($content), '', InstanceActionMessage::ACTION_COPY2WORKER_DEV),
            [new AmqpStamp($source->getIPv4(), AMQP_NOPARAM, [])]
        );

        return $workerFile;
    }

    public function ensureWorkerFile(ReferenceFile $reference, ConfigWorker $worker, ?string $source = null): WorkerFile
    {
        $workerFile = $this->workerFileRepository->findOneByReferenceAndWorker($reference, $worker);
        if (null === $workerFile) {
            $workerFile = new WorkerFile();
            $workerFile->setReferenceFile($reference);
            $workerFile->setWorker($worker);
            $workerFile->setStatus(WorkerFile::STATUS_PENDING);
            $workerFile->setSource($source);
            $reference->addWorkerFile($workerFile);
            $this->entityManager->persist($workerFile);
        } elseif (null !== $source && null === $workerFile->getSource()) {
            $workerFile->setSource($source);
        }

        return $workerFile;
    }

    /**
     * Prépare un worker redevenu disponible pour la synchro nocturne :
     * s'assure qu'une ligne worker_file existe pour chaque référence active et
     * la repasse en pending (l'état réel sera recalculé par l'inventaire /os
     * du job nocturne). Ne déclenche AUCUNE copie immédiate.
     *
     * @return int nombre de lignes worker_file réinitialisées
     */
    public function prepareWorkerForNightlySync(ConfigWorker $worker): int
    {
        $references = $this->referenceFileRepository->findActive();
        $reset = 0;
        foreach ($references as $reference) {
            $workerFile = $this->ensureWorkerFile($reference, $worker);
            // Le worker a été réactivé : on ne peut pas affirmer que le
            // fichier est présent ; le job nocturne vérifiera via /os.
            if (WorkerFile::STATUS_PENDING !== $workerFile->getStatus()) {
                $workerFile->setStatus(WorkerFile::STATUS_PENDING);
                $workerFile->setLastError(null);
            }
            ++$reset;
            $this->entityManager->persist($workerFile);
        }
        $this->entityManager->flush();

        $this->logger->info('[ReferenceFileManager:prepareWorkerForNightlySync]::Worker prepared for nightly sync', [
            'worker' => $worker->getIPv4(),
            'references' => $reset,
        ]);

        return $reset;
    }

    public function findWorkerByIp(?string $ip): ?ConfigWorker
    {
        if (null === $ip || '' === trim($ip)) {
            return null;
        }

        return $this->configWorkerRepository->findOneBy(['IPv4' => trim($ip)]);
    }

    public function resolveReference(?int $referenceId, ?string $revision, ?string $fileType, ?string $filename): ?ReferenceFile
    {
        $reference = null;
        if (null !== $referenceId) {
            $reference = $this->referenceFileRepository->find($referenceId);
        }
        if (null === $reference && null !== $filename && '' !== $filename) {
            if (null !== $fileType && '' !== $fileType) {
                $reference = $this->referenceFileRepository->findOneByTypeAndFilename($fileType, $filename);
            }
            if (null === $reference) {
                $reference = $this->referenceFileRepository->findOneByFilename($filename);
            }
        }

        if (null === $reference) {
            return null;
        }

        if (null !== $revision && '' !== $revision && $reference->getRevision() !== $revision) {
            $this->logger->info('[ReferenceFileManager]::Ignoring stale acknowledgement (revision mismatch)', [
                'reference_id' => $reference->getId(),
                'filename' => $reference->getFilename(),
                'expected_revision' => $reference->getRevision(),
                'received_revision' => $revision,
            ]);

            return null;
        }

        return $reference;
    }

    /**
     * Marque une copie confirmée par un worker et tente la purge du staging front.
     */
    public function markCopied(
        ?int $referenceId,
        ?string $revision,
        ?string $fileType,
        ?string $filename,
        ?string $workerIp,
        ?int $size = null,
        ?string $sha256 = null,
        ?string $source = null
    ): ?ReferenceFile {
        $reference = $this->resolveReference($referenceId, $revision, $fileType, $filename);
        if (null === $reference || ReferenceFile::STATUS_DELETED === $reference->getStatus()) {
            return null;
        }

        $worker = $this->findWorkerByIp($workerIp);
        if (null === $worker) {
            $this->logger->warning('[ReferenceFileManager:markCopied]::Unknown worker', [
                'worker_ip' => $workerIp,
                'filename' => $filename,
            ]);

            return null;
        }

        $workerFile = $this->ensureWorkerFile($reference, $worker, $source);
        $workerFile->setStatus(WorkerFile::STATUS_COPIED);
        if (null !== $source && null === $workerFile->getSource()) {
            $workerFile->setSource($source);
        }
        $workerFile->setObservedSize($size);
        if (null !== $sha256 && '' !== $sha256) {
            $workerFile->setObservedSha256($sha256);
        }
        $workerFile->setLastError(null);
        $workerFile->setCopiedAt(new \DateTimeImmutable());
        $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
        $reference->touchUpdatedAt();
        $this->entityManager->persist($workerFile);

        $this->refreshReferenceStatus($reference);
        $this->entityManager->flush();

        $this->tryPurgeFrontFile($reference);

        return $reference;
    }

    public function markError(
        ?int $referenceId,
        ?string $revision,
        ?string $fileType,
        ?string $filename,
        ?string $workerIp,
        ?string $error = null,
        ?string $source = null
    ): ?ReferenceFile {
        $reference = $this->resolveReference($referenceId, $revision, $fileType, $filename);
        if (null === $reference) {
            return null;
        }

        $worker = $this->findWorkerByIp($workerIp);
        $workerFile = null;
        if (null !== $worker) {
            $workerFile = $this->workerFileRepository->findOneByReferenceAndWorker($reference, $worker);
        } else {
            // Certains acquittements worker anciens ou incomplets n'incluent
            // pas l'IP cible. Si une seule copie est en cours pour cette
            // référence, on peut tout de même la passer en erreur afin que
            // l'interface ne reste pas bloquée sur « Copy in progress ».
            $copyingFiles = array_values(array_filter(
                $this->workerFileRepository->findByReference($reference),
                fn (WorkerFile $candidate) => WorkerFile::STATUS_COPYING === $candidate->getStatus()
            ));
            if (1 === count($copyingFiles)) {
                $workerFile = $copyingFiles[0];
                $worker = $workerFile->getWorker();
            }
        }

        if (null === $worker && null === $workerFile) {
            $this->logger->warning('[ReferenceFileManager:markError]::Unknown worker', [
                'worker_ip' => $workerIp,
                'filename' => $filename,
            ]);

            return null;
        }

        $wasCopying = null !== $workerFile && WorkerFile::STATUS_COPYING === $workerFile->getStatus();
        if (null === $workerFile) {
            $workerFile = $this->ensureWorkerFile($reference, $worker, $source);
        }
        $workerFile->setStatus(WorkerFile::STATUS_ERROR);
        if (null !== $source && null === $workerFile->getSource()) {
            $workerFile->setSource($source);
        }
        if (!$wasCopying) {
            $workerFile->incrementAttempts();
        }
        $workerFile->setLastError($error ?: 'unknown error');
        $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
        $reference->touchUpdatedAt();
        $this->entityManager->persist($workerFile);
        $this->refreshReferenceStatus($reference);
        $this->entityManager->flush();

        return $reference;
    }

    /**
     * Indique si une copie encore marquée « copying » doit être considérée
     * comme bloquée (aucune date de départ ou délai dépassé). Utilisé par la
     * page d'administration lors du rafraîchissement de l'inventaire.
     */
    public function isCopyStale(WorkerFile $workerFile, int $staleAfterSeconds = 600): bool
    {
        if (WorkerFile::STATUS_COPYING !== $workerFile->getStatus()) {
            return false;
        }

        $startedAt = $workerFile->getLastVerifiedAt();
        if (null === $startedAt) {
            return true;
        }

        return $startedAt->getTimestamp() < time() - max(0, $staleAfterSeconds);
    }

    public function markDeleted(
        ?int $referenceId,
        ?string $revision,
        ?string $fileType,
        ?string $filename,
        ?string $workerIp
    ): ?ReferenceFile {
        $reference = $this->resolveReference($referenceId, $revision, $fileType, $filename);
        if (null === $reference) {
            return null;
        }

        $worker = $this->findWorkerByIp($workerIp);
        if (null === $worker) {
            return null;
        }

        $workerFile = $this->workerFileRepository->findOneByReferenceAndWorker($reference, $worker);
        if (null !== $workerFile) {
            $workerFile->setStatus(WorkerFile::STATUS_DELETED);
            $workerFile->setLastError(null);
            $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
            $this->entityManager->persist($workerFile);
        }

        $reference->touchUpdatedAt();
        $this->entityManager->flush();

        return $reference;
    }

    /**
     * Passes à copied le worker_file si présent dans l'inventaire worker.
     */
    public function markPresentInInventory(ReferenceFile $reference, ConfigWorker $worker, ?int $size = null, ?string $source = null): WorkerFile
    {
        $workerFile = $this->ensureWorkerFile($reference, $worker, $source);
        $workerFile->setStatus(WorkerFile::STATUS_COPIED);
        $workerFile->setObservedSize($size);
        $workerFile->setLastError(null);
        if (null === $workerFile->getCopiedAt()) {
            $workerFile->setCopiedAt(new \DateTimeImmutable());
        }
        $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
        $this->entityManager->persist($workerFile);
        $this->refreshReferenceStatus($reference);

        return $workerFile;
    }

    public function tryPurgeFrontFile(ReferenceFile $reference): bool
    {
        if (!in_array($reference->getFileType(), [ReferenceFile::TYPE_IMAGE, ReferenceFile::TYPE_ISO], true)) {
            return false;
        }

        if (ReferenceFile::STATUS_DELETED === $reference->getStatus() || !$reference->isActive()) {
            return false;
        }

        if (null !== $reference->getFrontPurgedAt()) {
            return false;
        }

        // La révision doit toujours correspondre au contenu courant du catalogue.
        $current = $this->referenceFileRepository->find($reference->getId());
        if (null === $current || $current->getRevision() !== $reference->getRevision()) {
            $this->logger->info('[ReferenceFileManager:tryPurgeFrontFile]::Stale revision, purge refused', [
                'reference_id' => $reference->getId(),
                'filename' => $reference->getFilename(),
            ]);

            return false;
        }

        if (!$this->entityStillReferencesFilename($reference)) {
            $this->logger->info('[ReferenceFileManager:tryPurgeFrontFile]::Entity no longer references file, purge refused', [
                'reference_id' => $reference->getId(),
                'type' => $reference->getFileType(),
                'filename' => $reference->getFilename(),
            ]);

            return false;
        }

        $workerFiles = $this->workerFileRepository->findByReference($reference);
        $copied = array_filter($workerFiles, fn (WorkerFile $wf) => WorkerFile::STATUS_COPIED === $wf->getStatus());
        if (empty($copied)) {
            $this->logger->info('[ReferenceFileManager:tryPurgeFrontFile]::Purge refused: no confirmed worker copy', [
                'reference_id' => $reference->getId(),
                'filename' => $reference->getFilename(),
            ]);

            return false;
        }

        // Les workers ciblés lors de la distribution initiale (source front) doivent
        // tous avoir confirmé. À défaut de source explicite (legacy), tous les suivis
        // sont considérés comme ciblés.
        $initialTargets = array_filter($workerFiles, fn (WorkerFile $wf) => 'front' === $wf->getSource());
        if (empty($initialTargets)) {
            $initialTargets = $workerFiles;
        }
        foreach ($initialTargets as $workerFile) {
            if (WorkerFile::STATUS_COPIED !== $workerFile->getStatus()) {
                $this->logger->info('[ReferenceFileManager:tryPurgeFrontFile]::Purge refused: targeted worker not terminal', [
                    'reference_id' => $reference->getId(),
                    'filename' => $reference->getFilename(),
                    'worker_id' => $workerFile->getWorker()?->getId(),
                    'status' => $workerFile->getStatus(),
                ]);

                return false;
            }
        }

        $stagingPath = $this->getStagingPath($reference->getFileType(), $reference->getFilename());
        if (null === $stagingPath) {
            return false;
        }

        if (is_file($stagingPath)) {
            if (!@unlink($stagingPath)) {
                $this->logger->error('[ReferenceFileManager:tryPurgeFrontFile]::Unable to unlink front staging file', [
                    'path' => $stagingPath,
                    'reference_id' => $reference->getId(),
                ]);

                return false;
            }
            $this->logger->info('[ReferenceFileManager:tryPurgeFrontFile]::Front staging file purged', [
                'path' => $stagingPath,
                'reference_id' => $reference->getId(),
                'filename' => $reference->getFilename(),
            ]);
        }

        $reference->setFrontPurgedAt(new \DateTimeImmutable());
        $reference->setStatus(ReferenceFile::STATUS_FRONT_PURGED);
        $reference->touchUpdatedAt();
        $this->entityManager->persist($reference);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Propage la suppression d'un fichier de référence à tous les workers, même si
     * le staging front a déjà été purgé.
     */
    public function registerDeletion(string $type, string $filename, ?string $hypervisor = null): void
    {
        $this->assertValidFilename($filename);

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported file type "%s".', $type));
        }

        $reference = $this->referenceFileRepository->findOneByTypeAndFilename($type, $filename);
        if (null === $reference) {
            $reference = new ReferenceFile($type, $filename, $this->generateRevision());
            $reference->setOrigin(ReferenceFile::TYPE_LXC === $type ? ReferenceFile::ORIGIN_LXC_BASE : ReferenceFile::ORIGIN_WORKER_EXPORT);
            $this->entityManager->persist($reference);
        }

        $reference->setStatus(ReferenceFile::STATUS_DELETED);
        if (null === $reference->getFrontPurgedAt()) {
            $reference->setFrontPurgedAt(new \DateTimeImmutable());
        }
        $reference->touchUpdatedAt();

        $stagingPath = $this->getStagingPath($type, $filename);
        if (null !== $stagingPath && is_file($stagingPath)) {
            @unlink($stagingPath);
            $this->logger->info('[ReferenceFileManager:registerDeletion]::Removed front staging file', [
                'path' => $stagingPath,
                'reference_id' => $reference->getId(),
            ]);
        }

        $this->entityManager->flush();

        $userId = $this->getCurrentUserId();
        $workers = $this->configWorkerRepository->findAll();
        foreach ($workers as $worker) {
            $content = [
                'os_imagename' => $filename,
                'filename' => $filename,
                'file_type' => $type,
                'Worker_Dest_IP' => $worker->getIPv4(),
                'user_id' => $userId ?? $reference->getSourceWorkerIp(),
                'reference_id' => $reference->getId(),
                'revision' => $reference->getRevision(),
            ];
            if (ReferenceFile::TYPE_ISO === $type) {
                $content['iso_filename'] = $filename;
                $action = InstanceActionMessage::ACTION_DELETEISO;
            } else {
                $content['hypervisor'] = $hypervisor ?: (ReferenceFile::TYPE_LXC === $type ? 'lxc' : 'qemu');
                $action = InstanceActionMessage::ACTION_DELETEOS;
            }

            $this->logger->info('[ReferenceFileManager:registerDeletion]::Dispatch deletion to worker', [
                'reference_id' => $reference->getId(),
                'worker' => $worker->getIPv4(),
                'type' => $type,
                'filename' => $filename,
            ]);

            $this->bus->dispatch(
                new InstanceActionMessage(json_encode($content), '', $action),
                [new AmqpStamp($worker->getIPv4(), AMQP_NOPARAM, [])]
            );
        }
    }

    /**
     * Enregistre un template LXC de base dans le catalogue (aucun fichier front).
     */
    public function registerLxcTemplate(string $filename): ?ReferenceFile
    {
        if (!self::isValidFilename($filename)) {
            $this->logger->warning('[ReferenceFileManager:registerLxcTemplate]::Invalid LXC template name', [
                'filename' => $filename,
            ]);

            return null;
        }

        $reference = $this->referenceFileRepository->findOneByTypeAndFilename(ReferenceFile::TYPE_LXC, $filename);
        if (null === $reference) {
            $reference = new ReferenceFile(ReferenceFile::TYPE_LXC, $filename, $this->generateRevision());
            $reference->setOrigin(ReferenceFile::ORIGIN_LXC_BASE);
            $reference->setStatus(ReferenceFile::STATUS_STAGED);
            $this->entityManager->persist($reference);
            $this->entityManager->flush();
            $this->logger->info('[ReferenceFileManager:registerLxcTemplate]::LXC template registered', [
                'reference_id' => $reference->getId(),
                'filename' => $filename,
            ]);
        }

        return $reference;
    }

    /**
     * Propage un renommage de référence (ISO) à tous les workers et met à jour le catalogue.
     */
    public function registerRename(string $type, string $oldFilename, string $newFilename, ?string $hypervisor = null): void
    {
        $this->assertValidFilename($oldFilename);
        $this->assertValidFilename($newFilename);

        if ($oldFilename === $newFilename) {
            return;
        }

        if (!in_array($type, [ReferenceFile::TYPE_IMAGE, ReferenceFile::TYPE_ISO], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported file type "%s".', $type));
        }

        $oldStagingPath = $this->getStagingPath($type, $oldFilename);
        $newStagingPath = $this->getStagingPath($type, $newFilename);
        $hasStagingFile = null !== $oldStagingPath && is_file($oldStagingPath);
        if ($hasStagingFile && null !== $newStagingPath && $oldStagingPath !== $newStagingPath) {
            if (!@rename($oldStagingPath, $newStagingPath)) {
                throw new \RuntimeException(sprintf('Unable to rename staging file "%s" to "%s".', $oldStagingPath, $newStagingPath));
            }
        }

        $reference = $this->referenceFileRepository->findOneByTypeAndFilename($type, $oldFilename);
        if (null === $reference) {
            $reference = new ReferenceFile($type, $newFilename, $this->generateRevision());
            $reference->setOrigin(ReferenceFile::ORIGIN_UPLOAD_FRONT);
            $this->entityManager->persist($reference);
        } else {
            $existingNew = $this->referenceFileRepository->findOneByTypeAndFilename($type, $newFilename);
            if (null !== $existingNew && $existingNew->getId() !== $reference->getId()) {
                $existingNew->setStatus(ReferenceFile::STATUS_DELETED);
                $existingNew->setFrontPurgedAt(new \DateTimeImmutable());
                $existingNew->touchUpdatedAt();
            }
            $reference->setFilename($newFilename);
            $reference->setRevision($this->generateRevision());
        }

        if ($hasStagingFile) {
            $reference->setFrontPurgedAt(null);
            $reference->setStatus(ReferenceFile::STATUS_STAGED);
            $size = is_string($newStagingPath) && is_file($newStagingPath) ? @filesize($newStagingPath) : false;
            if (false !== $size) {
                $reference->setSizeBytes((int) $size);
            }
            foreach ($reference->getWorkerFiles() as $workerFile) {
                $workerFile->setStatus(WorkerFile::STATUS_PENDING);
                $workerFile->setSource(null);
                $workerFile->setLastError(null);
            }
        } else {
            if (null === $reference->getFrontPurgedAt()) {
                $reference->setFrontPurgedAt(new \DateTimeImmutable());
            }
            $reference->setStatus(ReferenceFile::STATUS_FRONT_PURGED);
        }
        $reference->touchUpdatedAt();
        $this->entityManager->flush();

        $action = ReferenceFile::TYPE_ISO === $type
            ? InstanceActionMessage::ACTION_RENAMEISO
            : InstanceActionMessage::ACTION_RENAMEOS;

        foreach ($this->configWorkerRepository->findAll() as $worker) {
            $content = [
                'old_name' => $oldFilename,
                'new_name' => $newFilename,
                'file_type' => $type,
                'Worker_Dest_IP' => $worker->getIPv4(),
                'reference_id' => $reference->getId(),
                'revision' => $reference->getRevision(),
                'user_id' => $this->getCurrentUserId(),
                'worker_ip' => $worker->getIPv4(),
            ];
            if (ReferenceFile::TYPE_IMAGE === $type) {
                $content['hypervisor'] = $hypervisor ?: 'qemu';
            }

            $this->bus->dispatch(
                new InstanceActionMessage(json_encode($content), '', $action),
                [new AmqpStamp($worker->getIPv4(), AMQP_NOPARAM, [])]
            );
        }

        if ($hasStagingFile) {
            // Le nouveau nom n'existe pas encore sur les workers : on le
            // distribue depuis le staging front comme un nouvel upload.
            $this->dispatchInitialDistribution($reference, $this->getCurrentUserId());
        }
    }

    /**
     * Enregistre l'OS exporté par un worker (aucun fichier front). Sa
     * réplication vers les autres workers est différée au service nocturne.
     */
    public function registerWorkerExport(string $type, string $filename, ?string $sourceWorkerIp): ?ReferenceFile
    {
        if (!self::isValidFilename($filename)) {
            $this->logger->warning('[ReferenceFileManager:registerWorkerExport]::Invalid filename', [
                'filename' => $filename,
            ]);

            return null;
        }

        if (!in_array($type, [ReferenceFile::TYPE_IMAGE, ReferenceFile::TYPE_LXC, ReferenceFile::TYPE_ISO], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported file type "%s".', $type));
        }

        $reference = $this->referenceFileRepository->findOneByTypeAndFilename($type, $filename);
        if (null === $reference) {
            $reference = new ReferenceFile($type, $filename, $this->generateRevision());
            $this->entityManager->persist($reference);
        } else {
            $reference->setRevision($this->generateRevision());
        }

        $reference->setOrigin(ReferenceFile::ORIGIN_WORKER_EXPORT);
        $reference->setSourceWorkerIp($sourceWorkerIp);
        $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTED);
        // Le fichier n'a jamais été stocké sur le front.
        $reference->setFrontPurgedAt($reference->getFrontPurgedAt() ?? new \DateTimeImmutable());
        $reference->touchUpdatedAt();

        if (null !== $sourceWorkerIp && '' !== $sourceWorkerIp) {
            $worker = $this->findWorkerByIp($sourceWorkerIp);
            if (null !== $worker) {
                $workerFile = $this->ensureWorkerFile($reference, $worker, 'worker:'.$sourceWorkerIp);
                $workerFile->setStatus(WorkerFile::STATUS_COPIED);
                $workerFile->setSource('worker:'.$sourceWorkerIp);
                $workerFile->setCopiedAt(new \DateTimeImmutable());
                $workerFile->setLastVerifiedAt(new \DateTimeImmutable());
                $workerFile->setLastError(null);
                $this->entityManager->persist($workerFile);
            }
        }

        $this->entityManager->flush();

        $this->logger->info('[ReferenceFileManager:registerWorkerExport]::Exported OS registered for nightly sync', [
            'reference_id' => $reference->getId(),
            'type' => $type,
            'filename' => $filename,
            'source_worker' => $sourceWorkerIp,
        ]);

        return $reference;
    }

    /**
     * Supprime les uploads en staging non référencés et plus vieux que le TTL.
     *
     * @return int nombre de fichiers supprimés
     */
    public function deleteOrphanUploads(int $ttlSeconds = 86400): int
    {
        $protected = [];
        foreach ($this->operatingSystemRepository->findAll() as $os) {
            $filename = $os->getImageFilename();
            if (is_string($filename) && '' !== $filename) {
                $protected[$filename] = true;
            }
        }
        foreach ($this->isoRepository->findAll() as $iso) {
            $filename = $iso->getFilename();
            if (is_string($filename) && '' !== $filename) {
                $protected[$filename] = true;
            }
        }
        foreach ($this->referenceFileRepository->findActive() as $reference) {
            $protected[$reference->getFilename()] = true;
        }
        // Les fichiers explicitement suivis mais pas encore purgés ne doivent
        // pas être considérés comme orphelins.
        foreach ($this->referenceFileRepository->findAll() as $reference) {
            if (null === $reference->getFrontPurgedAt() && ReferenceFile::STATUS_DELETED !== $reference->getStatus()) {
                $protected[$reference->getFilename()] = true;
            }
        }

        $deleted = 0;
        $freedBytes = 0;
        $threshold = time() - max(0, $ttlSeconds);

        foreach ([$this->imageDirectory, $this->isoDirectory] as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            $entries = @scandir($directory);
            if (false === $entries) {
                continue;
            }
            foreach ($entries as $entry) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                if (isset($protected[$entry])) {
                    continue;
                }
                $path = $directory.'/'.$entry;
                if (!is_file($path)) {
                    continue;
                }
                $mtime = @filemtime($path);
                if (false === $mtime || $mtime > $threshold) {
                    continue;
                }
                $size = @filesize($path);
                if (@unlink($path)) {
                    ++$deleted;
                    $freedBytes += false === $size ? 0 : $size;
                    $this->logger->info('[ReferenceFileManager:deleteOrphanUploads]::Deleted orphan staging file', [
                        'path' => $path,
                        'size' => $size,
                    ]);
                }
            }
        }

        if ($deleted > 0) {
            $this->logger->info('[ReferenceFileManager:deleteOrphanUploads]::Orphan cleanup done', [
                'deleted' => $deleted,
                'freed_bytes' => $freedBytes,
            ]);
        }

        return $deleted;
    }

    public function isWorkerReachable(ConfigWorker $worker): bool
    {
        $ip = $worker->getIPv4();
        if (null === $ip || '' === $ip) {
            return false;
        }

        try {
            $response = $this->httpClient->get(sprintf('http://%s:%d/os', $ip, $this->workerPort), [
                'timeout' => $this->workerHttpTimeout,
                'connect_timeout' => min(3, $this->workerHttpTimeout),
                'http_errors' => false,
            ]);

            return $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        } catch (\Throwable $e) {
            $this->logger->debug('[ReferenceFileManager:isWorkerReachable]::Worker unreachable', [
                'worker' => $ip,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function entityStillReferencesFilename(ReferenceFile $reference): bool
    {
        $filename = $reference->getFilename();
        if (ReferenceFile::TYPE_IMAGE === $reference->getFileType()) {
            return null !== $this->operatingSystemRepository->findOneBy(['imageFilename' => $filename]);
        }
        if (ReferenceFile::TYPE_ISO === $reference->getFileType()) {
            return null !== $this->isoRepository->findOneBy(['filename' => $filename]);
        }

        return false;
    }

    private function refreshReferenceStatus(ReferenceFile $reference): void
    {
        if (ReferenceFile::STATUS_DELETED === $reference->getStatus()) {
            return;
        }
        if (null !== $reference->getFrontPurgedAt()) {
            $reference->setStatus(ReferenceFile::STATUS_FRONT_PURGED);
            $reference->touchUpdatedAt();

            return;
        }

        $workerFiles = $reference->getWorkerFiles();
        $hasCopied = false;
        $hasNonTerminal = false;
        $hasError = false;
        foreach ($workerFiles as $workerFile) {
            if (WorkerFile::STATUS_COPIED === $workerFile->getStatus()) {
                $hasCopied = true;
            } elseif (in_array($workerFile->getStatus(), [WorkerFile::STATUS_PENDING, WorkerFile::STATUS_COPYING], true)) {
                $hasNonTerminal = true;
            } elseif (WorkerFile::STATUS_ERROR === $workerFile->getStatus()) {
                $hasError = true;
            }
        }

        if ($hasCopied && !$hasNonTerminal && !$hasError) {
            $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTED);
        } elseif ($hasCopied || $hasNonTerminal || $hasError) {
            $reference->setStatus(ReferenceFile::STATUS_DISTRIBUTING);
        } else {
            $reference->setStatus(ReferenceFile::STATUS_STAGED);
        }
        $reference->touchUpdatedAt();
    }

    private function dispatchCopyFromFront(ReferenceFile $reference, ConfigWorker $worker, ?string $userId): void
    {
        $content = [
            'filename' => $reference->getFilename(),
            'file_type' => $reference->getFileType(),
            'worker_ip' => $worker->getIPv4(),
            'user_id' => $userId ?? $this->getCurrentUserId(),
            'reference_id' => $reference->getId(),
            'revision' => $reference->getRevision(),
        ];
        if (null !== $reference->getSizeBytes()) {
            $content['expected_size'] = $reference->getSizeBytes();
        }
        if (null !== $reference->getSha256()) {
            $content['sha256'] = $reference->getSha256();
        }

        $this->logger->info('[ReferenceFileManager:dispatchCopyFromFront]::Dispatch front copy', [
            'reference_id' => $reference->getId(),
            'filename' => $reference->getFilename(),
            'type' => $reference->getFileType(),
            'worker' => $worker->getIPv4(),
        ]);

        $this->bus->dispatch(
            new InstanceActionMessage(json_encode($content), '', InstanceActionMessage::ACTION_COPYFROMFRONT),
            [new AmqpStamp($worker->getIPv4(), AMQP_NOPARAM, [])]
        );
    }

    private function hypervisorForType(string $type): string
    {
        switch ($type) {
            case ReferenceFile::TYPE_ISO:
                return 'iso';
            case ReferenceFile::TYPE_LXC:
                return 'lxc';
            case ReferenceFile::TYPE_IMAGE:
            default:
                return 'qemu';
        }
    }

    private function generateRevision(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
