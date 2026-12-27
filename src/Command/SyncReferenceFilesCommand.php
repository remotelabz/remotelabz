<?php

namespace App\Command;

use App\Service\ReferenceFileSyncManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/*
# Exécution ponctuelle de la synchronisation des fichiers de référence
# (tests, diagnostic, maintenance) :
php bin/console app:files:sync

# Affiche le plan sans dispatcher ni supprimer :
php bin/console app:files:sync --dry-run

# Limite aux cibles d'un worker, filtre par type, sans purge du front :
php bin/console app:files:sync --worker=192.168.1.10 --type=iso --no-purge

# Timeout par copie (secondes) :
php bin/console app:files:sync --timeout=3600
*/

#[AsCommand('app:files:sync')]
class SyncReferenceFilesCommand extends Command
{
    private ReferenceFileSyncManager $syncManager;

    public function __construct(ReferenceFileSyncManager $syncManager)
    {
        parent::__construct();
        $this->syncManager = $syncManager;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Synchronise les fichiers de référence entre workers (fallback front) et purge le staging front')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche le plan sans dispatcher ni supprimer')
            ->addOption('worker', null, InputOption::VALUE_OPTIONAL, 'Limite les cibles à ce worker (IP)')
            ->addOption('type', null, InputOption::VALUE_OPTIONAL, 'Filtre par type : image, iso ou lxc')
            ->addOption('no-purge', null, InputOption::VALUE_NONE, 'Ne purge pas les fichiers front')
            ->addOption('timeout', null, InputOption::VALUE_OPTIONAL, 'Timeout par copie en secondes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Synchronisation des fichiers de référence');

        $timeout = $input->getOption('timeout');
        $exitCode = $this->syncManager->run([
            'dryRun' => (bool) $input->getOption('dry-run'),
            'worker' => $input->getOption('worker'),
            'type' => $input->getOption('type'),
            'purge' => !$input->getOption('no-purge'),
            'timeout' => null !== $timeout ? (int) $timeout : null,
        ]);

        if ($this->syncManager->wasLastRunLockBusy()) {
            $io->warning('Un autre run de synchronisation est déjà en cours (verrou détenu) ; aucun second run lancé.');
        } elseif (ReferenceFileSyncManager::EXIT_OK === $exitCode) {
            $io->success('Synchronisation terminée sans avertissement.');
        } elseif (ReferenceFileSyncManager::EXIT_WARNINGS === $exitCode) {
            $io->warning('Synchronisation terminée avec des avertissements (voir les logs : fichiers missing_everywhere, copies échouées, workers injoignables).');
        } else {
            $io->error('Synchronisation échouée (voir les logs).');
        }

        return $exitCode;
    }
}
