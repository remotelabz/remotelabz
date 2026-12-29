<?php

namespace App\Controller;

use App\Controller\InstanceErrorHandlerTrait;
use App\Entity\Arch;
use App\Entity\ConfigWorker;
use App\Entity\Directory;
use App\Entity\Iso;
use App\Entity\OperatingSystem;

use App\Entity\User;
use App\Form\IsoType;
use App\Repository\ConfigWorkerRepository;
use App\Repository\DirectoryRepository;
use App\Repository\IsoRepository;
use App\Service\DirectoryService;
use App\Service\Files2WorkerManager;
use App\Service\ReferenceFileManager;
use App\Service\Network\UrlFetchPolicy;
use App\Service\SshService;
use App\Service\UploadLimit;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SortDirection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\SluggerInterface;



#[IsGranted("ROLE_TEACHER_EDITOR", message: "Access denied.")]
class IsoController extends AbstractController
{
 
    private LoggerInterface $logger;
    private Files2WorkerManager $Files2WorkerManager;
    private ReferenceFileManager $referenceFileManager;


    use InstanceErrorHandlerTrait;

    public function __construct(LoggerInterface $logger, Files2WorkerManager $Files2WorkerManager, ReferenceFileManager $referenceFileManager, UrlFetchPolicy $urlFetchPolicy)
    {
        $this->logger = $logger;
        $this->Files2WorkerManager = $Files2WorkerManager;
        $this->referenceFileManager = $referenceFileManager;
        // SECURITY FIX (H7): server-side fetch policy for ISO URLs.
        $this->urlFetchPolicy = $urlFetchPolicy;
    }

    #[Route('/admin/isos', name: 'app_iso_index', methods: ['GET'])]
    public function index(
        Request $request,
        IsoRepository $isoRepository,
        DirectoryService $directoryService
    ): Response {
        $search = trim($request->query->get('search', ''));
        $directoryParam = $request->query->get('directory', '');

        $queryBuilder = $isoRepository->createQueryBuilder('i')
            ->leftJoin('i.arch', 'a')
            ->addSelect('a');

        $scope = $directoryService->resolveScope($directoryParam);
        if ($scope['scope'] === 'root') {
            $queryBuilder->andWhere('i.directory IS NULL');
        } elseif ($scope['scope'] === 'dir' && $scope['directories']) {
            $queryBuilder->andWhere('i.directory IN (:directories)')
                ->setParameter('directories', $scope['directories']);
        }

        if ($search) {
            $queryBuilder->andWhere($queryBuilder->expr()->like('LOWER(i.name)', ':search'))
                ->setParameter('search', '%' . strtolower($search) . '%');
        }

        $queryBuilder->orderBy('i.name', SortDirection::Ascending);

        return $this->render('iso/index.html.twig', [
            'isos' => $queryBuilder->getQuery()->getResult(),
            'search' => $search,
            'selectedDirectory' => $directoryParam ?: 'all',
            'directoryOptions' => $directoryService->getSelectOptions($directoryParam ?: 'all'),
        ]);
    }

    #[Route('/admin/isos/move', name: 'app_iso_move', methods: ['POST'])]
    public function move(
        Request $request,
        EntityManagerInterface $entityManager,
        IsoRepository $isoRepository,
        DirectoryService $directoryService
    ): Response {
        if (!$this->isCsrfTokenValid('directory_move', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid security token');
            return $this->redirectToRoute('app_iso_index');
        }

        $ids = $directoryService->parseIds($request->request->get('ids', ''));
        $targetDirectory = $directoryService->resolveTarget($request->request->get('directory_id'));

        $moved = 0;
        foreach ($ids as $id) {
            $iso = $isoRepository->find($id);
            if ($iso) {
                $iso->setDirectory($targetDirectory);
                $moved++;
            }
        }
        $entityManager->flush();

        $this->addFlash('success', sprintf('%d ISO(s) moved successfully', $moved));

        return $this->redirect($directoryService->getReturnTo($request, $this->generateUrl('app_iso_index')));
    }

    #[Route('/admin/isos/new', name: 'app_iso_new', methods: ['GET','POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger): Response
    {
        $iso = new Iso();
        $form = $this->createForm(IsoType::class, $iso);
        $form->handleRequest($request);
        $maxUploadSize = UploadLimit::maxBytes();

        if ($form->isSubmitted() && $form->isValid()) {
            $this->logger->info('Creating ISO entry by user: ' . $this->getUser()->getName());
    
            $this->logger->debug('[IsoController:new]::Form data: ' . json_encode($form->getData()));
            $this->logger->debug('[IsoController:new]::Request data: ' . json_encode($request->request->all()));
   
            $fileSourceType = $form->get('fileSourceType')->getData();
            $filenameToDistribute = null;

            if ($fileSourceType === 'upload') {
                $uploadedFilename = $form->get('uploaded_filename')->getData();

                $this->logger->debug('[IsoController:new]::Uploaded filename from form: ' . $uploadedFilename);

                if ($uploadedFilename && trim($uploadedFilename) !== '') {
                    $iso->setFilename($uploadedFilename);
                    $iso->setFilenameUrl(null);
                    $filenameToDistribute = $uploadedFilename;

                } else {
                    $this->addFlash('danger', 'No file was uploaded. Please upload a file first.');
                    return $this->render('iso/new.html.twig', [
                        'iso' => $iso,
                        'sizeLimit' => UploadLimit::format($maxUploadSize),
                        'maxUploadBytes' => UploadLimit::maxBytes(),
                        'form' => $form,
                    ]);
                }
            } elseif ($fileSourceType === 'url') {
                // Mode URL : nettoyer le filename si présent
                $iso->setFilename(null);
                // L'URL est déjà définie par le formulaire via setFilenameUrl
            } elseif ($fileSourceType === 'filename') {
                // Mode filename only : nettoyer l'URL si présente
                $iso->setFilenameUrl(null);
                // Le filename est déjà défini par le formulaire
            }

            // Enregistrer l'entité avant de dispatcher la distribution (un
            // acquittement peut arriver immédiatement).
            $entityManager->persist($iso);
            $entityManager->flush();

            // Enregistrer l'ISO dans le catalogue puis le distribuer aux workers
            // disponibles. La purge du staging front est centralisée dans
            // ReferenceFileManager.
            if (null !== $filenameToDistribute) {
                $reference = $this->referenceFileManager->registerUploadedFile('iso', $filenameToDistribute);
                $this->referenceFileManager->dispatchInitialDistribution($reference);
            }

            $this->addFlashMsgSuccess($request->getSession(), 'ISO created successfully');

            return $this->redirectToRoute('app_iso_index');
        } elseif ($form->isSubmitted()) {
            $this->logger->error('Form submitted but invalid');
            $this->logger->debug('[IsoController:new]::Form errors: ' . (string) $form->getErrors(true));

            foreach ($form->getErrors(true) as $error) {
                $this->logger->error('Form error: ' . $error->getMessage());
            }
        }

        return $this->render('iso/new.html.twig', [
            'iso' => $iso,
            'sizeLimit' => UploadLimit::format($maxUploadSize),
            'maxUploadBytes' => UploadLimit::maxBytes(),
            'form' => $form,
        ]);
    }

    #[Route('/admin/isos/{id}', name: 'app_iso_show', methods: ['GET'])]
    public function show(Iso $iso): Response
    {
        return $this->render('iso/view.html.twig', [
            'iso' => $iso,
        ]);
    }

    #[Route('/admin/isos/{id}/edit', name: 'app_iso_edit', methods: ['GET','POST'])]
    public function edit(Request $request, Iso $iso, EntityManagerInterface $entityManager, SluggerInterface $slugger): Response
    {
        // Sauvegarder l'ancien filename pour comparaison
        $oldFilename = $iso->getFilename();
        $oldFilenameUrl = $iso->getFilenameUrl();
        
        $form = $this->createForm(IsoType::class, $iso);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->logger->info('Editing ISO entry by user: ' . $this->getUser()->getName());

            $fileSourceType = $form->get('fileSourceType')->getData();
            
            /*
            $this->logger->debug('[IsoController:edit]::File source type: ' . $fileSourceType);
            $this->logger->debug('[IsoController:edit]::Old filename: ' . $oldFilename);
            $this->logger->debug('[IsoController:edit]::Old URL: ' . $oldFilenameUrl);
            $this->logger->debug('[IsoController:edit]::New filename from form: ' . $iso->getFilename());
            $this->logger->debug('[IsoController:edit]::New URL from form: ' . $iso->getFilenameUrl());
            */
            $filenameToDistribute = null;

            if ($fileSourceType === 'upload') {
                $uploadedFileName = $form->get('uploaded_filename')->getData();
                $this->logger->debug('[IsoController:edit]::Uploaded filename from form: ' . $uploadedFileName);

                if ($uploadedFileName && trim($uploadedFileName) !== '') {
                    // Nouveau fichier uploadé

                    // Retirer l'ancien fichier du catalogue et propager sa
                    // suppression à TOUS les workers, même si le fichier front a
                    // déjà été purgé.
                    if ($oldFilename && $oldFilename !== $uploadedFileName) {
                        $this->logger->debug('[IsoController:edit]::Old file to delete on all workers: ' . $oldFilename);
                        $this->referenceFileManager->registerDeletion('iso', $oldFilename);
                    }

                    // Mettre à jour l'entité
                    $iso->setFilename($uploadedFileName);
                    $iso->setFilenameUrl(null);
                    $filenameToDistribute = $uploadedFileName;

                } else {
                    // Pas de nouveau fichier uploadé
                    if ($oldFilename) {
                        // Conserver l'ancien filename
                        $iso->setFilename($oldFilename);
                        $iso->setFilenameUrl(null);
                    } else {
                        $this->addFlash('danger', 'No file was uploaded. Please upload a file first.');
                        return $this->render('iso/new.html.twig', [
                            'iso' => $iso,
                            'form' => $form,
                            'sizeLimit' => UploadLimit::format(UploadLimit::maxBytes()),
                            'maxUploadBytes' => UploadLimit::maxBytes()
                        ]);
                    }
                }
                
            } elseif ($fileSourceType === 'url') {
                // Mode URL
                $this->logger->debug('[IsoController:edit]::Switching to URL mode');

                // Propager la suppression de l'ancien fichier à TOUS les workers,
                // même si le fichier front a déjà été purgé.
                if ($oldFilename) {
                    $this->logger->debug('[IsoController:edit]::Deleting old file when switching to URL: ' . $oldFilename);
                    $this->referenceFileManager->registerDeletion('iso', $oldFilename);
                }

                // Mettre à jour l'entité
                $iso->setFilename(null);
                // L'URL est déjà mise à jour par le formulaire

            } elseif ($fileSourceType === 'filename') {
                // Mode filename only
                $this->logger->debug('[IsoController:edit]::Switching to filename only mode');
                $new_filename=$iso->getFilename();
                $this->logger->debug('[IsoController:edit]::Filename from form: ' . $new_filename);

                // Si le nom du fichier change, mettre à jour le catalogue et
                // propager le renommage à tous les workers (ACTION_RENAMEISO, ou
                // suppression + copie si le staging front a encore le fichier).
                if ($oldFilename && $new_filename && $oldFilename !== $new_filename) {
                    $this->logger->debug('[IsoController:edit]::Renaming ISO file from ' . $oldFilename . ' to ' . $new_filename);
                    $this->referenceFileManager->registerRename('iso', $oldFilename, $new_filename);
                }

                // Nettoyer l'URL
                $iso->setFilenameUrl(null);

                // Le filename est déjà défini par le formulaire via le mapping
                $this->logger->debug('[IsoController:edit]::Final filename: ' . $iso->getFilename());
            }

            $entityManager->persist($iso);
            $entityManager->flush();

            // Distribuer le nouvel ISO (upload) aux workers disponibles.
            if (null !== $filenameToDistribute) {
                $reference = $this->referenceFileManager->registerUploadedFile('iso', $filenameToDistribute);
                $this->referenceFileManager->dispatchInitialDistribution($reference);
            }

            $this->logger->info('[IsoController:edit]::ISO updated successfully');

            $this->addFlashMsgSuccess($request->getSession(), 'ISO modified with success');

            return $this->redirectToRoute('app_iso_index');
            
        } elseif ($form->isSubmitted()) {
            $this->logger->error('Form submitted but invalid during edit');
            $this->logger->debug('[IsoController:edit]::Form errors: ' . (string) $form->getErrors(true));

            $uploadedFileName = $form->get('uploaded_filename')->getData();
            if ($uploadedFileName && trim($uploadedFileName) !== '') {
                if ($this->deleteLocalTempFile($uploadedFileName)) {
                    $this->logger->debug('[IsoController:edit]::Deleted temporary file: ' . $uploadedFileName);
                }
            }

            foreach ($form->getErrors(true) as $error) {
                $this->logger->error('Form error: ' . $error->getMessage());
            }
        }

        $maxUploadSize = UploadLimit::maxBytes();

        return $this->render('iso/new.html.twig', [
            'iso' => $iso,
            'form' => $form,
            'sizeLimit' => UploadLimit::format($maxUploadSize),
            'maxUploadBytes' => UploadLimit::maxBytes()
        ]);
    }

    #[Route('/admin/isos/{id}/delete', name: 'app_iso_delete', methods: ['DELETE'])]
    public function delete(Request $request, Iso $iso, EntityManagerInterface $entityManager): Response
    {
        if ($this->isCsrfTokenValid('delete'.$iso->getId(), $request->request->get('_token'))) {
            // La suppression est propagée à tous les workers à partir du
            // filename en base, même si le fichier front a déjà été purgé
            // après distribution.
            if ($iso->getFilename()) {
                $this->referenceFileManager->registerDeletion('iso', $iso->getFilename());
                $this->logger->debug('[IsoController:delete]::Sent delete order for '.$iso->getFilename().' to all workers');
            }

            $entityManager->remove($iso);
            $entityManager->flush();
            
            $this->addFlashMsgSuccess($request->getSession(), 'Old ISO deleted successfully and send order to worker');

        }

        return $this->redirectToRoute('app_iso_index');
    }

    #[Route('/api/isos/upload', name: 'app_iso_upload', methods: ['POST'])]
    public function upload(Request $request, SluggerInterface $slugger): Response
    {
        $this->logger->info('Uploading ISO file requested by user '.$this->getUser()->getName());
        
        $file = $request->files->get('file');
        $maxUploadSize = UploadLimit::maxBytes();

        if (null === $file) {
            return $this->json(['error' => 'No file uploaded'], 400);
        }

        if (!$file->isValid()) {
            $errorCode = $file->getError();
            $this->logger->warning('[IsoController:upload]::PHP upload error, code='.$errorCode.' file='.$file->getClientOriginalName());

            if (\UPLOAD_ERR_INI_SIZE === $errorCode || \UPLOAD_ERR_FORM_SIZE === $errorCode) {
                return $this->json(['error' => 'File too large (server limit: '.UploadLimit::format($maxUploadSize).')'], 413);
            }

            $error = UploadLimit::describeUploadError($errorCode, $maxUploadSize);
            if (null !== $error) {
                return $this->json(['error' => $error], \UPLOAD_ERR_NO_FILE === $errorCode ? 400 : 500);
            }

            return $this->json(['error' => 'No file uploaded'], 400);
        }

        $this->logger->debug('[IsoController:upload]::The file to upload will be '.$file.' of size '.$file->getSize());

        if ($maxUploadSize > 0 && $file->getSize() > $maxUploadSize) {
            return $this->json(['error' => 'File too large (server limit: '.UploadLimit::format($maxUploadSize).')'], 413);
        }

        // SECURITY FIX (H6): strict extension whitelist. The file is stored
        // inside the webroot (public/uploads/iso); a PHP/PHAR upload would be
        // executable. Only real ISO/disk-image extensions are accepted.
        $allowedIsoExtensions = ['iso', 'img', 'qcow2', 'vmdk'];
        $guessedExtension = strtolower((string) $file->guessExtension());
        $clientExtension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        if (!in_array($guessedExtension, $allowedIsoExtensions, true)
            || !in_array($clientExtension, $allowedIsoExtensions, true)) {
            return $this->json([
                'error' => 'Unsupported file type. Only ISO, IMG, QCOW2 or VMDK files are allowed.',
            ], 400);
        }
        $newFilename = $slugger->slug($originalFilename) . '-' . uniqid() . '.' . $guessedExtension;

        try {
            $uploadDir = $this->getParameter('iso_directory');
            $this->logger->debug('[IsoController:upload]::Try to move '.$file.' file to '.$newFilename);
            $file->move($uploadDir, $newFilename);

            $newFile = $uploadDir . '/' . $newFilename;
            $fileSize = file_exists($newFile) ? filesize($newFile) : null;

            $this->logger->debug('[IsoController:upload]::Move '.$file.' file to '.$newFile.' done. It\'s size is '.$fileSize);

        } catch (FileException $e) {
            return $this->json(['error' => 'Upload failed'], 500);
        } catch (\Exception $e) {
            $this->logger->error('[IsoController:upload]::Error during file upload: ' . $e->getMessage());
            return $this->json(['error' => 'Upload failed due to an unexpected error'], 500);
        }

        return $this->json([
            'success' => true,
            'filename' => $newFilename,
            'originalName' => $file->getClientOriginalName(),
            'size' => $fileSize
        ]);
    }

    #[Route('/api/isos/delete-temp-file', name: 'app_iso_delete_temp_file', methods: ['POST','DELETE'])]
    public function deleteTempFile(Request $request): Response
    {
        $filename = $request->request->get('filename');
        $this->logger->info('Deleting temporary ISO file '.$filename.' by user '.$this->getUser()->getName().' requested');

        if (!$filename) {
            return $this->json(['error' => 'No filename provided'], 400);
        }

        if ($this->deleteLocalTempFile($filename)) {
            return $this->json(['success' => true]);
        } else {
            $this->logger->warning('Temporary ISO file '.$filename.' not found for deletion');
            return $this->json(['error' => 'File not found'], 404);
        }
    }

    private function deleteLocalTempFile(string $filename): bool
    {
        // SECURITY FIX (H5): only plain basenames (no slashes, no ..) may be
        // deleted, and the resolved path must stay inside the ISO temp dir.
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $filename) || $filename === '.' || $filename === '..') {
            return false;
        }

        $baseDir = realpath($this->getParameter('iso_directory'));
        if ($baseDir === false) {
            return false;
        }
        $filePath = $baseDir . '/' . $filename;
        $real = realpath($filePath);
        if ($real === false || !is_file($real) || 0 !== strncmp($real, $baseDir . DIRECTORY_SEPARATOR, strlen($baseDir) + 1)) {
            return false;
        }
        unlink($real);
        return true;
    }

    #[Route('/api/isos/validate-url', name: 'app_iso_validate_url', methods: ['POST'])]
    public function validateUrl(Request $request): Response
    {
        $this->logger->debug('[IsoController:validateUrl]::Validating ISO URL by user :'.$this->getUser()->getName());
        $url = $request->request->get('url');
        if (!$url) {
            return $this->json(['error' => 'No URL provided'], 400);
        }

        $validation = $this->validateIsoUrl($url);
        
        if ($validation['valid']) {
            return $this->json([
                'success' => true,
                'valid' => true,
                'fileSize' => $validation['fileSize'],
                'contentType' => $validation['contentType'],
                'fileName' => $validation['fileName']
            ]);
        } else {
            return $this->json([
                'success' => true,
                'valid' => false,
                'error' => $validation['error']
            ]);
        }
    }

    private function validateIsoUrl(string $url): array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return ['valid' => false, 'error' => 'Invalid URL format'];
        }

        if (!preg_match('/\.iso(\?|$|#)/i', $url)) {
            return ['valid' => false, 'error' => 'URL does not appear to be an ISO file'];
        }

        // SECURITY FIX (H7): refuse internal/loopback/metadata targets (SSRF).
        if (null !== ($error = $this->urlFetchPolicy->validateFetchableUrl($url))) {
            return ['valid' => false, 'error' => 'URL not allowed: ' . $error];
        }

        try {
            // Initialiser cURL
            $ch = curl_init();
            
            // Configuration de cURL pour une requête HEAD
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_NOBODY => true,              // Requête HEAD uniquement
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => true,
                // SECURITY FIX (H7): never follow redirects — a 3xx to an
                // internal host would bypass the host validation above.
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 30,               // Timeout de 30 secondes
                CURLOPT_SSL_VERIFYPEER => true,      // Vérifier les certificats SSL
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; ISO-Validator/1.0)',
            ]);

            // Exécuter la requête
            $response = curl_exec($ch);
            
            // Vérifier les erreurs cURL
            if ($response === false) {
                $error = curl_error($ch);
                curl_close($ch);
                $this->logger->error('ISO URL validation cURL error: ' . $error . ' for URL: ' . $url);
                return ['valid' => false, 'error' => 'Unable to reach the URL: ' . $error];
            }

            // Récupérer le code HTTP
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            
            if ($httpCode !== 200) {
                curl_close($ch);
                return ['valid' => false, 'error' => 'URL is not accessible (HTTP ' . $httpCode . ')'];
            }

            // Récupérer les informations
            $contentLength = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
            $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            
            curl_close($ch);

            // Valider la taille du fichier
            $fileSize = null;
            if ($contentLength > 0) {
                $fileSize = (int)$contentLength;
                
                // Vérifier si la taille est raisonnable pour un ISO (entre 1 MB et 10 GB)
                if ($fileSize < 1024 * 1024 || $fileSize > 10 * 1024 * 1024 * 1024) {
                    return ['valid' => false, 'error' => 'File size seems unusual for an ISO file'];
                }
            }

            // Valider le type de contenu
            if ($contentType) {
                $validMimeTypes = [
                    'application/x-iso9660-image',
                    'application/octet-stream',
                    'application/x-cd-image',
                    'application/x-raw-disk-image'
                ];
                
                $isValidMime = false;
                foreach ($validMimeTypes as $validType) {
                    if (strpos($contentType, $validType) !== false) {
                        $isValidMime = true;
                        break;
                    }
                }
                
                if (!$isValidMime) {
                    $this->logger->warning('ISO URL validation: Unexpected content type: ' . $contentType . ' for URL: ' . $url);
                }
            }

            // Extraire le nom du fichier depuis l'URL
            $fileName = basename(parse_url($url, PHP_URL_PATH));
            if (empty($fileName) || !preg_match('/\.iso$/i', $fileName)) {
                $fileName = 'downloaded.iso';
            }

            return [
                'valid' => true,
                'fileSize' => $fileSize,
                'contentType' => $contentType,
                'fileName' => $fileName
            ];

        } catch (\Exception $e) {
            $this->logger->error('ISO URL validation error: ' . $e->getMessage() . ' for URL: ' . $url);
            return ['valid' => false, 'error' => 'Network error or timeout'];
        }
    }

    #[Route('/api/directories/{id}/isos', name: 'api_directory_isos', methods: ['GET'])]
    public function getIsosInDirectory(
        int $id,
        DirectoryRepository $directoryRepo
    ): JsonResponse {
        $directory = $directoryRepo->find($id);
        
        if (!$directory) {
            return $this->json(['error' => 'Directory not found'], Response::HTTP_NOT_FOUND);
        }
        
        $isos = $directory->getIsos()->toArray();
        
        return $this->json($isos, Response::HTTP_OK, [], ['groups' => ['worker', 'sandbox']]);
    }

    #[Route('/api/isos/{id}/move', name: 'api_iso_move', methods: ['PUT'])]
    public function moveIsoToDirectory(
        int $id,
        Request $request,
        EntityManagerInterface $em,
        IsoRepository $isoRepo,
        DirectoryRepository $directoryRepo
    ): JsonResponse {
        $iso = $isoRepo->find($id);
        
        if (!$iso) {
            return $this->json(['error' => 'ISO not found'], Response::HTTP_NOT_FOUND);
        }
        
        $data = json_decode($request->getContent(), true);
        $directoryId = $data['directory_id'] ?? null;
        
        if ($directoryId) {
            $directory = $directoryRepo->find($directoryId);
            
            if (!$directory) {
                return $this->json(['error' => 'Directory not found'], Response::HTTP_NOT_FOUND);
            }
            
            $iso->setDirectory($directory);
        } else {
            $iso->setDirectory(null);
        }
        
        $em->flush();
        
        return $this->json([
            'message' => 'ISO moved successfully',
            'iso' => $iso,
            'fullPath' => $iso->getFullPath()
        ], Response::HTTP_OK, [], ['groups' => ['worker', 'sandbox']]);
    }
}