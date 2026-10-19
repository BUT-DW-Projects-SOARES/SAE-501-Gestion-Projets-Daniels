<?php

namespace App\Security;

use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Confinement des comptes non validés sur la page d'attente (tout accès y ramène) et
 * purge à l'accès des non validés expirés (secours de la commande planifiée).
 */
final class ConfinementListener
{
    /**
     * Routes non confinées; la déconnexion est libre car la reconnexion ramène à la page d'attente.
     */
    private const ROUTES_LIBRES = [
        'app_security_waiting_validation',
        'app_security_resend_validation',
        'app_security_validate',
        'app_security_logout',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $redirection = $this->redirectionConfinement(
            $event->getRequest(),
            (string) $event->getRequest()->attributes->get('_route'),
        );

        if (null !== $redirection) {
            $event->setResponse($redirection);
        }
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION)]
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // Seul le refus d'accès (firewall ou CSRF) est récupéré; les autres erreurs gardent leur traitement.
        $exception = $event->getThrowable();

        if (!$exception instanceof AccessDeniedException && !$exception instanceof AccessDeniedHttpException) {
            return;
        }

        $redirection = $this->redirectionConfinement(
            $event->getRequest(),
            (string) $event->getRequest()->attributes->get('_route'),
        );

        if (null !== $redirection) {
            $event->setResponse($redirection);
        }
    }

    /**
     * Effet de bord : purge physique du compte si le délai de validation est expiré.
     */
    private function redirectionConfinement(Request $request, string $route): ?RedirectResponse
    {
        $user = $this->security->getUser();

        if (!$user instanceof Utilisateur || $user->isValide()) {
            return null;
        }

        if (null !== $user->getDateValidationExpiration() && $user->getDateValidationExpiration() < new \DateTimeImmutable()) {
            $this->entityManager->remove($user);
            $this->entityManager->flush();

            // La session ne doit pas garder le token du compte supprimé (" _security_main " : clé du firewall " main ").
            $this->tokenStorage->setToken(null);
            $request->getSession()->remove('_security_main');
            $request->getSession()->getFlashBag()->add('warning', 'Le délai de validation a expiré : le compte a été supprimé. Inscrivez-vous à nouveau.');

            return new RedirectResponse($this->urlGenerator->generate('app_security_register'));
        }

        if (in_array($route, self::ROUTES_LIBRES, true)) {
            return null;
        }

        return new RedirectResponse($this->urlGenerator->generate('app_security_waiting_validation'));
    }
}
