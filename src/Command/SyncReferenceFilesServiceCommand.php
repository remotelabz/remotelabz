<?php

namespace App\Command;

use App\Service\ReferenceFileSyncMailService;
use App\Service\ReferenceFileSyncManager;
use App\Service\ReferenceFileSyncSchedule;
use App\Service\ReferenceFileSyncState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Psr\Log\LoggerInterface;

/*
# Service permanent de synchronisation nocturne des fichiers de référence.
# Lancé par l'unité systemd remotelabz-files-sync.service (Type=simple,
# Restart=always) : le processus reste actif en permanence et planifie lui-même
# ses passages en UTC (01:00 et 04:00, aucun run entre 06:00 et 20:00 UTC).
#
# php bin/console app:files:sync-service
#
# Aucun timer systemd ni cron : ce service est l'unique planificateur des
# copies worker -> worker (voir doc/reference-files-workers-sync.md § 8.1).
*/

#[AsCommand('app:files:sync-service')]
class SyncReferenceFilesServiceCommand extends Command
{
    /** Tranche de sommeil maximale (pour réagir vite aux signaux). */
    private const SLEEP_CHUNK_SECONDS = 1;

    private ReferenceFileSyncManager $syncManager;
    private ReferenceFileSyncState $syncState;
    private ReferenceFileSyncMailService $mailService;
    private LoggerInterface $logger;
    private bool $stopping = false;

    public function __construct(
        ReferenceFileSyncManager $syncManager,
        ReferenceFileSyncState $syncState,
        ReferenceFileSyncMailService $mailService,
        LoggerInterface $logger
    ) {
        parent::__construct();
        $this->syncManager = $syncManager;
        $this->syncState = $syncState;
        $this->mailService = $mailService;
        $this->logger = $logger;
    }

    protected function configure(): void
    {
        $this->setDescription('Service permanent : synchronise les fichiers de référence deux fois par nuit (01:00 et 04:00 UTC, aucun run entre 06:00 et 20:00 UTC)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $stateDirectory = $this->syncState->getStateDirectory();
        $this->syncState->ensureDirectory();

        $this->installSignalHandlers();

        $slots = implode(', ', array_map(
            fn (int $hour) => sprintf('%02d:00', $hour),
            ReferenceFileSyncSchedule::SLOT_HOURS
        ));

        $io->title('Service de synchronisation nocturne des fichiers de référence');
        $io->text(sprintf(
            'Planification UTC : %s (aucun run de %02d:00 à %02d:00), état : %s/state.json, journal : %s/history.jsonl',
            $slots,
            ReferenceFileSyncSchedule::BLOCKED_START_HOUR,
            ReferenceFileSyncSchedule::BLOCKED_END_HOUR,
            $stateDirectory,
            $stateDirectory
        ));
        $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Service started', [
            'slots_utc' => $slots,
            'blocked_start_utc' => sprintf('%02d:00', ReferenceFileSyncSchedule::BLOCKED_START_HOUR),
            'blocked_end_utc' => sprintf('%02d:00', ReferenceFileSyncSchedule::BLOCKED_END_HOUR),
            'state_directory' => $stateDirectory,
        ]);

        while (!$this->stopping) {
            $now = ReferenceFileSyncSchedule::now();
            $state = $this->syncState->getState();
            $lastAttemptAt = $this->parseStateDate($state['last_attempt_at'] ?? null);
            $lastSuccessDate = $state['last_success_date'] ?? null;

            if (ReferenceFileSyncSchedule::isRunDue($now, $lastAttemptAt, $lastSuccessDate)) {
                $this->runNightly($now, $io);
                continue;
            }

            $nextRun = ReferenceFileSyncSchedule::nextActionTime($now, $lastAttemptAt, $lastSuccessDate);
            $io->text(sprintf('Prochain passage : %s UTC', $nextRun->format('Y-m-d H:i:s')));
            $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Waiting for next run', [
                'next_run' => $nextRun->format(\DATE_ATOM),
                'last_success_date' => $lastSuccessDate,
                'last_attempt_at' => $lastAttemptAt?->format(\DATE_ATOM),
            ]);
            if (!$this->sleepUntil($nextRun)) {
                break;
            }
        }

        $io->success('Service arrêté proprement.');
        $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Service stopped');

        return Command::SUCCESS;
    }

    private function runNightly(\DateTimeImmutable $now, SymfonyStyle $io): void
    {
        $startedAt = ReferenceFileSyncSchedule::ensureUtc($now);
        $attemptDate = $startedAt->format('Y-m-d');
        $exitCode = ReferenceFileSyncManager::EXIT_ERROR;
        $status = ReferenceFileSyncState::STATUS_ERROR;
        $error = null;
        $summary = null;

        $io->text(sprintf('Démarrage du run nocturne (%s UTC)', $startedAt->format('Y-m-d H:i:s')));
        $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Nightly run starting', [
            'attempt_date' => $attemptDate,
            'started_at' => $startedAt->format(\DATE_ATOM),
        ]);

        try {
            $exitCode = $this->syncManager->run([
                'purge' => true,
            ]);
            $summary = $this->syncManager->getLastRunSummary();

            if ($this->syncManager->wasLastRunLockBusy()) {
                $status = ReferenceFileSyncState::STATUS_LOCKED;
                $error = 'Another synchronization run is already in progress (lock held).';
            } elseif (ReferenceFileSyncManager::EXIT_OK === $exitCode) {
                $status = ReferenceFileSyncState::STATUS_SUCCESS;
            } elseif (ReferenceFileSyncManager::EXIT_WARNINGS === $exitCode) {
                $status = ReferenceFileSyncState::STATUS_WARNING;
                $error = 'Run completed with warnings (failed copies, unreachable workers or files missing everywhere).';
            } else {
                $status = ReferenceFileSyncState::STATUS_ERROR;
                $error = $this->syncManager->getLastRunError() ?? 'Run failed with an internal error.';
            }
        } catch (\Throwable $e) {
            $exitCode = ReferenceFileSyncManager::EXIT_ERROR;
            $status = ReferenceFileSyncState::STATUS_ERROR;
            $error = $e->getMessage();
            $summary = null;
            $this->logger->error('[SyncReferenceFilesServiceCommand:runNightly]::Unhandled run exception', [
                'error' => $e->getMessage(),
                'class' => $e::class,
            ]);
        }

        $finishedAt = ReferenceFileSyncSchedule::now();
        $entry = $this->syncState->recordRunResult(
            $attemptDate,
            $startedAt,
            $finishedAt,
            $exitCode,
            $status,
            $summary,
            $error
        );

        $io->text(sprintf('Run nocturne terminé (code %d, statut %s).', $exitCode, $status));
        $this->logRunResult($entry, $summary, $error);

        if (in_array($status, [ReferenceFileSyncState::STATUS_WARNING, ReferenceFileSyncState::STATUS_ERROR], true)) {
            $this->mailService->sendRunFailureNotification($entry);
        }
    }

    /**
     * @param array<string, mixed>      $entry
     * @param array<string, mixed>|null $summary
     */
    private function logRunResult(array $entry, ?array $summary, ?string $error): void
    {
        $status = (string) ($entry['status'] ?? ReferenceFileSyncState::STATUS_ERROR);
        $context = [
            'attempt_date' => $entry['attempt_date'] ?? null,
            'exit_code' => $entry['exit_code'] ?? null,
            'status' => $status,
            'duration_seconds' => $entry['duration_seconds'] ?? null,
            'error' => $error,
            'summary' => $summary,
        ];

        if (ReferenceFileSyncState::STATUS_SUCCESS === $status) {
            $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Nightly run finished', $context);

            return;
        }
        if (ReferenceFileSyncState::STATUS_WARNING === $status || ReferenceFileSyncState::STATUS_LOCKED === $status) {
            $this->logger->warning('[SyncReferenceFilesServiceCommand:execute]::Nightly run finished with '.$status, $context);

            return;
        }

        $this->logger->error('[SyncReferenceFilesServiceCommand:execute]::Nightly run failed', $context);
    }

    private function parseStateDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || '' === trim($value)) {
            return null;
        }

        try {
            return ReferenceFileSyncSchedule::ensureUtc(new \DateTimeImmutable($value));
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal')) {
            $this->logger->warning('[SyncReferenceFilesServiceCommand:installSignalHandlers]::pcntl not available, signals not handled');

            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(\SIGTERM, fn () => $this->onSignal('SIGTERM'));
        pcntl_signal(\SIGINT, fn () => $this->onSignal('SIGINT'));
    }

    private function onSignal(string $signal): void
    {
        $this->stopping = true;
        // Le run en cours termine ses copies en vol sans en démarrer de
        // nouvelles ; le verrou est libéré à la fin du run.
        $this->syncManager->requestStop();
        $this->logger->info('[SyncReferenceFilesServiceCommand:onSignal]::Signal received, stopping gracefully', [
            'signal' => $signal,
        ]);
    }

    /**
     * Dort jusqu'à $until par tranches courtes (réaction rapide aux signaux).
     */
    private function sleepUntil(\DateTimeImmutable $until): bool
    {
        while (!$this->stopping) {
            $now = ReferenceFileSyncSchedule::now();
            if ($now >= $until) {
                return true;
            }
            sleep(self::SLEEP_CHUNK_SECONDS);
        }

        return false;
    }
}
