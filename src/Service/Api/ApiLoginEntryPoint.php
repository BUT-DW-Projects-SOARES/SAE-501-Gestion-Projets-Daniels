<?php

namespace App\Service\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Entry point de refus de session : JSON 401 sur /api, redirection vers
 * /connexion pour le reste (comportement web inchangé).
 */
final class ApiLoginEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (str_starts_with($request->getPathInfo(), '/api')) {
            return (new JsonResponse(
                ['erreur' => 'Non authentifié. Connectez-vous via POST /api/login.'],
                Response::HTTP_UNAUTHORIZED,
            ))->setEncodingOptions(JSON_UNESCAPED_UNICODE);
        }

        // generate() garde le base path de l'app (ex: sous-dossier Plesk),
        // impossible avec un chemin en dur.
        return new RedirectResponse($this->urlGenerator->generate('app_security_login'), Response::HTTP_FOUND);
    }
}
