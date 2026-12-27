<?php

namespace App\Controller;

use App\Entity\ConfigWorker;
use App\Entity\ReferenceFile;
use App\Entity\WorkerFile;
use App\Repository\ConfigWorkerRepository;
use App\Repository\IsoRepository;
use App\Repository\OperatingSystemRepository;
use App\Repository\ReferenceFileRepository;
use App\Service\ReferenceFileManager;
use App\Service\ReferenceFileSyncManager;
use App\Service\ReferenceFileSyncSchedule;
use App\Service\ReferenceFileSyncState;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/reference-files', name: 'admin_reference_files_')]
#[IsGranted('ROLE_ADMINISTRATOR', message: 'Access denied.')]
class ReferenceFileAdminController extends AbstractController
{
    private const INVENTORY_KEYS = [
        ReferenceFile::TYPE_IMAGE => 'qemu',
        ReferenceFile::TYPE_ISO => 'iso',
        ReferenceFile::TYPE_LXC => 'lxc',
    ];

    public function __construct(
        private ConfigWorkerRepository $configWorkerRepository,
        private OperatingSystemRepository $operatingSystemRepository,
        private IsoRepository $isoRepository,
        private ReferenceFileRepository $referenceFileRepository,
        private ReferenceFileManager $referenceFileManager,
        private ReferenceFileSyncManager $referenceFileSyncManager,
        private ReferenceFileSyncState $referenceFileSyncState,
        private LoggerInterface $logger
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $workers = $this->configWorkerRepository->findAll();
        $inventories = [];
        foreach ($workers as $worker) {
            $inventories[$worker->getId()] = $worker->getAvailable()
                ? $this->referenceFileSyncManager->getWorkerInventory($worker)
                : ['reachable' => false, 'files' => [], 'raw' => null, 'error' => 'Worker disabled'];
        }

        $files = [];
        foreach ($this->operatingSystemRepository->findAll() as $operatingSystem) {
            $hypervisor = strtolower($operatingSystem->getHypervisor()?->getName() ?? '');
            $filename = $operatingSystem->getImageFilename();
            if (
                !in_array($hypervisor, ['qemu', 'lxc'], true)
                || null === $filename
                || '' === $filename
                || null !== $operatingSystem->getImageUrl()
                || ('lxc' === $hypervisor && in_array(strtolower($operatingSystem->getName() ?? ''), ['natif', 'service'], true))
            ) {
                continue;
            }

            $type = 'lxc' === $hypervisor ? ReferenceFile::TYPE_LXC : ReferenceFile::TYPE_IMAGE;
            $files[] = $this->buildFileRow(
                $type,
                $filename,
                $operatingSystem->getName() ?? '',
                $hypervisor,
                'show_operating_system',
                $operatingSystem->getId(),
                $workers,
                $inventories
            );
        }

        foreach ($this->isoRepository->findAll() as $iso) {
            $filename = $iso->getFilename();
            if (null === $filename || '' === $filename || null !== $iso->getFilenameUrl()) {
                continue;
            }

            $files[] = $this->buildFileRow(
                ReferenceFile::TYPE_ISO,
                $filename,
                $iso->getName() ?? '',
                'ISO',
                'app_iso_show',
                $iso->getId(),
                $workers,
                $inventories
            );
        }

        $syncState = $this->referenceFileSyncState->getState();
        $lastAttemptAt = null;
        if (!empty($syncState['last_attempt_at'])) {
            try {
                $lastAttemptAt = ReferenceFileSyncSchedule::ensureUtc(new \DateTimeImmutable((string) $syncState['last_attempt_at']));
            } catch (\Throwable $e) {
                $lastAttemptAt = null;
            }
        }
        $now = ReferenceFileSyncSchedule::now();
        $nextSyncRun = ReferenceFileSyncSchedule::nextActionTime(
            $now,
            $lastAttemptAt,
            $syncState['last_success_date'] ?? null
        );

        return $this->render('reference_file/admin_index.html.twig', [
            'files' => $files,
            'workers' => $workers,
            'checkedAt' => new \DateTimeImmutable(),
            'syncState' => $syncState,
            'syncHistory' => $this->referenceFileSyncState->getHistory(100),
            'syncNextRun' => $nextSyncRun,
            'syncSchedule' => [
                'slots' => array_map(
                    fn (int $hour) => sprintf('%02d:00', $hour),
                    ReferenceFileSyncSchedule::SLOT_HOURS
                ),
                'blocked_start' => sprintf('%02d:00', ReferenceFileSyncSchedule::BLOCKED_START_HOUR),
                'blocked_end' => sprintf('%02d:00', ReferenceFileSyncSchedule::BLOCKED_END_HOUR),
            ],
        ]);
    }

    #[Route('/{referenceId<\d+>}/copy/{workerId<\d+>}', name: 'copy', methods: ['POST'])]
    public function copy(Request $request, int $referenceId, int $workerId): Response
    {
        if (!$this->isCsrfTokenValid(
            'reference_file_copy_'.$referenceId.'_'.$workerId,
            (string) $request->request->get('_token')
        )) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $reference = $this->referenceFileRepository->find($referenceId);
        $target = $this->configWorkerRepository->find($workerId);
        if (null === $reference || !$reference->isActive()) {
            throw $this->createNotFoundException('Reference file not found.');
        }
        if (null === $target || !$target->getAvailable()) {
            $this->addFlash('danger', 'The target worker is not available.');

            return $this->redirectToRoute('admin_reference_files_index');
        }

        $inventories = [];
        foreach ($this->configWorkerRepository->findBy(['available' => true]) as $worker) {
            $inventories[$worker->getId()] = $this->referenceFileSyncManager->getWorkerInventory($worker);
        }

        $targetInventory = $inventories[$target->getId()] ?? null;
        if (null === $targetInventory || !$targetInventory['reachable']) {
            $this->addFlash('danger', sprintf('Worker %s is unreachable; no copy was dispatched.', $target->getIPv4()));

            return $this->redirectToRoute('admin_reference_files_index');
        }
        if ($this->workerHasFile($targetInventory, $reference)) {
            $this->addFlash('info', sprintf('%s is already present on worker %s.', $reference->getFilename(), $target->getIPv4()));

            return $this->redirectToRoute('admin_reference_files_index');
        }

        $targetWorkerFile = $reference->getWorkerFileForWorker($target);
        if (null !== $targetWorkerFile && WorkerFile::STATUS_COPYING === $targetWorkerFile->getStatus()) {
            $this->addFlash('info', sprintf('A copy of %s to worker %s is already in progress.', $reference->getFilename(), $target->getIPv4()));

            return $this->redirectToRoute('admin_reference_files_index');
        }

        $source = null;
        foreach ($this->configWorkerRepository->findBy(['available' => true]) as $worker) {
            if ($worker->getId() === $target->getId()) {
                continue;
            }
            $inventory = $inventories[$worker->getId()] ?? null;
            if (null !== $inventory && $inventory['reachable'] && $this->workerHasFile($inventory, $reference)) {
                $source = $worker;
                break;
            }
        }

        $stagingPath = $this->referenceFileManager->getStagingPath($reference->getFileType(), $reference->getFilename());
        $hasFrontFile = null !== $stagingPath && is_file($stagingPath);
        if (null === $source && !$hasFrontFile) {
            $this->addFlash('danger', sprintf(
                'No available source contains %s. The copy was not started.',
                $reference->getFilename()
            ));

            return $this->redirectToRoute('admin_reference_files_index');
        }

        $sourceLabel = null === $source ? 'front' : 'worker:'.$source->getIPv4();
        try {
            if (null === $source) {
                $this->referenceFileManager->dispatchFrontCopy($reference, $target, $this->referenceFileManager->getCurrentUserId());
            } else {
                $this->referenceFileManager->markPresentInInventory($reference, $source);
                $this->referenceFileManager->dispatchWorkerCopy(
                    $reference,
                    $source,
                    $target,
                    $this->referenceFileManager->getCurrentUserId()
                );
            }
        } catch (\Throwable $exception) {
            $this->referenceFileManager->markError(
                $reference->getId(),
                $reference->getRevision(),
                $reference->getFileType(),
                $reference->getFilename(),
                $target->getIPv4(),
                'Manual copy dispatch failed: '.$exception->getMessage(),
                $sourceLabel
            );
            $this->logger->error('[ReferenceFileAdminController:copy]::Unable to dispatch manual file copy', [
                'reference_id' => $reference->getId(),
                'target_worker' => $target->getIPv4(),
                'source' => $sourceLabel,
                'error' => $exception->getMessage(),
            ]);
            $this->addFlash('danger', sprintf('Copy dispatch failed: %s', $exception->getMessage()));

            return $this->redirectToRoute('admin_reference_files_index');
        }

        $this->addFlash('success', sprintf(
            'Copy of %s from %s to worker %s was queued. The status will update when the worker acknowledges it.',
            $reference->getFilename(),
            null === $source ? 'the front' : $source->getIPv4(),
            $target->getIPv4()
        ));

        return $this->redirectToRoute('admin_reference_files_index');
    }

    /**
     * @param ConfigWorker[] $workers
     * @param array<int, array> $inventories
     *
     * @return array<string, mixed>
     */
    private function buildFileRow(
        string $type,
        string $filename,
        string $name,
        string $platform,
        string $detailRoute,
        ?int $detailId,
        array $workers,
        array $inventories
    ): array {
        $reference = $this->referenceFileManager->ensureCatalogReference($type, $filename);
        $stagingPath = $this->referenceFileManager->getStagingPath($type, $filename);
        $frontPresent = null !== $stagingPath && is_file($stagingPath);
        $workerStates = [];
        $sourceAvailable = $frontPresent;

        foreach ($workers as $worker) {
            $inventory = $inventories[$worker->getId()] ?? null;
            $workerFile = null === $reference ? null : $reference->getWorkerFileForWorker($worker);
            if (!$worker->getAvailable()) {
                $state = 'disabled';
            } elseif (null === $inventory || !$inventory['reachable']) {
                $state = 'unreachable';
            } elseif (!($inventory['files'][$type] ?? false)) {
                $state = 'unknown';
            } elseif ($this->workerHasFile($inventory, $type, $filename)) {
                $state = 'present';
                $sourceAvailable = true;
            } else {
                $state = 'missing';
            }

            // Si l'inventaire live indique toujours le fichier absent alors
            // qu'une copie est restée bloquée en « copying » (acquittement
            // d'erreur perdu ou incomplet), on la passe en erreur pour rendre
            // le bouton « Copy here » de nouveau disponible.
            if (
                'missing' === $state
                && null !== $reference
                && null !== $workerFile
                && WorkerFile::STATUS_COPYING === $workerFile->getStatus()
                && $this->referenceFileManager->isCopyStale($workerFile)
            ) {
                $this->referenceFileManager->markError(
                    $reference->getId(),
                    $reference->getRevision(),
                    $reference->getFileType(),
                    $reference->getFilename(),
                    $worker->getIPv4(),
                    'Copy did not complete: file is still missing on the worker after inventory refresh. You can retry.',
                    $workerFile->getSource()
                );
                $workerFile = $reference->getWorkerFileForWorker($worker);
            }

            $workerStates[] = [
                'worker' => $worker,
                'state' => $state,
                'tracking' => $workerFile,
                'can_copy' => null !== $reference
                    && 'missing' === $state
                    && $sourceAvailable,
            ];
        }

        // A later worker may be the source; calculate copy availability after
        // collecting all live inventory responses.
        foreach ($workerStates as &$workerState) {
            $workerState['can_copy'] = null !== $reference
                && 'missing' === $workerState['state']
                && $sourceAvailable
                && (null === $workerState['tracking'] || WorkerFile::STATUS_COPYING !== $workerState['tracking']->getStatus());
        }
        unset($workerState);

        return [
            'type' => $type,
            'filename' => $filename,
            'name' => $name,
            'platform' => $platform,
            'detail_route' => $detailRoute,
            'detail_id' => $detailId,
            'reference' => $reference,
            'front_present' => $frontPresent,
            'workers' => $workerStates,
        ];
    }

    /**
     * @param array{reachable: bool, files: array<string, bool>, raw: array|null, error: string|null} $inventory
     */
    private function workerHasFile(array $inventory, ReferenceFile|string $referenceOrType, ?string $filename = null): bool
    {
        if ($referenceOrType instanceof ReferenceFile) {
            $type = $referenceOrType->getFileType();
            $filename = $referenceOrType->getFilename();
        } else {
            $type = $referenceOrType;
        }

        $key = self::INVENTORY_KEYS[$type] ?? null;

        return null !== $key
            && is_string($filename)
            && ($inventory['files'][$type] ?? false)
            && is_array($inventory['raw'])
            && in_array($filename, $inventory['raw'][$key] ?? [], true);
    }
}
