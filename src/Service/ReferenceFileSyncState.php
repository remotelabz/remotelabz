<?php

namespace App\Service;

use Psr\Log\LoggerInterface;

/**
 * État et journal des runs du service permanent de synchronisation des
 * fichiers de référence.
 *
 * Fichiers dans var/files-sync :
 *  - state.json   : dernier succès, dernier essai, dernier statut ;
 *  - history.jsonl: une ligne JSON par essai (journal admin).
 */
class ReferenceFileSyncState
{
    public const STATUS_SUCCESS = 'success';
    public const STATUS_WARNING = 'warning';
    public const STATUS_ERROR = 'error';
    public const STATUS_LOCKED = 'locked';

    private const STATE_FILE = 'state.json';
    private const HISTORY_FILE = 'history.jsonl';
    private const LEGACY_LAST_RUN_FILE = 'last-run';
    private const HISTORY_MAX_ENTRIES = 250;

    private string $stateDirectory;
    private LoggerInterface $logger;

    public function __construct(string $stateDirectory, LoggerInterface $logger)
    {
        $this->stateDirectory = rtrim($stateDirectory, '/');
        $this->logger = $logger;
    }

    public function getStateDirectory(): string
    {
        return $this->stateDirectory;
    }

    public function ensureDirectory(): void
    {
        if (!is_dir($this->stateDirectory) && !@mkdir($this->stateDirectory, 0775, true) && !is_dir($this->stateDirectory)) {
            $this->logger->error('[ReferenceFileSyncState:ensureDirectory]::Cannot create state directory', [
                'dir' => $this->stateDirectory,
            ]);
        }
    }

    /**
     * @return array{
     *   last_success_date: ?string,
     *   last_success_at: ?string,
     *   last_attempt_date: ?string,
     *   last_attempt_at: ?string,
     *   last_status: ?string,
     *   last_exit_code: ?int,
     *   last_message: ?string
     * }
     */
    public function getState(): array
    {
        $state = [
            'last_success_date' => null,
            'last_success_at' => null,
            'last_attempt_date' => null,
            'last_attempt_at' => null,
            'last_status' => null,
            'last_exit_code' => null,
            'last_message' => null,
        ];

        $stateFile = $this->stateDirectory.'/'.self::STATE_FILE;
        if (is_file($stateFile)) {
            $decoded = json_decode((string) @file_get_contents($stateFile), true);
            if (is_array($decoded)) {
                foreach (array_keys($state) as $key) {
                    if (array_key_exists($key, $decoded)) {
                        $state[$key] = $decoded[$key];
                    }
                }
            }
        } elseif (is_file($this->stateDirectory.'/'.self::LEGACY_LAST_RUN_FILE)) {
            // Compatibilité avec l'ancien fichier `last-run` (date simple).
            $legacy = trim((string) @file_get_contents($this->stateDirectory.'/'.self::LEGACY_LAST_RUN_FILE));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $legacy)) {
                $state['last_success_date'] = $legacy;
            }
        }

        return $state;
    }

    /**
     * Enregistre le résultat d'un essai dans l'état et le journal.
     *
     * @param array<string, mixed>|null $summary
     *
     * @return array<string, mixed> entrée de journal enregistrée
     */
    public function recordRunResult(
        string $attemptDate,
        \DateTimeImmutable $startedAt,
        \DateTimeImmutable $finishedAt,
        int $exitCode,
        string $status,
        ?array $summary,
        ?string $error
    ): array {
        $this->ensureDirectory();

        $startedUtc = ReferenceFileSyncSchedule::ensureUtc($startedAt);
        $finishedUtc = ReferenceFileSyncSchedule::ensureUtc($finishedAt);
        $duration = max(0, $finishedUtc->getTimestamp() - $startedUtc->getTimestamp());

        $entry = [
            'attempt_date' => $attemptDate,
            'started_at' => $startedUtc->format(\DATE_ATOM),
            'finished_at' => $finishedUtc->format(\DATE_ATOM),
            'duration_seconds' => $duration,
            'status' => $status,
            'exit_code' => $exitCode,
            'summary' => $summary,
            'error' => $error,
        ];

        $this->appendHistory($entry);

        $state = $this->getState();
        $state['last_attempt_date'] = $attemptDate;
        $state['last_attempt_at'] = $finishedUtc->format(\DATE_ATOM);
        $state['last_status'] = $status;
        $state['last_exit_code'] = $exitCode;
        $state['last_message'] = $error;
        if (self::STATUS_SUCCESS === $status) {
            $state['last_success_date'] = $attemptDate;
            $state['last_success_at'] = $finishedUtc->format(\DATE_ATOM);
        }

        $this->writeState($state);

        return $entry;
    }

    /**
     * @return array<int, array<string, mixed>> entrées les plus récentes d'abord
     */
    public function getHistory(int $limit = 100): array
    {
        $historyFile = $this->stateDirectory.'/'.self::HISTORY_FILE;
        if (!is_file($historyFile)) {
            return [];
        }

        $lines = @file($historyFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }

        $entries = [];
        foreach (array_reverse($lines) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $entries[] = $decoded;
                if (count($entries) >= $limit) {
                    break;
                }
            }
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        $stateFile = $this->stateDirectory.'/'.self::STATE_FILE;
        $encoded = json_encode($state, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (false === $encoded || false === @file_put_contents($stateFile, $encoded.PHP_EOL, \LOCK_EX)) {
            $this->logger->error('[ReferenceFileSyncState:writeState]::Unable to write state', [
                'file' => $stateFile,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function appendHistory(array $entry): void
    {
        $historyFile = $this->stateDirectory.'/'.self::HISTORY_FILE;
        $line = json_encode($entry, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (false === $line || false === @file_put_contents($historyFile, $line.PHP_EOL, \FILE_APPEND | \LOCK_EX)) {
            $this->logger->error('[ReferenceFileSyncState:appendHistory]::Unable to append history', [
                'file' => $historyFile,
            ]);

            return;
        }

        $lines = @file($historyFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if (is_array($lines) && count($lines) > self::HISTORY_MAX_ENTRIES) {
            $kept = array_slice($lines, -self::HISTORY_MAX_ENTRIES);
            @file_put_contents($historyFile, implode(\PHP_EOL, $kept).\PHP_EOL, \LOCK_EX);
        }
    }
}
