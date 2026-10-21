<?php

namespace App\Twig;

use App\Entity\Utilisateur;
use App\Repository\NotificationRepository;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Compteur de non-lus de la topbar (badge de la cloche), utilisable depuis
 * layout.html.twig sans variable ajoutée par contrôleur (pattern des fonctions
 * de plateforme) : une requête COUNT par page, pas de cache.
 */
final class NotificationBadgeExtension extends AbstractExtension
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly NotificationRepository $notificationRepository,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('notification_badge', [$this, 'compteurNonLues']),
        ];
    }

    public function compteurNonLues(): int
    {
        $utilisateur = $this->tokenStorage->getToken()?->getUser();

        return $utilisateur instanceof Utilisateur ? $this->notificationRepository->countNonLues($utilisateur->getId()) : 0;
    }
}
