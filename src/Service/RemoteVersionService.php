<?php

namespace App\Service;

use App\Repository\ConfigWorkerRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Vérifie à distance (GitHub + SSH) si une mise à jour est disponible pour le
 * front et pour les workers.
 *
 * La référence « disponible » suit la même logique pour le front et les workers,
 * selon la branche courante :
 *  - master          : dernière release GitHub du dépôt ;
 *  - dev             : milestone GitHub ouvert le plus récemment mis à jour ;
 *  - autre branche   : la référence de sa branche d'origine (dev ou master).
 *
 * Toutes les interrogations réseau sont limitées (timeout 2 s) et le résultat
 * complet est mis en cache : ce service n'est JAMAIS appelé dans la requête de
 * login, uniquement via la commande remotelabz:check-update (forkée après un
 * login admin) ou en lecture de cache (badge, page Update).
 */
class RemoteVersionService
{
    public const CACHE_KEY = 'remote_version_check';
    private const CACHE_TTL = 1800;      // 30 min
    private const ERROR_TTL = 300;       // 5 min si échec réseau
    private const HTTP_TIMEOUT = 2.0;    // secondes
    private const SSH_TIMEOUT = 2;       // secondes

    private $httpClient;
    private $cache;
    private $logger;
    private $gitVersionService;
    private $projectDir;
    private $githubRepository;
    private $githubWorkerRepository;
    private $configWorkerRepository;
    private $sshUser;
    private $sshPasswd;
    private $sshPrivateKey;
    private $sshPublicKey;
    private $sshPort;
    private $sshWorkerDirectory;

    public function __construct(
        HttpClientInterface $httpClient,
        CacheItemPoolInterface $cache,
        LoggerInterface $logger,
        GitVersionService $gitVersionService,
        string $projectDir,
        string $githubRepository,
        string $githubWorkerRepository,
        ConfigWorkerRepository $configWorkerRepository,
        string $sshUser,
        string $sshPasswd,
        string $sshPrivateKey,
        string $sshPublicKey,
        string $sshPort,
        string $sshWorkerDirectory
    ) {
        $this->httpClient = $httpClient;
        $this->cache = $cache;
        $this->logger = $logger;
        $this->gitVersionService = $gitVersionService;
        $this->projectDir = $projectDir;
        $this->githubRepository = rtrim($githubRepository, '/');
        $this->githubWorkerRepository = rtrim($githubWorkerRepository, '/');
        $this->configWorkerRepository = $configWorkerRepository;
        $this->sshUser = $sshUser;
        $this->sshPasswd = $sshPasswd;
        $this->sshPrivateKey = $sshPrivateKey;
        $this->sshPublicKey = $sshPublicKey;
        $this->sshPort = $sshPort ?: 22;
        $this->sshWorkerDirectory = $sshWorkerDirectory;
    }

    /**
     * Statut mis en cache (front + workers), ou null si jamais vérifié.
     * Lecture seule : aucune interrogation réseau.
     */
    public function getCachedStatus(): ?array
    {
        // Attention : CacheInterface::get() avec un callback renvoyant null
        // enregistre null comme entrée de cache valide (et la rend ensuite
        // définitivement « hit »). On passe donc par l'API PSR-6 (getItem /
        // isHit) pour ne jamais écrire null dans le pool.
        $item = $this->cache->getItem(self::CACHE_KEY);
        if (!$item->isHit()) {
            return null;
        }

        $status = $item->get();

        return is_array($status) ? $status : null;
    }

    /**
     * Vérification complète (GitHub + SSH). À lancer hors requête de login
     * (commande console forkée par le listener post-login).
     */
    public function checkUpdateStatus(): array
    {
        $startedAt = microtime(true);
        $error = null;
        $front = $this->checkFront();
        $workers = $this->checkWorkers();

        $updateAvailable = (bool) ($front['update_available'] ?? false);
        foreach ($workers as $worker) {
            if (!empty($worker['update_available'])) {
                $updateAvailable = true;
            }
        }

        $status = [
            'front' => $front,
            'workers' => $workers,
            'update_available' => $updateAvailable,
            'checked_at' => date('c'),
            'error' => $error,
            'tooltip' => $this->buildTooltip($front, $workers),
        ];

        $ttl = $error !== null ? self::ERROR_TTL : self::CACHE_TTL;
        $item = $this->cache->getItem(self::CACHE_KEY);
        $item->set($status);
        $item->expiresAfter($ttl);
        $this->cache->save($item);

        $this->logger->info('[RemoteVersionService:checkUpdateStatus]::Check completed', [
            'update_available' => $updateAvailable,
            'error' => $error,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return $status;
    }

    /**
     * Front : référence selon la branche courante (var/git-version.json).
     */
    private function checkFront(): array
    {
        $front = [
            'update_available' => false,
            'current' => null,
            'remote' => null,
        ];

        try {
            // GitVersionService (et non le fichier brut) : il complète la clé
            // origin_branch localement si le fichier date d'avant son ajout.
            $gitVersion = $this->gitVersionService->getFullVersion();
            $branch = $gitVersion['branch'] ?? 'unknown';
            $versionFile = $gitVersion['version_file'] ?? 'unknown';
            $originBranch = $gitVersion['origin_branch'] ?? 'unknown';

            $reference = $this->referenceForBranch($branch, $originBranch, $this->githubRepository);
            if ($reference === null) {
                $front['current'] = $this->formatLocalLabel($branch, $originBranch, $versionFile);
                $this->logger->warning('[RemoteVersionService:checkFront]::No remote reference available (network?)', [
                    'branch' => $branch,
                ]);
                return $front;
            }

            $front['remote'] = $reference['label'];
            $front['current'] = $this->formatLocalLabel($branch, $originBranch, $versionFile);

            if ($branch === 'master') {
                // À jour si la version locale couvre la release disponible.
                $front['update_available'] = !$this->isLocalUpToDate($versionFile, $reference['version']);
            } else {
                // dev ou branche issue de dev : à jour si HEAD n'est pas en
                // retard sur origin/dev (vérification locale, sans réseau).
                $behind = $this->countCommitsBehind('origin/dev');
                if ($behind !== null) {
                    $front['update_available'] = $behind > 0;
                    $front['current'] .= sprintf(' (%d commit(s) en retard sur dev)', $behind);
                } else {
                    // origin/dev introuvable : repli sur la comparaison de version.
                    $front['update_available'] = !$this->isLocalUpToDate($versionFile, $reference['version']);
                }
            }
        } catch (\Exception $e) {
            $this->logger->error('[RemoteVersionService:checkFront]::Error', ['exception' => $e->getMessage()]);
        }

        return $front;
    }

    /**
     * Workers : même logique que le front, exécutée sur chaque worker via SSH.
     */
    private function checkWorkers(): array
    {
        $workers = [];

        foreach ($this->configWorkerRepository->findAll() as $configWorker) {
            $ip = $configWorker->getIPv4();
            if (!$ip || isset($workers[$ip])) {
                continue;
            }

            $worker = [
                'ip' => $ip,
                'available' => (bool) $configWorker->getAvailable(),
                'reachable' => false,
                'update_available' => false,
                'current' => null,
                'remote' => null,
            ];

            if (!$worker['available']) {
                $workers[$ip] = $worker;
                continue;
            }

            try {
                $info = $this->probeWorkerVersion($ip);
                if ($info === null) {
                    $workers[$ip] = $worker;
                    continue;
                }

                $worker['reachable'] = true;
                $worker['current'] = sprintf('%s (%s)', $info['branch'], $info['version']);

                $reference = $this->referenceForBranch($info['branch'], $info['origin_branch'], $this->githubWorkerRepository);
                if ($reference !== null) {
                    $worker['remote'] = $reference['label'];
                    $referenceBranch = in_array($info['branch'], ['dev', 'master'], true)
                        ? $info['branch']
                        : $info['origin_branch'];

                    if ($referenceBranch === 'master') {
                        $worker['update_available'] = !$this->isLocalUpToDate($info['version'], $reference['version']);
                    } else {
                        // Même logique que le front sur dev / branche issue de
                        // dev : à jour si HEAD n'est pas en retard sur origin/dev
                        // (et non comparaison du tag au titre du milestone, qui
                        // marque à tort comme en retard un worker pourtant au
                        // dernier commit de dev).
                        $behind = $info['behind_dev'] ?? null;
                        if ($behind !== null) {
                            $worker['update_available'] = $behind > 0;
                            $worker['current'] .= sprintf(' (%d commit(s) en retard sur dev)', $behind);
                        } else {
                            $worker['update_available'] = !$this->isLocalUpToDate($info['version'], $reference['version']);
                        }
                    }
                }
            } catch (\Exception $e) {
                $this->logger->warning('[RemoteVersionService:checkWorkers]::Probe failed', [
                    'worker' => $ip,
                    'exception' => $e->getMessage(),
                ]);
            }

            $workers[$ip] = $worker;
        }

        return $workers;
    }

    /**
     * Référence « disponible » selon la branche (front ou worker, selon $repo).
     * Retourne ['version' => '2.5.0', 'label' => 'release 2.5.0'] ou null.
     */
    public function referenceForBranch(string $branch, string $originBranch, string $repository): ?array
    {
        $referenceBranch = $branch;
        if ($branch !== 'dev' && $branch !== 'master') {
            $referenceBranch = $originBranch;
        }

        if ($referenceBranch === 'master') {
            $release = $this->getLatestRelease($repository);
            if ($release === null) {
                return null;
            }

            return ['version' => $release, 'label' => 'release ' . $release];
        }

        if ($referenceBranch === 'dev') {
            $milestone = $this->getLatestOpenMilestone($repository);
            if ($milestone !== null) {
                return ['version' => $milestone, 'label' => 'milestone ' . $milestone];
            }
            // Pas de milestone ouvert : repli sur la dernière release.
            $release = $this->getLatestRelease($repository);

            return $release !== null
                ? ['version' => $release, 'label' => 'release ' . $release]
                : null;
        }

        return null;
    }

    /**
     * Dernière release GitHub du dépôt (tag), ou null.
     */
    public function getLatestRelease(string $repository): ?string
    {
        [$owner, $name] = $this->parseRepository($repository);
        if ($owner === null) {
            return null;
        }

        try {
            $response = $this->httpClient->request('GET',
                sprintf('https://api.github.com/repos/%s/%s/releases/latest', $owner, $name),
                $this->githubOptions()
            );
            $data = json_decode($response->getContent(), true);
            $tag = $data['tag_name'] ?? null;

            return $tag !== null && $tag !== '' ? $tag : null;
        } catch (\Exception $e) {
            $this->logger->debug('[RemoteVersionService:getLatestRelease]::Failed', [
                'repository' => $repository,
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Milestone GitHub ouvert le plus récemment mis à jour (titre), ou null.
     */
    public function getLatestOpenMilestone(string $repository): ?string
    {
        [$owner, $name] = $this->parseRepository($repository);
        if ($owner === null) {
            return null;
        }

        try {
            $response = $this->httpClient->request('GET',
                sprintf('https://api.github.com/repos/%s/%s/milestones?state=open&per_page=100', $owner, $name),
                $this->githubOptions()
            );
            $data = json_decode($response->getContent(), true);
            if (!is_array($data)) {
                return null;
            }

            $latest = null;
            foreach ($data as $milestone) {
                $updatedAt = $milestone['updated_at'] ?? '';
                if ($latest === null || strcmp($updatedAt, $latest['updated_at'] ?? '') > 0) {
                    $latest = $milestone;
                }
            }

            return $latest['title'] ?? null;
        } catch (\Exception $e) {
            $this->logger->debug('[RemoteVersionService:getLatestOpenMilestone]::Failed', [
                'repository' => $repository,
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Interroge un worker en SSH : branche, version (git describe) et branche
     * d'origine (merge-base). Retourne null si injoignable.
     */
    public function probeWorkerVersion(string $ip): ?array
    {
        $connection = $this->connectWorker($ip);
        if ($connection === false) {
            return null;
        }

        try {
            $dir = escapeshellarg($this->sshWorkerDirectory);
            $command = sprintf(
                'set -o pipefail; '
                // Chemin réel (le déploiement peut être un lien symbolique) et
                // safe.directory via GIT_CONFIG_* : le repo peut être
                // propriétaire d\'un autre utilisateur (« dubious ownership »)
                // et le home du user SSH n\'est pas toujours writable.
                . 'real=$(readlink -f %s 2>/dev/null || echo %s); '
                . 'export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="$real"; '
                . 'branch=$(git -C "$real" rev-parse --abbrev-ref HEAD 2>/dev/null); '
                . 'version=$(git -C "$real" describe --tags --always --dirty 2>/dev/null); '
                . 'dev_mb=$(git -C "$real" merge-base dev HEAD 2>/dev/null); '
                . 'master_mb=$(git -C "$real" merge-base master HEAD 2>/dev/null); '
                . 'dev_date=$(git -C "$real" log -1 --format=%%ct "$dev_mb" 2>/dev/null || echo 0); '
                . 'master_date=$(git -C "$real" log -1 --format=%%ct "$master_mb" 2>/dev/null || echo 0); '
                . 'if [ "$branch" = "dev" ] || [ "$branch" = "master" ]; then origin="$branch"; '
                . 'elif [ -n "$dev_date" ] && [ -n "$master_date" ]; then '
                . 'if [ "$dev_date" -ge "$master_date" ]; then origin=dev; else origin=master; fi; '
                . 'elif [ -n "$dev_mb" ]; then origin=dev; '
                . 'elif [ -n "$master_mb" ]; then origin=master; else origin=unknown; fi; '
                . 'behind_dev=$(git -C "$real" rev-list --count HEAD..origin/dev 2>/dev/null || echo -1); '
                . 'behind_master=$(git -C "$real" rev-list --count HEAD..origin/master 2>/dev/null || echo -1); '
                . 'printf "%%s\\n%%s\\n%%s\\n%%s\\n%%s\\n" "$branch" "$version" "$origin" "$behind_dev" "$behind_master"',
                $dir, $dir
            );

            $output = $this->executeRemoteCommand($connection, $command);
            $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn($l) => $l !== ''));
            if (count($lines) < 2) {
                $this->logger->warning('[RemoteVersionService:probeWorkerVersion]::Unexpected output', [
                    'worker' => $ip,
                    'output' => $output,
                ]);

                return null;
            }

            $toCountOrNull = static function ($value): ?int {
                return is_numeric($value) && (int) $value >= 0 ? (int) $value : null;
            };

            return [
                'branch' => $lines[0],
                'version' => $lines[1],
                'origin_branch' => $lines[2] ?? 'unknown',
                'behind_dev' => $toCountOrNull($lines[3] ?? null),
                'behind_master' => $toCountOrNull($lines[4] ?? null),
            ];
        } finally {
            @ssh2_disconnect($connection);
        }
    }

    /**
     * La version locale couvre-t-elle la référence disponible ?
     * Gère les suffixes git describe : 2.5.0-3-gabc (3 commits après le tag)
     * ou -dirty.
     */
    public function isLocalUpToDate(string $localVersion, string $referenceVersion): bool
    {
        $localVersion = trim($localVersion);
        $referenceVersion = trim($referenceVersion);
        if ($localVersion === '' || $referenceVersion === '') {
            return false;
        }

        // Suffixe -dirty d'abord, puis 2.5.0-3-gabcdef -> tag 2.5.0 + 3 commits
        $base = str_ends_with($localVersion, '-dirty')
            ? substr($localVersion, 0, -6)
            : $localVersion;

        if (preg_match('/^(?P<tag>[0-9][0-9A-Za-z.\-]*?)-(?P<ahead>\d+)-g[0-9a-f]+$/', $base, $m)) {
            $localTag = $m['tag'];
            $ahead = (int) $m['ahead'];
        } else {
            $localTag = $base;
            $ahead = 0;
        }

        if ($localTag === $referenceVersion) {
            return true; // même tag (les commits d'avance sont un bonus)
        }

        return version_compare($localTag, $referenceVersion, '>=');
    }

    /**
     * Nombre de commits dont HEAD est en retard sur $remoteBranch, ou null si
     * la branche distante est introuvable. Vérification locale, sans réseau.
     */
    private function countCommitsBehind(string $remoteBranch): ?int
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            'git rev-list --count HEAD..' . escapeshellarg($remoteBranch),
            $descriptors,
            $pipes,
            $this->projectDir
        );
        if (!is_resource($process)) {
            return null;
        }
        fclose($pipes[0]);
        $output = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || !is_numeric($output)) {
            return null;
        }

        return (int) $output;
    }

    /**
     * Libellé local pour l'affichage (login, page Update).
     */
    private function formatLocalLabel(string $branch, string $originBranch, string $versionFile): string
    {
        if ($branch === 'dev' || $branch === 'master') {
            return $versionFile . ' (' . $branch . ')';
        }

        return $versionFile . ' (branche issue de ' . $originBranch . ')';
    }

    private function buildTooltip(array $front, array $workers): string
    {
        $parts = [];
        if (!empty($front['update_available'])) {
            $parts[] = 'Front : ' . ($front['remote'] ?? 'nouvelle version') . ' disponible';
        }
        $total = count($workers);
        $toUpdate = 0;
        foreach ($workers as $worker) {
            if (!empty($worker['update_available'])) {
                $toUpdate++;
            }
        }
        if ($total > 0) {
            $parts[] = $toUpdate > 0
                ? sprintf('Workers : %d/%d à mettre à jour', $toUpdate, $total)
                : 'Workers : à jour';
        }

        return implode(' — ', $parts);
    }

    private function connectWorker(string $ip)
    {
        $connection = @ssh2_connect($ip, (int) $this->sshPort, null, ['timeout' => self::SSH_TIMEOUT]);
        if (!$connection) {
            $this->logger->debug('[RemoteVersionService:connectWorker]::Connection failed', ['worker' => $ip]);

            return false;
        }

        try {
            if ($this->sshPublicKey !== '' && $this->sshPrivateKey !== ''
                && file_exists($this->sshPublicKey) && file_exists($this->sshPrivateKey)
            ) {
                if (@ssh2_auth_pubkey_file($connection, $this->sshUser, $this->sshPublicKey, $this->sshPrivateKey)) {
                    return $connection;
                }
            }
        } catch (\Exception $e) {
            // fallback sur le mot de passe
        }

        if (@ssh2_auth_password($connection, $this->sshUser, $this->sshPasswd)) {
            return $connection;
        }

        @ssh2_disconnect($connection);
        $this->logger->debug('[RemoteVersionService:connectWorker]::Authentication failed', ['worker' => $ip]);

        return false;
    }

    private function executeRemoteCommand($connection, string $command): string
    {
        $stream = @ssh2_exec($connection, $command . ' 2>&1');
        if (!$stream) {
            throw new \RuntimeException('SSH execution failed');
        }
        stream_set_blocking($stream, true);
        $output = (string) stream_get_contents($stream);
        fclose($stream);

        return $output;
    }

    private function githubOptions(): array
    {
        return [
            'timeout' => self::HTTP_TIMEOUT,
            'max_duration' => self::HTTP_TIMEOUT + 1.0,
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'User-Agent' => 'remotelabz-update-check',
            ],
        ];
    }

    /**
     * Extrait owner/name depuis une URL GitHub.
     *
     * @return array{0:?string,1:?string}
     */
    private function parseRepository(string $repository): array
    {
        if (preg_match('#github\.com[/:]([^/]+)/([^/\#?]+?)(?:\.git)?$#i', $repository, $m)) {
            return [$m[1], $m[2]];
        }

        return [null, null];
    }
}
