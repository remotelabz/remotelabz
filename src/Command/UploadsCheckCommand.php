<?php

namespace App\Command;

use App\Service\Monitor\UploadConfigMonitor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/*
# Contrôle de la configuration d'upload (détection d'une mauvaise
# configuration PHP/Apache avant qu'elle ne casse les gros uploads) :
php bin/console app:uploads:check

# Sans notification admin (simple vérification) :
php bin/console app:uploads:check --no-alert

# Sortie JSON (pour scripts / supervision) :
php bin/console app:uploads:check --json
*/

#[AsCommand(
    name: 'app:uploads:check',
    description: 'Check the upload configuration (PHP limits, temp dir, disk space) and alert administrators on degradation'
)]
class UploadsCheckCommand extends Command
{
    private UploadConfigMonitor $monitor;

    public function __construct(UploadConfigMonitor $monitor)
    {
        parent::__construct();
        $this->monitor = $monitor;
    }

    protected function configure(): void
    {
        $this
            ->addOption('no-alert', null, InputOption::VALUE_NONE, 'Do not notify the administrators')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the report as JSON')
            ->setHelp('Checks the effective upload configuration of the web SAPI (via the local /api/uploads/check endpoint, with a CLI fallback).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = $this->monitor->run(!$input->getOption('no-alert'));

        if ($input->getOption('json')) {
            $output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->render($report, $output);
        }

        return match ($report['status']) {
            'error' => Command::FAILURE,
            'warning' => 1,
            default => Command::SUCCESS,
        };
    }

    private function render(array $report, OutputInterface $output): void
    {
        $io = new SymfonyStyle(new \Symfony\Component\Console\Input\ArgvInput(), $output);
        $io->title('Upload configuration check');
        $io->text('Source: '.$report['source'] ?? 'unknown');

        $limits = $report['limits'];
        $io->table(
            ['Setting', 'Value'],
            [
                ['upload_max_filesize', $this->formatBytes($limits['upload_max_filesize'])],
                ['post_max_size', $this->formatBytes($limits['post_max_size'])],
                ['max_input_time', $limits['max_input_time'].' s'.($limits['max_input_time'] < 0 ? ' (unlimited)' : ($limits['max_input_time'] === 0 ? ' (ABORT — broken!)' : ''))],
                ['max_execution_time', $limits['max_execution_time'].' s'],
                ['Effective maximum upload', $limits['effective_max']],
            ]
        );

        $fsRows = [];
        foreach (['upload_tmp_dir', 'image_directory', 'iso_directory'] as $key) {
            $fs = $report['filesystem'][$key];
            $fsRows[] = [
                $key,
                $fs['path'],
                $fs['exists'] ? ($fs['writable'] ? 'writable' : 'NOT writable') : 'missing',
                null !== $fs['free_bytes'] ? $this->formatBytes($fs['free_bytes']) : '-',
            ];
        }
        $io->table(['Directory', 'Path', 'State', 'Free'], $fsRows);

        if (empty($report['issues'])) {
            $io->success('Upload configuration is OK');
        } else {
            $rows = array_map(fn ($i) => [$i['severity'], $i['message']], $report['issues']);
            $io->table(['Severity', 'Problem'], $rows);
            $io->newLine();
            $fixes = array_map(fn ($i) => '- '.implode(' ', explode("\n", $i['fix'])), $report['issues']);
            $io->section('Recommended fixes');
            foreach ($fixes as $fix) {
                $io->text($fix);
            }
            $io->newLine();
            if ('error' === $report['status']) {
                $io->error('Upload configuration is BROKEN — large uploads will fail');
            } else {
                $io->warning('Upload configuration has warnings');
            }
        }
    }

    private function formatBytes(int $bytes): string
    {
        return $bytes <= 0 ? 'unlimited' : \App\Service\UploadLimit::format($bytes);
    }
}
