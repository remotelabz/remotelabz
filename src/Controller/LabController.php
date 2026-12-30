<?php

namespace App\Controller;

use IPTools;
use App\Entity\Lab;
use App\Entity\Device;
use App\Entity\Network;
use App\Entity\Activity;
use App\Entity\LabInstance;
use App\Entity\EditorData;
use App\Entity\DeviceInstance;
use App\Entity\NetworkInterfaceInstance;
use App\Entity\NetworkInterface;
use App\Entity\NetworkSettings;
use App\Security\ACL\LabVoter;
use GuzzleHttp\Psr7;
use App\Form\LabType;
use GuzzleHttp\Client;
use App\Form\DeviceType;
use Psr\Log\LoggerInterface;
use App\Repository\LabRepository;
use App\Repository\ConfigWorkerRepository;
use App\Exception\WorkerException;
use App\Service\Network\UrlFetchPolicy;
use App\Repository\UserRepository;
use App\Repository\BookingRepository;
use FOS\RestBundle\Context\Context;
use App\Repository\DeviceRepository;
use Remotelabz\Message\Message\InstanceActionMessage;
use JMS\Serializer\SerializerInterface;
use App\Exception\NotInstancedException;
use JMS\Serializer\SerializationContext;
use App\Repository\LabInstanceRepository;
use Doctrine\Common\Collections\Criteria;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\RequestException;
use App\Exception\AlreadyInstancedException;
use App\Repository\OperatingSystemRepository;
use App\Repository\HypervisorRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use App\Repository\NetworkInterfaceRepository;
use App\Service\ChatService;
use App\Service\EveNg\ImageCatalog;
use App\Service\Lab\LabImporter;
use App\Service\Lab\Unl\UnlImporter;
use App\Service\UploadLimit;
use App\Service\Lab\BannerManager;
use App\Service\LabInternetManager;
use App\Service\LabShareManager;
use App\Service\SharedLabSecurityManager;
use App\Repository\FlavorRepository;
use App\Service\LabBannerFileUploader;
use App\Repository\PracticalSubjectRepository;
use App\Entity\TextObject;
use App\Entity\Picture;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use FOS\RestBundle\Controller\Annotations\QueryParam;
use FOS\RestBundle\Controller\Annotations\Get;
use FOS\RestBundle\Controller\Annotations\Post;
use FOS\RestBundle\Controller\Annotations\Put;
use FOS\RestBundle\Controller\Annotations\Patch;
use FOS\RestBundle\Controller\Annotations\Delete;
use FOS\RestBundle\Controller\Annotations\View;
use FOS\RestBundle\Controller\Annotations\Route as RestRoute;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use App\Entity\User;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\ORMException;
use Exception;
use ZipArchive;
use PharData;
use Phar;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\ParamConverter;
use Symfony\Component\Security\Http\Attribute\Security;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Common\Collections\Order;


class LabController extends Controller
{
    /** @var LoggerInterface $logger */
    private $logger;

    /** @var LabRepository $labRepository */
    private $labRepository;
    private $deviceRepository;
    private $operatingSystemRepository;
    private $flavorRepository;
    private $serializer;
    private $labInstanceRepository;
    private $bookingRepository;
    private $configWorkerRepository;
    private $hypervisorRepository;
    private $entityManager;
    private $chatService;
    private $labInternetManager;
    /** @var \App\Service\Network\UrlFetchPolicy */
    private $urlFetchPolicy;
    /**
     * LabController constructor.
     *
     * @param LoggerInterface $logger
     * @param LabRepository $labRepository
     * @param DeviceRepository $deviceRepository
     * @param operatingSystemRepository $operatingSystemRepository
     * @param HypervisorRepository $hypervisorRepository
     * @param FlavorRepository $flavorRepository
     * @param SerializerInterface $serializerInterface
     * @param LabInstanceRepository $labInstanceRepository
     * @param BookingRepository $bookingRepository
     * @param ConfigWorkerRepository $configWorkerRepository
     * @param EntityManagerInterface $entityManager
     */
    

    public function __construct(
        LoggerInterface $logger,
        LabRepository $labRepository,
        DeviceRepository $deviceRepository,
        operatingSystemRepository $operatingSystemRepository,
        HypervisorRepository $hypervisorRepository,
        FlavorRepository $flavorRepository,
        SerializerInterface $serializerInterface,
        LabInstanceRepository $labInstanceRepository,
        BookingRepository $bookingRepository,
        ConfigWorkerRepository $configWorkerRepository,
        EntityManagerInterface $entityManager,
        ChatService $chatService,
        LabInternetManager $labInternetManager,
        UrlFetchPolicy $urlFetchPolicy)
    {
        // SECURITY FIX (H2): server-side fetch policy for image URLs.
        $this->urlFetchPolicy = $urlFetchPolicy;
        $this->chatService = $chatService;
        $this->labInternetManager = $labInternetManager;
        $this->logger = $logger;
        $this->labRepository = $labRepository;
        $this->deviceRepository = $deviceRepository;
        $this->operatingSystemRepository=$operatingSystemRepository;
        $this->hypervisorRepository=$hypervisorRepository;
        $this->flavorRepository=$flavorRepository;
        $this->serializer = $serializerInterface;
        $this->labInstanceRepository = $labInstanceRepository;
        $this->bookingRepository = $bookingRepository;
        $this->configWorkerRepository = $configWorkerRepository;
        $this->entityManager = $entityManager;
    }

    
	#[Get('/api/labs', name: 'api_get_labs')]
	#[QueryParam(name: "limit", requirements: "\d+", default: "10")]
    // SECURITY FIX (H10): listing labs is a teacher capability. The attribute
    // was commented out, letting any ROLE_USER enumerate every lab.
    #[Security("is_granted('ROLE_TEACHER') or is_granted('ROLE_ADMINISTRATOR')", message: "Access denied.")]
    #[Route(path: '/labs', name: 'labs')]
    public function indexAction(Request $request, UserRepository $userRepository)
    {
        $search = $request->query->get('search', '');
        //$this->logger->debug("[LabController:]Search:".$search);
        //$this->logger->debug("[LabController:]User id:".$this->getUser()->getId());
        if  ($this->getUser()->isAdministrator())
            $author = $request->query->get('author', 1);
        // SECURITY FIX (H10): non-admins may not list another user's labs
        // through the "author" parameter — always scope to their own id.
        else
            $author = $this->getUser()->getId();
        //$this->logger->debug("[LabController:]Author :".$author);
        
        $limit = $request->query->get('limit', 10);
        $page = $request->query->get('page', 1);
        $virtuality = $request->query->get('virtuality');
        $orderBy = $request->query->get('order_by', 'lastUpdated');
        $sortDirection = $request->query->get('sort_direction', 'DESC');
        $sortDirection = 'ASC' === strtoupper($sortDirection) ? Order::Ascending : Order::Descending;

        //Have to distinguish exact request from Sandbox and other request
        if (strpos($search,"Sandbox_") === false ) {
            $criteria = Criteria::create()
                ->where(Criteria::expr()->contains('name', $search));
        }
        else {$criteria = Criteria::create()
            ->where(Criteria::expr()->eq('name', $search));
            //$this->logger->debug("[LabController:indexAction]::Sandbox search detected"); 
        }

        if ($author > 1) {
            $criteria->andWhere(Criteria::expr()->eq('author', $userRepository->find($author)));
            $criteria_Sandbox = Criteria::create()
            	->where(Criteria::expr()->startsWith('name', 'Sandbox_'))
				->andWhere(Criteria::expr()->eq('author', $userRepository->find($author)));
		} else {
			 $criteria_Sandbox = Criteria::create()
            	->where(Criteria::expr()->startsWith('name', 'Sandbox_'));
		}

        $criteria
            ->andWhere(Criteria::expr()->eq('isTemplate', false))
            ->orderBy([
                $orderBy => $sortDirection
            ]);

        $labs = $this->labRepository->matching($criteria);
        $count = $labs->count();
        $virtualCount = $labs->filter(function ($lab) {
            return $lab->getVirtuality() === 1;
        })->count();
        $physicalCount = $labs->filter(function ($lab) {
            return $lab->getVirtuality() === 0;
        })->count();

        if ($virtuality !== null) {
            if ($virtuality === "1") {
                $labs = $labs->filter(function ($lab) {
                    return $lab->getVirtuality() === 1;
                });
            }
            elseif ($virtuality === "0") {
                $labs = $labs->filter(function ($lab) {
                    return $lab->getVirtuality() === 0;
                });
            }
        }

        $nb_sandbox = $this->labRepository->matching($criteria_Sandbox)->count();

        $currentCount = $labs->count();
        // paging results
        try {
            $labs = $labs->slice($page * $limit - $limit, $limit);
        } catch (ORMException $e) {
            throw new NotFoundHttpException('Incorrect order field or sort direction', $e, $e->getCode());
        }

        if ('json' === $request->getRequestFormat()) {
            return $this->json($labs, 200, [], ["api_get_lab"]);
        }

        return $this->render('lab/index.html.twig', [
            'labs' => $labs,
            'count' => [
                'total' => $count-$nb_sandbox,
                'current' => $currentCount,
                'virtual' => $virtualCount-$nb_sandbox,
                'physical' => $physicalCount
            ],
            'search' => $search,
            'limit' => $limit,
            'page' => $page,
            'author' => $author,
        ]);
    }

    
    /*
     
    #[Route(path: '/dashboard/labs', name: 'dashboard_labs')]
    public function dashboardIndexAction(Request $request, UserRepository $userRepository)
    {
        $search = $request->query->get('search', '');
        $author = $request->query->get('author', 0);
        $limit = $request->query->get('limit', 10);
        $page = $request->query->get('page', 1);

        $criteria = Criteria::create()
            ->where(Criteria::expr()->contains('name', $search));

        if ($author > 0) {
            $criteria->andWhere(Criteria::expr()->eq('author', $userRepository->find($author)));
        }

        $criteria
            ->orderBy([
                'name' => Order::Ascending
            ])
        ;

        $labs = $this->labRepository->matching($criteria);
        $count = $labs->count();

        return $this->render('lab/dashboard_index.html.twig', [
            'labs' => $labs->slice($page * $limit - $limit, $limit),
            'count' => $count,
            'search' => $search,
            'limit' => $limit,
            'page' => $page,
            'author' => $author,
        ]);
    }
        */
    
	#[Get('/api/labs/template', name: 'api_get_labs_template')]
	#[Security("is_granted('ROLE_TEACHER') or is_granted('ROLE_ADMINISTRATOR')", message: "Access denied.")]
    public function getLabTemplates(Request $request, UserRepository $userRepository)
    {

        $labs = $this->labRepository->findBy(["isTemplate" => true]);
        
        if ('json' === $request->getRequestFormat()) {
            return $this->json($labs, 200, [], ["api_get_lab"]);
        }
    }

    #[Get('/api/labs/template/{id<\d+>}', name: 'api_get_lab_template_by_uuid')]
    #[Security("is_granted('ROLE_TEACHER') or is_granted('ROLE_ADMINISTRATOR')", message:"Access denied.")]
    public function getOneLabTemplate(Request $request, int $id)
    {
        $labs = $this->labRepository->find($id);
        if ('json' === $request->getRequestFormat()) {
            return $this->json($labs, 200, [], ["api_get_lab_template"]);
        }
    }

    
    /*public function getTeacherLabs(Request $request, UserRepository $userRepository)
        {
            //$user = $userRepository->find(['id' => $id]);
            $user = $this->getUser();
            if ($user && $user->hasRole("ROLE_TEACHER")) {
                $labs = $this->labRepository->findByAuthorAndGroups($user);
    
                if ('json' === $request->getRequestFormat()) {
                    return $this->json($labs, 200, [], ["api_get_lab"]);
                }
            }
            else {
                throw new BadRequestHttpException("User ".$user->getName()." is not a teacher");
            }
        }*/
    
	#[Get('/api/labs/{id<\d+>}', name: 'api_get_lab')]
    #[Route(path: '/labs/{id<\d+>}', name: 'show_lab', methods: 'GET')]
    public function showAction(
        int $id,
        Request $request,
        UserInterface $user,
        LabInstanceRepository $labInstanceRepository,
        LabRepository $labRepository,
        SerializerInterface $serializer)
    {
        $lab = $labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::SEE, $lab);

        if (!$lab) {
            throw new NotFoundHttpException("Lab " . $id . " does not exist.");
        }
        
        // Remove all instances not belongs to current user (changes are not stored in database)
        $userLabInstance = $labInstanceRepository->findByUserAndLab($user, $lab);
        // $lab->setInstances($userLabInstance != null ? [$userLabInstance] : []);
        $deviceStarted = [];

        foreach ($lab->getDevices()->getValues() as $device) {
            $deviceStarted[$device->getId()] = false;

            if ($userLabInstance && $userLabInstance->getUserDeviceInstance($device)) {
                $deviceStarted[$device->getId()] = true;
            }
        }

        $bookings = $this->bookingRepository->findBy(["lab" => $lab],['startDate'=>'ASC']);
        $hasBooking = false;
        foreach ($bookings as $booking) {
            $now = new \DateTimeImmutable("now");
            if ($booking->getStartDate() <= $now && $now < $booking->getEndDate()) {
                $hasBooking = ['uuid' => $booking->getOwner()->getUuid(), 'type' => $booking->getReservedFor()];
                break;
            }
        }
        if ('json' === $request->getRequestFormat()) {
            $context=$request->get('_route');
            //Change the context value to limit the return information
            return $this->json($lab, 200, [], [$context]);
        }

        $instanceManagerProps = [
            'user' => $this->getUser(),
            'labInstance' => $userLabInstance,
            'lab' => $lab,
            'isJitsiCallEnabled' => (bool) $this->getParameter('app.enable_jitsi_call'),
            'isSandbox' => false,
            'hasBooking' => $hasBooking,
            'chatAccessible' => $this->chatService->canChat($lab, $this->getUser())
        ];

        $props=$serializer->serialize(
            $instanceManagerProps,
            'json',
            //SerializationContext::create()->setGroups(['api_get_lab', 'api_get_user', 'api_get_group', 'api_get_lab_instance', 'api_get_device_instance'])
            SerializationContext::create()->setGroups(['api_get_lab','api_get_lab_instance'])
        );
        //$this->logger->debug("[LabController:]show_lab props".$props);
        return $this->render('lab/view.html.twig', [
            'lab' => $lab,
            'labInstance' => $userLabInstance,
            'deviceStarted' => $deviceStarted,
            'user' => $user,
            'props' => $props,
            // Lab-level Internet state: the Connect/Disconnect button follows
            // it, but only when the lab is internet authorized.
            'internetConnected' => $labInstanceRepository->isLabInternetConnected($lab),
        ]);
    }

    #[Route(path: '/labs/chat/{labUuid}', name: 'lab_chat_window', methods: ['GET'],
        requirements: ['labUuid' => '[[:xdigit:]]{8}-[[:xdigit:]]{4}-[[:xdigit:]]{4}-[[:xdigit:]]{4}-[[:xdigit:]]{12}'])]
    public function chatWindowAction(
        string $labUuid,
        UserInterface $user,
        LabRepository $labRepository
    ): Response
    {
        $lab = $labRepository->findOneBy(['uuid' => $labUuid]);
        if (!$lab) {
            throw new NotFoundHttpException("Lab with uuid " . $labUuid . " does not exist.");
        }

        $this->denyAccessUnlessGranted(LabVoter::SEE, $lab);
        if (!$this->chatService->canChat($lab, $user)) {
            throw new AccessDeniedException('You are not allowed to open the chat window of this lab.');
        }

        $props = $this->serializer->serialize(
            ['user' => $user, 'lab' => $lab],
            'json',
            SerializationContext::create()->setGroups(['api_get_lab'])
        );

        return $this->render('lab/chat_window.html.twig', [
            'lab' => $lab,
            'props' => $props,
        ]);
    }

    #[Route(path: '/labs/guest/{id<\d+>}', name: 'show_lab_to_guest', methods: 'GET')]
    public function showToGuestAction(
        int $id,
        Request $request,
        UserInterface $guestUser,
        LabInstanceRepository $labInstanceRepository,
        LabRepository $labRepository,
        SerializerInterface $serializer)
    {
        $lab = $labRepository->find($id);

        if (!$lab) {
            throw new NotFoundHttpException("Lab " . $id . " does not exist.");
        }
        if ($lab != $this->getUser()->getLab()) {
            return $this->redirectToRoute("show_lab_to_guest", ["id" => $this->getUser()->getLab()->getId()]);
        }
        // Remove all instances not belongs to current user (changes are not stored in database)
        $userLabInstance = $labInstanceRepository->findByGuestAndLab($guestUser, $lab);
        // $lab->setInstances($userLabInstance != null ? [$userLabInstance] : []);
        $deviceStarted = [];

        foreach ($lab->getDevices()->getValues() as $device) {
            $deviceStarted[$device->getId()] = false;

            if ($userLabInstance && $userLabInstance->getUserDeviceInstance($device)) {
                $deviceStarted[$device->getId()] = true;
            }
        }

        if ('json' === $request->getRequestFormat()) {
            $context=$request->get('_route');
            //Change the context value to limit the return information
            return $this->json($lab, 200, [], [$context]);
        }

        $instanceManagerProps = [
            'user' => $this->getUser(),
            'labInstance' => $userLabInstance,
            'lab' => $lab,
            'isJitsiCallEnabled' => (bool) $this->getParameter('app.enable_jitsi_call'),
            'isSandbox' => false,
            'hasBooking' => false,
            'chatAccessible' => $this->chatService->canChat($lab, $this->getUser())
        ];

        $props=$serializer->serialize(
            $instanceManagerProps,
            'json',
            //SerializationContext::create()->setGroups(['api_get_lab', 'api_get_user', 'api_get_group', 'api_get_lab_instance', 'api_get_device_instance'])
            SerializationContext::create()->setGroups(['api_invitation_codes','api_get_lab','api_get_lab_instance'])
        );
        //$this->logger->debug("[LabController:]show_lab props".$props);
        return $this->render('lab/guest_view.html.twig', [
            'lab' => $lab,
            'labInstance' => $userLabInstance,
            'deviceStarted' => $deviceStarted,
            'user' => $guestUser,
            'props' => $props,
        ]);
    }

    
	#[Get('/api/labs/info/{id<\d+>}', name: 'api_get_lab_test')]
    public function showActionTest(
        int $id,
        Request $request,
        UserInterface $user,
        LabInstanceRepository $labInstanceRepository,
        LabRepository $labRepository,
        SerializerInterface $serializer)
    {
        $lab = $labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::SEE, $lab);

        $labInfo = $labRepository->findLabInfoById($id);

        $shares = [];
        $shareChoices = [];
        if (!is_null($lab)) {
            foreach ($lab->getShares() as $share) {
                $shares[] = [
                    'id' => $share->getId(),
                    'sharedWith' => $share->getSharedWith()?->getId(),
                    'sharedWithUuid' => $share->getSharedWith()?->getUuid(),
                    'sharedWithName' => $share->getSharedWith()?->getName(),
                    'group' => $share->getGroup()?->getUuid(),
                    'groupName' => $share->getGroup()?->getName()
                ];
            }

            // Every group the current user belongs to is offered as a scope of a
            // sharing rule, with the labs of that group as possible targets.
            // The shared lab does not have to be available in that group: this
            // is what allows it to stay hidden from the members of the group.
            $userGroups = (method_exists($user, 'getGroupsInfo')) ? $user->getGroupsInfo() : [];
            foreach ($userGroups as $userGroup) {
                $targets = [];
                foreach ($userGroup->getLabs() as $target) {
                    if ($target->getId() === $lab->getId()) {
                        continue;
                    }
                    $targets[] = ['id' => $target->getId(), 'name' => (string) $target->getName()];
                }
                usort($targets, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

                $shareChoices[] = [
                    'group' => [
                        'uuid' => $userGroup->getUuid(),
                        'name' => (string) $userGroup->getName()
                    ],
                    'labs' => $targets
                ];
            }
            usort($shareChoices, fn (array $a, array $b) => strcasecmp($a['group']['name'], $b['group']['name']));
        }

        $data = [
            "id"=>$labInfo["id"],
            "name"=>$labInfo["name"],
            "description"=>$labInfo["description"],
            "body"=>$labInfo["body"],
            "author"=>$labInfo["author"],
            "author_id"=>$labInfo["authorId"] ?? null,
            "version"=>$labInfo["version"],
            "lock"=>$labInfo["locked"],
            "banner"=>$labInfo["banner"],
            "timer"=>$labInfo["timer"],
            "chatEnabled"=>$labInfo["chatEnabled"] ?? false,
            "isInternetAuthorized"=>$labInfo["isInternetAuthorized"] ?? true,
            "isInternetConnected"=>$labInstanceRepository->isLabInternetConnected($lab),
            "shares"=>$shares,
            "shareChoices"=>$shareChoices
        ];

        $response = new Response();
        $response->setContent(json_encode([
            'code'=>200,
            'status'=>'success',
            'data' =>$data]));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }

    #[Route(path: '/labs/{id<\d+>}/see/{instanceId<\d+>}', name: 'see_lab')]
    #[Route(path: '/labs/guest/{id<\d+>}/see/{instanceId<\d+>}', name: 'see_lab_guest')]
    public function seeAction(Request $request, int $id, int $instanceId)
    {

        $lab = $this->labRepository->find($id);
        //$labInstance = $this->labInstanceRepository->findByUserAndLab($this->getUser(), $lab);
        $labInstance = $this->labInstanceRepository->find($instanceId);
        if($labInstance == null || $labInstance->getLab() != $lab) {
            //$redirectTo = $this->getRedirectUrl();
               /* return new JsonResponse(array(
                    'status' => 'error',
                    'message' => 'Forbidden',
                    //'redirect' => $redirectTo,
                ), Response::HTTP_FORBIDDEN);*/
                return new Response('Forbidden', Response::HTTP_FORBIDDEN);
            //throw new NotFoundHttpException("Lab " . $id . " does not exist.");
        }
        if ($request->get('_route') == "see_lab_guest") {
            if ($lab != $this->getUser()->getLab() || $labInstance->getOwner() != $this->getUser()) {
                return $this->redirectToRoute("show_lab_to_guest", ["id"=>$this->getUser()->getLab()->getId()]);
            }
        }
        else {
            $isMember = false;
            $isGroupAdmin = false;
            foreach($lab->getGroups() as $group) {
                if ($this->getUser()->isMemberOf($group)) {
                    $isMember = true;
                }
                if ($group->isElevatedUser($this->getUser())) {
                    $isGroupAdmin = true;
                }
            }
            $isAdmin = ($this->getUser()->isAdministrator());
            $isLabAuthor = ($lab->getAuthor() == $this->getUser());
            if (!$isAdmin && !$isLabAuthor && !$isMember) {
                return $this->redirectToRoute("index");
            }
            $isOwner = false;
            if ($labInstance->getOwnedBy() == "group") {
                $isOwner = $this->getUser()->isMemberOf($labInstance->getOwner());
            }
            else if ($labInstance->getOwnedBy() == "user"){
                $isOwner = ($this->getUser() == $labInstance->getOwner());
            }
                 
            if (!$isAdmin && !$isLabAuthor && !$isGroupAdmin && !$isOwner) {
                return $this->redirectToRoute("index");
            }
        }

        if ( !is_null($lab))
        {
            $this->logger->info("Lab '".$lab->getName()."' is seen by : ".$this->getUser()->getUserIdentifier());
        

        if (!$lab) {
            throw new NotFoundHttpException("Lab " . $id . " does not exist.");
        };

        if ($request->getContentTypeFormat() === 'json') {
            $lab = json_decode($request->getContent(), true);
        }

        return $this->render('editor.html.twig', ['id' => $id]);
    }
    else
        { 
            if (!is_null($lab))
                $this->logger->warning("User ".$this->getUser()->getUserIdentifier()." has tried to see the lab".$lab->getName());
            else 
                $this->logger->warning("User ".$this->getUser()->getUserIdentifier()." has tried to see a lab");
            return $this->redirectToRoute('index');
        }
    }

    
	#[Get('/api/labs/{id<\d+>}/html', name: 'api_get_lab_details')]
    public function getLabDetails(
        int $id,
        Request $request,
        UserInterface $user,
        LabInstanceRepository $labInstanceRepository,
        LabRepository $labRepository,
        SerializerInterface $serializer)
    {
        $lab = $labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::SEE, $lab);

        $details = $labRepository->findLabDetailsById($id);

        $response = new Response();
        $response->setContent(json_encode([
            'code '=> 200,
            'status'=>'success',
            'data' => $details['tasks']]));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }

    
	#[Post('/api/labs', name: 'api_new_lab')]
	#[Security("is_granted('ROLE_TEACHER') or is_granted('ROLE_ADMINISTRATOR') or is_granted('ROLE_SUPER_ADMINISTRATOR')", message: "Access denied.")]
    #[Route(path: '/labs/new', name: 'new_lab')]
    #[Route(path: '/labsSandbox/new', name: 'new_lab_template')]
    #[Route(path: '/labsPhysical/new', name: 'new_physical_lab')]
    public function newAction(Request $request)
    {

        $lab = json_decode($request->getContent(), true);

        //$this->logger->debug('[LabController:newAction]:New lab data: ' . json_encode($lab));

        $criteria = Criteria::create()
            ->where(Criteria::expr()->startsWith('name', 'Untitled Lab'));

        $untitledLabsCount = count($this->labRepository->matching($criteria));
        $name = 'Untitled Lab';

        if ($untitledLabsCount != 0) {
            $name .= ' (' . $untitledLabsCount . ')';
        }

        $lab = new Lab();
        $lab->setName($name)
            ->setAuthor($this->getUser());

        if ('new_physical_lab' == $request->get('_route')) {
            $lab->setVirtuality(false);
        }
        else {
            $lab->setVirtuality(true);
        }

        $entityManager = $this->entityManager;
        $entityManager->persist($lab);
        $entityManager->flush();

        if ('new_lab_template' == $request->get('_route')) {
            $lab->setIsTemplate(true);
        }

        $filesystem = new Filesystem();
            try {
                $src=$this->getParameter('directory.public.images').'/logo/nopic.jpg';
                $dst=$this->getParameter('directory.public.upload.lab.banner').'/'.$lab->getId().'/nopic.jpg';
            $filesystem->copy($src,$dst);
            //$this->logger->debug("[LabController:newAction]:Copy banner from ".$src." to ".$dst);
            $lab->setBanner('nopic.jpg');
            }
            catch (IOExceptionInterface $exception) {
                $this->logger->error("[LabController:newAction]:An error occurred while creating your directory at ".$exception->getPath());
            }

        /* foreach($this->getUser()->getGroups() as $group) {
            if ($group->getGroup()->getName() !== "Default group")
                $group->getGroup()->addLab($lab);
        }
        */

        $this->logger->info($this->getUser()->getUserIdentifier() . " creates lab named " . $lab->getName());
        $entityManager->persist($lab);

        if ('json' === $request->getRequestFormat()) {
            return $this->json($lab, 200, [], ['api_get_lab']);
        }
        $entityManager->flush();

        if ('new_lab_template' == $request->get('_route')) {
            return $this->redirectToRoute('edit_lab_template', [
                'id' => $lab->getId()
            ]);
        }

        return $this->redirectToRoute('edit_lab', [
            'id' => $lab->getId()
        ]);
    }

    /*
    Add a device submitted from API to the lab $id
    */
	#[Post('/api/labs/{id<\d+>}/devices', name: 'api_add_device_lab')]
    public function addDeviceAction(Request $request, int $id, NetworkInterfaceRepository $networkInterfaceRepository)
    {
        $lab = $this->labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);
        

        if ( ($lab->getAuthor()->getId() == $this->getUser()->getId() ) or $this->getUser()->isAdministrator() )
        {
            $this->logger->debug("[LabController:addDeviceAction]::Add device to a lab ".$lab->getName()." from API by : ".$this->getUser()->getUserIdentifier());
        
        $device = new Device();
        
        $deviceForm = $this->createForm(DeviceType::class, $device);
        $deviceForm->handleRequest($request);

        if ($request->getContentTypeFormat() === 'json') {
            $device_array = json_decode($request->getContent(), true);
            /*$json_example='{
                "id": 121,
                "name": "FortiGate-v7.2.0",
                "brand": "",
                "model": "",
                "launchOrder": 0,
                "launchScript": null,
                "type": "vm",
                "virtuality": 1,
                "hypervisor": 7,
                "operatingSystem": 34,
                "controlInterface": null,
                "flavor": 8,
                "networkInterfaces":2,
                "uuid": "a697b0da-1427-46a7-9dc5-34e3435060c3",
                "createdAt": "2022-09-16T22:16:36+02:00",
                "lastUpdated": "2022-09-18T12:01:23+02:00",
                "controlProtocolTypes": [{ "id": 3 }],
                "editorData": {
                    "id": 119,
                    "x": 0,
                    "y": 0
                },
                "isTemplate": true
            }';
            $device_array = json_decode($json_example, true);*/
            //Delete this key otherwise the validation doesn't work.
            unset($device_array['controlProtocolTypes']);
            $device_array['networkInterfaces']=count($device_array['networkInterfaces']);
            $this->logger->debug("[LabController:addDeviceAction]::Add a device to lab via API from addDeviceAction: the request and json:",$device_array);
            
            if (!empty($device_array["isos"])) {
                // Extraire uniquement les IDs des ISOs
                $isoIds = array_map(function($iso) {
                    // Si c'est un tableau avec un 'id', on le récupère
                    if (is_array($iso) && isset($iso['id'])) {
                        return $iso['id'];
                    }
                    // Si c'est déjà un ID, on le garde
                    if (is_numeric($iso)) {
                        return $iso;
                    }
                    return null;
                }, $device_array["isos"]);
                
                // Filtrer les valeurs null
                $device_array["isos"] = array_filter($isoIds);
                
                $this->logger->debug("[LabController:addDeviceAction]::ISO IDs:", $device_array["isos"]);
            } else {
                $device_array["isos"] = [];
            }
          
            $deviceForm->submit($device_array);
        }

        if ($deviceForm->isSubmitted()) {
            if ($deviceForm->isValid()) {
                $entityManager = $this->entityManager;
                $this->logger->debug("[LabController:addDeviceAction]::Add device in lab form submitted is valid");

                /*$editorData = new EditorData();
                $editorData->
                $editorData->
                $entityManager->persist($editorData);*/

                /** @var Device $device */
                $new_device = $deviceForm->getData();
                $editorData=$new_device->getEditorData();
                $editorData->setX($device_array['editorData']['x']);
                $editorData->setY($device_array['editorData']['y']);

                // Récupérer le device source plus tôt pour pouvoir copier ses specs CPU
                $sourceDevice = $this->deviceRepository->find($device_array['id']);

                //$new_device->setCount($device_array['count']);
                if (isset($device_array['icon'])) {
                    $new_device->setIcon($device_array['icon']);
                }
                if (isset($device_array['template'])) {
                    $new_device->setTemplate($device_array['template']);
                }
                $new_device->setType($device_array['type']);
                $new_device->setAuthor($this->getUser());
                $hypervisor = $this->hypervisorRepository->find($device_array['hypervisor']);
                
                $new_device->setHypervisor($hypervisor);
                $new_device->setVirtuality($device_array['virtuality']);

                $new_device->setNbCpu($device_array['nbCpu'] ?? $sourceDevice?->getNbCpu() ?? 1);
                $new_device->setNbCore($device_array['nbCore'] ?? $sourceDevice?->getNbCore());
                $new_device->setNbSocket($device_array['nbSocket'] ?? $sourceDevice?->getNbSocket());
                $new_device->setNbThread($device_array['nbThread'] ?? $sourceDevice?->getNbThread());


                $this->logger->debug("[LabController:addDeviceAction]::Device added : ".$new_device->getName());
                $entityManager->persist($new_device);
                $editorData->setDevice($new_device);
                $entityManager->flush();
                $device = $this->deviceRepository->find($device_array['id']);
                //$this->logger->debug("[LabController:addDeviceAction]::Source device id adds is :".$device_array['id']);
                //$i=0;
                
                // TODO Create an networkinterface for sanbox_device 

                if ( str_starts_with(strtolower($lab->getName()),"sandbox_device") ) {
                    $new_network_inter=new NetworkInterface();
                    $new_network_inter->setName("eth_sandbox");
                    $new_network_inter->setVlan(0);
                    $new_network_setting=new NetworkSettings();
                    $new_network_setting->setName("eth_sandbox");
                    $new_network_inter->setSettings($new_network_setting);
                    $new_device->addNetworkInterface($new_network_inter);
                }
                
                if ($device_array['networkInterfaces'] > 0) {
                    foreach ($device->getNetworkInterfaces() as $network_int) {
                        $new_network_inter=new NetworkInterface();
                        $new_setting=new NetworkSettings();
                        $new_setting=clone $network_int->getSettings();
                        $new_network_inter->setSettings($new_setting);
                        $new_network_inter->setName($network_int->getName());
                        //$i=$i+1;
                        $new_network_inter->setIsTemplate(true);
                        $new_network_inter->setVlan($network_int->getVlan());
                        $new_network_inter->setConnection($network_int->getConnection());
                        $new_network_inter->setConnectorType($network_int->getConnectorType());
                        $new_network_inter->setConnectorLabel($network_int->getConnectorLabel());
                        $new_device->addNetworkInterface($new_network_inter);
                        $new_setting->setName($new_network_inter->getName());
                        $entityManager->persist($new_network_inter);
                        $entityManager->persist($new_setting);
                    }
                }

                foreach ($device->getControlProtocolTypes() as $control_protocol) {
                    $new_device->addControlProtocolType($control_protocol);        

                }
                $entityManager->persist($new_device);
                $entityManager->flush();
                $this->adddeviceinlab($new_device, $lab);

                return $this->json($new_device, 201, [], ['api_get_device']);
            } else {
                $this->logger->debug("[LabController:addDeviceAction]::Add device in lab form submitted is not valid");
                $this->logger->debug($deviceForm->getErrors());
                foreach ($deviceForm->getErrors(true) as $error) {
                    $this->logger->debug("[LabController:addDeviceAction]::Error validating on data :".$error->getOrigin()->getName());
                    $this->logger->debug("[LabController:addDeviceAction]::Error validating :".$error->getMessage());
                }
            }
        }
        return $this->json($deviceForm, 200, [], ['api_get_device']);
    }
        else {
            $this->logger->warning("User ".$this->getUser()->getUserIdentifier()." has tried, via API, to add a device to lab".$lab->getName());
            return $this->redirectToRoute('index');
        }
    }

    private function adddeviceinlab(Device $new_device, Lab $lab) {
        
        // Imported devices may have no hypervisor (e.g. an image the user chose
        // to skip during an EVE-NG import).
        if (null !== $new_device->getHypervisor() && 'lxc' === $new_device->getHypervisor()->getName()) {
            //$this->logger->debug("[LabController:adddeviceinlab]::Set type to container to device ". $new_device->getName() .",".$new_device->getUuid());
            $new_device->setType('container');
        }

        $entityManager = $this->entityManager;
        $lab->setLastUpdated(new \DateTimeImmutable());
        $entityManager->persist($new_device);
        $lab->addDevice($new_device);
        $entityManager->persist($lab);
        $entityManager->flush();
        $this->logger->debug("[LabController:adddeviceinlab]::Add device ".$new_device->getName()." in lab ".$lab->getName()." is done");
    }

    #[Route(path: '/admin/labs/{id<\d+>}/edit', name: 'edit_lab')]
    #[Route(path: '/admin/labs_template/{id<\d+>}/edit', name: 'edit_lab_template')]
    public function edit2Action(Request $request, int $id)
    {

        $lab = $this->labRepository->find($id);

        if ( !is_null($lab) and (($lab->getAuthor()->getId() == $this->getUser()->getId() ) or $this->getUser()->isAdministrator()) )
        {
            $this->logger->info("Lab '".$lab->getName()."' is edited by : ".$this->getUser()->getUserIdentifier());
        

        if (!$lab) {
            throw new NotFoundHttpException("Lab " . $id . " does not exist.");
        };

        if ($request->getContentTypeFormat() === 'json') {
            $lab = json_decode($request->getContent(), true);
        }

        return $this->render('editor.html.twig', ['id' => $id]);
    }
    else
        { 
            if (!is_null($lab))
                $this->logger->warning("User ".$this->getUser()->getUserIdentifier()." has tried to edit the lab".$lab->getName());
            else 
                $this->logger->warning("User ".$this->getUser()->getUserIdentifier()." has tried to edit a lab");
            return $this->redirectToRoute('index');
        }
    }
    
    // Update the lab $id to add an Service device.
	#[Put('/api/labs/{id<\d+>}', name: 'api_edit_lab')]
    public function updateAction(Request $request, int $id)
    {
        $lab = $this->labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);
        
        $device=null;
        if (!$lab = $this->labRepository->find($id)) {
            throw new NotFoundHttpException("Lab " . $id . " does not exist.");
        }

        $labForm = $this->createForm(LabType::class, $lab);
        $labForm->handleRequest($request);

        $lab = json_decode($request->getContent(), true);
        $labForm->submit($lab, false);

        if ($labForm->isSubmitted() && $labForm->isValid()) {
            $entityManager = $this->entityManager;

            try {
                /** @var Lab $lab */
                $lab = $labForm->getData();
                $lab->setLastUpdated(new \DateTimeImmutable());
                $entityManager->persist($lab);
                $entityManager->flush();

                $lab_name=$lab->getName();
                $this->logger->debug("[LabController:updateAction]::API Lab updated: ".$lab_name);
                if (strstr($lab_name,"Sandbox_Device_")) 
                { // Add Service container to provide IP address with DHCP
                    $this->logger->debug("[LabController:updateAction]::Update of Lab Sandbox detected: ".$lab_name);
                    $srv_device=new Device();
                    
                    $device = $this->deviceRepository->findBy([
                        'operatingSystem' => $this->operatingSystemRepository->findOneBy(['name' => 'Service']),
                        'isTemplate' => true
                    ]);

                    if (!is_null($device) && count($device) > 0) {
                        $this->logger->debug("[LabController:updateAction]::Device \"DHCP Service\" found");
                        $srv_device=$this->copyDevice($device[0],'DHCP_service');
                        $srv_device->setIsTemplate(false);
                        $entityManager->persist($srv_device);
                        $this->logger->debug("[LabController:updateAction]::Add additional device ".$srv_device->getName()." to lab ".$lab_name);
                        $this->adddeviceinlab($srv_device,$lab);
                    } else {
                        $this->logger->debug("[LabController:updateAction]::Device \"DHCP Service\" not found, creating a new one.");
                    }

                $src=$this->getParameter('directory.public.images').'/logo/nopic.jpg';
                $dst=$this->getParameter('directory.public.upload.lab.banner').'/'.$lab->getId().'/nopic.jpg';
                $filesystem = new Filesystem();
                $filesystem->copy($src,$dst);
                $lab->setBanner('nopic.jpg');

                $entityManager->persist($lab);
                $entityManager->flush();
                }
                return $this->json($lab, 200, [], ['api_get_lab']);
            } catch (\Exception $e) {
                $this->logger->error("[LabController:updateAction]::Error updating lab: " . $e->getMessage());
                // Evite d'utiliser un EM potentiellement fermé
                if (!is_null($this->labRepository->find($id))){
                    $this->delete_lab($lab);
                    // Récupère un nouvel EntityManager                       
                }
                return $this->json(['error' => 'An error occurred while updating the lab.'], 500);
            }
        }
        return $this->json($labForm, 200, [], ['api_get_lab']);
    }

    // This function copies a device and sets it as a template.
    // It also copies the network interfaces and their settings.
    // The name of the new device is set to the provided name.
    //@Return the id of the new Device created
    public function copyDevice(Device $device,string $name): Device
    {
        $entityManager = $this->entityManager;
        $this->logger->debug("[LabController:copyDevice]::Copy of device ".$device->getId()." ".$device->getName()." with new name ".$name);
        $newDevice = new Device();
        $newDevice->setName($name);
        $newDevice->setBrand($device->getBrand());
        $newDevice->setModel($device->getModel());
        $newDevice->setFlavor($device->getFlavor());
        $newDevice->setType($device->getType());
        $newDevice->setHypervisor($device->getHypervisor());
        $newDevice->setOperatingSystem($device->getOperatingSystem());
        $newDevice->setNbCpu($device->getNbCpu());
        $newDevice->setNbSocket($device->getNbSocket());
        $newDevice->setNbCore($device->getNbCore());
        $newDevice->setNbThread($device->getNbThread());
        $newDevice->setDelay($device->getDelay());
        $newDevice->setNetworkCardType($device->getNetworkCardType());
        $newDevice->setMinimumNetworkInterfaces($device->getMinimumNetworkInterfaces());
        $newDevice->setQemuAgent($device->isQemuAgent());
        $newDevice->setCpuHost($device->isCpuHost());
        $newDevice->setUsbEnabled($device->isUsbEnabled());
        $newDevice->setHidden($device->getHidden());
        $newDevice->setIsTemplate(true);
        $newDevice->setAuthor($this->getUser());
        
        //$this->logger->debug("[LabController:copyDevice]::editorData ".$device->getEditorData()->getId()." X:".$device->getEditorData()->getX()." Y:".$device->getEditorData()->getY());
        
        $editorData=$newDevice->getEditorData();
        $editorData->setX($device->getEditorData()->getX());
        $editorData->setY($device->getEditorData()->getY());
        $newDevice->setAuthor($this->getUser());
        
        $newDevice->setIcon($device->getIcon());
        if (!is_null($device->getTemplate()))
            $newDevice->setTemplate($device->getTemplate());
        foreach ($device->getNetworkInterfaces() as $network_int) {
            $new_network_inter=new NetworkInterface();
            $this->copyNetworkInterface($network_int, $new_network_inter);
            $entityManager->persist($new_network_inter);
            $newDevice->addNetworkInterface($new_network_inter);
            $new_network_inter->setIsTemplate(true);
        }

        foreach ($device->getControlProtocolTypes() as $control_protocol) {
            $newDevice->addControlProtocolType($control_protocol);
        }

        foreach ($device->getIsos() as $iso) {
            $newDevice->addIso($iso);
        }

        $this->logger->debug("[copyDevice] avant flush", [
            'nbCpu' => $newDevice->getNbCpu(),
            'nbSocket' => $newDevice->getNbSocket(),
            'nbCore' => $newDevice->getNbCore(),
            'nbThread' => $newDevice->getNbThread(),
        ]);

        $entityManager->persist($newDevice);
        $entityManager->flush();
        return $newDevice;
    }

    public function copyNetworkInterface(NetworkInterface $Net_int_src, NetworkInterface $Net_int_dst) {
        $entityManager = $this->entityManager;
        $Net_int_dst->setType($Net_int_src->getType());
        $Net_int_dst->setName($Net_int_src->getName());
        $Net_int_dst->setSettings($Net_int_src->getSettings());
        $Net_int_dst->setVlan($Net_int_src->getVlan());
        $Net_int_dst->setConnection($Net_int_src->getConnection());
        $Net_int_dst->setConnectorType($Net_int_src->getConnectorType());
        $Net_int_dst->setConnectorLabel($Net_int_src->getConnectorLabel());
        $Net_int_dst->setIsTemplate($Net_int_src->getIsTemplate());
        $new_setting=new NetworkSettings();
        $this->copyNetworkSetting($Net_int_src->getSettings(), $new_setting);
        $Net_int_dst->setSettings($new_setting);
        $entityManager->persist($Net_int_dst);
        $entityManager->persist($new_setting);
        $entityManager->flush();
        //$this->logger->debug("[LabController:copyNetworkInterface]::Network interface settings copied from ".$Net_int_src->getName()." to ".$Net_int_dst->getName());
    }

    public function copyNetworkSetting(NetworkSettings $Net_src, NetworkSettings $Net_dst) {
        $entityManager = $this->entityManager;
        $Net_dst->setName($Net_src->getName());
        $Net_dst->setIp($Net_src->getIp());
        $Net_dst->setIpv6($Net_src->getIpv6());
        $Net_dst->setGateway($Net_src->getGateway());
        $Net_dst->setProtocol($Net_src->getProtocol());
        $Net_dst->setPort($Net_src->getPort());
        //$this->logger->debug("[LabController:copyNetworkSetting]::Network settings copied from ".$Net_src->getName()." to ".$Net_dst->getName());
    }


    //Return the id of the new lab created from the copy of the lab $id.
  	#[Post('/api/labs/{id<\d+>}/createcopy/', name: 'api_create_copy_lab')]
    public function createcopyLab(Request $request,int $id): JsonResponse 
    {
        //$this->logger->debug("[LabController:createcopyLab]::Request:" . $request->getContent());
        $entityManager = $this->entityManager;
        $lab_name = json_decode($request->getContent(), true)['name'];
        $new_lab= new Lab();
        $new_lab->setName($lab_name);
        $new_lab->setAuthor($this->getUser());
        $new_lab->setVirtuality(true);
        $new_lab->setIsTemplate(false);
        $entityManager->persist($new_lab);

        $lab = $this->labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $this->logger->debug("[LabController:createcopyLab]::Lab id ".$id." is copied to create a new lab ".$lab_name." by " . $this->getUser()->getUserIdentifier() . " is created");
        $this->logger->info("Lab ".$lab->getName()." is copied to create a new lab ".$lab_name." by " . $this->getUser()->getUserIdentifier());

        //Find all devices of the lab $id
        $devices = $lab->getDevices();
        if ($devices == null || count($devices) == 0) {
            $this->logger->debug("[LabController:createcopyLab]::No devices found in lab ".$lab_name);
        }
        $entityManager->flush();

        //Copy the lab configuration so the new lab is independent from the original one
        $new_lab->setShortDescription($lab->getShortDescription());
        $new_lab->setDescription($lab->getDescription());
        $new_lab->setTasks($lab->getTasks());
        $new_lab->setVersion($lab->getVersion());
        $new_lab->setIsInternetAuthorized($lab->isInternetAuthorized());
        $new_lab->setHasTimer($lab->getHasTimer());
        $new_lab->setTimer($lab->getTimer());

        //Copy the text objects (independent copies)
        foreach ($lab->getTextobjects() as $textobject) {
            $new_textobject = new TextObject();
            $new_textobject->setName($textobject->getName());
            if (null !== $textobject->getType()) {
                $new_textobject->setType($textobject->getType());
            }
            if (null !== $textobject->getData()) {
                $new_textobject->setData($textobject->getData());
            }
            $entityManager->persist($new_textobject);
            $new_lab->addTextobject($new_textobject);
        }

        //Copy the pictures (independent copies, including their binary data)
        foreach ($lab->getPictures() as $picture) {
            $new_picture = new Picture();
            $new_picture->setName($picture->getName());
            if (null !== $picture->getType()) {
                $new_picture->setType($picture->getType());
            }
            if (null !== $picture->getMap()) {
                $new_picture->setMap($picture->getMap());
            }
            if (null !== $picture->getHeight()) {
                $new_picture->setHeight($picture->getHeight());
            }
            if (null !== $picture->getWidth()) {
                $new_picture->setWidth($picture->getWidth());
            }
            // Doctrine returns BLOB columns as a stream resource, while
            // Picture::setData() expects the raw string content.
            $pictureData = $picture->getData();
            if (is_resource($pictureData)) {
                $pictureData = stream_get_contents($pictureData);
            }
            if (null !== $pictureData) {
                $new_picture->setData($pictureData);
            }
            $entityManager->persist($new_picture);
            $new_lab->addPicture($new_picture);
        }

        //Link the same practical subjects (shared content, not duplicated)
        foreach ($lab->getPracticalSubjects() as $practicalSubject) {
            $new_lab->addPracticalSubject($practicalSubject);
        }

        //Copy the banner file
        if (null !== $lab->getBanner()) {
            $bannerSource = $this->getParameter('directory.public.upload.lab.banner').'/'.$lab->getId().'/'.$lab->getBanner();
            if (is_file($bannerSource)) {
                $bannerTargetDirectory = $this->getParameter('directory.public.upload.lab.banner').'/'.$new_lab->getId();
                $filesystem = new Filesystem();
                if (!$filesystem->exists($bannerTargetDirectory)) {
                    $filesystem->mkdir($bannerTargetDirectory);
                }
                $filesystem->copy($bannerSource, $bannerTargetDirectory.'/'.$lab->getBanner());
                $new_lab->setBanner($lab->getBanner());
            }
        }
        $entityManager->flush();

        try {
            foreach ($devices as $device) {
                $this->logger->debug("[LabController:createcopyLab]::Device ".$device->getName()." is a sandbox device, copying it.");
                //$new_device= $this->deviceRepository->find($this->copyDevice($device,'Sandbox_Lab_'.$device->getName()));
                $new_device = $this->copyDevice($device, $device->getName());
                $new_device->setIsTemplate(false);
                $new_device->setAuthor($this->getUser());                 
                $entityManager->persist($new_device);

                $entityManager->flush();
                $this->logger->debug("[LabController:createcopyLab]::Flush done");                
                

                $this->logger->debug("[LabController:createcopyLab]::New device ".$new_device->getName()." created");
                
                $this->adddeviceinlab($new_device,$new_lab);
                $this->logger->debug("[LabController:createcopyLab]::Device ".$new_device->getName()." added to lab ".$lab_name);
            }
        } catch (\Exception $e) {
            $this->logger->error("[LabController:createcopyLab]::An error occurred while copy devices into lab: " . $e->getMessage());
            return $this->json(['error' => 'An error occurred while copying devices.'], 500);
        }
        $entityManager->persist($new_lab);
        $entityManager->flush();
        
        return $this->json([
            'id' => $new_lab->getId(),
            'uuid' => $new_lab->getUuid()
        ], 200);

    }

    
	#[Put('/api/labs/test/{id<\d+>}', name: 'api_edit_lab_test')]
    public function updateActionTest(
        Request $request,
        int $id,
        LabBannerFileUploader $fileUploader,
        UserRepository $userRepository,
        LabShareManager $labShareManager,
        SharedLabSecurityManager $securityManager)
    {
        $lab = $this->labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $data = json_decode($request->getContent(), true);

        // Share rules are validated first: an invalid payload changes nothing
        // (atomic replacement, see shared-labs-front-plan.md §2.5)
        $impactedGroups = [];
        if (array_key_exists('shares', $data)) {
            foreach ($lab->getShares() as $share) {
                if (!is_null($share->getGroup())) {
                    $impactedGroups[$share->getGroup()->getId()] = $share->getGroup();
                }
            }

            if (!is_array($data['shares'])) {
                $response = new Response();
                $response->setContent(json_encode([
                    'code' => 400,
                    'status' => 'error',
                    'message' => 'The shares field must be an array.']));
                $response->headers->set('Content-Type', 'application/json');
                return $response;
            }

            $errors = $labShareManager->replaceShares($lab, $data['shares']);

            if ($errors) {
                $response = new Response();
                $response->setContent(json_encode([
                    'code' => 400,
                    'status' => 'error',
                    'message' => implode(' ', $errors),
                    'errors' => $errors]));
                $response->headers->set('Content-Type', 'application/json');
                return $response;
            }

            foreach ($lab->getShares() as $share) {
                if (!is_null($share->getGroup())) {
                    $impactedGroups[$share->getGroup()->getId()] = $share->getGroup();
                }
            }
        }

        if (isset($data['author']) && $data['author'] !== '' && $data['author'] !== null) {
            $newAuthor = $userRepository->find((int) $data['author']);
            if ($newAuthor === null || !($newAuthor->isAdministrator() || $newAuthor->isEditor() || $newAuthor->isTeacher())) {
                $this->logger->warning("Lab named ".$lab->getName()." author change denied: user id ".$data['author']." is not eligible.");
                $response = new Response();
                $response->setContent(json_encode([
                    'code' => 403,
                    'status' => 'error',
                    'message' => 'The new author must be a teacher editor, an administrator or a super administrator.']));
                $response->headers->set('Content-Type', 'application/json');
                return $response;
            }
            $lab->setAuthor($newAuthor);
            $this->logger->info("Lab named ".$lab->getName()." author changed to ".$newAuthor->getName());
        }

        $lab->setName($data['name']);
        $lab->setVersion($data['version']);
        $lab->setShortDescription($data['description']);    
        if (array_key_exists('chatEnabled', $data)) {
            $lab->setChatEnabled((bool) $data['chatEnabled']);
        }
        if (array_key_exists('isInternetAuthorized', $data)) {
            $internetAuthorized = (bool) $data['isInternetAuthorized'];
            // The flag is the permission of the lab: enabling it also connects
            // the instances that already exist and disabling it disconnects
            // them (see LabInternetManager). The Connect/Disconnect buttons of
            // the lab page and of the editor never write this flag.
            $changed = $internetAuthorized !== $lab->isInternetAuthorized();
            $lab->setIsInternetAuthorized($internetAuthorized);
            if ($changed) {
                if ($internetAuthorized) {
                    $this->labInternetManager->connectLab($lab);
                } else {
                    $this->labInternetManager->disconnectLab($lab);
                }
            }
        }
        if ($lab->getVirtuality() == 1 && $data['timer'] !== "" && $data['timer'] != "0") {
            $lab->setHasTimer(true);
            $lab->setTimer($data['timer']);
        }
        else {
            $lab->setHasTimer(false);
            $lab->setTimer(null);          
        }
        //$lab->setDescription($data['body']);

        $entityManager = $this->entityManager;
        $entityManager->persist($lab);
        $entityManager->flush();

        foreach ($impactedGroups as $impactedGroup) {
            try {
                $securityManager->syncGroup($impactedGroup);
            } catch (\Throwable $e) {
                $this->logger->error('Could not sync the shared lab topology of group '.$impactedGroup->getPath().': '.$e->getMessage());
            }
        }

        $this->logger->info("Lab named" . $lab->getName() . " modified");

        $response = new Response();
        $response->setContent(json_encode([
            'code' => 201,
            'status'=> 'success',
            'message' => 'Lab has been saved (60023).',
            // Lets the editor refresh the Connect/Disconnect entry of the
            // "More actions" menu right after the permission was changed.
            'isInternetAuthorized' => $lab->isInternetAuthorized(),
            'isInternetConnected' => $this->labInstanceRepository->isLabInternetConnected($lab)]));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }
    
	#[Put('/api/labs/subject/{id<\d+>}', name: 'api_edit_lab_subject')]
    public function updateSubjectAction(Request $request, int $id)
    {
        $lab = $this->labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $data = json_decode($request->getContent(), true);   

        $lab->setDescription($data['body']);

        $entityManager = $this->entityManager;
        $entityManager->persist($lab);
        $entityManager->flush();

		$this->logger->info("Lab named" . $lab->getName() . " modified");

		$response = new Response();
		$response->setContent(json_encode([
			'code' => 201,
			'status'=> 'success',
			'message' => 'Lab has been saved (60023).']));
		$response->headers->set('Content-Type', 'application/json');
		return $response;
	}

	#[Get('/api/labs/{id<\d+>}/practical-subjects', name: 'api_get_lab_practical_subjects')]
	public function getPracticalSubjectsAction(Request $request, int $id)
	{
		$lab = $this->labRepository->find($id);
		if (!$lab) {
			throw new NotFoundHttpException("Lab " . $id . " does not exist.");
		}
		$this->denyAccessUnlessGranted(LabVoter::SEE, $lab);

		return $this->json($lab->getPracticalSubjects(), 200, [], ['api_get_practical_subjects']);
	}

	#[Post('/api/labs/{id<\d+>}/practical-subjects/{subjectId<\d+>}', name: 'api_add_practical_subject_to_lab')]
	public function addPracticalSubjectAction(int $id, int $subjectId, PracticalSubjectRepository $practicalSubjectRepository)
	{
		$lab = $this->labRepository->find($id);
		if (!$lab) {
			throw new NotFoundHttpException("Lab " . $id . " does not exist.");
		}
		$this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

		$practicalSubject = $practicalSubjectRepository->find($subjectId);
		if (!$practicalSubject) {
			throw new NotFoundHttpException("Practical subject " . $subjectId . " does not exist.");
		}

		$lab->addPracticalSubject($practicalSubject);

		$entityManager = $this->entityManager;
		$entityManager->persist($lab);
		$entityManager->flush();

		$this->logger->info("Practical subject " . $practicalSubject->getName() . " (" . $subjectId . ") linked to lab " . $lab->getName() . " by " . $this->getUser()->getUserIdentifier());

		return new JsonResponse(['code' => 201, 'status' => 'success'], 201);
	}

	#[Delete('/api/labs/{id<\d+>}/practical-subjects/{subjectId<\d+>}', name: 'api_remove_practical_subject_from_lab')]
	public function removePracticalSubjectAction(int $id, int $subjectId, PracticalSubjectRepository $practicalSubjectRepository)
	{
		$lab = $this->labRepository->find($id);
		if (!$lab) {
			throw new NotFoundHttpException("Lab " . $id . " does not exist.");
		}
		$this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

		$practicalSubject = $practicalSubjectRepository->find($subjectId);
		if (!$practicalSubject || !$lab->getPracticalSubjects()->contains($practicalSubject)) {
			throw new NotFoundHttpException("Practical subject " . $subjectId . " is not linked to lab " . $id . ".");
		}

		$lab->removePracticalSubject($practicalSubject);

		$entityManager = $this->entityManager;
		$entityManager->persist($lab);
		$entityManager->flush();

		$this->logger->info("Practical subject " . $practicalSubject->getName() . " (" . $subjectId . ") unlinked from lab " . $lab->getName() . " by " . $this->getUser()->getUserIdentifier());

		return new JsonResponse(['code' => 200, 'status' => 'success'], 200);
	}

	#[Route(path: '/labs/{id<\d+>}/subject/{subjectId<\d+>}', name: 'view_practical_subject', methods: 'GET')]
	public function viewPracticalSubjectAction(int $id, int $subjectId, PracticalSubjectRepository $practicalSubjectRepository)
	{
		$lab = $this->labRepository->find($id);
		if (!$lab) {
			throw new NotFoundHttpException("Lab " . $id . " does not exist.");
		}
		$this->denyAccessUnlessGranted(LabVoter::SEE, $lab);

		$practicalSubject = $practicalSubjectRepository->find($subjectId);
		if (!$practicalSubject || !$lab->getPracticalSubjects()->contains($practicalSubject)) {
			throw new NotFoundHttpException("Practical subject " . $subjectId . " is not linked to lab " . $id . ".");
		}

		if ($practicalSubject->isPdf()) {
			return $this->redirectToRoute('get_practical_subject_pdf', ['id' => $id, 'subjectId' => $subjectId]);
		}

		if ($practicalSubject->isUrl()) {
			return new RedirectResponse($practicalSubject->getUrl());
		}

		return $this->render('practical_subject/view.html.twig', [
			'lab' => $lab,
			'subject' => $practicalSubject,
		]);
	}

	#[Route(path: '/labs/{id<\d+>}/subject/{subjectId<\d+>}/pdf', name: 'get_practical_subject_pdf', methods: 'GET')]
	public function getPracticalSubjectPdfAction(int $id, int $subjectId, PracticalSubjectRepository $practicalSubjectRepository)
	{
		$lab = $this->labRepository->find($id);
		if (!$lab) {
			throw new NotFoundHttpException("Lab " . $id . " does not exist.");
		}
		$this->denyAccessUnlessGranted(LabVoter::SEE, $lab);

		$practicalSubject = $practicalSubjectRepository->find($subjectId);
		if (!$practicalSubject || !$practicalSubject->isPdf() || !$lab->getPracticalSubjects()->contains($practicalSubject)) {
			throw new NotFoundHttpException("Practical subject PDF does not exist.");
		}

		$directory = $this->getParameter('directory.public.upload.practical_subjects').'/'.$practicalSubject->getId();
		$file = $directory.'/'.$practicalSubject->getPdfFilename();
		if (!is_file($file)) {
			throw new NotFoundHttpException("Practical subject PDF file does not exist.");
		}

		return $this->file($file, $practicalSubject->getId(), ResponseHeaderBag::DISPOSITION_INLINE);
	}


	#[Delete('/api/labs/{id<\d+>}', name: 'api_delete_lab')]
    #[Route(path: '/admin/labs/{id<\d+>}/delete', name: 'delete_lab', methods: 'GET')]
    public function deleteAction(Request $request, int $id, UserInterface $user,LabInstanceRepository $labInstanceRepository)
    {

        if (!$lab = $this->labRepository->find($id)) {
            throw new NotFoundHttpException();
        }

        $lab = $this->labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);
        $this->logger->debug("[LabController:deleteAction]::Lab ".$lab->getName()." will be deleted by : ".$this->getUser()->getUserIdentifier());

        
        if ( ($lab->getAuthor()->getId() == $this->getUser()->getId() ) or $this->getUser()->isAdministrator() )
        {
            $this->logger->debug("[LabController:deleteAction]::Lab deleted by : ".$this->getUser()->getUserIdentifier());

        $return=$this->delete_lab($lab);
        if ($return > 0) {
            $this->logger->error('This lab is used by an instance');
            $this->addFlash('danger','This lab '.$lab->getName().' is used by an instance');
            //return $this->redirectToRoute('labs', array('id' => $id));
            return $this->redirectToRoute('labs');
        }
        else {
            if ('json' === $request->getRequestFormat()) {
                return $this->json();
            }
            $this->logger->info($user->getUserIdentifier() . " has deleted lab \"" . $lab->getName()."\"");

            $this->addFlash('success',$lab->getName() . ' has been deleted.');
            return $this->redirectToRoute('labs');
        }
    }
    else 
    { 
        $this->logger->warning("User ".$this->getUser()->getUserIdentifier()." has tried to delete the lab".$lab->getName());
        return $this->redirectToRoute('index');
    }
    }

    public function delete_lab(Lab $lab){
        $entityManager = $this->entityManager;
        $labInstanceRepository=$entityManager->getRepository(LabInstance::class);
        
        
        if ($labInstanceRepository->findByLab($this->labRepository->find($lab->getId()))) {
            // The lab is used by an instance
            return true;
        }
        else {
            foreach ($lab->getDevices() as $device) {
                foreach($device->getNetworkInterfaces() as $net_int) {

                    $entityManager->remove($net_int);
                    $entityManager->flush();
                }
                $this->logger->debug("[LabController:delete_lab]::Delete device name: ".$device->getName());
                $entityManager->remove($device);
                //$entityManager->flush();
            }

            if (null !== $lab->getPictures()) {
                foreach($lab->getPictures() as $picture) {
                    $type = explode("image/",$picture->getType())[1];
                    if(is_file($this->getParameter('kernel.project_dir').'/assets/js/components/Editor2/images/pictures/lab'.$lab->getId().'-'.$picture->getName().'.'.$type)) {
                        unlink($this->getParameter('kernel.project_dir').'/assets/js/components/Editor2/images/pictures/lab'.$lab->getId().'-'.$picture->getName().'.'.$type);
                    }
                }
            }
            $entityManager->remove($lab);
            $entityManager->flush();
            return 0;
        }

    }

    
	#[Post('/api/labs/import', name: 'api_import_lab')]
	#[Security("is_granted('ROLE_TEACHER') or is_granted('ROLE_ADMINISTRATOR')", message: "Access denied.")]
    #[Route(path: '/admin/labs/import', name: 'import_lab', methods: 'POST')]
    public function importAction(Request $request, LabImporter $labImporter)
    {
        #$json = $request->request->get('json');
        $json = $request->request->all()['json'] ?? [];

        // An imported lab is also exposed on the sandbox page through an
        // independent template copy (see LabImporter::import()).
        $data = $labImporter->import($json, $this->getUser(), true);

        return $this->redirectToRoute('show_lab', ['id' => $data]);
    }

    /**
     * Analyse d'un lab EVE-NG (.unl ou .zip) : dry-run, rien n'est persiste.
     *
     * Renvoie un LabPreview serialise (source, lab, devices, images, warnings)
     * utilise par la fenetre de revue EveNgImporter cote client.
     */
    #[Post('/api/labs/import/eve-ng/analyze', name: 'api_eve_ng_import_analyze')]
    #[Security("is_granted('ROLE_TEACHER') or is_granted('ROLE_ADMINISTRATOR')", message: "Access denied.")]
    public function eveNgAnalyzeAction(Request $request, UnlImporter $unlImporter): JsonResponse
    {
        $file = $request->files->get('file');
        if (null === $file || !$file->isValid()) {
            if ($oversized = $this->oversizedUploadResponse($request, $file)) {
                return $oversized;
            }

            return new JsonResponse(['status' => 'error', 'error' => 'No file uploaded.'], 400);
        }

        $temporaryPath = $this->storeTemporaryUpload($file);

        try {
            $preview = $unlImporter->analyze($temporaryPath, $file->getClientOriginalName());
        } catch (\Throwable $exception) {
            $this->logger->error('[LabController:eveNgAnalyzeAction]::'.$exception->getMessage());

            return new JsonResponse([
                'status' => 'error',
                'error' => $exception->getMessage(),
            ], 400);
        } finally {
            @unlink($temporaryPath);
        }

        $data = $preview->toArray();

        // Advertise PHP's effective upload limit so the review window can reject
        // an oversized image before sending it (a body bigger than
        // `post_max_size` is silently discarded by PHP, which would otherwise
        // surface as a confusing "no file uploaded").
        $maxUploadBytes = UploadLimit::maxBytes();
        $data['limits'] = [
            'upload_max_bytes' => $maxUploadBytes,
            'upload_max_human' => UploadLimit::format($maxUploadBytes),
        ];

        return new JsonResponse(['status' => 'success', 'data' => $data], 200);
    }

    /**
     * Commit d'un import EVE-NG : applique les decisions d'images, cree les OS
     * manquants, diffuse les fichiers puis cree le Lab (via LabImporter).
     */
    #[Post('/api/labs/import/eve-ng/commit', name: 'api_eve_ng_import_commit')]
    #[Security("is_granted('ROLE_TEACHER') or is_granted('ROLE_ADMINISTRATOR')", message: "Access denied.")]
    public function eveNgCommitAction(Request $request, UnlImporter $unlImporter): JsonResponse
    {
        $file = $request->files->get('file');
        if (null === $file || !$file->isValid()) {
            if ($oversized = $this->oversizedUploadResponse($request, $file)) {
                return $oversized;
            }

            return new JsonResponse(['status' => 'error', 'error' => 'No file uploaded.'], 400);
        }

        // Le mapping est transmis en JSON dans le champ "mapping".
        $mapping = json_decode((string) $request->request->get('mapping', '[]'), true);
        if (!is_array($mapping)) {
            $mapping = [];
        }

        // Les choix utilisateur arrivent indexes par index ; on les reindexe par
        // identifiant d'image EVE-NG.
        $decisions = [];
        foreach ($mapping as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if (isset($value['eve_image']) && '' !== $value['eve_image']) {
                $decisions[(string) $value['eve_image']] = $value;
            } elseif (is_string($key) && '' !== $key) {
                $decisions[$key] = $value;
            }
        }

        // Device de remplacement choisi pour les noeuds sans image (vpcs/PC).
        $deviceMapping = json_decode((string) $request->request->get('devices', '[]'), true);
        if (!is_array($deviceMapping)) {
            $deviceMapping = [];
        }

        $temporaryPath = $this->storeTemporaryUpload($file);

        try {
            // The imported lab is also exposed on the sandbox page through an
            // independent template copy (see LabImporter::import()).
            $labId = $unlImporter->import($temporaryPath, $decisions, $deviceMapping, $this->getUser(), true);
        } catch (\Throwable $exception) {
            $this->logger->error('[LabController:eveNgCommitAction]::'.$exception->getMessage());

            return new JsonResponse([
                'status' => 'error',
                'error' => $exception->getMessage(),
            ], 400);
        } finally {
            @unlink($temporaryPath);
        }

        return new JsonResponse([
            'status' => 'success',
            'data' => [
                'id' => $labId,
                'url' => $this->generateUrl('show_lab', ['id' => $labId]),
            ],
        ], 200);
    }

    /**
     * Glossaire des correspondances image EVE-NG -> OperatingSystem RemoteLabz.
     */
    #[Get('/api/eve-ng/images/mappings', name: 'api_eve_ng_image_mappings')]
    #[Security("is_granted('ROLE_TEACHER') or is_granted('ROLE_ADMINISTRATOR')", message: "Access denied.")]
    public function eveNgImageMappingsAction(ImageCatalog $imageCatalog): JsonResponse
    {
        $mappings = [];
        foreach ($imageCatalog->all() as $eveImage => $mapping) {
            $operatingSystem = $mapping->getOperatingSystem();
            $mappings[] = [
                'eve_image' => $eveImage,
                'os_id' => $operatingSystem?->getId(),
                'os_name' => $operatingSystem?->getName(),
                'os_image' => $operatingSystem?->getImageUrl() ?: $operatingSystem?->getImageFilename(),
                'created_at' => $mapping->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        return new JsonResponse(['status' => 'success', 'data' => $mappings], 200);
    }

    /**
     * Builds a JSON response describing an oversized upload (file bigger than
     * `upload_max_filesize`, or request body bigger than `post_max_size`, in
     * which case PHP drops the file and hands us a null `$file`).
     *
     * Returns null when the failure is not a size issue, so the caller can fall
     * back to its own error handling.
     */
    private function oversizedUploadResponse(Request $request, ?UploadedFile $file): ?JsonResponse
    {
        $maxUploadSize = UploadLimit::maxBytes();
        if ($maxUploadSize <= 0) {
            return null;
        }

        if (null === $file) {
            // Body bigger than post_max_size: PHP dropped the file altogether.
            $tooLarge = (int) $request->headers->get('Content-Length', '0') > $maxUploadSize;
        } else {
            // upload_max_filesize / MAX_FILE_SIZE rejected the file.
            $tooLarge = \UPLOAD_ERR_INI_SIZE === $file->getError() || \UPLOAD_ERR_FORM_SIZE === $file->getError();
        }

        if (!$tooLarge) {
            return null;
        }

        return new JsonResponse(['status' => 'error', 'error' => $this->tooLargeMessage($maxUploadSize)], 413);
    }

    private function tooLargeMessage(int $maxUploadSize): string
    {
        return sprintf(
            'The file is too large. Maximum upload size is %s.',
            UploadLimit::format($maxUploadSize)
        );
    }

    /**
     * Stocke un upload dans un fichier temporaire (le parser accepte un chemin
     * disque, ce qui permet de gerer aussi bien .unl que .zip).
     */
    private function storeTemporaryUpload(UploadedFile $file): string
    {
        $directory = rtrim(sys_get_temp_dir(), '/').'/remotelabz-eve-ng';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        $temporaryPath = $directory.'/'.uniqid('unl_', true).'_'.preg_replace('/[^A-Za-z0-9._-]/', '_', $file->getClientOriginalName());
        $file->move($directory, basename($temporaryPath));

        return $temporaryPath;
    }

    #[Route(path: '/admin/labs/{id<\d+>}/export', name: 'export_lab', methods: 'GET')]
    public function exportAction(int $id, Request $request, LabImporter $labImporter)
    {
        if (!$lab = $this->labRepository->find($id)) {
            throw new NotFoundHttpException();
        }

        // SECURITY FIX (H9): only the lab author or an administrator may
        // export a lab (the archive contains the full topology and, by
        // default, the disk images).
        $user = $this->getUser();
        if (!($user instanceof User && ($user->isAdministrator() || $lab->getAuthor() === $user))) {
            throw new AccessDeniedHttpException('You are not allowed to export this lab.');
        }

        // Include the device images in the archive (default) or only the
        // JSON topology (?images=0, fast sharing).
        $includeImages = '0' !== (string) $request->query->get('images', '1');

        // B5: optionally embed remote (URL) images too, by downloading them
        // front-side (§8.2 limitation #2). Off by default because the worker
        // can fetch the URL itself, so the file is not always needed.
        $includeUrlImages = '1' === (string) $request->query->get('url_images', '0');

        $workers = $this->configWorkerRepository->findBy(["available" => true]);
        $data = $labImporter->export($lab);

        $exportRoot = $this->getParameter('kernel.project_dir').'/public/uploads/lab/export';
        $exportDir = $exportRoot.'/lab_'.$lab->getUuid();

        $fileSystem = new FileSystem();

        // B4: only purge the export directory of *this* lab (and stale exports
        // older than a day), instead of wiping every previously generated
        // export on the whole platform.
        $fileSystem->remove($exportDir);
        $this->purgeOldExports($exportRoot, $exportDir);
        $fileSystem->mkdir($exportDir);

        set_time_limit(120);

        $seenImages = [];

        foreach ($lab->getDevices() as $device) {
            $operatingSystem = $device->getOperatingSystem();
            if (null === $operatingSystem || null === $operatingSystem->getHypervisor()) {
                $this->logger->debug("[LabController:exportAction]::Skipping device without operating system or hypervisor", [
                    'device' => $device->getName(),
                ]);
                continue;
            }

            $hypervisorName = $operatingSystem->getHypervisor()->getName();

            if ('qemu' === $hypervisorName) {
                // B5 / §8.2: base the decision on the real nature of the OS.
                // A disk file present on the workers (imageFilename) must be
                // embedded; an URL image is fetched by the worker itself and is
                // therefore left to the worker (the URL stays in the JSON),
                // unless the caller explicitly asks to embed URL images too.
                $imageFilename = $operatingSystem->getImageFilename();
                if (null === $imageFilename || '' === $imageFilename) {
                    if ($includeImages && $includeUrlImages) {
                        $this->embedUrlImage($operatingSystem->getImageUrl(), $exportDir, $fileSystem);
                    } else {
                        $this->logger->debug("[LabController:exportAction]::OS image is an URL, not embedding it in the archive", [
                            'image' => $operatingSystem->getImage(),
                        ]);
                    }
                    continue;
                }

                if (isset($seenImages['qemu'][$imageFilename]) || !$includeImages) {
                    continue;
                }
                $seenImages['qemu'][$imageFilename] = true;

                // SECURITY FIX (H3): the filename is interpolated into a
                // filesystem path; reduce it to a basename so a value that
                // somehow carries traversal cannot escape the export dir.
                $image = basename(str_replace('\\', '/', $imageFilename));
                $targetFile = $exportDir.'/'.$image;
                if ($fileSystem->exists($targetFile)) {
                    continue;
                }

                if (!empty($workers)) {
                    foreach ($workers as $worker) {
                        $workerPort = $this->getParameter('app.worker_port');
                        $this->logger->debug("[LabController:exportAction]::Downloading image ".$image." from worker ".$worker->getIPv4());

                        $resource = fopen($targetFile, 'w');
                        if (false === $resource) {
                            $this->logger->error("[LabController:exportAction]::Unable to open ".$targetFile." for writing");
                            break;
                        }

                        $curl = curl_init();
                        curl_setopt($curl, CURLOPT_URL, "http://".$worker->getIPv4().":".$workerPort."/images/".rawurlencode($image));
                        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "GET");
                        curl_setopt($curl, CURLOPT_TIMEOUT, 600);
                        curl_setopt($curl, CURLOPT_FILE, $resource);
                        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
                        curl_exec($curl);

                        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
                        $curlError = curl_errno($curl);
                        if ($curlError) {
                            $this->logger->debug("[LabController:exportAction]::Curl error of image download: ".curl_error($curl));
                        } elseif (200 !== $httpCode) {
                            $this->logger->debug("[LabController:exportAction]::Http code of image download : ".$httpCode);
                        }
                        curl_close($curl);
                        fclose($resource);

                        if (0 === $curlError && 200 === $httpCode) {
                            break;
                        }

                        // Image not found on this worker: remove the partial
                        // file and try the next worker.
                        if ($fileSystem->exists($targetFile)) {
                            $fileSystem->remove($targetFile);
                        }
                    }
                }
            }
            elseif ('lxc' === $hypervisorName) {
                $imageFilename = $operatingSystem->getImageFilename();
                if (null === $imageFilename || '' === $imageFilename || !$includeImages) {
                    continue;
                }

                // SECURITY FIX (H3): reduce to a basename — this value is
                // used both as an archive name and as a `-C` tar directory.
                $imageFilename = basename(str_replace('\\', '/', $imageFilename));
                if (str_contains($imageFilename, '..')) {
                    continue;
                }

                $containerArchive = $imageFilename.".tar.gz";
                if (isset($seenImages['lxc'][$containerArchive])) {
                    continue;
                }
                $seenImages['lxc'][$containerArchive] = true;

                $targetArchive = $exportDir.'/'.$containerArchive;
                if (!$fileSystem->exists($targetArchive)) {
                    $containersOutput = [];
                    exec("ls /var/lib/lxc/ 2>/dev/null", $containersOutput);
                    foreach ($containersOutput as $container) {
                        if ($container === $imageFilename) {
                            $this->logger->debug("[LabController:exportAction]::Compressing container ".$imageFilename);
                            $process = new Process([
                                'tar', '-czf', $targetArchive,
                                '-C', '/var/lib/lxc/'.$imageFilename, '.',
                            ]);
                            try {
                                $process->run();
                            } catch (\Exception $exception) {
                                $this->logger->debug("[LabController:exportAction]::Container compression failed: ".$exception->getMessage());
                            }
                            break;
                        }
                    }
                }

                if (!empty($workers) && $fileSystem->exists($targetArchive)) {
                    foreach ($workers as $worker) {
                        $this->logger->debug("[LabController:exportAction]::Copying container archive to worker ".$worker->getIPv4());
                        $workerPort = $this->getParameter('app.worker_port');
                        $localFile = fopen($targetArchive, 'r');
                        if (false === $localFile) {
                            break;
                        }
                        $curl = curl_init();
                        curl_setopt($curl, CURLOPT_URL, "http://".$worker->getIPv4().":".$workerPort."/images/containers/".rawurlencode($containerArchive));
                        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "PUT");
                        curl_setopt($curl, CURLOPT_TIMEOUT, 600);
                        curl_setopt($curl, CURLOPT_INFILE, $localFile);
                        curl_setopt($curl, CURLOPT_INFILESIZE, filesize($targetArchive));
                        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
                        curl_exec($curl);

                        if (curl_errno($curl)) {
                            $this->logger->debug("[LabController:exportAction]::Curl error of container archive upload: ".curl_error($curl));
                        } else if (curl_getinfo($curl, CURLINFO_HTTP_CODE) != 200 && curl_getinfo($curl, CURLINFO_HTTP_CODE) != 201) {
                            $this->logger->debug("[LabController:exportAction]::Http code of container archive upload: ".curl_getinfo($curl, CURLINFO_HTTP_CODE));
                        }

                        curl_close($curl);
                        fclose($localFile);
                    }
                }
            }
        }

        $jsonFile = $exportDir.'/lab_'.$lab->getUuid().'.json';
        $fileSystem->dumpFile($jsonFile, $data);

        $this->logger->debug("[LabController:exportAction]::Compressing to tar.gz");
        $tarFile = $exportDir.'/lab_'.$lab->getUuid().'.tar.gz';
        $process = new Process([
            'tar', '-czf', $tarFile,
            '-C', $exportDir, '.',
        ]);
        try {
            $process->run();
        } catch (\Exception $exception) {
            $this->logger->error("[LabController:exportAction]::Compression failed: ".$exception->getMessage());
            throw new BadRequestHttpException("Unable to create the export archive.");
        }

        $this->logger->debug("[LabController:exportAction]::Starting download");
        $filePath = $tarFile;
        $response = new StreamedResponse(function() use ($filePath) {
            readfile($filePath);exit;
        });
        
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            'lab_'.$lab->getUuid().'.tar.gz'
        );

        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    /**
     * Télécharge une image distante (`OperatingSystem.imageUrl`) et l'ajoute à
     * l'archive d'export (option `?url_images=1`).
     */
    private function embedUrlImage(?string $url, string $exportDir, FileSystem $fileSystem): void
    {
        if (null === $url || '' === $url) {
            return;
        }

        // SECURITY FIX (H2): refuse to fetch internal/loopback/metadata
        // addresses (SSRF) before any network request is made.
        if (null !== ($error = $this->urlFetchPolicy->validateFetchableUrl($url))) {
            $this->logger->warning('[LabController:exportAction]::Refusing to embed URL image: '.$url.' ('.$error.')');
            return;
        }

        $targetFile = $exportDir.'/'.basename(parse_url($url, PHP_URL_PATH) ?: $url);
        if ($fileSystem->exists($targetFile)) {
            return;
        }

        $this->logger->debug("[LabController:exportAction]::Downloading URL image ".$url);

        $resource = fopen($targetFile, 'w');
        if (false === $resource) {
            $this->logger->error("[LabController:exportAction]::Unable to open ".$targetFile." for writing");

            return;
        }

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'GET');
        curl_setopt($curl, CURLOPT_TIMEOUT, 600);
        curl_setopt($curl, CURLOPT_FILE, $resource);
        // SECURITY FIX (H2): never follow redirects — a 3xx to an internal
        // host would bypass the host validation above.
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
        curl_exec($curl);

        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_errno($curl);
        curl_close($curl);
        fclose($resource);

        if (0 !== $curlError || 200 !== $httpCode) {
            $this->logger->warning("[LabController:exportAction]::Unable to download URL image ".$url." (http ".$httpCode.")");
            if ($fileSystem->exists($targetFile)) {
                $fileSystem->remove($targetFile);
            }
        }
    }

    /**
     * Purge les exports perimes (plus vieux qu'un jour) du repertoire d'export
     * partage, sans toucher aux exports recents des autres labs.
     */
    private function purgeOldExports(string $exportRoot, string $keepDirectory): void
    {
        if (!is_dir($exportRoot)) {
            return;
        }

        $threshold = time() - 86400;

        foreach (scandir($exportRoot) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $exportRoot.'/'.$entry;
            if (!is_dir($path) || $path === $keepDirectory) {
                continue;
            }

            $modifiedAt = @filemtime($path);
            if (false === $modifiedAt || $modifiedAt >= $threshold) {
                continue;
            }

            try {
                (new FileSystem())->remove($path);
            } catch (IOExceptionInterface $exception) {
                $this->logger->warning("[LabController:purgeOldExports]::Unable to remove stale export ".$path);
            }
        }
    }

    
	#[Get('/labs/{id<\d+>}/banner', name: 'api_get_lab_banner')]
    #[Route(path: '/labs/{id<\d+>}/banner', name: 'get_lab_banner', methods: 'GET')]
    public function getBannerAction(Request $request, int $id, LabBannerFileUploader $fileUploader)
    {
        $lab = $this->labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::SEE, $lab);
        
        if (!$lab = $this->labRepository->find($id)) {
            throw new NotFoundHttpException();
        }

        if (null === $lab->getBanner()) {
            $fileName = 'default_banner.png';
            $file = $this->getParameter('directory.public.images').'/'.$fileName;
            return $this->file($file, $lab->getId(), ResponseHeaderBag::DISPOSITION_INLINE);
        } else {
            $fileName = $lab->getBanner();
            $file = $this->getParameter('directory.public.upload.lab.banner').'/'.$lab->getId().'/'.$fileName;
            return $this->file($file, $lab->getId(), ResponseHeaderBag::DISPOSITION_INLINE);
        }
    }

    
	#[Post('/api/labs/{id<\d+>}/banner', name: 'api_upload_lab_banner')]
    public function uploadBannerAction(Request $request, int $id, LabBannerFileUploader $fileUploader, UrlGeneratorInterface $router)
    {
        if (!$lab = $this->labRepository->find($id)) {
            throw new NotFoundHttpException();
        }
        
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $pictureFile = $request->files->get('banner');
        
        
        if ($pictureFile) {
            $fileUploader->setLab($lab);
            $pictureFileName = $fileUploader->upload($pictureFile);
            //$this->logger->debug("[LabController:]Add banner with picture file: ".$pictureFileName);
            $lab->setBanner($pictureFileName);

            $entityManager = $this->entityManager;
            $entityManager->persist($lab);
            $entityManager->flush();

            return new JsonResponse(['url' => $router->generate('api_get_lab_banner', ['id' => $id], UrlGeneratorInterface::ABSOLUTE_URL)]);
        }

        return new JsonResponse(null, 400);
    }

	#[Get('/api/labs/{id<\d+>}/banner/{newId<\d+>}', name: 'api_copy_lab_banner')]
    public function copyBannerAction(Request $request, int $id, int $newId, UrlGeneratorInterface $router, BannerManager $bannerManager){
       $this->logger->debug("[LabController:copyBannerAction]::Copying banner from lab id ".$id." to lab id ".$newId);
        $lab = $this->labRepository->find($newId);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        return $bannerManager->copyBanner($id, $newId);

    }

    #[Route(path: '/labs/{id<\d+>}/connect', name: 'connect_internet')]
    public function connectLabInstanceAction(int $id, UserInterface $user)
    {
        $lab = $this->labRepository->find($id);
        if (!$lab) {
            throw new NotFoundHttpException("Lab " . $id . " does not exist.");
        }
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $this->labInternetManager->connectLab($lab);
        $this->addFlash('success', 'The lab ' . $lab->getName() . ' is connected to the internet.');

        return $this->redirectToRoute('show_lab', [
            'id' => $id
        ]);
    }

    #[Route(path: '/labs/{id<\d+>}/disconnect', name: 'disconnect_internet')]
    public function disconnectLabInstanceAction(int $id, UserInterface $user)
    {
        $lab = $this->labRepository->find($id);
        if (!$lab) {
            throw new NotFoundHttpException("Lab " . $id . " does not exist.");
        }
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $this->labInternetManager->disconnectLab($lab);
        $this->addFlash('success', 'The lab ' . $lab->getName() . ' is disconnected from the internet.');

        return $this->redirectToRoute('show_lab', [
            'id' => $id
        ]);
    }

    #[Post('/api/labs/{id<\d+>}/internet/connect', name: 'api_connect_internet')]
    public function apiConnectLabInternetAction(int $id)
    {
        $lab = $this->labRepository->find($id);
        if (!$lab) {
            return $this->json(['message' => 'Lab not found'], 404);
        }
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $this->labInternetManager->connectLab($lab);

        return $this->json([
            'status' => 'success',
            'isInternetAuthorized' => $lab->isInternetAuthorized(),
            'isInternetConnected' => $this->labInstanceRepository->isLabInternetConnected($lab),
        ]);
    }

    #[Post('/api/labs/{id<\d+>}/internet/disconnect', name: 'api_disconnect_internet')]
    public function apiDisconnectLabInternetAction(int $id)
    {
        $lab = $this->labRepository->find($id);
        if (!$lab) {
            return $this->json(['message' => 'Lab not found'], 404);
        }
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $this->labInternetManager->disconnectLab($lab);

        return $this->json([
            'status' => 'success',
            'isInternetAuthorized' => $lab->isInternetAuthorized(),
            'isInternetConnected' => $this->labInstanceRepository->isLabInternetConnected($lab),
        ]);
    }

    #[Route(path: '/labs/{id<\d+>}/interconnect', name: 'interconnect')]
    public function interconnectLabInstanceAction(int $id, UserInterface $user)
    {
        $lab = $this->labRepository->find($id);
        $labInstanceTemp = $this->labInstanceRepository->findByUserAndLab($user, $lab);

        if (count($labInstanceTemp) > 0) {
            $labInstance = $labInstanceTemp[0];
        } else {
            $labInstance = null;
        }

        $this->interconnectLabInstance($labInstance);
        $this->addFlash('success', 'The lab ' . $lab->getName() . ' is interconnected to other labs.');

        return $this->redirectToRoute('show_lab', [
            'id' => $id
        ]);
    }

    #[Route(path: '/labs/{id<\d+>}/disinterconnect', name: 'disinterconnect')]
    public function disinterconnectLabInstanceAction(int $id, UserInterface $user)
    {
        $lab = $this->labRepository->find($id);
        $labInstanceTemp = $this->labInstanceRepository->findByUserAndLab($user, $lab);

        if (count($labInstanceTemp) > 0) {
            $labInstance = $labInstanceTemp[0];
        } else {
            $labInstance = null;
        }

        $this->disinterconnectLabInstance($labInstance);
        $this->addFlash('success', 'The lab ' . $lab->getName() . ' is dis-interconnected to other labs.');

        return $this->redirectToRoute('show_lab', [
            'id' => $id
        ]);
    }

    private function interconnectLabInstance(LabInstance $labInstance)
    {
        $entityManager = $this->entityManager;
        $user = $this->getUser();
        $client = new Client();
        $workerUrl = $labInstance->getWorketIp();
        $workerPort = (string) getenv('WORKER_PORT');

        $context = SerializationContext::create()->setGroups("lab");
        $labXml = $this->serializer->serialize($labInstance, 'json', $context);

        $url = "http://{$workerUrl}:{$workerPort}/lab/interconnect";
        $headers = ['Content-Type' => 'application/json'];
        try {
            $response = $client->post($url, [
                'body' => $labXml,
                'headers' => $headers
            ]);
            $labInstance->setInterconnected(true);
            $entityManager->persist($labInstance);
            $entityManager->flush();
        } catch (RequestException $exception) {
            //dd($exception->getResponse()->getBody()->getContents(), $labXml, $lab->getInstances());
            dd($exception->getResponse()->getBody()->getContents());
        }
    }

    private function disinterconnectLabInstance(LabInstance $labInstance)
    {
        $entityManager = $this->entityManager;
        $user = $this->getUser();
        $client = new Client();
        $serializer = $this->container->get('jms_serializer');

        $workerUrl = $labInstance->getWorketIp();
        $workerPort = (string) getenv('WORKER_PORT');

        $context = SerializationContext::create()->setGroups("lab");
        $labXml = $serializer->serialize($labInstance, 'json', $context);

        $url = "http://{$workerUrl}:{$workerPort}/lab/disinterconnect";
        $headers = ['Content-Type' => 'application/json'];
        try {
            $response = $client->post($url, [
                'body' => $labXml,
                'headers' => $headers
            ]);
            $labInstance->setInterconnected(false);
            $entityManager->persist($labInstance);
            $entityManager->flush();
        } catch (RequestException $exception) {
            //dd($exception->getResponse()->getBody()->getContents(), $labXml, $lab->getInstances());
            dd($exception->getResponse()->getBody()->getContents());
        }
    }

    
	#[Delete('/api/labs/close', name: 'api_close_lab')]
    #[Route(path: '/labs/close', name: 'close_lab', methods: 'GET')]
    public function closeLab(
        Request $request,
        UserInterface $user,
        LabInstanceRepository $labInstanceRepository,
        LabRepository $labRepository,
        SerializerInterface $serializer)
    {
        $response = new Response();
        $response->setContent(json_encode(['status' => 'success']));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }

    
	#[Put('$device->getLabs()Lock', name: 'api_lock_lab')]
    public function lockLab(
        Request $request,
        UserInterface $user,
        LabRepository $labRepository,
        int $id)
    {
        $lab = $labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);

        $lab->setLocked(1);
        $response = new Response();
        $response->setContent(json_encode([
            'code' => 200,
            'status' => 'success',
            'message' => 'Lab has been saved (60023).'
        ]));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }

    
	#[Put('/api/labs/{id<\d+>}/Unlock', name: 'api_unlock_lab')]
    public function unlockLab(
        Request $request,
        UserInterface $user,
        LabRepository $labRepository,
        int $id)
    {
        $lab = $labRepository->find($id);
        $this->denyAccessUnlessGranted(LabVoter::EDIT, $lab);
        
        $lab->setLocked(0);
        $response = new Response();
        $response->setContent(json_encode([
            'code' => 200,
            'status' => 'success',
            'message' => 'Lab has been saved (60023).'
        ]));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }

}
