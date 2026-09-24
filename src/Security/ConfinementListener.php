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
 * Confinement des comptes non validés sur la page d'attente
 * (spec-validation-compte) : « un compte non validé est confiné sur la page
 * d'attente — tout accès (y compris déconnexion/reconnexion) y ramène,
 * jamais l'app » (« accès quelconque en non validé → page d'attente »).
 *
 * En secours de la purge planifiée (« app:purge-comptes-non-valides »), le
 * contrôle à l'accès supprime aussi physiquement les comptes non validés
 * dont le délai de validation est expiré (« plus de renvoi possible, il faut
 * se réinscrire »).
 *
 * Deux points d'entrée :
 * - kernel.request, APRÈS le firewall (le compte est alors chargé depuis la
 *   session) : court-circuite la requête avant les contrôleurs ;
 * - kernel.exception : le firewall refuse (access_control) avant ce
 *   listener — un accès refusé (ex. /admin) d'un compte non validé ramène
 *   lui aussi à la page d'attente, pas sur une page 403. La règle
 *   « ^/admin → ROLE_ADMIN » reste inchangée : les comptes admin sont
 *   validés, la règle ne s'applique jamais à un compte confiné.
 */
final class ConfinementListener
{
    /**
     * Routes atteignables par un compte non validé : la page d'attente, son
     * renvoi d'e-mail, le lien de validation lui-même et la déconnexion (la
     * reconnexion ramène ensuite à la page d'attente). Toute autre route est
     * confinée.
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

        // Uniquement les accès refusés (access_control du firewall ou CSRF) :
        // les autres erreurs gardent leur traitement normal.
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
     * La redirection de confinement du compte non validé, null s'il n'y a
     * pas lieu d'en appliquer une (compte validé ou absent, route libre).
     * Effet de bord en cas de délai expiré : purge physique du compte.
     */
    private function redirectionConfinement(Request $request, string $route): ?RedirectResponse
    {
        $user = $this->security->getUser();

        if (!$user instanceof Utilisateur || $user->isValide()) {
            return null;
        }

        // Délai de validation expiré : purge de secours (après la commande
        // planifiée), suppression physique du compte jamais utilisé — puis
        // retour à l'inscription (« se réinscrire »).
        if (null !== $user->getDateValidationExpiration() && $user->getDateValidationExpiration() < new \DateTimeImmutable()) {
            $this->entityManager->remove($user);
            $this->entityManager->flush();

            // La session ne doit pas conserver le token du compte supprimé :
            // déconnexion immédiate (« _security_main » = clé de session du
            // firewall « main »), avant le message et la redirection.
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
