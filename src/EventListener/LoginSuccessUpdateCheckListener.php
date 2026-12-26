<?php

namespace App\EventListener;

use App\Service\RemoteVersionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\InteractiveLoginEvent;

/**
 * Après un login administrateur, déclenche en fork (sans bloquer la
 * redirection) la vérification de mise à jour si le cache est vide ou
 * expiré. Les users non-admins ne déclenchent aucun check.
 */
class LoginSuccessUpdateCheckListener
{
    private $logger;
    private $remoteVersionService;
    private $projectDir;

    public function __construct(LoggerInterface $logger, RemoteVersionService $remoteVersionService, string $projectDir)
    {
        $this->logger = $logger;
        $this->remoteVersionService = $remoteVersionService;
        $this->projectDir = $projectDir;
    }

    public function onInteractiveLogin(InteractiveLoginEvent $event): void
    {
        $token = $event->getAuthenticationToken();
        if (!$token instanceof TokenInterface) {
            return;
        }
        $user = $token->getUser();
        if (!$user instanceof UserInterface) {
            return;
        }

        $roles = $user->getRoles();
        $isAdmin = in_array('ROLE_ADMINISTRATOR', $roles, true)
            || in_array('ROLE_SUPER_ADMINISTRATOR', $roles, true);
        if (!$isAdmin) {
            return;
        }

        // Le cache est frais : rien à faire.
        if ($this->remoteVersionService->getCachedStatus() !== null) {
            return;
        }

        // Fork : la requête de login ne doit jamais attendre le check réseau.
        $command = sprintf(
            'cd %s && nohup php bin/console remotelabz:check-update --no-interaction >> var/log/check-update.log 2>&1 & disown',
            escapeshellarg($this->projectDir)
        );
        exec($command . ' 2>/dev/null', $output, $returnCode);

        $this->logger->debug('[LoginSuccessUpdateCheckListener:onInteractiveLogin]::Forked update check', [
            'user' => $user->getUserIdentifier(),
            'return_code' => $returnCode,
        ]);
    }
}
