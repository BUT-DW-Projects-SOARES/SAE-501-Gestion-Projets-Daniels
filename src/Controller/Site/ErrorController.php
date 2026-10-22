<?php

namespace App\Controller\Site;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page d'erreur du site (404, 403, 500 et autres) : le framework appelle cette
 * action avec les attributs de la sous-requête d'exception.
 */
final class ErrorController extends AbstractController
{
    #[Route(
        '/{path}',
        name: 'app_not_found',
        requirements: ['path' => '(?!(?:admin|api|home)(?:/|$)).+'],
        priority: -1000,
    )]
    public function notFound(): never
    {
        throw new NotFoundHttpException();
    }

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
