<?php

namespace App\Twig;

use App\Service\RemoteVersionService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Expose le statut de mise à jour (lecture de cache uniquement, jamais de
 * réseau) aux templates : badge du bandeau et page Update.
 */
class RemoteVersionExtension extends AbstractExtension
{
    public function __construct(private readonly RemoteVersionService $remoteVersionService)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('update_status', [$this, 'getStatus']),
        ];
    }

    /**
     * @return array|null Statut front/workers ou null si jamais vérifié.
     */
    public function getStatus(): ?array
    {
        return $this->remoteVersionService->getCachedStatus();
    }
}
