<?php

namespace App\Controller;

use App\Service\System\FrontendStatus;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class AdminSystemdController extends AbstractController
{
    public function __construct(
        private readonly FrontendStatus $frontendStatus,
        private readonly LoggerInterface $logger
    ) {
    }

    #[Route(
        '/admin/systemd/{unit}/{action}',
        name: 'admin_systemd_unit_action',
        requirements: ['unit' => '[A-Za-z0-9_.@-]+', 'action' => 'start|restart|stop'],
        methods: ['POST']
    )]
    #[IsGranted('ROLE_ADMINISTRATOR', message: 'Access denied.')]
    public function control(Request $request, string $unit, string $action): RedirectResponse
    {
        if (
            !in_array($unit, $this->frontendStatus->getManagedUnitNames(), true)
            || !preg_match('/\.(service|timer)$/D', $unit)
        ) {
            throw $this->createNotFoundException('The requested systemd unit is not managed by the application.');
        }

        if (!$this->isCsrfTokenValid('admin_systemd_'.$action.'_'.$unit, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $process = new Process(['sudo', '-n', '/bin/systemctl', $action, $unit]);
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            $error = trim($process->getErrorOutput().' '.$process->getOutput());
            $this->logger->error('[AdminSystemdController:control]::Systemd action failed', [
                'action' => $action,
                'unit' => $unit,
                'exit_code' => $process->getExitCode(),
                'error' => $error,
            ]);
            $this->addFlash('danger', sprintf(
                'Unable to %s %s: %s',
                $action,
                $unit,
                '' !== $error ? $error : 'systemctl returned an error.'
            ));

            return $this->redirectToRoute('services');
        }

        $this->logger->info('[AdminSystemdController:control]::Systemd action completed', [
            'action' => $action,
            'unit' => $unit,
        ]);
        $this->addFlash('success', sprintf('%s %s command completed.', $action, $unit));

        return $this->redirectToRoute('services');
    }
}
