<?php

namespace App\Controller\Api;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Route de secours de /api/login : json_login intercepte la requête en
 * amont (succès 200 / refus 401), cette action ne court que si
 * l'interception est désactivée.
 */
final class LoginApiController extends ApiBaseController
{
    #[Route('/api/login', name: 'api_login', methods: ['POST'])]
    public function login(): Response
    {
        // Meme message de refus qu'un login echoue (anti-enumeration).
        return $this->jsonErreur('Identifiants invalides.', Response::HTTP_UNAUTHORIZED);
    }
}
