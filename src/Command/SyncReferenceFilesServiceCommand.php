<?php

namespace App\Command;

use App\Service\ReferenceFileSyncManager;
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
# son passage nocturne (03:00, rattrapage jusqu'à 07:00, une fois par jour).
#
# php bin/console app:files:sync-service
#
# Aucun timer systemd ni cron : ce service est l'unique planificateur des
# copies worker -> worker (voir doc/reference-files-workers-sync.md § 8.1).
*/

#[AsCommand('app:files:sync-service')]
class SyncReferenceFilesServiceCommand extends Command
{
    /** Heure du passage nocturne quotidien (fuseau horaire du serveur/PHP). */
    private const SCHEDULE_HOUR = 3;
    /** Fin de la fenêtre de rattrapage : au-delà, on attend le lendemain. */
    private const CATCHUP_END_HOUR = 7;
    /** Tranche de sommeil maximale (pour réagir vite aux signaux). */
    private const SLEEP_CHUNK_SECONDS = 1;

    private ReferenceFileSyncManager $syncManager;
    private LoggerInterface $logger;
    private bool $stopping = false;

    public function __construct(ReferenceFileSyncManager $syncManager, LoggerInterface $logger)
    {
        parent::__construct();
        $this->syncManager = $syncManager;
        $this->logger = $logger;
    }

    protected function configure(): void
    {
        $this->setDescription('Service permanent : synchronise les fichiers de référence une fois par nuit (03:00, rattrapage jusqu\'à 07:00)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $stateDirectory = $this->syncManager->getStateDirectory();
        $this->ensureDirectory($stateDirectory);

        $this->installSignalHandlers();

        $io->title('Service de synchronisation nocturne des fichiers de référence');
        $io->text(sprintf(
            'Planification : %02d:00 (rattrapage jusqu\'à %02d:00), état : %s/last-run',
            self::SCHEDULE_HOUR,
            self::CATCHUP_END_HOUR,
            $stateDirectory
        ));
        $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Service started', [
            'schedule' => sprintf('%02d:00', self::SCHEDULE_HOUR),
            'catchup_end' => sprintf('%02d:00', self::CATCHUP_END_HOUR),
            'state_directory' => $stateDirectory,
        ]);

        while (!$this->stopping) {
            $now = new \DateTime();
            $lastRunDate = $this->readLastRunDate($stateDirectory);
            $nextRun = $this->nextRunTime($now);

            if ($now < $nextRun) {
                $io->text(sprintf('Prochain passage : %s', $nextRun->format('Y-m-d H:i:s')));
                $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Waiting for next run', [
                    'next_run' => $nextRun->format('Y-m-d H:i:s'),
                ]);
                if (!$this->sleepUntil($nextRun)) {
                    break;
                }
                continue;
            }

            // Il est au moins l'heure du passage nocturne.
            if ($this->shouldRunNow($now, $lastRunDate)) {
                // La date est écrite AVANT le run : un redémarrage le même
                // jour ne relance pas un second run.
                $this->writeLastRunDate($stateDirectory, $now->format('Y-m-d'));
                $io->text(sprintf('Démarrage du run nocturne (dernier run : %s)', $lastRunDate ?? 'jamais'));
                $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Nightly run starting', [
                    'last_run' => $lastRunDate,
                ]);

                $exitCode = $this->syncManager->run([
                    'purge' => true,
                ]);

                $io->text(sprintf('Run nocturne terminé (code %d).', $exitCode));
                $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Nightly run finished', [
                    'exit_code' => $exitCode,
                ]);
            } else {
                $reason = null !== $lastRunDate && $lastRunDate === $now->format('Y-m-d')
                    ? 'déjà exécuté aujourd\'hui'
                    : 'fenêtre de rattrapage dépassée';
                $io->text(sprintf('Pas de run (%s) ; prochain passage : %s', $reason, $nextRun->format('Y-m-d H:i:s')));
                $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Skipping run', [
                    'reason' => $reason,
                    'next_run' => $nextRun->format('Y-m-d H:i:s'),
                ]);
                if (!$this->sleepUntil($nextRun)) {
                    break;
                }
            }
        }

        $io->success('Service arrêté proprement.');
        $this->logger->info('[SyncReferenceFilesServiceCommand:execute]::Service stopped');

        return Command::SUCCESS;
    }

    /**
     * Prochaine occurrence à 03:00 (aujourd'hui si pas encore passée, sinon demain).
     */
    private function nextRunTime(\DateTime $now): \DateTime
    {
        $next = clone $now;
        $next->setTime(self::SCHEDULE_HOUR, 0, 0);
        if ($now >= $next) {
            $next->modify('+1 day');
        }

        return $next;
    }

    /**
     * Rattrapage : on exécute si nous sommes dans la fenêtre nocturne
     * (03:00 -> 07:00) et qu'aucun run n'est enregistré pour la date du jour.
     */
    private function shouldRunNow(\DateTime $now, ?string $lastRunDate): bool
    {
        $windowEnd = clone $now;
        $windowEnd->setTime(self::CATCHUP_END_HOUR, 0, 0);
        if ($now > $windowEnd) {
            return false;
        }

        return $lastRunDate !== $now->format('Y-m-d');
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
    private function sleepUntil(\DateTime $until): bool
    {
        while (!$this->stopping) {
            $now = new \DateTime();
            if ($now >= $until) {
                return true;
            }
            sleep(self::SLEEP_CHUNK_SECONDS);
        }

        return false;
    }

    private function readLastRunDate(string $stateDirectory): ?string
    {
        $file = $stateDirectory.'/last-run';
        if (!is_file($file)) {
            return null;
        }
        $content = trim((string) @file_get_contents($file));
        if ('' === $content || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $content)) {
            return null;
        }

        return $content;
    }

    private function writeLastRunDate(string $stateDirectory, string $date): void
    {
        $file = $stateDirectory.'/last-run';
        if (false === @file_put_contents($file, $date.PHP_EOL, LOCK_EX)) {
            $this->logger->error('[SyncReferenceFilesServiceCommand:writeLastRunDate]::Unable to write last-run state', [
                'file' => $file,
                'date' => $date,
            ]);
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            $this->logger->error('[SyncReferenceFilesServiceCommand:ensureDirectory]::Cannot create state directory', [
                'dir' => $directory,
            ]);
        }
    }
}
