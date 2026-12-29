<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Bundle\SecurityBundle\Security;;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class AccessDeniedHandler implements AccessDeniedHandlerInterface
{
    private $logger;
    private $router;
    private $security;
    /**
     * AccessDeniedHandler constructor.
     *
     * @param LoggerInterface $logger
     * @param Security $security
     * @param UrlGeneratorInterface $router
     */
    

    public function __construct(
        LoggerInterface $logger,
        Security $security,
        UrlGeneratorInterface $router
    ) {
        $this->logger = $logger;
        $this->security = $security;
        $this->router = $router;
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        // SECURITY FIX (L3): log the actual request URI (the previous
        // `$request->query->get('GET')` was a no-op) and guard against an
        // anonymous token — `getUser()` can be null, which used to throw a
        // null-deref (500) instead of a clean 403 redirect.
        $this->logger->info('Exception AccessDeniedHandler, request: ' . $request->getRequestUri());

        $user = $this->security->getUser();
        // Only guest (invitation-code) users have a lab to redirect back to.
        if (null !== $user && $user instanceof \App\Entity\InvitationCode && null !== $user->getLab()) {
            return new RedirectResponse($this->router->generate('show_lab_to_guest', ['id'=> $user->getLab()->getId()]));
        }
        return new RedirectResponse('/');
    }
}