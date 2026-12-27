<?php

namespace App\Service;

use App\Entity\ReferenceFile;
use App\Entity\WorkerFile;
use App\Repository\ConfigWorkerRepository;
use App\Repository\IsoRepository;
use App\Repository\OperatingSystemRepository;
use App\Repository\ReferenceFileRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Synchronisation nocturne des fichiers de référence (worker -> worker,
 * fallback front -> worker).
 *
 * Algorithme (voir doc/reference-files-workers-sync.md § 8.2) :
 *  1. verrou exclusif non bloquant ;
 *  2. reconciliation du catalogue reference_file avec OperatingSystem/Iso ;
 *  3. inventaire des workers (GET /os) ;
 *  4. calcul du plan (présents / copies worker->worker / fallback front /
 *     missing_everywhere) ;
 *  5. exécution par lots bornés (1 copie par source, 2 simultanées au plus) ;
 *  6. post-traitement (purge du staging front, uploads orphelins, résumé) ;
 *  7. code de sortie 0 (cohérent) ou 1 (avertissements).
 *
 * Ce service est l'unique déclencheur périodique des copies worker -> worker :
 * le service systemd permanent `remotelabz-files-sync.service` (commande
 * `app:files:sync-service`) est le seul planificateur, une fois par nuit.
 */
class ReferenceFileSyncManager
{
    /** Sortie : catalogue cohérent, aucune copie en échec. */
    public const EXIT_OK = 0;
    /** Sortie : avertissements (fichiers missing_everywhere, copies échouées, workers injoignables). */
    public const EXIT_WARNINGS = 1;
    /** Sortie : erreur interne du run. */
    public const EXIT_ERROR = 2;

    /** Clés attendues dans la réponse GET /os d'un worker. */
    private const INVENTORY_KEYS = [
        ReferenceFile::TYPE_IMAGE => 'qemu',
        ReferenceFile::TYPE_ISO => 'iso',
        ReferenceFile::TYPE_LXC => 'lxc',
    ];

    /** Noms d'OS réservés qui ne représentent pas de fichier de référence LXC. */
    private const LXC_RESERVED_NAMES = ['natif', 'service'];

    private EntityManagerInterface $entityManager;
    private ReferenceFileRepository $referenceFileRepository;
    private ConfigWorkerRepository $configWorkerRepository;
    private OperatingSystemRepository $operatingSystemRepository;
    private IsoRepository $isoRepository;
    private ReferenceFileManager $referenceFileManager;
    private UserRepository $userRepository;
    private LoggerInterface $logger;
    private ClientInterface $httpClient;
    private string $lockFile;
    private string $stateDirectory;
    private int $workerPort;
    private int $workerHttpTimeout;
    private int $maxCopiesPerSource;
    private int $maxConcurrentCopies;
    private int $pollIntervalSeconds;
    private int $orphanTtlSeconds;
    private int $baseCopyTimeoutSeconds;
    private int $bytesPerSecond;

    /** @var resource|null */
    private $lockHandle = null;
    private bool $stopRequested = false;

    /** Dernier run : le verrou était-il déjà tenu par un autre processus ? */
    private bool $lastRunLockBusy = false;
    /** @var array<string, mixed>|null Résumé du dernier run (pour le journal/les alertes). */
    private ?array $lastRunSummary = null;
    /** Message d'erreur du dernier run, le cas échéant. */
    private ?string $lastRunError = null;

    /** Copies actives par source ('front' ou 'worker:<id>'). */
    private array $sourceLoad = [];

    /**
     * @param string $lockFile              chemin du verrou exclusif partagé (flock)
     * @param string $stateDirectory        répertoire d'état (var/files-sync)
     * @param int    $workerPort            port HTTP des workers (endpoint /os)
     * @param int    $workerHttpTimeout     timeout HTTP de l'inventaire /os
     * @param int    $maxCopiesPerSource    copies actives maximales par worker source
     * @param int    $maxConcurrentCopies   copies actives maximales au total
     * @param int    $pollIntervalSeconds   période de polling des acquittements
     * @param int    $orphanTtlSeconds      TTL des uploads orphelins du staging front
     * @param int    $baseCopyTimeoutSeconds timeout de base par copie
     * @param int    $bytesPerSecond        débit minimal supposé (timeout proportionnel)
     */
    public function __construct(
        EntityManagerInterface $entityManager,
        ReferenceFileRepository $referenceFileRepository,
        ConfigWorkerRepository $configWorkerRepository,
        OperatingSystemRepository $operatingSystemRepository,
        IsoRepository $isoRepository,
        ReferenceFileManager $referenceFileManager,
        UserRepository $userRepository,
        LoggerInterface $logger,
        ClientInterface $httpClient,
        string $lockFile,
        string $stateDirectory,
        int $workerPort = 8081,
        int $workerHttpTimeout = 10,
        int $maxCopiesPerSource = 1,
        int $maxConcurrentCopies = 2,
        int $pollIntervalSeconds = 5,
        int $orphanTtlSeconds = 86400,
        int $baseCopyTimeoutSeconds = 300,
        int $bytesPerSecond = 1048576
    ) {
        $this->entityManager = $entityManager;
        $this->referenceFileRepository = $referenceFileRepository;
        $this->configWorkerRepository = $configWorkerRepository;
        $this->operatingSystemRepository = $operatingSystemRepository;
        $this->isoRepository = $isoRepository;
        $this->referenceFileManager = $referenceFileManager;
        $this->userRepository = $userRepository;
        $this->logger = $logger;
        $this->httpClient = $httpClient;
        $this->lockFile = $lockFile;
        $this->stateDirectory = $stateDirectory;
        $this->workerPort = $workerPort;
        $this->workerHttpTimeout = $workerHttpTimeout;
        $this->maxCopiesPerSource = max(1, $maxCopiesPerSource);
        $this->maxConcurrentCopies = max(1, $maxConcurrentCopies);
        $this->pollIntervalSeconds = max(1, $pollIntervalSeconds);
        $this->orphanTtlSeconds = $orphanTtlSeconds;
        $this->baseCopyTimeoutSeconds = max(60, $baseCopyTimeoutSeconds);
        $this->bytesPerSecond = max(1, $bytesPerSecond);
    }

    /**
     * Demande un arrêt propre (appelé par le gestionnaire de signaux du service
     * permanent) : les copies en cours attendent leur acquittement/timeout,
     * aucune nouvelle copie n'est démarrée.
     */
    public function requestStop(): void
    {
        $this->stopRequested = true;
        $this->logger->info('[ReferenceFileSyncManager:requestStop]::Stop requested, finishing in-flight copies');
    }

    public function isStopRequested(): bool
    {
        return $this->stopRequested;
    }

    public function getStateDirectory(): string
    {
        return $this->stateDirectory;
    }

    public function wasLastRunLockBusy(): bool
    {
        return $this->lastRunLockBusy;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastRunSummary(): ?array
    {
        return $this->lastRunSummary;
    }

    public function getLastRunError(): ?string
    {
        return $this->lastRunError;
    }

    /**
     * Retrieves the current file inventory of a worker.
     *
     * @return array{reachable: bool, files: array<string, bool>, raw: array|null, error: string|null}
     */
    public function getWorkerInventory(\App\Entity\ConfigWorker $worker): array
    {
        return $this->fetchWorkerInventory($worker);
    }

    /**
     * Exécute un run de synchronisation complet.
     *
     * @param array{
     *   dryRun?: bool,          affiche le plan sans modifier ni dispatcher
     *   worker?: ?string,       limite les cibles à ce worker (IP)
     *   type?: ?string,         filtre image|iso|lxc
     *   purge?: bool,           autorise la purge du staging front (post-run)
     *   timeout?: ?int,         timeout par copie (secondes), remplace la formule
     *   orphanTtlSeconds?: int  TTL des uploads orphelins
     * } $options
     *
     * @return int EXIT_OK | EXIT_WARNINGS | EXIT_ERROR
     */
    public function run(array $options = []): int
    {
        $dryRun = (bool) ($options['dryRun'] ?? false);
        $targetWorkerIp = isset($options['worker']) && '' !== trim((string) $options['worker']) ? trim((string) $options['worker']) : null;
        $typeFilter = isset($options['type']) && '' !== trim((string) $options['type']) ? trim((string) $options['type']) : null;
        $purgeAllowed = (bool) ($options['purge'] ?? true);
        $copyTimeoutOverride = isset($options['timeout']) && null !== $options['timeout'] ? (int) $options['timeout'] : null;
        $orphanTtl = isset($options['orphanTtlSeconds']) ? (int) $options['orphanTtlSeconds'] : $this->orphanTtlSeconds;

        $this->lastRunLockBusy = false;
        $this->lastRunSummary = null;
        $this->lastRunError = null;

        if (null !== $typeFilter && !in_array($typeFilter, ReferenceFileManager::ALLOWED_TYPES, true)) {
            $this->lastRunError = 'Invalid type filter: '.$typeFilter;
            $this->logger->error('[ReferenceFileSyncManager:run]::Invalid type filter', ['type' => $typeFilter]);

            return self::EXIT_ERROR;
        }

        $this->stopRequested = false;
        $startedAt = microtime(true);

        if (!$this->acquireLock()) {
            $this->lastRunLockBusy = true;
            $this->logger->info('[ReferenceFileSyncManager:run]::Lock already held by another run, skipping');

            return self::EXIT_OK;
        }

        try {
            // 2. Reconciliation du catalogue.
            $this->reconcileCatalog($dryRun);
            $this->entityManager->flush();

            // 3. Inventaire des workers disponibles.
            $targets = $this->selectTargetWorkers($targetWorkerIp);
            $inventory = [];
            foreach ($targets as $worker) {
                $inventory[$worker->getIPv4()] = $this->fetchWorkerInventory($worker);
            }

            // 4. Plan.
            $references = $this->selectReferences($typeFilter);
            $plan = $this->buildPlan($references, $targets, $inventory, $dryRun);
            $jobs = $plan['jobs'];
            $missingEverywhere = $plan['missing_everywhere'];
            $presentCount = $plan['present'];

            // 5. Exécution (ou simple affichage en dry-run).
            $stats = $this->executePlan($jobs, $dryRun, $copyTimeoutOverride);

            // 6. Post-traitement.
            if (!$dryRun) {
                $stats = array_merge($stats, $this->finalize($references, $purgeAllowed, $orphanTtl));
            } else {
                $stats += ['purged' => 0, 'orphans_deleted' => 0];
            }

            $duration = microtime(true) - $startedAt;
            $summary = $this->buildSummary($references, $targets, $inventory, $stats, $duration, $dryRun, $missingEverywhere, $presentCount);
            $this->lastRunSummary = $summary;

            // 7. Codes et alertes.
            if (!empty($summary['missing_everywhere'])) {
                $this->logger->critical('[ReferenceFileSyncManager:run]::Files missing everywhere (potential data loss)', [
                    'files' => $summary['missing_everywhere'],
                ]);
                $this->notifyAdministrators(sprintf(
                    'Files sync: %d reference file(s) are missing on every worker AND on the front (potential data loss): %s',
                    count($summary['missing_everywhere']),
                    implode(', ', array_map(fn (array $f) => $f['type'].'/'.$f['filename'], $summary['missing_everywhere']))
                ));
            }
            if (!empty($summary['unreachable_workers'])) {
                $this->logger->warning('[ReferenceFileSyncManager:run]::Unreachable workers during inventory', [
                    'workers' => $summary['unreachable_workers'],
                ]);
            }

            $this->logger->info('[ReferenceFileSyncManager:run]::Summary', [
                'dry_run' => $dryRun,
                'duration_seconds' => round($duration, 1),
                'workers' => $summary['workers'],
                'unreachable_workers' => $summary['unreachable_workers'],
                'files_total' => $summary['files_total'],
                'files_by_type' => $summary['files_by_type'],
                'present' => $summary['present'],
                'copies_dispatched' => $summary['copies_dispatched'],
                'copies_ok' => $summary['copies_ok'],
                'copies_failed' => $summary['copies_failed'],
                'copied_bytes' => $summary['copied_bytes'],
                'missing_everywhere' => $summary['missing_everywhere'],
                'purged' => $summary['purged'],
                'orphans_deleted' => $summary['orphans_deleted'],
            ]);

            $exitCode = self::EXIT_OK;
            if (!empty($summary['missing_everywhere']) || !empty($stats['failed'])) {
                $exitCode = self::EXIT_WARNINGS;
            }

            return $exitCode;
        } catch (\Throwable $e) {
            $this->lastRunError = $e->getMessage();
            $this->logger->error('[ReferenceFileSyncManager:run]::Run failed', [
                'error' => $e->getMessage(),
                'class' => $e::class,
            ]);

            return self::EXIT_ERROR;
        } finally {
            $this->releaseLock();
        }
    }

    // -----------------------------------------------------------------
    // Verrou exclusif partagé (flock) : empêche deux runs simultanés
    // (service permanent + commande manuelle).
    // -----------------------------------------------------------------

    private function acquireLock(): bool
    {
        $dir = dirname($this->lockFile);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->logger->error('[ReferenceFileSyncManager:acquireLock]::Cannot create lock directory', ['dir' => $dir]);

            return false;
        }

        $handle = @fopen($this->lockFile, 'c');
        if (false === $handle) {
            $this->logger->error('[ReferenceFileSyncManager:acquireLock]::Cannot open lock file', ['file' => $this->lockFile]);

            return false;
        }

        if (!flock($handle, \LOCK_EX | \LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->lockHandle = $handle;

        return true;
    }

    private function releaseLock(): void
    {
        if (null !== $this->lockHandle) {
            flock($this->lockHandle, \LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
        }
    }

    // -----------------------------------------------------------------
    // 2. Reconciliation du catalogue
    // -----------------------------------------------------------------

    /**
     * Crée les références manquantes pour les entités existantes, met à jour
     * leurs métadonnées (taille du staging front) et marque `deleted` les
     * références qui n'ont plus d'entité référente. Les sources URL externes
     * ne sont jamais incluses.
     */
    private function reconcileCatalog(bool $dryRun): void
    {
        $expected = [];
        foreach ($this->operatingSystemRepository->findAll() as $os) {
            $hypervisor = strtolower($os->getHypervisor()?->getName() ?? '');
            $filename = $os->getImageFilename();
            if (null === $filename || '' === $filename || null !== $os->getImageUrl()) {
                continue; // pas de fichier de référence (OS défini par URL)
            }
            if ('lxc' === $hypervisor && in_array(strtolower($os->getName()), self::LXC_RESERVED_NAMES, true)) {
                continue; // OS natif/service : pas de template de référence
            }
            $type = 'lxc' === $hypervisor ? ReferenceFile::TYPE_LXC : ReferenceFile::TYPE_IMAGE;
            $expected[$type.'|'.$filename] = ['type' => $type, 'filename' => $filename];
        }
        foreach ($this->isoRepository->findAll() as $iso) {
            $filename = $iso->getFilename();
            if (null === $filename || '' === $filename || null !== $iso->getFilenameUrl()) {
                continue;
            }
            $key = ReferenceFile::TYPE_ISO.'|'.$filename;
            $expected[$key] = ['type' => ReferenceFile::TYPE_ISO, 'filename' => $filename];
        }

        $active = $this->referenceFileRepository->findActive();
        $activeKeys = [];

        foreach ($expected as $key => $info) {
            $reference = $this->referenceFileRepository->findOneByTypeAndFilename($info['type'], $info['filename']);
            if (null === $reference && $dryRun) {
                $this->logger->info('[ReferenceFileSyncManager:reconcileCatalog]::[dry-run] Missing reference to create', $info);
            } elseif (null === $reference) {
                $reference = $this->createReference($info['type'], $info['filename']);
            }
            $activeKeys[$key] = true;
            if (!$dryRun) {
                $this->refreshReferenceMetadata($reference);
            }
        }

        // Références actives sans entité référente -> deletion propagée.
        foreach ($active as $reference) {
            $key = $reference->getFileType().'|'.$reference->getFilename();
            if (isset($activeKeys[$key])) {
                continue;
            }
            if ($dryRun) {
                $this->logger->info('[ReferenceFileSyncManager:reconcileCatalog]::[dry-run] Orphan reference to delete', [
                    'type' => $reference->getFileType(),
                    'filename' => $reference->getFilename(),
                ]);
                continue;
            }
            $this->logger->info('[ReferenceFileSyncManager:reconcileCatalog]::No more entity references file, propagating deletion', [
                'reference_id' => $reference->getId(),
                'type' => $reference->getFileType(),
                'filename' => $reference->getFilename(),
            ]);
            $this->referenceFileManager->registerDeletion(
                $reference->getFileType(),
                $reference->getFilename(),
                ReferenceFile::TYPE_LXC === $reference->getFileType() ? 'lxc' : null
            );
        }

        $this->entityManager->flush();
    }

    private function createReference(string $type, string $filename): ReferenceFile
    {
        $reference = new ReferenceFile($type, $filename, $this->generateRevision());
        $reference->setOrigin(ReferenceFile::TYPE_LXC === $type ? ReferenceFile::ORIGIN_LXC_BASE : ReferenceFile::ORIGIN_UPLOAD_FRONT);
        $reference->setStatus(ReferenceFile::STATUS_STAGED);
        $this->entityManager->persist($reference);
        $this->entityManager->flush();

        $this->refreshReferenceMetadata($reference);

        $this->logger->info('[ReferenceFileSyncManager:reconcileCatalog]::Reference created', [
            'reference_id' => $reference->getId(),
            'type' => $type,
            'filename' => $filename,
        ]);

        return $reference;
    }

    private function refreshReferenceMetadata(ReferenceFile $reference): void
    {
        $stagingPath = $this->referenceFileManager->getStagingPath($reference->getFileType(), $reference->getFilename());
        if (null !== $stagingPath && is_file($stagingPath)) {
            // Le fichier est encore présent dans le staging front : la purge
            // est encore possible (le contenu courant correspond à la révision).
            if (null !== $reference->getFrontPurgedAt()) {
                $reference->setFrontPurgedAt(null);
            }
            if (null === $reference->getSizeBytes()) {
                $size = @filesize($stagingPath);
                if (false !== $size) {
                    $reference->setSizeBytes((int) $size);
                }
            }
        }
        $reference->touchUpdatedAt();
        $this->entityManager->persist($reference);
    }

    // -----------------------------------------------------------------
    // 3. Inventaire
    // -----------------------------------------------------------------

    /**
     * @return \App\Entity\ConfigWorker[]
     */
    private function selectTargetWorkers(?string $targetWorkerIp): array
    {
        $workers = [];
        foreach ($this->configWorkerRepository->findAll() as $worker) {
            if (!$worker->getAvailable()) {
                continue;
            }
            $ip = $worker->getIPv4();
            if (null === $ip || '' === $ip) {
                continue;
            }
            if (null !== $targetWorkerIp && $ip !== $targetWorkerIp) {
                continue;
            }
            $workers[] = $worker;
        }
        if (null !== $targetWorkerIp && empty($workers)) {
            $this->logger->warning('[ReferenceFileSyncManager:selectTargetWorkers]::Requested worker not found or not available', [
                'worker' => $targetWorkerIp,
            ]);
        }

        return $workers;
    }

    /**
     * Récupère l'inventaire GET /os d'un worker.
     *
     * @return array{reachable: bool, files: array<string, bool>, raw: array|null, error: string|null}
     *         files est indexé par type (image|iso|lxc) -> présent booléen ;
     *         une clé absente de la réponse vaut "inconnu" (false + warning).
     */
    private function fetchWorkerInventory(\App\Entity\ConfigWorker $worker): array
    {
        $ip = $worker->getIPv4();
        if (null === $ip || '' === $ip) {
            return ['reachable' => false, 'files' => [], 'raw' => null, 'error' => 'no ip'];
        }

        try {
            $response = $this->httpClient->get(sprintf('http://%s:%d/os', $ip, $this->workerPort), [
                'timeout' => $this->workerHttpTimeout,
                'connect_timeout' => min(3, $this->workerHttpTimeout),
                'http_errors' => false,
            ]);
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $data = json_decode((string) $response->getBody(), true);
                if (!is_array($data)) {
                    return ['reachable' => false, 'files' => [], 'raw' => null, 'error' => 'invalid json'];
                }

                $files = [];
                foreach (self::INVENTORY_KEYS as $type => $key) {
                    $files[$type] = is_array($data[$key] ?? null);
                    if (!is_array($data[$key] ?? null)) {
                        $this->logger->warning('[ReferenceFileSyncManager:fetchWorkerInventory]::Inventory key missing, files of this type will be considered absent', [
                            'worker' => $ip,
                            'key' => $key,
                            'type' => $type,
                        ]);
                    }
                }

                return ['reachable' => true, 'files' => $files, 'raw' => $data, 'error' => null];
            }

            return ['reachable' => false, 'files' => [], 'raw' => null, 'error' => 'http '.$response->getStatusCode()];
        } catch (\Throwable $e) {
            return ['reachable' => false, 'files' => [], 'raw' => null, 'error' => $e->getMessage()];
        }
    }

    // -----------------------------------------------------------------
    // 4. Plan
    // -----------------------------------------------------------------

    /**
     * @return ReferenceFile[]
     */
    private function selectReferences(?string $typeFilter): array
    {
        $references = [];
        foreach ($this->referenceFileRepository->findActive() as $reference) {
            if (null !== $typeFilter && $reference->getFileType() !== $typeFilter) {
                continue;
            }
            $references[] = $reference;
        }

        return $references;
    }

    /**
     * @param ReferenceFile[]              $references
     * @param \App\Entity\ConfigWorker[]   $targets
     * @param array<int, array>            $inventory
     *
     * @return array{
     *   jobs: array[],                 {reference, source (ConfigWorker|null si front), target, size}
     *   missing_everywhere: array[],   {type, filename}
     *   present: int                   couples (référence, worker) déjà présents
     * }
     */
    private function buildPlan(array $references, array $targets, array $inventory, bool $dryRun): array
    {
        $jobs = [];
        $missingEverywhere = [];
        $presentCount = 0;
        // Répartition équilibrée des sources : compteur de sorties par source.
        $sourceLoad = [];

        foreach ($references as $reference) {
            $filename = $reference->getFilename();
            $type = $reference->getFileType();
            $sourceWorkers = [];

            foreach ($targets as $worker) {
                $inv = $inventory[$worker->getIPv4()] ?? ['reachable' => false, 'files' => []];
                if (!$inv['reachable']) {
                    continue;
                }
                $present = isset($inv['files'][$type])
                    && in_array($filename, $inv['raw'][self::INVENTORY_KEYS[$type]] ?? [], true);
                if ($present) {
                    $sourceWorkers[] = $worker;
                    ++$presentCount;
                    if (!$dryRun) {
                        $this->referenceFileManager->markPresentInInventory($reference, $worker);
                    }
                }
            }

            $hasFrontFile = false;
            $stagingPath = $this->referenceFileManager->getStagingPath($type, $filename);
            if (null !== $stagingPath && is_file($stagingPath)) {
                $hasFrontFile = true;
            }

            foreach ($targets as $target) {
                $inv = $inventory[$target->getIPv4()] ?? ['reachable' => false, 'files' => []];
                if (!$inv['reachable']) {
                    continue; // worker injoignable : ignoré ce run, rattrapé la nuit suivante
                }
                $present = isset($inv['files'][$type])
                    && in_array($filename, $inv['raw'][self::INVENTORY_KEYS[$type]] ?? [], true);
                if ($present) {
                    continue;
                }

                // 1. Un autre worker possédant le fichier (copie worker -> worker).
                $source = $this->pickSource($sourceWorkers, $target, $sourceLoad);
                if (null === $source && $hasFrontFile) {
                    // 2. Fallback : le fichier est encore dans le staging front.
                    $source = null;
                }
                if (null === $source && !$hasFrontFile) {
                    // 3. Partout manquant : on n'invente rien.
                    if (!isset($missingEverywhere[$type.'|'.$filename])) {
                        $missingEverywhere[$type.'|'.$filename] = ['type' => $type, 'filename' => $filename];
                        if (!$dryRun) {
                            $reference->setStatus(ReferenceFile::STATUS_MISSING);
                            $reference->touchUpdatedAt();
                            $this->entityManager->persist($reference);
                        }
                        $this->logger->error('[ReferenceFileSyncManager:buildPlan]::File missing everywhere', [
                            'reference_id' => $reference->getId(),
                            'type' => $type,
                            'filename' => $filename,
                            'targets' => array_map(fn ($w) => $w->getIPv4(), $targets),
                        ]);
                    }
                    continue;
                }

                $jobs[] = [
                    'reference' => $reference,
                    'source' => $source,
                    'target' => $target,
                    'size' => $reference->getSizeBytes(),
                ];
            }
        }

        if (!$dryRun) {
            $this->entityManager->flush();
        }

        return [
            'jobs' => $jobs,
            'missing_everywhere' => array_values($missingEverywhere),
            'present' => $presentCount,
        ];
    }

    /**
     * Choisit la source worker la moins sollicitée (évite la cible elle-même).
     * La limite de concurrence par source est appliquée à l'exécution, pas ici.
     */
    private function pickSource(array $sourceWorkers, \App\Entity\ConfigWorker $target, array &$sourceLoad): ?\App\Entity\ConfigWorker
    {
        if (empty($sourceWorkers)) {
            return null;
        }
        usort($sourceWorkers, function ($a, $b) use ($sourceLoad) {
            $la = $sourceLoad[$a->getIPv4()] ?? 0;
            $lb = $sourceLoad[$b->getIPv4()] ?? 0;
            if ($la === $lb) {
                return 0;
            }

            return $la < $lb ? -1 : 1;
        });

        foreach ($sourceWorkers as $candidate) {
            if ($candidate->getIPv4() === $target->getIPv4()) {
                continue;
            }
            $sourceLoad[$candidate->getIPv4()] = ($sourceLoad[$candidate->getIPv4()] ?? 0) + 1;

            return $candidate;
        }

        return null;
    }

    // -----------------------------------------------------------------
    // 5. Exécution
    // -----------------------------------------------------------------

    /**
     * Exécute le plan en respectant les limites de concurrence :
     * au plus $maxCopiesPerSource copie active par worker source et
     * $maxConcurrentCopies copies actives au total. Les acquittements sont
     * suivis par polling des worker_file (mis à jour par le consumer via
     * InstanceStateMessageHandler) jusqu'à confirmation ou timeout.
     *
     * @param array[] $jobs
     */
    private function executePlan(array $jobs, bool $dryRun, ?int $copyTimeoutOverride): array
    {
        $stats = [
            'dispatched' => 0,
            'ok' => 0,
            'failed' => [],
            'copied_bytes' => 0,
        ];

        if ($dryRun) {
            foreach ($jobs as $job) {
                $this->logger->info('[ReferenceFileSyncManager:executePlan]::[dry-run] Planned copy', [
                    'copy' => $this->jobLabel($job),
                    'reference_id' => $job['reference']->getId(),
                ]);
            }

            return $stats;
        }

        $queue = $jobs;
        $inFlight = [];
        $this->sourceLoad = [];

        while (!empty($queue) || !empty($inFlight)) {
            if ($this->stopRequested) {
                $this->logger->info('[ReferenceFileSyncManager:executePlan]::Stop requested, leaving in-flight copies to the next run', [
                    'in_flight' => count($inFlight),
                    'queued' => count($queue),
                ]);
                foreach (array_merge($inFlight, $queue) as $job) {
                    $stats['failed'][] = $this->jobLabel($job).' (interrupted by stop request)';
                }

                return $stats;
            }

            // Démarre autant de copies que les limites le permettent.
            while (!empty($queue)) {
                $next = null;
                $nextIndex = null;
                foreach ($queue as $index => $candidate) {
                    if (count($inFlight) >= $this->maxConcurrentCopies) {
                        break;
                    }
                    $sourceKey = null === $candidate['source'] ? 'front' : 'worker:'.$candidate['source']->getIPv4();
                    $limit = 'front' === $sourceKey ? $this->maxConcurrentCopies : $this->maxCopiesPerSource;
                    if (($this->sourceLoad[$sourceKey] ?? 0) < $limit) {
                        $next = $candidate;
                        $nextIndex = $index;
                        break;
                    }
                }
                if (null === $next) {
                    break;
                }
                unset($queue[$nextIndex]);

                try {
                    $this->dispatchJob($next);
                    ++$stats['dispatched'];
                    $sourceKey = null === $next['source'] ? 'front' : 'worker:'.$next['source']->getIPv4();
                    $this->sourceLoad[$sourceKey] = ($this->sourceLoad[$sourceKey] ?? 0) + 1;
                    $inFlight[] = [
                        'job' => $next,
                        'source_key' => $sourceKey,
                        'started_at' => time(),
                        'timeout' => $this->computeCopyTimeout($next['size'] ?? null, $copyTimeoutOverride),
                    ];
                } catch (\Throwable $e) {
                    $stats['failed'][] = $this->jobLabel($next).' (dispatch failed: '.$e->getMessage().')';
                    $this->logger->error('[ReferenceFileSyncManager:executePlan]::Dispatch failed', [
                        'copy' => $this->jobLabel($next),
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if (empty($inFlight)) {
                break;
            }

            // Attend l'acquittement (ou le timeout) d'au moins une copie.
            $this->pollInFlight($inFlight, $stats);
            if (!empty($inFlight)) {
                $this->sleepInterruptible($this->pollIntervalSeconds);
            }
        }

        return $stats;
    }

    private function jobLabel(array $job): string
    {
        return sprintf(
            '%s/%s -> %s (source: %s)',
            $job['reference']->getFileType(),
            $job['reference']->getFilename(),
            $job['target']->getIPv4(),
            null === $job['source'] ? 'front' : $job['source']->getIPv4()
        );
    }

    private function dispatchJob(array $job): void
    {
        /** @var ReferenceFile $reference */
        $reference = $job['reference'];
        /** @var \App\Entity\ConfigWorker $target */
        $target = $job['target'];

        if (null === $job['source']) {
            // Fallback front -> worker (staging encore présent).
            $this->referenceFileManager->dispatchFrontCopy($reference, $target, null);
        } else {
            $this->referenceFileManager->dispatchWorkerCopy($reference, $job['source'], $target);
        }
    }

    /**
     * Vérifie le statut des copies en cours ; retire celles qui sont terminales
     * et libère les slots de concurrence.
     *
     * @param array[] $inFlight
     */
    private function pollInFlight(array &$inFlight, array &$stats): void
    {
        $now = time();
        foreach ($inFlight as $i => $flight) {
            $reference = $flight['job']['reference'];
            $target = $flight['job']['target'];
            $workerFile = $this->entityManager->getRepository(WorkerFile::class)->findOneByReferenceAndWorker($reference, $target);
            if (null === $workerFile) {
                continue; // l'acquittement n'a pas encore créé la ligne
            }
            $this->entityManager->refresh($workerFile);

            if (WorkerFile::STATUS_COPIED === $workerFile->getStatus()) {
                $this->freeSlot($inFlight, $i, $flight['source_key']);
                ++$stats['ok'];
                if (null !== $flight['job']['size']) {
                    $stats['copied_bytes'] += (int) $flight['job']['size'];
                }
                $this->logger->info('[ReferenceFileSyncManager:pollInFlight]::Copy acknowledged', [
                    'copy' => $this->jobLabel($flight['job']),
                    'reference_id' => $reference->getId(),
                ]);
            } elseif (WorkerFile::STATUS_ERROR === $workerFile->getStatus() || WorkerFile::STATUS_MISSING === $workerFile->getStatus()) {
                $this->freeSlot($inFlight, $i, $flight['source_key']);
                $stats['failed'][] = $this->jobLabel($flight['job']).' ('.($workerFile->getLastError() ?? $workerFile->getStatus()).')';
                $this->logger->error('[ReferenceFileSyncManager:pollInFlight]::Copy failed', [
                    'copy' => $this->jobLabel($flight['job']),
                    'error' => $workerFile->getLastError(),
                ]);
            } elseif ($now - $flight['started_at'] > $flight['timeout']) {
                // Timeout : le worker laisse un .part qui permettra la reprise
                // à la nuit suivante ; on marque error et on continue.
                $workerFile->setStatus(WorkerFile::STATUS_ERROR);
                $workerFile->setLastError('timeout after '.$flight['timeout'].'s');
                $reference->touchUpdatedAt();
                $this->entityManager->persist($workerFile);
                $this->entityManager->flush();
                $this->freeSlot($inFlight, $i, $flight['source_key']);
                $stats['failed'][] = $this->jobLabel($flight['job']).' (timeout)';
                $this->logger->error('[ReferenceFileSyncManager:pollInFlight]::Copy timed out', [
                    'copy' => $this->jobLabel($flight['job']),
                    'timeout_seconds' => $flight['timeout'],
                    'reference_id' => $reference->getId(),
                ]);
            }
        }
    }

    /**
     * @param array[] $inFlight
     */
    private function freeSlot(array &$inFlight, int $index, string $sourceKey): void
    {
        unset($inFlight[$index]);
        $inFlight = array_values($inFlight);
        if (isset($this->sourceLoad[$sourceKey])) {
            $this->sourceLoad[$sourceKey] = max(0, $this->sourceLoad[$sourceKey] - 1);
        }
    }

    private function computeCopyTimeout(?int $sizeBytes, ?int $override): int
    {
        if (null !== $override && $override > 0) {
            return $override;
        }

        return $this->baseCopyTimeoutSeconds + intdiv((int) ($sizeBytes ?? 0), $this->bytesPerSecond);
    }

    /**
     * Dorme en tranches de 1 s pour réagir rapidement à une demande d'arrêt.
     */
    private function sleepInterruptible(int $seconds): void
    {
        $remaining = $seconds;
        while ($remaining > 0 && !$this->stopRequested) {
            $chunk = min(1, $remaining);
            sleep($chunk);
            $remaining -= $chunk;
        }
    }

    // -----------------------------------------------------------------
    // 6. Post-traitement
    // -----------------------------------------------------------------

    /**
     * @param ReferenceFile[] $references
     */
    private function finalize(array $references, bool $purgeAllowed, int $orphanTtl): array
    {
        $purged = 0;
        if ($purgeAllowed) {
            foreach ($references as $reference) {
                if (!$reference->isActive()) {
                    continue;
                }
                $stagingPath = $this->referenceFileManager->getStagingPath($reference->getFileType(), $reference->getFilename());
                if (null === $stagingPath || !is_file($stagingPath)) {
                    continue;
                }
                if ($this->referenceFileManager->tryPurgeFrontFile($reference)) {
                    ++$purged;
                }
            }
        }

        $orphans = $this->referenceFileManager->deleteOrphanUploads($orphanTtl);

        return ['purged' => $purged, 'orphans_deleted' => $orphans];
    }

    // -----------------------------------------------------------------
    // Résumé
    // -----------------------------------------------------------------

    /**
     * @param ReferenceFile[]            $references
     * @param \App\Entity\ConfigWorker[] $targets
     * @param array<int, array>          $inventory
     * @param array[]                    $missingEverywhere
     */
    private function buildSummary(array $references, array $targets, array $inventory, array $stats, float $duration, bool $dryRun, array $missingEverywhere, int $presentCount): array
    {
        $byType = [ReferenceFile::TYPE_IMAGE => 0, ReferenceFile::TYPE_ISO => 0, ReferenceFile::TYPE_LXC => 0];
        foreach ($references as $reference) {
            $byType[$reference->getFileType()] = ($byType[$reference->getFileType()] ?? 0) + 1;
        }

        $unreachable = [];
        foreach ($targets as $worker) {
            $inv = $inventory[$worker->getIPv4()] ?? ['reachable' => false];
            if (empty($inv['reachable'])) {
                $unreachable[] = $worker->getIPv4();
            }
        }

        return [
            'workers' => count($targets),
            'unreachable_workers' => $unreachable,
            'files_total' => count($references),
            'files_by_type' => $byType,
            'present' => $presentCount,
            'copies_dispatched' => $stats['dispatched'] ?? 0,
            'copies_ok' => $stats['ok'] ?? 0,
            'copies_failed' => $stats['failed'] ?? [],
            'copied_bytes' => $stats['copied_bytes'] ?? 0,
            'missing_everywhere' => $missingEverywhere,
            'purged' => $stats['purged'] ?? 0,
            'orphans_deleted' => $stats['orphans_deleted'] ?? 0,
            'duration_seconds' => round($duration, 1),
            'dry_run' => $dryRun,
        ];
    }

    private function notifyAdministrators(string $message): void
    {
        $adminIds = [];
        foreach ($this->userRepository->findByRole('%ROLE_SUPER_ADMINISTRATOR%') as $admin) {
            $adminIds[] = $admin->getId();
        }
        if (empty($adminIds)) {
            $this->logger->warning('[ReferenceFileSyncManager:notifyAdministrators]::No administrator found to notify', ['message' => $message]);

            return;
        }

        // Notification via le service existant si disponible (pas d'injection
        // directe pour garder le manager léger) ; sinon journalisation critical.
        $this->logger->critical('[ReferenceFileSyncManager:notifyAdministrators]::', [
            'message' => $message,
            'admin_ids' => $adminIds,
        ]);
    }

    private function generateRevision(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
