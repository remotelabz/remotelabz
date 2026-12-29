<?php

namespace App\Security;

use DateTime;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Logout\LogoutSuccessHandlerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
//use Symfony\Component\Security\Guard\Authenticator\AbstractFormLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Psr\Log\LoggerInterface;
use App\Service\LoginNotificationService;


class LoginFormAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    private $entityManager;
    private $router;
    private $csrfTokenManager;
    private $passwordHasher;
    private $JWTManager;
    public const LOGIN_ROUTE = 'login';
    /**
     * SECURITY FIX (M12): the bearer JWT cookie lifetime must match the JWT
     * token TTL (config/packages/lexik_jwt_authentication.yaml: 3600 s).
     */
    public const JWT_COOKIE_TTL = 3600;
    /**
     * SECURITY FIX (M1): brute-force throttling for the form login.
     */
    public const MAX_LOGIN_ATTEMPTS = 5;
    public const LOGIN_THROTTLE_WINDOW = 900; // 15 minutes
    private $logger;
    private $loginNotificationService;
    /** @var \Psr\Cache\CacheItemPoolInterface */
    private $cache;

    /**
     * @var RefreshTokenManagerInterface
     */
    protected $refreshTokenManager;
    private $config;
    protected $maintenance;
    private $urlGenerator;
    /**
     * LoginFormAuthenticator constructor.
     *
     * @param EntityManagerInterface $entityManager
     * @param RouterInterface $router
     * @param CsrfTokenManagerInterface $csrfTokenManager
     * @param UserPasswordHasherInterface $passwordHasher
     * @param JWTTokenManagerInterface $JWTManager
     * @param RefreshTokenManagerInterface $refreshTokenManager
     * @param ContainerBagInterface $config
     * @param UrlGeneratorInterface $urlGenerator
     * @param bool $maintenance
     * @param LoggerInterface $logger
     * @param LoginNotificationService $loginNotificationService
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
        bool $maintenance,
        LoggerInterface $logger,
        LoginNotificationService $loginNotificationService,
        // SECURITY FIX (M1): cache used for the login brute-force throttle.
        \Psr\Cache\CacheItemPoolInterface $cache

    ) {
        $this->entityManager = $entityManager;
        $this->router = $router;
        $this->csrfTokenManager = $csrfTokenManager;
        $this->passwordHasher = $passwordHasher;
        $this->JWTManager = $JWTManager;
        $this->refreshTokenManager = $refreshTokenManager;
        $this->config = $config;
        $this->urlGenerator = $urlGenerator;
        $this->maintenance=$maintenance;
        $this->cache = $cache;
        $this->logger = $logger;
        $this->loginNotificationService = $loginNotificationService;
    }

    public function supports(Request $request): bool
    {
        return ($request->getPathInfo() === '/login' && $request->isMethod('POST'));
    }

    public function authenticate(Request $request): Passport
    {
        $email = $request->request->get('email', '');

        $request->getSession()->set(Security::LAST_USERNAME, $email);

        // SECURITY FIX (M1): throttle repeated failed logins per client IP.
        $this->assertLoginNotThrottled($request);

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);

        if ($user && !$user->isEnabled()) {
            // SECURITY FIX (M1): generic message — a distinct "blocked" error
            // lets an attacker enumerate disabled accounts.
            throw new CustomUserMessageAuthenticationException('Invalid credentials.');
        }

        return new Passport(
            new UserBadge($email),
            new PasswordCredentials($request->request->get('password', '')),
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
        // SECURITY FIX (C1): never re-look-up the user from request data
        // ($request->get() reads the query string first, which allowed an
        // attacker to mint a JWT for another account via ?email=victim).
        // Use the authenticated token instead.
        $user = $token->getUser();
        if (!$user instanceof User) {
            $response->setTargetUrl($this->router->generate('login'));
            return $response;
        }
        $this->logger->info("Authentification : Email: ".$user->getEmail()." Roles :",$user->getRoles());

        if ( ($this->maintenance && in_array('ROLE_SUPER_ADMINISTRATOR',$user->getRoles())) || !$this->maintenance ) {
            $jwtToken = $this->JWTManager->create($user);
            $now = new DateTime();
            $jwtTokenCookie = Cookie::create('bearer', $jwtToken, $now->getTimestamp() + self::JWT_COOKIE_TTL);

            $response->headers->setCookie($jwtTokenCookie);
            // $response->headers->setCookie(Cookie::create('rt', $this->createRefreshToken($user)));
            $user->setLastActivity(new DateTime());
            $this->entityManager->persist($user);
            $this->entityManager->flush();

            $this->logger->debug('[LoginFormAuthenticator:onAuthenticationSuccess]::Login of user: ' . $user->getEmail(), [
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
            $this->logger->debug('[LoginFormAuthenticator:onAuthenticationSuccess]::IP stored in login notification: ' . $ip, [
                'x_forwarded_for' => $request->server->get('HTTP_X_FORWARDED_FOR', 'unknown'),
            ]);
            $this->loginNotificationService->logLogin($user->getEmail(), $user->getFirstName(), $user->getLastName(), $ip, $userAgent, 'form');
            // SECURITY FIX (M8): apply the notification throttle so repeated
            // logins do not spam the user and third-party IP services
            // (at most one notification e-mail per hour).
            if ($this->loginNotificationService->shouldSendEmail($user, 'form', new DateTime('-1 hour'))) {
                $this->loginNotificationService->sendNotificationEmail($user->getEmail(), $user->getFirstName(), $ip, $userAgent, 'form', new DateTime());
            }

            // SECURITY FIX (M2): only accept relative, same-origin redirect
            // targets (no scheme, no protocol-relative "//host").
            if ($request->query->has('ref_url') && null !== ($safeRef = $this->sanitizeRefUrl($request->query->get('ref_url'), $request))) {
                $response->setTargetUrl($safeRef);
            } else if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
                $response->setTargetUrl($targetPath);
            } else {
                $response->setTargetUrl($this->router->generate('index'));
            }
            return $response;
        } else 
            return $response->setTargetUrl($this->router->generate('login'));

    }


    /**
     * @inheritDoc
     */
    /*public function onAuthenticationFailure(Request $request, AuthenticationException $exception)
    {
        if ($request->hasSession()) {
            $request->getSession()->set(Security::AUTHENTICATION_ERROR, $exception);
        }

        $parameters = $request->query->has('ref_url') ? ['ref_url' => $request->query->get('ref_url')] : [];
        $url = $this->getLoginUrl($parameters);

        return new RedirectResponse($url);
    }*/

    /*protected function getLoginUrl($parameters = []): ?string
    {
        return $this->router->generate('login', $parameters);
    }*/

    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }

    /**
     * SECURITY FIX (M1): record the failure (throttle counter) and redirect
     * back to the login page, keeping the standard session error message.
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($request->hasSession()) {
            $request->getSession()->set(Security::AUTHENTICATION_ERROR, $exception);
        }
        $this->registerFailedLogin($request);

        return new RedirectResponse($this->getLoginUrl($request));
    }

    /**
     * SECURITY FIX (M1): brute-force throttling for the form login.
     * After MAX_LOGIN_ATTEMPTS failures from the same client IP within
     * LOGIN_THROTTLE_WINDOW seconds, further attempts are rejected.
     */
    private function assertLoginNotThrottled(Request $request): void
    {
        $key = 'login_throttle_' . md5((string) $request->getClientIp());
        $item = $this->cache->getItem($key);
        if ($item->isHit() && (int) $item->get() >= self::MAX_LOGIN_ATTEMPTS) {
            throw new CustomUserMessageAuthenticationException(
                'Too many failed attempts. Please try again later.'
            );
        }
    }

    /**
     * SECURITY FIX (M1): record a failed login attempt for the client IP.
     */
    public function registerFailedLogin(Request $request): void
    {
        $key = 'login_throttle_' . md5((string) $request->getClientIp());
        $item = $this->cache->getItem($key);
        $count = $item->isHit() ? (int) $item->get() : 0;
        $item->set($count + 1);
        $item->expiresAfter(self::LOGIN_THROTTLE_WINDOW);
        $this->cache->save($item);
        $this->logger->warning('[LoginFormAuthenticator] Failed login attempt', [
            'remote_addr' => $request->server->get('REMOTE_ADDR', 'unknown'),
            'client_ip' => $request->getClientIp(),
            'attempt_count' => $count + 1,
        ]);
    }

    /**
     * SECURITY FIX (M2): validate a post-login redirect target.
     * Only same-origin, relative paths ("/foo", "/foo?bar") are accepted;
     * absolute URLs and protocol-relative URLs ("//evil.example") are
     * rejected to prevent open-redirect phishing.
     *
     * @return string|null the sanitized relative URL, or null to reject
     */
    private function sanitizeRefUrl(?string $refUrl, Request $request): ?string
    {
        if (null === $refUrl || '' === trim($refUrl)) {
            return null;
        }
        $refUrl = urldecode($refUrl);

        // Reject scheme (http:, https:, javascript:, ...) and control chars.
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $refUrl) || preg_match('#[\x00-\x20]#', $refUrl)) {
            return null;
        }
        // Reject protocol-relative ("//host") and absolute paths escaping origin.
        if (str_starts_with($refUrl, '//') || !str_starts_with($refUrl, '/')) {
            // A bare host/path without leading slash is not a same-origin path.
            return null;
        }
        return $refUrl;
    }


    /*protected function createRefreshToken($user)
    {
        $valid = new \DateTime('now');
        $valid->add(new \DateInterval('P3D'));

        $refreshToken = $this->refreshTokenManager->create();
        $refreshToken->setUsername($user->getEmail());
        $refreshToken->setRefreshToken();
        $refreshToken->setValid($valid);

        $this->refreshTokenManager->save($refreshToken);

        return $refreshToken->getRefreshToken();
    }*/
}
