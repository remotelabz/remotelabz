<?php

namespace App\Service\Monitor;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use App\Repository\LabInstanceRepository;
use App\Bridge\Network\IPTools;

class WorkerServiceMonitor extends AbstractServiceMonitor
{
    protected $workerServer;
    protected $workerPort;
    private $logger;
    private $labInstanceRepository;
    private $publicKeyFile;
    private $privateKeyFile;
    private $sshUser;
    private $sshPassword;
    private $sshPort;
    private $lastError = '';
    protected $healthCheckAttempts = 6;
    protected $healthCheckDelayMs = 500;

    public function __construct(
        string $workerPort,
        string $workerServer,
        string $publicKeyFile,
        string $privateKeyFile,
        string $sshUser,
        string $sshPassword,
        LabInstanceRepository $labInstanceRepository,
        ?LoggerInterface $logger = null,
        string $sshPort = '22'
    ) {
        $this->workerPort = $workerPort;
        $this->workerServer = $workerServer;
        $this->sshUser = $sshUser;
        $this->sshPassword = $sshPassword;
        $this->publicKeyFile = $publicKeyFile;
        $this->privateKeyFile = $privateKeyFile;
        $this->sshPort = $sshPort;
        $this->labInstanceRepository = $labInstanceRepository;
        $this->logger = $logger ?: new NullLogger();
    }

    public static function getServiceName(): string
    {
        return 'remotelabz-worker';
    }

    public function getServiceSubName(): string
    {
        return $this->workerServer;
    }

    public function start()
    {
        $this->lastError = '';
        $this->logger->info("Try to start remotelabz-worker service worker: ".$this->workerServer. " Port: ".$this->workerPort);

        $connection = null;
        try {
            $connection = $this->ssh(
                $this->workerServer,
                $this->sshPort,
                $this->sshUser,
                $this->sshPassword,
                $this->publicKeyFile,
                $this->privateKeyFile
            );
            // -n : sudo échoue immédiatement (« a password is required ») au lieu
            // du message TTY si la règle NOPASSWD est absente côté worker
            $cmd = "sudo -n systemctl restart remotelabz-worker";
            $this->executeRemoteCommand($connection, $cmd);
            ssh2_disconnect($connection);
            $connection = null;

            // Un restart systemctl réussi (code 0) ne garantit pas que le
            // worker répond réellement : on vérifie le healthcheck HTTP avant
            // d'annoncer un succès à l'administrateur.
            $this->waitForHealthyWorker();
            $this->logger->info("remotelabz-worker service started with ssh on ".$this->workerServer);

            //Looking for all routes to lab on this worker
            $labinstances = $this->labInstanceRepository->findBy(['workerIp' => $this->workerServer]);
            foreach ($labinstances as $labinstance) {
                $network = $labinstance->getNetwork();
                $this->logger->debug("Network for lab ".$labinstance->getLab()->getName()." is ".$network);
                //route exists?
                if (IPTools::routeExists($network)) {
                    $this->logger->debug("Route to ".$network." exists, via ".$this->workerServer);
                } else {
                    $this->logger->debug("Route to ".$network." doesn't exist, via ".$this->workerServer);
                    if (IPTools::routeAdd($network, $this->workerServer)) {
                        $this->logger->info("Route to ".$network." via ".$this->workerServer. " added");
                    }
                }
            }

            return true;
        } catch (\Throwable $e) {
            if ($connection) {
                @ssh2_disconnect($connection);
            }
            $this->lastError = $e->getMessage();
            $this->logger->error("Error to start remotelabz-worker service on ".$this->workerServer." with ssh: ".$e->getMessage());
            return false;
        }
    }

    public function stop()
    {
        $this->lastError = '';
        $this->logger->info("Try to stop remotelabz-worker service worker: ".$this->workerServer. " Port: ".$this->workerPort);

        $this->logger->debug("[WorkerServiceMonitor:stop]::Try to use ssh with pubkey ",
            [
                "publicKeyFile" => $this->publicKeyFile,
                "privateKeyFile" => $this->privateKeyFile,
                "sshUser" => $this->sshUser
            ]);

        $connection = null;
        try {
            $connection = $this->ssh(
                $this->workerServer,
                $this->sshPort,
                $this->sshUser,
                $this->sshPassword,
                $this->publicKeyFile,
                $this->privateKeyFile
            );
            // -n : sudo échoue immédiatement (« a password is required ») au lieu
            // du message TTY si la règle NOPASSWD est absente côté worker
            $cmd = "sudo -n systemctl stop remotelabz-worker";
            $this->executeRemoteCommand($connection, $cmd);
            ssh2_disconnect($connection);
            $connection = null;
            $this->logger->info("remotelabz-worker service stopped with ssh on ".$this->workerServer);
            return true;
        } catch (\Throwable $e) {
            if ($connection) {
                @ssh2_disconnect($connection);
            }
            $this->lastError = $e->getMessage();
            $this->logger->error("Failed to stop service via ssh: ".$e->getMessage());
            return false;
        }
    }

    public function isStarted(): array
    {
        $client = new Client();
        $url = 'http://'.$this->workerServer.':'.$this->workerPort.'/healthcheck';
        try {
            $response = $client->get($url, ['timeout' => 3]);
        } catch (Exception $e) {
            return array(
                "power" => (bool) false,
                "error_code" => 1,
                "service" => $this->describeHttpException($e)
            );
        }

        $health = json_decode($response->getBody()->getContents(), true);

        if (!is_array($health) || !isset($health['remotelabz-worker']['isStarted'])) {
            return array(
                "power" => false,
                "error_code" => 1,
                "service" => "Invalid healthcheck response"
            );
        }

        return array(
            "power" => (bool) true,
            "error_code" => 0,
            "service" => (bool) $health['remotelabz-worker']['isStarted']
        );
    }

    /**
     * Attend que le healthcheck HTTP du worker confirme que le service
     * remotelabz-worker est démarré. Lève une exception avec la dernière
     * erreur constatée sinon.
     */
    private function waitForHealthyWorker(): void
    {
        $lastError = 'Healthcheck did not report remotelabz-worker as started';

        for ($attempt = 0; $attempt < $this->healthCheckAttempts; $attempt++) {
            $result = $this->isStarted();

            if (($result['power'] ?? false) === true && ($result['service'] ?? false) === true) {
                return;
            }

            if (($result['power'] ?? false) === true) {
                $lastError = 'Worker HTTP API is reachable, but remotelabz-worker is reported as stopped.';
            } else {
                $lastError = (string) ($result['service'] ?? $lastError);
            }

            if ($attempt < $this->healthCheckAttempts - 1 && $this->healthCheckDelayMs > 0) {
                usleep($this->healthCheckDelayMs * 1000);
            }
        }

        throw new Exception('Worker healthcheck still failing after restart: '.$lastError);
    }

    /**
     * Produit un message concis pour une erreur HTTP du healthcheck au lieu
     * d'exposer toute la page d'erreur renvoyée par le worker.
     */
    private function describeHttpException(Exception $e): string
    {
        if ($e instanceof RequestException && $e->hasResponse()) {
            $response = $e->getResponse();
            $message = 'HTTP '.$response->getStatusCode().' '.$response->getReasonPhrase();

            $debug = $response->getHeaderLine('X-Debug-Exception');
            if ($debug !== '') {
                $debug = (string) preg_replace('/\s+/', ' ', trim(strip_tags(urldecode($debug))));
                if ($debug !== '') {
                    $message .= ': '.$debug;
                }
            }

            return $message;
        }

        return $e->getMessage();
    }

    /**
     * Fonction pour se connecter à un serveur distant via SSH en utilisant une clé privée
     * (avec repli sur l'authentification par mot de passe).
     *
     * @param string $host            L'adresse IP ou le nom de domaine du serveur distant.
     * @param int    $port            Le port SSH.
     * @param string $username        Le nom d'utilisateur SSH.
     * @param string $password        Le mot de passe SSH (utilisé en repli).
     * @param string $publicKeyFile   Le chemin vers la clé publique.
     * @param string $privateKeyFile  Le chemin vers la clé privée.
     * @return resource               La connexion SSH authentifiée.
     * @throws Exception              Lève une exception en cas d'échec de connexion ou d'authentification.
     */
    function ssh($host, $port, $username, $password, $publicKeyFile, $privateKeyFile)
    {
        $connection = @ssh2_connect($host, (int) $port, null, ['timeout' => 5]);
        if (!$connection) {
            throw new Exception('Échec de la connexion au serveur distant.');
        }
        $this->logger->debug("[WorkerServiceMonitor:ssh]::Starting ssh connection");

        // Authentification avec la clé privée
        if ($publicKeyFile !== '' && $privateKeyFile !== ''
            && file_exists($publicKeyFile) && file_exists($privateKeyFile)) {
            $this->logger->debug("[WorkerServiceMonitor:ssh]::Try to authenticate with pubkey ".$publicKeyFile);
            try {
                if (@ssh2_auth_pubkey_file($connection, $username, $publicKeyFile, $privateKeyFile)) {
                    $this->logger->debug("[WorkerServiceMonitor:ssh]::Authentication with pubkey successfull");
                    return $connection;
                }
                $this->logger->debug("[WorkerServiceMonitor:ssh]::Authentication with pubkey failed");
            } catch (\Throwable $e) {
                $this->logger->debug("[WorkerServiceMonitor:ssh]::Authentication with pubkey failed: ".$e->getMessage());
            }
        } else {
            $this->logger->debug("[WorkerServiceMonitor:ssh]::Public or private key file not found, skipping pubkey authentication");
        }

        // Repli sur l'authentification par mot de passe
        $this->logger->debug("[WorkerServiceMonitor:ssh]::Test with authentication password");
        try {
            if (@ssh2_auth_password($connection, $username, $password)) {
                $this->logger->debug("[WorkerServiceMonitor:ssh]::Authentication with password successfull");
                return $connection;
            }
        } catch (\Throwable $e) {
            $this->logger->debug("[WorkerServiceMonitor:ssh]::Authentication with password failed: ".$e->getMessage());
        }

        @ssh2_disconnect($connection);
        throw new Exception('SSH authentication failed for '.$username.'@'.$host);
    }

    /**
     * Exécute une commande sur un serveur distant via une connexion SSH authentifiée.
     *
     * @param resource $connection    Une connexion SSH authentifiée.
     * @param string   $command       La commande à exécuter sur le serveur distant.
     * @return bool                   true si la commande s'est terminée avec le code 0.
     * @throws Exception              Lève une exception en cas d'échec d'exécution.
     */
    function executeRemoteCommand($connection, $command)
    {
        $marker = '__REMOTELABZ_EXIT_CODE__';
        $wrappedCommand = $command.' 2>&1; printf "\n'.$marker.':%s\n" "$?"';

        $stream = @ssh2_exec($connection, $wrappedCommand);
        if (!$stream) {
            throw new Exception('Command execution failed');
        }

        stream_set_blocking($stream, true);
        $output = (string) stream_get_contents($stream);
        fclose($stream);

        $this->logger->debug("[WorkerServiceMonitor:executeRemoteCommand]::Command output", [
            "command" => $command,
            "output" => trim($output)
        ]);

        if (preg_match('/'.$marker.':(\d+)\s*$/', $output, $matches)) {
            $exitCode = (int) $matches[1];
            if ($exitCode !== 0) {
                throw new Exception('Remote command failed with exit code '.$exitCode.': '.trim($output));
            }
            return true;
        }

        throw new Exception('Unable to determine remote command exit code');
    }

    /**
     * Renvoie le dernier message d'erreur rencontré par start()/stop()
     * (vide si aucune erreur, ou si la dernière opération a réussi).
     */
    public function getLastError(): string
    {
        return $this->lastError;
    }
}
