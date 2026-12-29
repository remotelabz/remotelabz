<?php

namespace App\Security;

use DateTime;
use App\Entity\InvitationCode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Bundle\SecurityBundle\Security;;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Logout\LogoutSuccessHandlerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
//use Symfony\Component\Security\Guard\Authenticator\AbstractFormLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Psr\Log\LoggerInterface;
use App\Service\LoginNotificationService;


class CodeLoginAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    private $entityManager;
    private $router;
    private $csrfTokenManager;
    private $passwordHasher;
    private $JWTManager;
    public const LOGIN_ROUTE = 'code_login';

    /**
     * @var RefreshTokenManagerInterface
     */
    protected $refreshTokenManager;
    private $config;
    private $urlGenerator;
    private $loginNotificationService;
    private $logger;
    /**
     * CodeLoginAuthenticator constructor.
     *
     * @param EntityManagerInterface $entityManager
     * @param RouterInterface $router
     * @param CsrfTokenManagerInterface $csrfTokenManager
     * @param UserPasswordHasherInterface $passwordHasher
     * @param JWTTokenManagerInterface $JWTManager
     * @param RefreshTokenManagerInterface $refreshTokenManager
     * @param ContainerBagInterface $config
     * @param UrlGeneratorInterface $urlGenerator
     * @param LoginNotificationService $loginNotificationService
     * @param LoggerInterface $logger
     */


    public function __construct(
        EntityManagerInterface $entityManager,
        RouterInterface $router,
        CsrfTokenManagerInterface $csrfTokenManager,
        UserPasswordHasherInterface $passwordHasher,
        JWTTokenManagerInterface $JWTManager,
        RefreshTokenManagerInterface $refreshTokenManager,
        ContainerBagInterface $config,
        UrlGeneratorInterface $urlGenerator,
        LoginNotificationService $loginNotificationService,
        LoggerInterface $logger
    ) {
        $this->entityManager = $entityManager;
        $this->router = $router;
        $this->csrfTokenManager = $csrfTokenManager;
        $this->passwordHasher = $passwordHasher;
        $this->JWTManager = $JWTManager;
        $this->refreshTokenManager = $refreshTokenManager;
        $this->config = $config;
        $this->urlGenerator = $urlGenerator;
        $this->loginNotificationService = $loginNotificationService;
        $this->logger = $logger;
    }

    public function supports(Request $request): bool
    {
        return 'code_login' === $request->attributes->get('_route')
            && $request->isMethod('POST');
    }

public function authenticate(Request $request): Passport
{
    $code = trim($request->request->get('code', ''));
    $invitedUser = $this->entityManager->getRepository(InvitationCode::class)->findOneBy(['code' => $code]);

    if (is_null($invitedUser)) {
        throw new CustomUserMessageAuthenticationException('Invalid invitation code.');
    }

    if (null !== $invitedUser->getExpiryDate() && $invitedUser->getExpiryDate() <= new DateTime()) {
        // SECURITY FIX (M1): same generic message as an unknown code —
        // a distinct "expired" error lets an attacker enumerate valid codes.
        throw new CustomUserMessageAuthenticationException('Invalid invitation code.');
    }

    return new Passport(
        new UserBadge($invitedUser->getMail()." ".$code, function($credentials) {
            [$mail, $userCode] = explode(" ", $credentials);

            return $this->entityManager->getRepository(InvitationCode::class)->findOneBy([
                'mail' => $mail, 
                'code' => $userCode
            ]);
        }),
        new PasswordCredentials($code),
        [
            new CsrfTokenBadge('authenticate', $request->request->get('_csrf_token')),
        ]
    );
}












    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        /*if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
            return new RedirectResponse($targetPath);
        }*/
        $response = new RedirectResponse('/');
        // SECURITY FIX (C1): use the authenticated token instead of
        // re-reading the code from the request ($request->get() reads the
        // query string first, which allowed minting a JWT for another code).
        $user = $token->getUser();
        if (!$user instanceof InvitationCode) {
            return $response->setTargetUrl($this->router->generate('login'));
        }

        $jwtToken = $this->JWTManager->create($user);
        $now = new DateTime();
        $jwtTokenCookie = Cookie::create('bearer', $jwtToken, $now->getTimestamp() + LoginFormAuthenticator::JWT_COOKIE_TTL);

        $response->headers->setCookie($jwtTokenCookie);

        $this->logger->debug('[CodeLoginAuthenticator:onAuthenticationSuccess]::Login of user: ' . $user->getMail(), [
            'remote_addr' => $request->server->get('REMOTE_ADDR', 'unknown'),
            'x_forwarded_for' => $request->server->get('HTTP_X_FORWARDED_FOR', 'unknown'),
            'x_real_ip' => $request->server->get('HTTP_X_REAL_IP', 'unknown'),
            'client_real_ip' => $request->server->get('HTTP_CLIENT_REAL_IP', 'unknown'),
            'cf_connecting_ip' => $request->server->get('HTTP_CF_CONNECTING_IP', 'unknown'),
            'resolved_client_ip' => $request->getClientIp(),
            'user_agent' => $request->server->get('HTTP_USER_AGENT', 'unknown'),
        ]);

        $ip = $request->getClientIp() ?: $request->server->get('REMOTE_ADDR', 'unknown');
        $userAgent = $request->server->get('HTTP_USER_AGENT', 'unknown');
        $this->logger->debug('[CodeLoginAuthenticator:onAuthenticationSuccess]::IP stored in login notification: ' . $ip, [
            'x_forwarded_for' => $request->server->get('HTTP_X_FORWARDED_FOR', 'unknown'),
        ]);
        $this->loginNotificationService->logLogin($user->getMail(), null, null, $ip, $userAgent, 'code');
        $this->loginNotificationService->sendNotificationEmail($user->getMail(), null, $ip, $userAgent, 'code', new DateTime());

        $response->setTargetUrl($this->router->generate('show_lab_to_guest', ['id'=> $user->getLab()->getId()]));
        return $response;
    }


    /**
     * @inheritDoc
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception):Response
    {
        if (self::LOGIN_ROUTE === $request->attributes->get('_route') && $request->hasSession()) {
            $request->getSession()->getFlashBag()->add(
                'danger',
                strtr($exception->getMessageKey(), $exception->getMessageData())
            );

            return new RedirectResponse($this->urlGenerator->generate(self::LOGIN_ROUTE));
        }

        $data = [
            // you may want to customize or obfuscate the message first
            'message' => strtr($exception->getMessageKey(), $exception->getMessageData())

            // or to translate this message
            // $this->translator->trans($exception->getMessageKey(), $exception->getMessageData())
        ];

        return new JsonResponse($data, Response::HTTP_UNAUTHORIZED);
    }

    /*protected function getLoginUrl($parameters = []): ?string
    {
        return $this->router->generate('login', $parameters);
    }*/

    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }

}
