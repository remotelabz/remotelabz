<?php

namespace App\Controller;

use App\Repository\ConfigWorkerRepository;
use App\Repository\LabInstanceRepository;
use App\Entity\ConfigWorker;
use Exception;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\ExpressionLanguage\Expression;
use Psr\Log\LoggerInterface;
use GuzzleHttp\Client;
use FOS\RestBundle\Controller\Annotations\Get;
use FOS\RestBundle\Controller\Annotations\Post;
use FOS\RestBundle\Controller\Annotations\Put;
use FOS\RestBundle\Controller\Annotations\Patch;
use FOS\RestBundle\Controller\Annotations\Delete;
use FOS\RestBundle\Controller\Annotations\View;
use FOS\RestBundle\Controller\Annotations\Route as RestRoute;
use JMS\Serializer\SerializerInterface;
use JMS\Serializer\SerializationContext;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Remotelabz\Message\Message\InstanceActionMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use App\Repository\OperatingSystemRepository;
use App\Entity\OperatingSystem;
use App\Service\Worker\WorkerManager;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Files2WorkerManager;
use App\Service\ReferenceFileManager;

class ConfigWorkerController extends Controller
{
    private $logger;
    private $workerRepository;
    private $serializer;
    private $labInstanceRepository;
    private $bus;
    private $operatingSystemRepository;
    private $workerManager;
    private Files2WorkerManager $Files2WorkerManager;
    private ReferenceFileManager $referenceFileManager;
    private $configWorkerRepository;
    private $entityManager;


    public function __construct(
        ?LoggerInterface $logger=null,
        ConfigWorkerRepository $configWorkerRepository,
        LabInstanceRepository $labInstanceRepository,
        SerializerInterface $serializer,
        MessageBusInterface $bus,
        OperatingSystemRepository $operatingSystemRepository,
        WorkerManager $workerManager,
        EntityManagerInterface $entityManager,
        Files2WorkerManager $Files2WorkerManager,
        ReferenceFileManager $referenceFileManager,
    ) {
        $this->logger = $logger;
        if ($logger == null) {
            $this->logger = new Logger();
        }
        $this->configWorkerRepository = $configWorkerRepository;
        $this->labInstanceRepository = $labInstanceRepository;
        $this->serializer = $serializer;
        $this->bus = $bus;
        $this->operatingSystemRepository = $operatingSystemRepository;
        $this->workerManager = $workerManager;
        $this->entityManager = $entityManager;
        $this->Files2WorkerManager = $Files2WorkerManager;
        $this->referenceFileManager = $referenceFileManager;

    }

    
	#[Get('/api/config/workers', name: 'api_get_workers')]
	#[IsGranted(new Expression('is_granted("ROLE_ADMINISTRATOR") or is_granted("ROLE_TEACHER_EDITOR")'), message: "Access denied.")]
    #[Route(path: '/admin/config', name: 'admin_config')]
    public function indexAction(Request $request)
    {
        $workers = $this->configWorkerRepository->findAll();
        $nbWorkers = count($workers);
        $workerProps = [
            "workers" => $workers,
            "nbWorkers" => $nbWorkers
        ];

        $props=$this->serializer->serialize(
            $workerProps,
            'json',
            SerializationContext::create()->setGroups(['api_get_worker_config'])
        );

        if ('json' === $request->getRequestFormat()) {
            return $this->json($workers, 200, [], ['api_get_worker_config']);
        }

        return $this->render('config.html.twig', [
            'props' => $props,
        ]);
    }

    
	#[Post('/api/config/worker/new', name: 'api_new_worker')]
	#[IsGranted("ROLE_ADMINISTRATOR", message: "Access denied.")]
    public function newAction(Request $request) {
        $data = json_decode($request->getContent(), true);

        $worker = new ConfigWorker();
        $worker->setIPv4($data['IPv4']);
        $worker->setAvailable(true);
        $worker->setQueueName($this->getQueueName());

        $entityManager = $this->entityManager;
        $entityManager->persist($worker);
        $entityManager->flush();
        $this->logger->debug("worker ". $worker->getIPv4(). " has been created.");

        $this->createQueue($worker->getIPv4(), $worker->getQueueName());

        return $this->json($worker, 200, [], ['api_get_worker_config']);
    }

    private function getQueueName() {
        $workers = $this->configWorkerRepository->findAll();
        $numbers = [];
        foreach ($workers as $worker) {
            $number = preg_replace("/messages_worker/", "", $worker->getQueueName());
            array_push($numbers, $number);
        }
        $exit = false;
        $i = 1;

        while($exit == false) {
            if (in_array($i, $numbers)) {
                $i++;
            }
            else {
                $exit = true;
            }
        }
        $queueName = "messages_worker".$i;
        return $queueName;
    }

    
	#[Put('/api/config/worker/{id<\d+>}', name: 'api_update_worker')]
	#[IsGranted("ROLE_ADMINISTRATOR", message: "Access denied.")]
    public function updateAction(Request $request, int $id) {
        $entityManager = $this->entityManager;
        $workerPort = $this->getParameter('app.worker_port');
        $data = json_decode($request->getContent(), true);

        if (!is_array($data)) {
            return $this->json(['message' => 'Invalid request payload.'], 400);
        }

        $worker = $this->configWorkerRepository->find($id);
        if (!$worker) {
            return $this->json(['message' => 'Worker not found.'], 404);
        }

        if (isset($data['IPv4'])) {
            $workerIP = $data['IPv4'];
            $worker->setIPv4($workerIP);
            $entityManager->persist($worker);
            $entityManager->flush();

            $this->bindQueue($workerIP, $worker->getQueueName());

            return $this->json($worker, 200, [], ['api_get_worker_config']);
        }

        if (array_key_exists('available', $data)) {
            $workerIP = $worker->getIPv4();
            $available = filter_var($data['available'], FILTER_VALIDATE_BOOLEAN);

            if ($available) {
                if (!$this->checkWorkerAvailable($workerIP, $workerPort)) {
                    $this->logger->warning("[ConfigWorkerController:updateAction]::Worker ".$workerIP." cannot be enabled because it is unreachable");

                    return $this->json([
                        'message' => 'Worker '.$workerIP.' is unreachable: cannot enable it.',
                    ], 400);
                }

                $worker->setAvailable(true);
                $entityManager->persist($worker);
                $entityManager->flush();
                $this->logger->info("State of worker ".$workerIP. " has been updated (Available).");

                // La synchronisation worker -> worker est strictement
                // nocturne (service remotelabz-files-sync.service) :
                // on ne déclenche AUCUNE copie immédiate à
                // l'activation d'un worker. On se contente de préparer
                // le suivi worker_file pour que le job nocturne
                // retrouve les fichiers manquants lors du prochain
                // passage (inventaire /os).
                try {
                    $this->referenceFileManager->prepareWorkerForNightlySync($worker);
                } catch (\Throwable $e) {
                    $this->logger->error('[ConfigWorkerController:updateAction]::Could not prepare worker '.$workerIP.' for nightly sync: '.$e->getMessage());
                }
                $this->logger->info("[ConfigWorkerController:updateAction]::Worker ".$workerIP." enabled; missing reference files will be synced by the nightly files sync service");

                return $this->json($worker, 200, [], ['api_get_worker_config']);
            }

            // Désactiver un worker doit rester possible même si son API HTTP
            // est injoignable : c'est justement le cas où un administrateur
            // doit pouvoir le sortir de la rotation.
            $worker->setAvailable(false);
            $entityManager->persist($worker);
            $entityManager->flush();
            $this->logger->info("State of worker ".$workerIP. " has been updated (Disable).");

            return $this->json($worker, 200, [], ['api_get_worker_config']);
        }

        return $this->json(['message' => 'No supported field to update.'], 400);
    }

    
	#[Delete('/api/config/worker/{id<\d+>}', name: 'api_delete_worker')]
	#[IsGranted("ROLE_ADMINISTRATOR", message: "Access denied.")]
    public function deleteAction(Request $request, int $id) {
        $data = json_decode($request->getContent(), true);
        if (!isset($id)) {
            $this->logger->error("No worker ID provided for deletion.");
            throw new BadRequestHttpException('No worker ID provided for deletion.');
        }
        $worker = $this->configWorkerRepository->find(["id" => $id]);
        if (!$worker) {
            $this->logger->error("Worker with ID ".$id." not found.");
            throw new BadRequestHttpException('Worker with ID '.$id.' not found.');
        }
        $labInstances = $this->labInstanceRepository->findByWorkerIP($worker->getIPv4());
        if (count($labInstances) != 0) {
            
            $this->logger->error('Worker '.$worker->getIPv4().' is used by an instance');
            throw new BadRequestHttpException('Worker '.$worker->getIPv4().' is used by an instance');
        }
        $queueName = $worker->getQueueName();

        $entityManager = $this->entityManager;
        $entityManager->remove($worker);
        $entityManager->flush(); 
        $this->logger->debug("Worker ". $worker->getIPv4(). " has been deleted.");

        $this->deleteQueue($queueName);

        return $this->json();
    }

    private function createQueue($ipAdress, $queueName) {        
        if ($this->queueExists($queueName)) {
            $this->logger->info("The creation of the queue ". $queueName. " succeed.");
            $this->modifyMessengerConfig();
        } else
        {
            // $cmd = ['rabbitmqadmin', "declare", "queue", "name=".$queueName,"type=direct"];
            // $process = new Process($cmd);

            // $process->run();

            // if (!$process->isSuccessful()) {
            //     $this->addFlash("danger", "The queue of worker ".$ipAdress. " has not been created");
            //     $this->logger->error("The creation of the queue ". $queueName. " failed.");
            //     //throw new ProcessFailedException($process);
            // }
            // else {
            //     $this->logger->info("The creation of the queue ". $queueName. " succeed.");
            //     $this->logger->debug($process->getOutput());
            //     $this->bindQueue($ipAdress, $queueName);
            // }


            $cmd = ['rabbitmqadmin', 'declare', 'queue', "name=$queueName", 'durable=true'];
            try {
                $process = new Process($cmd);
                $process->run();
            
                if (!$process->isSuccessful()) {
                    throw new ProcessFailedException($process);
                }
            
                $this->logger->info("La création de la queue $queueName a réussi.");
                $this->bindQueue($ipAdress, $queueName);
            } catch (ProcessFailedException $exception) {
                $this->logger->error("La création de la queue $queueName a échoué : " . $exception->getMessage());
                throw $exception;
            }
            
        }
    }

    private function deleteQueue($queueName) {
        $cmd = ['rabbitmqadmin', "delete", "queue", "name=".$queueName];

        $process = new Process($cmd);

        $process->run();

        if (!$process->isSuccessful()) {
            $this->addFlash("danger", "The queue of worker ".$ipAdress. " has not been deleted");
            $this->logger->warning("The deletion of the queue ". $queueName. " failed.");
            throw new ProcessFailedException($process);
        }
        else {
            $this->logger->debug($process->getOutput());
            $this->modifyMessengerConfig();
        }
    }

    private function bindQueue($ipAdress, $queueName) {

        $cmd = ['rabbitmqadmin', "declare", "binding", "source=worker", "destination_type=queue" , "destination=".$queueName, "routing_key=".$ipAdress];

        $process = new Process($cmd);

        $process->run();

        if (!$process->isSuccessful()) {
            $this->addFlash("danger", "The binding of worker ".$ipAdress. " failed");
            $this->logger->warning("The binding of worker ". $queueName. " failed.");
            throw new ProcessFailedException($process);
        }
        else {
            $this->logger->debug("The binding of worker ". $queueName. " succeed.");
            $this->modifyMessengerConfig();
        }
    }

    private function queueExists($queueName) {
        //$this->logger->debug("Test if ". $queueName. " exist.");

        // SECURITY FIX (L1): use the Process component (argument array)
        // instead of a shell one-liner — a crafted queue name containing
        // shell metacharacters (e.g. "$(...)") could not be executed.
        $process = new Process(['rabbitmqadmin', 'list', 'queues', 'name']);
        $process->setTimeout(30);
        $process->run();

        // Vérifie si la sortie contient le nom de la queue (correspondance exacte).
        $names = array_filter(array_map('trim', explode("\n", (string) $process->getOutput())));

        return in_array($queueName, $names, true);
    }

    
    private function modifyMessengerConfig() {
        $yaml = Yaml::parse(file_get_contents($this->getParameter('kernel.project_dir').'/config/packages/messenger.yaml'));

        $queues = [];
        $workers = $this->configWorkerRepository->findAll();
        foreach($workers as $worker) {
            $queues[$worker->getQueueName()] = [
                "binding_keys" => [$worker->getIPv4()]
            ];
        }
        $yaml["framework"]["messenger"]["transports"]["worker"]["options"]["queues"] = $queues;

        
        $new_yaml = Yaml::dump($yaml, 8);
        file_put_contents($this->getParameter('kernel.project_dir').'/config/packages/messenger.yaml', $new_yaml);
    }

    //Return a JSON with all OS on this given worker
    private function getOS_Worker(string $workerIP, $workerPort) {
        $client = new Client();
        $url = "http://".$workerIP.":".$workerPort."/os";

        try {
            $response = $client->get($url);
        } catch (Exception $exception) {
            $this->logger->info("Worker ".$workerIP." is not responding:: ".$exception->getMessage());
            return false;
        }
        //$this->logger->debug("OS available on worker ".$workerIP." ".$response->getBody()->getContents());
        return $response->getBody()->getContents();
    }

    private function checkWorkerAvailable(string $workerIP, $workerPort) {
        $client = new Client(['timeout' => 5]);
        $url = "http://".$workerIP.":".$workerPort."/os";

        try {
            $response = $client->get($url);
        } catch (Exception $exception) {
            $this->logger->info("Worker ".$workerIP." is not responding: ".$exception->getMessage());
            return false;
        }
        //$this->logger->debug("OS available on worker ".$workerIP." ".$response->getBody()->getContents());
        return true;
    }

}
