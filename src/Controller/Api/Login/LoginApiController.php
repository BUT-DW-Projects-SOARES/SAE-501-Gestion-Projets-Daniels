<?php

namespace App\Controller\Api\Login;

use App\Controller\Api\ApiBaseController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Route de secours de /api/login: ne court que si l'intercepteur json_login est désactivé.
 */
final class LoginApiController extends ApiBaseController
{
    #[Route('/api/login', name: 'api_login', methods: ['POST'])]
    public function login(): Response
    {
        // Même message de refus qu'un login échoué (anti-énumération).
        return $this->jsonErreur('Identifiants invalides.', Response::HTTP_UNAUTHORIZED);
    }
}
