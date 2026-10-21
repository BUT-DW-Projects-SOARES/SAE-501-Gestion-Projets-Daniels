<?php

namespace App\Service\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

/**
 * Login API refusé : même message pour mot de passe faux, email inconnu et
 * compte bloqué (anti-enumeration de comptes, OWASP).
 */
final class ApiLoginFailureHandler implements AuthenticationFailureHandlerInterface
{
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return (new JsonResponse(
            ['erreur' => 'Identifiants invalides.'],
            Response::HTTP_UNAUTHORIZED,
        ))->setEncodingOptions(JSON_UNESCAPED_UNICODE);
    }
}
