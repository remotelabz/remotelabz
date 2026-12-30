<?php

namespace App\Controller;

use DateTimeImmutable;
use App\Form\NewPasswordType;
use App\Service\GitVersionService;
use App\Service\RemoteVersionService;

use App\Repository\UserRepository;
use App\Entity\PasswordResetRequest;
use App\Entity\SiteMessage;
use Doctrine\Common\Collections\Criteria;
use Nelmio\ApiDocBundle\Annotation\Model;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpKernel\KernelInterface;
use App\Repository\PasswordResetRequestRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use FOS\RestBundle\Controller\Annotations\Get;
use FOS\RestBundle\Controller\Annotations\Post;
use FOS\RestBundle\Controller\Annotations\Put;
use FOS\RestBundle\Controller\Annotations\Patch;
use FOS\RestBundle\Controller\Annotations\Delete;
use FOS\RestBundle\Controller\Annotations\View;
use FOS\RestBundle\Controller\Annotations\Route as RestRoute;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;


class SecurityController extends AbstractController
{
    /**
     * @var UrlGeneratorInterface
     */
    private $urlGenerator;

    /**
     * @var UserRepository
     */
    private $userRepository;

    /**
     * @var PasswordResetRequestRepository
     */
    private $passwordResetRequestRepository;

    /**
     * @var UserPasswordHasherInterface
     */
    public $passwordHasher;

    /**
     * @var GitVersionService
     */
    private $gitVersionService;

    /**
     * @var RemoteVersionService
     */
    private $remoteVersionService;

    protected $maintenance;
    protected $contact_mail;
    protected $entityManager;
     /** @var LoggerInterface $logger */
    private $logger;
    private Security $security;
    private bool $enableShibboleth;
    /** @var \Psr\Cache\CacheItemPoolInterface */
    private $cache;

    public function __construct(UrlGeneratorInterface $urlGenerator,
        UserRepository $userRepository,
        PasswordResetRequestRepository $passwordResetRequestRepository,
        UserPasswordHasherInterface $passwordHasher,
        bool $maintenance,
        string $contact_mail,
        EntityManagerInterface $entityManager,
        GitVersionService $gitVersionService,
        RemoteVersionService $remoteVersionService,
        LoggerInterface $logger,
        Security $security,
        // SECURITY FIX (H12): cache used to throttle password-reset requests.
        \Psr\Cache\CacheItemPoolInterface $cache,
        bool $enableShibboleth
    )
    {
        $this->urlGenerator = $urlGenerator;
        $this->userRepository = $userRepository;
        $this->passwordResetRequestRepository = $passwordResetRequestRepository;
        $this->passwordHasher = $passwordHasher;
        $this->maintenance = $maintenance;
        $this->contact_mail = $contact_mail;
        $this->entityManager = $entityManager;
        $this->gitVersionService = $gitVersionService;
        $this->remoteVersionService = $remoteVersionService;
        $this->logger = $logger;
        $this->security = $security;
        $this->cache = $cache;
        $this->enableShibboleth = $enableShibboleth;
    }

    #[Route(path: '/login', name: 'login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils, KernelInterface $kernel): Response
    {
        // get the login error if there is one
        $error = $authenticationUtils->getLastAuthenticationError();
        // last username entered by the user
        $lastUsername = $authenticationUtils->getLastUsername();
        if ($lastUsername === null) $lastUsername = "";
               
        $versionData = $this->gitVersionService->getFullVersion();
        $this->logger->debug('[SecurityController:login]::getFullVersion git version',$versionData);

        $generalMessage = $this->entityManager->getRepository(SiteMessage::class)->findActiveGeneral();

        return $this->render('security/login.html.twig',
        [
            'last_username' => $lastUsername,
            'error' => $error,
            'version' => $versionData['version_file'],
            'version_detail' => $this->buildVersionDetail($versionData),
            'maintenance' => $this->maintenance,
            'general_message' => $generalMessage ? $generalMessage->getMessage() : null
        ]);
    }

    #[Route(path: '/login/shibboleth', name: 'shibboleth_login', methods: ['GET', 'POST'])]
    public function shibboleth(UrlGeneratorInterface $urlGenerator): Response
    {
        return new RedirectResponse('/');
    }

    /**
     * Filet de sécurité des routes shib_login et shib_logout
     * (définies dans config/routes.yaml, sans attribut #[Route]).
     *
     * Quand le SP Shibboleth est correctement configuré, les chemins
     * /Shibboleth.sso/* sont interceptés au niveau Apache
     * (config/shibboleth/shib2.conf : "SetHandler shib") et n'atteignent
     * jamais Symfony. Si cette action s'exécute, la requête est passée
     * devant le SP : le handshake SSO n'a pas pu démarrer (mod_shib
     * désactivé, shib2.conf absent, shibd down...). On répond 503 avec une
     * explication et on loggue, au lieu du 302 silencieux vers /login qui
     * rendait le défaut invisible (incident du 30/12/2026 sur staging).
     */
    public function shibSpUnavailable(Request $request): Response
    {
        $this->logger->warning(
            '[SecurityController:shibSpUnavailable]::/Shibboleth.sso request reached Symfony: '
            . 'the Shibboleth SP (Apache mod_shib) did not handle it. '
            . 'Check on the server: apache2ctl -M | grep shib, '
            . '/etc/apache2/conf-enabled/shib2.conf, systemctl status shibd, '
            . 'curl -ks https://127.0.0.1:8443/Shibboleth.sso/status',
            [
                'url' => $request->getPathInfo(),
                'ip' => $request->getClientIp(),
                'shibboleth_enabled' => $this->enableShibboleth,
            ]
        );

        return $this->render(
            'security/shib_unavailable.html.twig',
            ['shibboleth_enabled' => $this->enableShibboleth],
            new Response('', Response::HTTP_SERVICE_UNAVAILABLE)
        );
    }

    /**
     * Détail de version affiché sous la page de login, selon la branche
     * courante (plan : doc/update-available-indicator.md) :
     *  - master          : dernière release GitHub ;
     *  - dev             : milestone ouvert courant ;
     *  - autre branche   : branche d'origine (+ milestone si issue de dev).
     *
     * Lecture de cache uniquement (remplie par le check post-login admin) :
     * la page de login est publique, on n'effectue AUCUN appel réseau ici.
     */
    private function buildVersionDetail(array $versionData): ?string
    {
        $status = $this->remoteVersionService->getCachedStatus();
        if ($status === null || empty($status['front'])) {
            return null;
        }

        $branch = $versionData['branch'] ?? 'unknown';
        $originBranch = $versionData['origin_branch'] ?? 'unknown';
        $remote = $status['front']['remote'] ?? null;
        if ($remote === null || $remote === '') {
            return null;
        }

        if ($branch === 'master') {
            return $remote;
        }
        if ($branch === 'dev') {
            return $remote;
        }

        return sprintf('branche issue de %s, %s', $originBranch, $remote);
    }

    #[Route(path: '/api/auth', name: 'api_login_check', methods: ['POST'])]
    public function jsonLogin(Request $request)
    {
        // logic is managed by JWT
    }

    
	#[Get('/api/logout', name: 'api_logout')]
    #[Route(path: '/logout', name: 'logout')]
    public function logout()
    {
        $this->logger->debug('[SecurityController:logout]::logout the user '.$this->security->getUser());
        $response = new Response();
        $response->headers->clearCookie('bearer', '/', null);
        $response->setContent(json_encode([
            'code'=> 200,
            'status'=>'success',
            'message' => 'logout']));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }

    #[Route(path: '/password/reset', name: 'reset_password', methods: ['GET', 'POST'])]
    public function resetPasswordAction(Request $request, MailerInterface $mailer): Response
    {
        $resetPasswordForm = $this->createFormBuilder([])
            ->add('email', EmailType::class)
            ->add('submit', SubmitType::class)
            ->getForm()
        ;

        $resetPasswordForm->handleRequest($request);

        if ($resetPasswordForm->isSubmitted() && $resetPasswordForm->isValid()) {
            $formData = $resetPasswordForm->getData();

            // SECURITY FIX (H12): throttle password-reset requests both per
            // client IP and per requested e-mail address, to stop e-mail
            // bombing and to limit the rate an attacker can request tokens.
            $emailKey = strtolower(trim((string) $formData['email']));
            if ($this->isResetThrottled($request, $emailKey)) {
                $this->addFlash('info', 'If your account exists, you will receive a link. Please check your emails (please do not forget to check spams).');

                return $this->render('security/request_reset.html.twig', [
                    'resetPasswordForm' => $resetPasswordForm->createView()
                ]);
            }

            $user = $this->userRepository->findOneBy([
                'email' => $formData['email']
            ]);

            if (null !== $user) {
                // SECURITY FIX (H12): cryptographically strong token (256 bits).
                // The previous value was sha1(email).sha1(uniqid()) — the first
                // 40 chars were derived from the (attacker-known) e-mail.
                $token = bin2hex(random_bytes(32));

                // SECURITY FIX (H12): keep a single active token per user —
                // issuing a new one invalidates all previous requests so an
                // attacker cannot hold several valid 30-minute windows.
                $entityManager = $this->entityManager;
                foreach ($this->passwordResetRequestRepository->findBy(['user' => $user]) as $previous) {
                    $entityManager->remove($previous);
                }

                $passwordResetRequest = new PasswordResetRequest();
                $passwordResetRequest
                    ->setUser($user)
                    ->setToken($token)
                    ->setCreatedAt(new DateTimeImmutable())
                ;

                $entityManager->persist($passwordResetRequest);
                $entityManager->flush();
                $this->registerResetAttempt($request, $emailKey);

                $message = (new Email())
                    ->from($this->contact_mail)
                    ->to($user->getEmail())
                    ->subject('Password reset')
                    ->html(
                        $this->renderView(
                            'emails/reset.html.twig',
                            [
                                'name' => $user->getName(),
                                'link' => $this->generateUrl('new_password', [
                                    'token' => $token
                                ], UrlGeneratorInterface::ABSOLUTE_URL)
                            ]
                        ),
                        'text/html'
                    )
                ;

                $mailer->send($message);

                //$this->addFlash('info', 'A link has been sent. Please check your emails (please do not forget to check spams).');
                $this->addFlash('info', 'If your account exists, you will receive a link. Please check your emails (please do not forget to check spams).');
            } else {
                //$this->addFlash('danger', 'There is no account registered with this email.');
                $this->addFlash('info', 'If your account exists, you will receive a link. Please check your emails (please do not forget to check spams).');
            }
        }

        return $this->render('security/request_reset.html.twig', [
            'resetPasswordForm' => $resetPasswordForm->createView()
        ]);
    }

    #[Route(path: '/password/reset/new', name: 'new_password', methods: ['GET', 'POST'])]
    public function newPasswordAction(Request $request)
    {
        $newPasswordForm = $this->createForm(NewPasswordType::class);
        $invalidToken = false;
        $expiredToken = false;

        $token = $request->query->get('token');
        $passwordResetRequest = $this->passwordResetRequestRepository->findOneBy(['token' => $token]);
        $invalidToken = (null === $passwordResetRequest);

        if (!$invalidToken) {
            $now = new DateTimeImmutable();
            $createdAt = $passwordResetRequest->getCreatedAt();
            $diffInMinutes = ($now->getTimestamp() - $createdAt->getTimestamp()) / 60;
            $expiredToken = ($diffInMinutes > 30);

            if (!$expiredToken) {
                $newPasswordForm->handleRequest($request);

                if ($newPasswordForm->isSubmitted() && $newPasswordForm->isValid()) {
                    $user = $passwordResetRequest->getUser();
                    $newPassword = $newPasswordForm->get('newPassword')->getData();
                    $confirmPassword = $newPasswordForm->get('confirmPassword')->getData();

                    if ($newPassword !== $confirmPassword) {
                        $this->addFlash('danger', "Passwords don't match.");
                    } else {
                        // Validation supplémentaire côté serveur (au cas où)
                        if (!$this->isPasswordComplex($newPassword)) {
                            $this->addFlash('danger', 'Password does not meet complexity requirements.');
                        } else {
                            $user->setPassword($this->passwordHasher->hashPassword($user, $newPassword));
                            
                            $entityManager = $this->entityManager;
                            $entityManager->persist($user);
                            
                            foreach ($this->passwordResetRequestRepository->findBy(['user' => $user]) as $request) {
                                $entityManager->remove($request);
                            }
                            
                            $entityManager->flush();
                            
                            $this->addFlash('success', 'Your password has been changed.');
                            
                            return $this->redirectToRoute('login');
                        }
                    }
                }
            }
        }

        return $this->render('security/password_reset.html.twig', [
            'invalidToken' => $invalidToken,
            'expiredToken' => $expiredToken,
            'newPasswordForm' => $newPasswordForm->createView()
        ]);
    }

    #[Route(path: '/login/code', name: 'code_login', methods: ['GET', 'POST'])]
    public function Codelogin(AuthenticationUtils $authenticationUtils, KernelInterface $kernel): Response
    {
        return $this->render('security/code_login.html.twig');
    }

    private function isPasswordComplex(string $password): bool
    {
        $hasMinLength = strlen($password) >= 12;
        $hasUpperCase = preg_match('/[A-Z]/', $password);
        $hasLowerCase = preg_match('/[a-z]/', $password);
        $hasNumber = preg_match('/[0-9]/', $password);
        $hasSpecialChar = preg_match('/[!@#$%\'&*{}()_+=;:,.<>?]/', $password);
        
        return $hasMinLength
            && $hasUpperCase
            && $hasLowerCase
            && $hasNumber
            && $hasSpecialChar;
    }

    /**
     * SECURITY FIX (H12): password-reset request throttling.
     * Limits both the number of requests per client IP and the number of
     * distinct e-mail addresses a single IP may target within an hour.
     */
    private function isResetThrottled(Request $request, string $emailKey): bool
    {
        $ip = $request->getClientIp() ?: $request->server->get('REMOTE_ADDR', 'unknown');

        // Max reset requests per IP per hour.
        $ipItem = $this->cache->getItem('pwreset_ip_' . md5($ip));
        if ($ipItem->isHit() && (int) $ipItem->get() >= 10) {
            return true;
        }
        // Max reset requests per e-mail address per hour.
        $emailItem = $this->cache->getItem('pwreset_email_' . md5($emailKey));
        if ($emailItem->isHit() && (int) $emailItem->get() >= 5) {
            return true;
        }
        // Max distinct e-mails targeted per IP per hour.
        $distinctItem = $this->cache->getItem('pwreset_distinct_' . md5($ip));
        if ($distinctItem->isHit()) {
            $set = (array) $distinctItem->get();
            if (!in_array($emailKey, $set, true) && count($set) >= 10) {
                return true;
            }
        }

        return false;
    }

    /**
     * SECURITY FIX (H12): record a (successful) reset request for throttling.
     */
    private function registerResetAttempt(Request $request, string $emailKey): void
    {
        $ip = $request->getClientIp() ?: $request->server->get('REMOTE_ADDR', 'unknown');

        $ipItem = $this->cache->getItem('pwreset_ip_' . md5($ip));
        $ipItem->set(($ipItem->isHit() ? (int) $ipItem->get() : 0) + 1);
        $ipItem->expiresAfter(3600);
        $this->cache->save($ipItem);

        $emailItem = $this->cache->getItem('pwreset_email_' . md5($emailKey));
        $emailItem->set(($emailItem->isHit() ? (int) $emailItem->get() : 0) + 1);
        $emailItem->expiresAfter(3600);
        $this->cache->save($emailItem);

        $distinctItem = $this->cache->getItem('pwreset_distinct_' . md5($ip));
        $set = $distinctItem->isHit() ? (array) $distinctItem->get() : [];
        if (!in_array($emailKey, $set, true)) {
            $set[] = $emailKey;
            $distinctItem->set($set);
            $distinctItem->expiresAfter(3600);
            $this->cache->save($distinctItem);
        }
    }
}
