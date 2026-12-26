<?php

namespace App\Service\Monitor;

use App\Repository\UserRepository;
use App\Service\NotificationService;
use App\Service\UploadConfigChecker;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Moniteur de la configuration d'upload : interroge l'endpoint
 * /api/uploads/check (SAPI web) pour détecter toute régression de
 * configuration PHP (upload_max_filesize, post_max_size, max_input_time,
 * tmp dir, espace disque) et alerte les administrateurs.
 *
 * Lancé périodiquement par le route-monitor (toutes les 5 minutes) et à la
 * main via `app:uploads:check`. Si l'endpoint local est injoignable (Apache
 * arrêté, port changé), repli sur le checker local (valeurs CLI, avec
 * avertissement explicite) pour ne jamais rester aveugle.
 */
class UploadConfigMonitor
{
    /** URL locales candidates pour joindre le SAPI web (port principal, SSL, 80). */
    private const CHECK_PATH = '/api/uploads/check';

    private const CANDIDATE_HOSTS = [
        'http://127.0.0.1:8888',
        'https://127.0.0.1:8443',
        'http://127.0.0.1:80',
        'https://127.0.0.1:443',
    ];

    private const LAST_ALERT_FILE = 'last-alert.json';
    private const DEFAULT_ALERT_COOLDOWN = 3600; // une alerte admin par heure max

    private ClientInterface $httpClient;
    private UploadConfigChecker $checker;
    private NotificationService $notificationService;
    private UserRepository $userRepository;
    private LoggerInterface $logger;
    private string $stateDirectory;
    private int $alertCooldown;

    public function __construct(
        ClientInterface $httpClient,
        UploadConfigChecker $checker,
        NotificationService $notificationService,
        UserRepository $userRepository,
        LoggerInterface $logger,
        string $stateDirectory,
        int $alertCooldown = self::DEFAULT_ALERT_COOLDOWN
    ) {
        $this->httpClient = $httpClient;
        $this->checker = $checker;
        $this->notificationService = $notificationService;
        $this->userRepository = $userRepository;
        $this->logger = $logger;
        $this->stateDirectory = rtrim($stateDirectory, '/');
        $this->alertCooldown = $alertCooldown;
    }

    /**
     * Exécute le contrôle et, en cas de problème, alerte les administrateurs
     * (avec anti-spam : un seul alert par signature pendant le cooldown).
     *
     * @return array rapport de UploadConfigChecker, enrichi de la clé `source`
     */
    public function run(bool $allowAlert = true): array
    {
        $report = $this->fetchReport();

        if (UploadConfigChecker::STATUS_OK !== $report['status']) {
            $this->logger->warning('[UploadConfigMonitor:run]::Upload configuration degraded', [
                'status' => $report['status'],
                'source' => $report['source'] ?? 'unknown',
                'issues' => array_map(fn ($i) => $i['code'], $report['issues']),
            ]);

            if ($allowAlert) {
                $this->alertAdministrators($report);
            }
        } else {
            $this->logger->debug('[UploadConfigMonitor:run]::Upload configuration OK');
        }

        return $report;
    }

    /**
     * Interroge le SAPI web via l'endpoint local ; repli sur le checker local.
     */
    private function fetchReport(): array
    {
        foreach (self::CANDIDATE_HOSTS as $base) {
            try {
                $response = $this->httpClient->get($base.self::CHECK_PATH, [
                    'timeout' => 5,
                    'connect_timeout' => 2,
                    'verify' => false,
                    'http_errors' => false,
                    'follow' => true, // le vhost principal redirige http -> https
                ]);
            } catch (\Throwable $e) {
                continue; // hôte suivant
            }

            if ($response->getStatusCode() !== 200) {
                continue;
            }

            $data = json_decode((string) $response->getBody(), true);
            if (!is_array($data) || !isset($data['status'])) {
                continue;
            }

            $data['source'] = 'web-sapi ('.$base.')';

            return $data;
        }

        // SAPI web injoignable : contrôle local (valeurs CLI) pour ne pas
        // rester sans visibilité, avec un avertissement explicite.
        $report = $this->checker->check();
        $report['source'] = 'local-cli (web SAPI unreachable — values may differ from the web server)';
        $report['issues'][] = [
            'code' => 'web_sapi_unreachable',
            'severity' => 'warning',
            'message' => 'The local /api/uploads/check endpoint is unreachable (Apache down, port changed or firewall) — this report comes from the CLI SAPI and may not reflect the web server',
            'fix' => 'Check the Apache service (systemctl status apache2) and the front ports',
        ];
        if (UploadConfigChecker::STATUS_OK === $report['status']) {
            $report['status'] = UploadConfigChecker::STATUS_WARNING;
        }

        return $report;
    }

    /**
     * Alertes les super-administrateurs, avec anti-spam : une même signature
     * (codes des problèmes) n'est pas re-notifiée pendant le cooldown.
     */
    private function alertAdministrators(array $report): void
    {
        $signature = md5(implode('|', array_map(fn ($i) => $i['code'], $report['issues'])));

        if ($this->isAlertThrottled($signature)) {
            $this->logger->debug('[UploadConfigMonitor:alertAdministrators]::Alert throttled (cooldown)', ['signature' => $signature]);

            return;
        }

        $adminIds = [];
        foreach ($this->userRepository->findByRole('%ROLE_SUPER_ADMINISTRATOR%') as $admin) {
            $adminIds[] = $admin->getId();
        }
        if (empty($adminIds)) {
            $this->logger->warning('[UploadConfigMonitor:alertAdministrators]::No administrator found to notify');

            return;
        }

        $summary = array_map(
            fn ($i) => strtoupper($i['severity']).' '.($i['code']),
            $report['issues']
        );
        $this->notificationService->error(
            $adminIds,
            'Upload configuration degraded: '.implode(', ', $summary).
            ' (run `php bin/console app:uploads:check` for details)',
            null
        );
        $this->rememberAlert($signature);
    }

    private function isAlertThrottled(string $signature): bool
    {
        $state = $this->readState();
        if (!isset($state['signature'], $state['at'])) {
            return false;
        }

        return $state['signature'] === $signature && (time() - (int) $state['at']) < $this->alertCooldown;
    }

    private function rememberAlert(string $signature): void
    {
        try {
            if (!is_dir($this->stateDirectory) && !@mkdir($this->stateDirectory, 0775, true) && !is_dir($this->stateDirectory)) {
                $this->logger->error('[UploadConfigMonitor:rememberAlert]::Cannot create state directory', ['dir' => $this->stateDirectory]);

                return;
            }
            @file_put_contents(
                $this->stateDirectory.'/'.self::LAST_ALERT_FILE,
                json_encode(['signature' => $signature, 'at' => time()]).PHP_EOL,
                LOCK_EX
            );
        } catch (\Throwable $e) {
            $this->logger->error('[UploadConfigMonitor:rememberAlert]::'. $e->getMessage());
        }
    }

    private function readState(): array
    {
        $file = $this->stateDirectory.'/'.self::LAST_ALERT_FILE;
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }
}
