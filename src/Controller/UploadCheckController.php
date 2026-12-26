<?php

namespace App\Controller;

use App\Service\UploadConfigChecker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Contrôle de la configuration d'upload, vu du SAPI qui traite les uploads
 * (le CLI lit son propre ini, qui peut différer — cet endpoint est la vérité
 * de terrain).
 *
 * Accessible sans authentification depuis la machine même (voir la règle
 * `access_control` `^/api` en `PUBLIC_ACCESS` limitée aux IPs locales) et
 * par tout utilisateur authentifié depuis ailleurs : les informations
 * renvoyées (limites, espaces disque) ne sont pas sensibles.
 *
 * Utilisé par `app:uploads:check` et le moniteur périodique (route-monitor)
 * pour détecter une régression de configuration PHP/Apache avant qu'elle ne
 * casse les uploads de gros fichiers.
 */
class UploadCheckController extends AbstractController
{
    #[Route('/api/uploads/check', name: 'app_uploads_check', methods: ['GET'])]
    public function check(UploadConfigChecker $checker): JsonResponse
    {
        return new JsonResponse($checker->check());
    }
}
