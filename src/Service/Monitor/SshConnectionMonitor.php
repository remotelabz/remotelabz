<?php

namespace App\Service\Monitor;

use Exception;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use App\Repository\ConfigWorkerRepository;

class SshConnectionMonitor implements ServiceMonitorInterface
{
    private $logger;
    private $configWorkerRepository;
    private $sshUser;
    private $sshPassword;
    private $publicKeyFile;
    private $privateKeyFile;
    private $sshPort;

    public function __construct(
        string $sshUser,
        string $sshPassword,
        string $publicKeyFile,
        string $privateKeyFile,
        string $sshPort,
        ConfigWorkerRepository $configWorkerRepository,
        ?LoggerInterface $logger = null
    ) {
        $this->sshUser = $sshUser;
        $this->sshPassword = $sshPassword;
        $this->publicKeyFile = $publicKeyFile;
        $this->privateKeyFile = $privateKeyFile;
        $this->sshPort = $sshPort;
        $this->configWorkerRepository = $configWorkerRepository;
        $this->logger = $logger ?: new NullLogger();
    }

    public static function getServiceName(): string
    {
        return 'ssh-connection-check';
    }

    /**
     * Check SSH connectivity to all enabled workers
     * Disabled workers are not tested, they are reported with a 'disabled' status
     * Returns an array with worker IPs as keys and connection status as values
     */
    public function isStarted()
    {
        $results = [];
        
        // Get all unique worker IPs from the worker configuration
        $configWorkers = $this->configWorkerRepository->findAll();
        
        foreach ($configWorkers as $configWorker) {
            $workerIp = $configWorker->getIPv4();
            if (!$workerIp || isset($results[$workerIp])) {
                continue;
            }

            // Disabled workers must not be probed
            if (!$configWorker->getAvailable()) {
                $results[$workerIp] = [
                    'status' => null,
                    'disabled' => true,
                    'method' => null,
                    'error' => null,
                    'sudo' => null,
                    'sudo_error' => null
                ];
                continue;
            }

            $results[$workerIp] = $this->testSshConnection($workerIp);
        }

        return $results;
    }

    /**
     * Test SSH connection to a specific worker
     */
    private function testSshConnection(string $host): array
    {
        try {
            // @ silences the "Unable to connect" warning raised by ssh2_connect
            $connection = @ssh2_connect($host, $this->sshPort, null, ['timeout' => 5]);
            
            if (!$connection) {
                $this->logger->warning("SSH connection failed to {$host}");
                return [
                    'status' => false,
                    'method' => null,
                    'error' => 'Connection failed',
                    'sudo' => null,
                    'sudo_error' => null
                ];
            }

            // Try public key authentication first
            if (file_exists($this->publicKeyFile) && file_exists($this->privateKeyFile)) {
                try {
                    if (@ssh2_auth_pubkey_file($connection, $this->sshUser, $this->publicKeyFile, $this->privateKeyFile)) {
                        $this->logger->info("SSH connection successful to {$host} using public key");
                        $sudo = $this->testSudoCapability($host, $connection);
                        ssh2_disconnect($connection);
                        return [
                            'status' => true,
                            'method' => 'pubkey',
                            'error' => null,
                            'sudo' => $sudo['ok'],
                            'sudo_error' => $sudo['error']
                        ];
                    }
                } catch (Exception $e) {
                    $this->logger->debug("[SshConnectionMonitor:testSshConnection]::Public key authentication failed for {$host}: " . $e->getMessage());
                }
            }

            // Try password authentication as fallback
            try {
                if (@ssh2_auth_password($connection, $this->sshUser, $this->sshPassword)) {
                    $this->logger->info("SSH connection successful to {$host} using password");
                    $sudo = $this->testSudoCapability($host, $connection);
                    ssh2_disconnect($connection);
                    return [
                        'status' => true,
                        'method' => 'password',
                        'error' => null,
                        'sudo' => $sudo['ok'],
                        'sudo_error' => $sudo['error']
                    ];
                }
            } catch (Exception $e) {
                $this->logger->warning("Password authentication failed for {$host}: " . $e->getMessage());
            }

            ssh2_disconnect($connection);
            return [
                'status' => false,
                'method' => null,
                'error' => 'Authentication failed',
                'sudo' => null,
                'sudo_error' => null
            ];

        } catch (Exception $e) {
            $this->logger->error("SSH connection error to {$host}: " . $e->getMessage());
            return [
                'status' => false,
                'method' => null,
                'error' => $e->getMessage(),
                'sudo' => null,
                'sudo_error' => null
            ];
        }
    }

    /**
     * Vérifie que l'utilisateur SSH peut exécuter la commande du front
     * (sudo systemctl sur remotelabz-worker) sans mot de passe.
     * Sans règle NOPASSWD côté worker, sudo refuse (pas de TTY en ssh2_exec)
     * et le résultat expose l'erreur pour la console admin.
     *
     * @param string   $host       IP du worker (pour les logs).
     * @param resource $connection Une connexion SSH authentifiée (restée ouverte).
     * @return array['ok' => bool, 'error' => ?string]
     */
    private function testSudoCapability(string $host, $connection): array
    {
        $stream = @ssh2_exec(
            $connection,
            'sudo -n systemctl status remotelabz-worker 2>&1; printf "__RC__:%s\n" "$?"'
        );

        if (!$stream) {
            return ['ok' => false, 'error' => 'sudo check: unable to run remote command'];
        }

        stream_set_blocking($stream, true);
        $output = trim((string) stream_get_contents($stream));
        fclose($stream);

        if (!preg_match('/__RC__:(\d+)\s*$/', $output, $matches)) {
            return ['ok' => false, 'error' => 'sudo check: unable to determine exit code'];
        }

        $rc = (int) $matches[1];
        // Codes de sortie systemctl : 0 (active), 3 (inactive), 4 (unité inconnue) => sudo fonctionnel
        if (in_array($rc, [0, 3, 4], true)) {
            return ['ok' => true, 'error' => null];
        }

        $error = $output !== '' ? $output : 'sudo check failed (rc '.$rc.')';
        $this->logger->warning("Sudo capability check failed on {$host}: " . $error);

        return ['ok' => false, 'error' => $error];
    }

    /**
     * Not applicable for this monitor
     */
    public function start()
    {
        $this->logger->info("SSH Connection Monitor: start() is not applicable");
        return true;
    }

    /**
     * Not applicable for this monitor
     */
    public function stop()
    {
        $this->logger->info("SSH Connection Monitor: stop() is not applicable");
        return true;
    }

    /**
     * Get detailed SSH status for a specific worker
     */
    public function getWorkerStatus(string $workerIp): array
    {
        return $this->testSshConnection($workerIp);
    }
}