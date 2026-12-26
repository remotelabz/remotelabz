<?php

namespace App\Controller;

use App\Repository\ConfigWorkerRepository;
use App\Service\GitVersionService;
use App\Service\RemoteVersionService;
use App\Service\UpdateRunner;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Process\Process;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Page Update (admin) : versions front/workers et lancement des mises à jour.
 * Accès protégé par la règle ^/admin (ROLE_ADMINISTRATOR) de security.yaml.
 */
class AdminUpdateController extends AbstractController
{
    public function __construct(
        private readonly GitVersionService $gitVersionService,
        private readonly RemoteVersionService $remoteVersionService,
        private readonly UpdateRunner $updateRunner,
        private readonly ConfigWorkerRepository $configWorkerRepository,
        private readonly string $projectDir,
        private readonly LoggerInterface $logger
    ) {
    }

    #[Route(path: '/admin/update', name: 'admin_update', methods: ['GET'])]
    #[IsGranted('ROLE_ADMINISTRATOR', message: 'Access denied.')]
    public function index(): Response
    {
        $versionData = $this->gitVersionService->getFullVersion();
        $updateStatus = $this->remoteVersionService->getCachedStatus();

        // Le front doit être à jour avant les workers : tant que le front a
        // une update disponible (ou qu'elle est en cours), les boutons workers
        // sont désactivés.
        $frontUpdateRunning = ($this->updateRunner->getFrontUpdateState() === 'running');
        $frontBlocked = ($updateStatus['front']['update_available'] ?? false) || $frontUpdateRunning;

        return $this->render('admin/update.html.twig', [
            'versionData' => $versionData,
            'updateStatus' => $updateStatus,
            'frontBlocked' => $frontBlocked,
            'frontBlockedReason' => $frontUpdateRunning
                ? 'Update du front en cours'
                : 'Mettre à jour le front d\'abord',
        ]);
    }

    #[Route(path: '/admin/update/start', name: 'admin_update_start', methods: ['POST'])]
    #[IsGranted('ROLE_ADMINISTRATOR', message: 'Access denied.')]
    public function start(Request $request): Response
    {
        $target = (string) $request->request->get('target', '');

        if ($target === 'front') {
            $result = $this->updateRunner->startFrontUpdate();
        } elseif (preg_match('/^worker_([0-9.]+)$/', $target, $m)) {
            $ip = $m[1];
            if (!array_key_exists($ip, $this->updateRunner->getWorkerIps())) {
                throw $this->createNotFoundException('Unknown worker.');
            }

            // Ordre imposé : front d'abord.
            $updateStatus = $this->remoteVersionService->getCachedStatus();
            $frontUpdateAvailable = ($updateStatus['front']['update_available'] ?? false);
            $frontUpdateRunning = $this->updateRunner->getFrontUpdateState() === 'running';
            if ($frontUpdateAvailable || $frontUpdateRunning) {
                return $this->redirectWithFlash('admin_update', 'warning',
                    'Le front doit être mis à jour avant les workers.');
            }

            $result = $this->updateRunner->startWorkerUpdate($ip);
        } else {
            throw $this->createNotFoundException('Unknown target.');
        }

        $label = $target === 'front' ? 'Front' : 'Worker ' . explode('_', $target, 2)[1];
        if ($result['ok']) {
            $this->addFlash('success', sprintf('%s : %s', $label, $result['message']));
        } else {
            $this->addFlash('danger', sprintf('%s : %s', $label, $result['message']));
        }

        return $this->redirectToRoute('admin_update');
    }

    #[Route(path: '/admin/update/status', name: 'admin_update_status', methods: ['GET'])]
    #[IsGranted('ROLE_ADMINISTRATOR', message: 'Access denied.')]
    public function status(): JsonResponse
    {
        return $this->json([
            'front' => $this->updateRunner->getStatus(),
            'checked_at' => $this->remoteVersionService->getCachedStatus()['checked_at'] ?? null,
        ]);
    }

    /**
     * Relance (en fork, sans bloquer) la vérification de version.
     * Utilisé après la fin d'une update pour rafraîchir le cache.
     */
    #[Route(path: '/admin/update/check', name: 'admin_update_check', methods: ['POST'])]
    #[IsGranted('ROLE_ADMINISTRATOR', message: 'Access denied.')]
    public function check(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('admin_update_check', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $command = sprintf(
            'cd %s && nohup php bin/console remotelabz:check-update --no-interaction >> var/log/check-update.log 2>&1 & disown',
            escapeshellarg($this->projectDir)
        );
        $process = new Process(['/bin/bash', '-c', $command]);
        $process->setTimeout(5);
        $process->run();

        $this->logger->debug('[AdminUpdateController:check]::Forked update check');

        return $this->json(['ok' => $process->isSuccessful()]);
    }

    private function redirectWithFlash(string $route, string $label, string $message): Response
    {
        $this->addFlash($label, $message);

        return $this->redirectToRoute($route);
    }
}
