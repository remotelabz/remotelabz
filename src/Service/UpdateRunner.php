<?php

namespace App\Service;

use App\Repository\ConfigWorkerRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Déclenche les mises à jour (front + workers) et agrège leur statut pour la
 * page Update.
 *
 *  - Front : sudo -n /opt/remotelabz/bin/remotelabz-update.sh en arrière-plan,
 *    statut local var/update-status.json.
 *  - Workers : sudo -n …/remotelabz-worker-update.sh en arrière-plan via SSH,
 *    statut lu sur le worker (var/update-status.json) lors du polling.
 *
 * Règles :
 *  - une seule update à la fois par cible (verrou sur le fichier de statut) ;
 *  - ordre imposé : le front doit être à jour (ou en cours) avant de pouvoir
 *    mettre à jour les workers (contrôlé dans le controller).
 */
class UpdateRunner
{
    private const WORKER_STATUS_CACHE_TTL = 10; // secondes

    private $logger;
    private $cache;
    private $projectDir;
    private $configWorkerRepository;
    private $remoteVersionService;
    private $sshUser;
    private $sshPasswd;
    private $sshPrivateKey;
    private $sshPublicKey;
    private $sshPort;
    private $sshWorkerDirectory;

    public function __construct(
        LoggerInterface $logger,
        CacheInterface $cache,
        string $projectDir,
        ConfigWorkerRepository $configWorkerRepository,
        RemoteVersionService $remoteVersionService,
        string $sshUser,
        string $sshPasswd,
        string $sshPrivateKey,
        string $sshPublicKey,
        string $sshPort,
        string $sshWorkerDirectory
    ) {
        $this->logger = $logger;
        $this->cache = $cache;
        $this->projectDir = $projectDir;
        $this->configWorkerRepository = $configWorkerRepository;
        $this->remoteVersionService = $remoteVersionService;
        $this->sshUser = $sshUser;
        $this->sshPasswd = $sshPasswd;
        $this->sshPrivateKey = $sshPrivateKey;
        $this->sshPublicKey = $sshPublicKey;
        $this->sshPort = $sshPort ?: 22;
        $this->sshWorkerDirectory = $sshWorkerDirectory;
    }

    private function statusFile(): string
    {
        return $this->projectDir . '/var/update-status.json';
    }

    private function frontLog(): string
    {
        return $this->projectDir . '/var/log/update-front.log';
    }

    /**
     * IPs des workers connus (tous, pas seulement les available).
     */
    public function getWorkerIps(): array
    {
        $ips = [];
        foreach ($this->configWorkerRepository->findAll() as $configWorker) {
            $ip = $configWorker->getIPv4();
            if ($ip && !isset($ips[$ip])) {
                $ips[$ip] = (bool) $configWorker->getAvailable();
            }
        }

        return $ips;
    }

    /**
     * État courant de la mise à jour du front : running | done | error | idle.
     */
    public function getFrontUpdateState(): string
    {
        return $this->readLocalStatus()['front']['state'] ?? 'idle';
    }

    /**
     * Lancement de la mise à jour du front.
     *
     * @return array{ok:bool,message:string}
     */
    public function startFrontUpdate(): array
    {
        $status = $this->readLocalStatus();
        if (($status['front']['state'] ?? null) === 'running') {
            return ['ok' => false, 'message' => 'Une mise à jour du front est déjà en cours.'];
        }

        // Pré-vérification sudo (sans exécuter) : message explicite si la
        // règle REMOTELABZ_UPDATE n'est pas installée sur le front.
        $probe = new Process(['sudo', '-n', '-l', '/bin/bash', $this->projectDir . '/bin/remotelabz-update.sh']);
        $probe->setTimeout(5);
        $probe->run();
        if (!$probe->isSuccessful()) {
            return ['ok' => false, 'message' =>
                'Droits sudo insuffisants : installez la règle REMOTELABZ_UPDATE '
                . '(voir la note de déploiement dans doc/update-available-indicator.md).'];
        }

        // Écriture du statut « running » par le script lui-même ; on marque
        // simplement le verrou local pour refuser un second clic pendant que
        // le script démarre (quelques secondes).
        $this->writeLocalStatus('front', ['state' => 'running', 'started_at' => date('c')]);

        $log = escapeshellarg($this->frontLog());
        $script = escapeshellarg($this->projectDir . '/bin/remotelabz-update.sh');
        $cmd = sprintf('nohup sudo -n /bin/bash %s >> %s 2>&1 & disown', $script, $log);

        $process = new Process(['/bin/bash', '-c', $cmd]);
        $process->setTimeout(10);
        $process->run();

        if (!$process->isSuccessful()) {
            $this->writeLocalStatus('front', ['state' => 'error', 'started_at' => date('c'), 'finished_at' => date('c'), 'exit_code' => -1]);
            return ['ok' => false, 'message' => 'Impossible de lancer le processus de mise à jour du front.'];
        }

        $this->logger->info('[UpdateRunner:startFrontUpdate]::Front update launched');

        return ['ok' => true, 'message' => 'Mise à jour du front lancée.'];
    }

    /**
     * Lancement de la mise à jour d'un worker (en arrière-plan sur le worker).
     *
     * @return array{ok:bool,message:string}
     */
    public function startWorkerUpdate(string $ip): array
    {
        $remote = $this->probeWorkerStatus($ip);
        if ($remote === null) {
            return ['ok' => false, 'message' => sprintf('Worker %s injoignable en SSH.', $ip)];
        }
        if (($remote['status']['state'] ?? null) === 'running') {
            return ['ok' => false, 'message' => sprintf('Une mise à jour du worker %s est déjà en cours.', $ip)];
        }

        $dir = escapeshellarg($this->sshWorkerDirectory);
        $command = sprintf(
            'nohup sudo -n /bin/bash %s/bin/remotelabz-worker-update.sh >> %s/var/log/update.log 2>&1 & disown; '
            . 'sleep 1; '
            . 'if pgrep -f remotelabz-worker-update.sh >/dev/null; then echo REMOTELABZ_UPDATE_STARTED; '
            . 'else echo REMOTELABZ_UPDATE_FAILED; fi',
            $dir, $dir
        );

        $connection = $this->connectWorker($ip);
        if ($connection === false) {
            return ['ok' => false, 'message' => sprintf('Worker %s injoignable en SSH.', $ip)];
        }

        try {
            $output = $this->executeRemoteCommand($connection, $command);
        } finally {
            @ssh2_disconnect($connection);
        }

        if (str_contains($output, 'REMOTELABZ_UPDATE_STARTED')) {
            $this->logger->info('[UpdateRunner:startWorkerUpdate]::Worker update launched', ['worker' => $ip]);

            return ['ok' => true, 'message' => sprintf('Mise à jour du worker %s lancée.', $ip)];
        }

        $this->logger->error('[UpdateRunner:startWorkerUpdate]::Launch failed', ['worker' => $ip, 'output' => $output]);

        return ['ok' => false, 'message' =>
            'Échec du lancement sur ' . $ip . ' : ' . trim($output)
            . ' (règle sudoers REMOTELABZ_UPDATE à installer, voir doc/update-available-indicator.md)'];
    }

    /**
     * Statut agrégé pour le polling de la page Update.
     *
     * @return array{front:array,workers:array<string,array>}
     */
    public function getStatus(): array
    {
        $status = $this->readLocalStatus();
        $front = $status['front'] ?? ['state' => 'idle'];
        if ($front['state'] === 'running') {
            // Le script peut avoir été tué sans avoir écrit son statut final.
            $front['log_tail'] = $this->tailLocalLog($this->frontLog(), 10);
        }

        $workers = [];
        foreach ($this->getWorkerIps() as $ip => $available) {
            $remote = $this->probeWorkerStatus($ip);
            $workers[$ip] = [
                'available' => $available,
                'reachable' => $remote !== null,
                'status' => $remote['status'] ?? ['state' => 'idle'],
                'log_tail' => $remote['log_tail'] ?? '',
            ];
        }

        return ['front' => $front, 'workers' => $workers];
    }

    /**
     * Probing SSH d'un worker : statut + log de fin (cache 10 s).
     *
     * @return array{status:array,log_tail:string}|null
     */
    public function probeWorkerStatus(string $ip): ?array
    {
        return $this->cache->get('worker_update_status_' . $ip, function () use ($ip) {
            $connection = $this->connectWorker($ip);
            if ($connection === false) {
                return null;
            }

            try {
                $dir = escapeshellarg($this->sshWorkerDirectory);
                $command = sprintf(
                    'status=$(cat %s/var/update-status.json 2>/dev/null); '
                    . 'if [ -n "$status" ]; then printf "%%s" "$status"; else printf "{%%}"; fi; '
                    . 'printf "\\n__LOG__\\n"; '
                    . 'tail -n 10 %s/var/log/update.log 2>/dev/null; '
                    . 'printf "\\n__DONE__"',
                    $dir, $dir
                );
                $output = $this->executeRemoteCommand($connection, $command);
            } finally {
                @ssh2_disconnect($connection);
            }

            $parts = explode("\n__LOG__\n", $output, 2);
            $rawStatus = trim($parts[0]);
            $logTail = $parts[1] ?? '';
            $logTail = trim(substr($logTail, 0, -strlen('__DONE__')));

            $status = json_decode($rawStatus, true);
            if (!is_array($status) || !isset($status['worker'])) {
                $status = ['worker' => ['state' => 'idle']];
            }

            return ['status' => $status['worker'], 'log_tail' => $logTail];
        }, [], ['lifetime' => self::WORKER_STATUS_CACHE_TTL]);
    }

    private function readLocalStatus(): array
    {
        $file = $this->statusFile();
        if (!file_exists($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    private function writeLocalStatus(string $key, array $entry): void
    {
        $file = $this->statusFile();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $data = $this->readLocalStatus();
        $data[$key] = array_merge($data[$key] ?? [], $entry);
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    }

    private function tailLocalLog(string $file, int $lines): string
    {
        if (!file_exists($file)) {
            return '';
        }
        $content = (string) @file_get_contents($file);
        $linesArr = array_values(array_filter(explode("\n", $content), fn($l) => trim($l) !== ''));

        return implode("\n", array_slice($linesArr, -$lines));
    }

    private function connectWorker(string $ip)
    {
        $connection = @ssh2_connect($ip, (int) $this->sshPort, null, ['timeout' => 5]);
        if (!$connection) {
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
}
