<?php

namespace App\Controller\Site;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Page d'erreur du site (404, 403, 500...) : le framework appelle cette
 * action avec les attributs de la sous-requête d'exception.
 */
final class ErrorController extends AbstractController
{
    public function __invoke(\Throwable $exception): Response
    {
        $status = $exception instanceof HttpExceptionInterface
            ? $exception->getStatusCode()
            : Response::HTTP_INTERNAL_SERVER_ERROR;
        $response = $this->render('error/erreur.html.twig', [
            'statut' => $status,
        ]);
        $response->setStatusCode($status);
        if ($exception instanceof HttpExceptionInterface) {
            $response->headers->add($exception->getHeaders());
        }

        return $response;
    }
}
