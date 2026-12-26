<?php

namespace App\Command;

use App\Service\RemoteVersionService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Vérifie la disponibilité d'une mise à jour (front + workers) et met à jour
 * le cache consommé par le badge « Update available » et la page Update.
 *
 * Lancée :
 *  - en fork après un login administrateur (LoginSuccessUpdateCheckListener) ;
 *  - manuellement : php bin/console remotelabz:check-update
 */
#[AsCommand(
    name: 'remotelabz:check-update',
    description: 'Check for available updates (front + workers) and refresh the version cache.'
)]
class CheckUpdateCommand extends Command
{
    public function __construct(private readonly RemoteVersionService $remoteVersionService)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->section('Update check');

        $status = $this->remoteVersionService->checkUpdateStatus();

        $front = $status['front'] ?? [];
        $io->writeln(sprintf(
            'Front   : %s%s',
            $front['current'] ?? 'unknown',
            !empty($front['update_available']) ? '  →  UPDATE AVAILABLE (' . ($front['remote'] ?? '?') . ')' : '  (up to date)'
        ));

        foreach ($status['workers'] ?? [] as $ip => $worker) {
            if (!empty($worker['update_available'])) {
                $marker = sprintf('  →  UPDATE AVAILABLE (%s)', $worker['remote'] ?? '?');
            } elseif (empty($worker['reachable'])) {
                $marker = '  (unreachable)';
            } elseif (empty($worker['available'])) {
                $marker = '  (disabled)';
            } else {
                $marker = '  (up to date)';
            }
            $io->writeln(sprintf('Worker %s: %s%s', $ip, $worker['current'] ?? 'unknown', $marker));
        }

        if (!empty($status['update_available'])) {
            $io->success('Update available.');
        } else {
            $io->success('Everything is up to date.');
        }

        return Command::SUCCESS;
    }
}
