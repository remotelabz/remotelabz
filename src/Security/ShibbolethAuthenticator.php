<?php

namespace App\Security;

use DateTimeImmutable;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Core\Exception\DisabledException;
//use Symfony\Component\Security\Guard\AbstractGuardAuthenticator;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use App\Entity\Group;
use App\Repository\GroupRepository;


use Psr\Log\LoggerInterface;
use App\Service\LoginNotificationService;

class ShibbolethAuthenticator extends AbstractAuthenticator
{
    private $logger;
    private $loginNotificationService;

    /**
     * @var
     */
    private $idpUrl;

    /**
     * @var string|null
     */
    private $remoteUserVar;

    /**
     * @var UrlGeneratorInterface
     */
    private $urlGenerator;

    private $entityManager;

    private $passwordHasher;

    private $JWTManager;
    private $params;
    private $tokenStorage;
    private $groupRepository;
    /**
     * @var string (format "domain1, domain2, ... ")
     */
    private $authorized_affiliation;

    public function __construct(
        UrlGeneratorInterface $urlGenerator,
        $idpUrl,
        $remoteUserVar,
        TokenStorageInterface $tokenStorage,
        ?EntityManagerInterface $entityManager = null,
        ?UserPasswordHasherInterface $passwordHasher = null,
        JWTTokenManagerInterface $JWTManager,
        LoggerInterface $logger,
        ParameterBagInterface $params,
        $authorized_affiliation,
        ?GroupRepository $groupRepository = null,
        ?LoginNotificationService $loginNotificationService = null
    ) {
        $this->idpUrl = $idpUrl ?: 'unknown';
        $this->remoteUserVar = $remoteUserVar ?: 'HTTP_EPPN';
        $this->urlGenerator = $urlGenerator;
        $this->entityManager = $entityManager;
        $this->passwordHasher = $passwordHasher;
        $this->JWTManager = $JWTManager;
        $this->logger = $logger;
        $this->params = $params;
        $this->tokenStorage = $tokenStorage;
        $this->groupRepository = $groupRepository;
        $this->authorized_affiliation = $authorized_affiliation;
        $this->loginNotificationService = $loginNotificationService;
    }

    protected function getRedirectUrl()
    {
        return $this->urlGenerator->generate('login');
    }

    /**
     * @param Request $request
     *
     * @return mixed|null
     */
    /*public function getCredentials(Request $request)
    {
        $credentials = [
            'eppn' => $request->server->get($this->remoteUserVar),
            'email' => $request->server->get('mail'),
            'firstName' => $request->server->get('givenName'),
            'lastName' => $request->server->get('sn'),
            'affiliation' => $request->server->get('o'),
            'statut' => $request->server->get('eduPersonPrimaryAffiliation')
        ];
        $this->logger->info("User information from getCredentials of shibboleth :", $credentials);
        return $credentials;
    }*/

    /**
     *
     * @param mixed $credentials
     * @param UserProviderInterface $userProvider
     *
     * @throws AuthenticationException
     *
     * @return UserInterface|null
     */
   /* public function getUser($credentials, UserProviderInterface $userProvider)
    {
        /** @var User $user */
        /*$user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $credentials['email']]);

        if (! (is_null($credentials['email']) or $credentials['email']==="")) {
            $this->logger->debug("Shibboleth email not null: ".$credentials['email']);
            if (!$user) {
                $this->logger->debug("Shibboleth user doesn't exist in local user base: ".$credentials['email']);
                $user = new User();
                $email=$credentials['email'];
                $firstName=$credentials['firstName'];
                $lastName=$credentials['lastName'];
                $role = array("ROLE_USER");
                $user
                    ->setEmail($email)
                    ->setPassword($this->passwordHasher->encodePassword(
                        $user,
                        random_bytes(32)
                    ))
                    ->setFirstName(ucfirst(strtolower($firstName)))
                    ->setLastName($lastName)
                    ->setIsShibbolethUser(true)
                    ->setRoles($role);
            
                $this->entityManager->persist($user);
                $this->entityManager->flush();
            
            }
            if (!$user->isShibbolethUser()) {
                // backward compatibility to already created shib users
                $user->setIsShibbolethUser(true);
            }

            if (!$user->isEnabled()) {
                throw new DisabledException();
            }
        }

        $this->logger->info("All shibboleth credentials from getUser: ",$credentials);
        
        return $user;
    }*/

    public function authenticate(Request $request): Passport
    {
        // SECURITY FIX (M6): require the canonical Shibboleth SP session
        // variable (REMOTE_USER). It is set by the Shibboleth SP module only
        // for authenticated SSO sessions, so its absence means the SSO
        // handshake did not happen and no attribute header may be trusted.
        $remoteUser = $this->getValidatedRemoteUser($request);
        if (null === $remoteUser) {
            $this->logger->warning('Shibboleth authentication requested without a REMOTE_USER (no validated SSO session); rejecting.');
            throw new CustomUserMessageAuthenticationException('Invalid or missing SSO session. Please log in again.');
        }

        // Shibboleth attributes can reach PHP as environment variables
        // (mail, givenName, ...), as HTTP_* headers (ShibUseHeaders On) or
        // prefixed with REDIRECT_ after an Apache internal redirect
        // (FallbackResource /index.php, mod_rewrite). Read them defensively
        // once the SSO session itself has been validated via REMOTE_USER.
        $credentials = [
            'eppn' => $this->getShibbolethAttribute($request, 'eppn', [$this->remoteUserVar]),
            'email' => $this->getShibbolethAttribute($request, 'mail')
                ?? $this->getShibbolethAttribute($request, 'email'),
            'firstName' => $this->getShibbolethAttribute($request, 'givenName'),
            'lastName' => $this->getShibbolethAttribute($request, 'sn'),
            'affiliation' => $this->getShibbolethAttribute($request, 'o'),
            'statut' => $this->getShibbolethAttribute($request, 'eduPersonPrimaryAffiliation')
        ];

        // SECURITY FIX (M6): fall back to the validated REMOTE_USER when the
        // e-mail attribute header is absent, instead of authenticating
        // against an empty identity.
        if (is_null($credentials['email']) || $credentials['email'] === '') {
            $this->logger->warning('Shibboleth e-mail attribute missing; using REMOTE_USER as the identity.');
            $credentials['email'] = $remoteUser;
        }

        $this->logger->debug("Shibboleth email not null: " . $credentials['email']);

        // Vérification de l'affiliation AVANT toute création d'utilisateur
        if (!$this->isAffiliationAuthorized($credentials['email'])) {
            $this->logger->warning("This user is not from an authorized shibboleth affiliation:", $credentials);
            throw new CustomUserMessageAuthenticationException('Your organization is not allowed to use this application.');
        }

        $this->logger->info("This user is from an authorized shibboleth affiliation:", $credentials);

        // Recherche de l'utilisateur existant
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $credentials['email']]);

        // Création de l'utilisateur s'il n'existe pas
        if (!$user) {
            $this->logger->debug("Shibboleth user doesn't exist in local user base: " . $credentials['email']);
            $user = $this->createShibbolethUser($credentials);
        }

        // Mise à jour du flag Shibboleth pour la rétrocompatibilité
        if (!$user->isShibbolethUser()) {
            $user->setIsShibbolethUser(true);
            $this->entityManager->flush();
        }

        // Ajout automatique aux groupes en attente
        $this->addToAwaitingGroups($user);

        // Vérification que le compte est actif
        if (!$user->isEnabled()) {
            throw new DisabledException();
        }

        return new SelfValidatingPassport(new UserBadge($credentials['email']));
    }

    /**
     * Ajoute l'utilisateur aux groupes dont l'email est en attente
     *
     * @param User $user
     */
    private function addToAwaitingGroups(User $user): void
    {
        if (!$this->groupRepository) {
            return;
        }

        $groups = $this->groupRepository->findAll();
        foreach ($groups as $group) {
            $awaiting = $group->getAwaiting();
            if (in_array($user->getEmail(), $awaiting)) {
                $group->removeAwaiting($user->getEmail());
                $group->addUser($user);
                $this->logger->info("User ".$user->getEmail()." from Shibboleth automatically added to group ".$group->getName()." from awaiting list");
                $this->entityManager->persist($group);
            }
        }
            $this->entityManager->flush();

    }

    /**
     * @param mixed $credentials
     * @param UserInterface $user
     *
     * @return bool
     *
     *
     */
    /*public function checkCredentials($credentials, UserInterface $user)
    {
        $this->logger->debug("Check credentials",$credentials);
        $authorized=explode(",",$this->authorized_affiliation);
        //Looking for affiliation in the string and before, delete all spaces and tab

        $affiliation=explode("@",$credentials['email']);//Looking for the domain of the mail
        $this->logger->debug("Your affiliation: ".$affiliation[1]);
        if (in_array($affiliation[1],preg_replace('/\s+/', '', $authorized))) {
            $this->logger->info("This user is from an authorized shibboleth affiliation : ",$credentials);
            return true;
        }
        else {
            $this->logger->warning("This user is not in an authorized shibboleth affiliation : ",$credentials);
            throw new CustomUserMessageAuthenticationException();
            return false;
        }
    }*/

    /**
     * @param Request $request
     * @param AuthenticationException $exception
     *
     * @return Response|null
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $this->logger->debug("[ShibbolethAuthenticator:onAuthenticationFailure]::Authentification shibboleth failure");

        $redirectTo = $this->getRedirectUrl();
        if (in_array('application/json', $request->getAcceptableContentTypes())) {
            return new JsonResponse(array(
                'status' => 'error',
                'message' => 'Authentication failed.',
                'redirect' => $redirectTo,
            ), Response::HTTP_FORBIDDEN);
        } else {
            if ($exception instanceof DisabledException) {
                /** @var FlashBagInterface $flashbag */
                $flashbag = $request->getSession()->getBag('flashes');
                $flashbag->add('danger', 'This university account has been locked by a RemoteLabz administrator. Please try again later.');
            }
            if ($exception instanceof CustomUserMessageAuthenticationException) {
                /** @var FlashBagInterface $flashbag */
                $flashbag = $request->getSession()->getBag('flashes');
                $flashbag->add('danger', $exception->getMessageKey());
            }

            return null;
        }
    }

    /**
     * @param Request $request
     * @param TokenInterface $token
     * @param string $providerKey The provider (i.e. firewall) key
     *
     * @return Response|null
     */
    /*public function onAuthenticationSuccess(Request $request, TokenInterface $token, $providerKey)
    {
            $this->logger->debug("authentification shibboleth success");
        if (!$request->cookies->has('bearer')) {
            $response = new RedirectResponse($this->urlGenerator->generate('index'));
            /** @var User $user */
            /*$user = $token->getUser();

            $jwtToken = $this->JWTManager->create($user);
            $now = new DateTimeImmutable();
            $jwtTokenCookie = Cookie::create('bearer', $jwtToken, $now->getTimestamp() + 24 * 3600);

            $response->headers->setCookie($jwtTokenCookie);
            $user->setLastActivity(new DateTimeImmutable());
            $this->entityManager->persist($user);
            $this->entityManager->flush();

            return $response;
        }

        return new RedirectResponse($this->urlGenerator->generate('index'));
    }*/

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $this->logger->debug("[ShibbolethAuthenticator:onAuthenticationSuccess]::Authentification shibboleth success");
        if (!$request->cookies->has('bearer')) {
            $response = new RedirectResponse($this->urlGenerator->generate('index'));
            /** @var User $user */
            $user = $token->getUser();

            $jwtToken = $this->JWTManager->create($user);
            $now = new DateTimeImmutable();
            // SECURITY FIX (M12): cookie lifetime must match the JWT TTL.
            $jwtTokenCookie = Cookie::create('bearer', $jwtToken, $now->getTimestamp() + LoginFormAuthenticator::JWT_COOKIE_TTL);

            $response->headers->setCookie($jwtTokenCookie);
            $user->setLastActivity(new DateTimeImmutable());
            $this->entityManager->persist($user);
            $this->entityManager->flush();

            $this->logger->debug('[ShibbolethAuthenticator:onAuthenticationSuccess]::Login of user: ' . $user->getEmail(), [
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
            $this->logger->debug('[ShibbolethAuthenticator:onAuthenticationSuccess]::IP stored in login notification: ' . $ip, [
                'x_forwarded_for' => $request->server->get('HTTP_X_FORWARDED_FOR', 'unknown'),
            ]);
            if ($this->loginNotificationService) {
                $this->loginNotificationService->logLogin($user->getEmail(), $user->getFirstName(), $user->getLastName(), $ip, $userAgent, 'shibboleth');
                $this->loginNotificationService->sendNotificationEmail($user->getEmail(), $user->getFirstName(), $ip, $userAgent, 'shibboleth', new DateTimeImmutable());
            }

            return $response;
        }

        return new RedirectResponse($this->urlGenerator->generate('index'));
    }

    /**
     * @param Request $request The request that resulted in an AuthenticationException
     * @param AuthenticationException $authException The exception that started the authentication process
     *
     * @return Response
     */
    public function start(Request $request, ?AuthenticationException $authException = null)
    {
        if (in_array('application/json', $request->getAcceptableContentTypes())) {
            return new JsonResponse(array(
                'status' => 'error',
                'message' => 'You are not authenticated.',
                'redirect' => $this->urlGenerator->generate('shib_login'),
            ), Response::HTTP_FORBIDDEN);
        } else {
            return new RedirectResponse($this->urlGenerator->generate('shib_login'));
        }
    }

    /**
     * @return bool
     */
    public function supportsRememberMe(): bool
    {
        return false;
    }

    public function supports(Request $request): bool
    {
        if (!$this->params->get("enable_shibboleth")) {
            return false;
        }

        // Only claim /login when the Shibboleth SP actually validated a
        // session (REMOTE_USER). Checking an attribute header such as
        // HTTP_EPPN here made the authenticator run on every /login that
        // still carried an old Shibboleth header, then reject it because
        // REMOTE_USER was missing — producing a rejection loop.
        if (null === $this->getValidatedRemoteUser($request)) {
            return false;
        }

        return $request->getPathInfo() == $this->getRedirectUrl();
    }

    /**
     * Returns the identity set by the Shibboleth SP for a validated SSO
     * session. REDIRECT_REMOTE_USER is the same server variable after an
     * Apache internal redirect (FallbackResource /index.php, mod_rewrite).
     */
    private function getValidatedRemoteUser(Request $request): ?string
    {
        return $this->getServerValue($request, [
            'REMOTE_USER',
            'REDIRECT_REMOTE_USER',
        ]);
    }

    /**
     * Reads a Shibboleth attribute from the server variables, tolerating the
     * different ways mod_shib exposes it to PHP (environment variable,
     * HTTP_* header via ShibUseHeaders, REDIRECT_* after an internal
     * redirect). Only call this after REMOTE_USER has been validated.
     */
    private function getShibbolethAttribute(Request $request, string $name, array $extraKeys = []): ?string
    {
        $upper = strtoupper($name);
        $keys = array_merge(
            [
                $name,
                'REDIRECT_' . $name,
                'HTTP_' . $upper,
                'REDIRECT_HTTP_' . $upper,
            ],
            $extraKeys,
            array_map(static fn (string $key): string => 'REDIRECT_' . $key, $extraKeys)
        );

        return $this->getServerValue($request, array_unique($keys));
    }

    private function getServerValue(Request $request, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $request->server->get($key);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * @param Request $request
     *
     * @return Response never null
     */
    public function onLogoutSuccess(Request $request)
    {
        $this->logger->debug("[ShibbolethAuthenticator:onLogoutSuccess]::Logout shibboleth success");

        $redirectTo = $this->urlGenerator->generate('shib_logout', array(
            'return'  => $this->idpUrl . '/profile/Logout'
        ));
        return new RedirectResponse($redirectTo);
    }


    /**
     * Vérifie si l'affiliation de l'utilisateur est autorisée
     *
     * @param string $email
     * @return bool
     */
    private function isAffiliationAuthorized(string $email): bool
    {
        // Extraction du domaine de l'email
        $emailParts = explode("@", $email);
        
        if (count($emailParts) < 2) {
            $this->logger->warning("Invalid email format: " . $email);
            return false;
        }

        $userDomain = $emailParts[1];
        $this->logger->debug("User affiliation domain: " . $userDomain);

        // Parsing des affiliations autorisées (suppression des espaces)
        $authorizedDomains = array_map('trim', explode(",", $this->authorized_affiliation));

        return in_array($userDomain, $authorizedDomains);
    }

    /**
     * Crée un nouvel utilisateur Shibboleth dans la base de données
     *
     * @param array $credentials
     * @return User
     */
    private function createShibbolethUser(array $credentials): User
    {
        $user = new User();
        $firstName = $credentials['firstName'] ?? '';
        $lastName = $credentials['lastName'] ?? '';
        
        $user
            ->setEmail($credentials['email'])
            ->setPassword($this->passwordHasher->hashPassword($user, random_bytes(32)))
            ->setFirstName($firstName !== '' ? ucfirst(strtolower($firstName)) : '')
            ->setLastName($lastName)
            ->setIsShibbolethUser(true)
            ->setRoles(["ROLE_USER"]);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $this->logger->info("New Shibboleth user created: " . $credentials['email']);

        $this->addToAwaitingGroups($user);

        return $user;
    }
}