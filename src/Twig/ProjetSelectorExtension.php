<?php

namespace App\Twig;

use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Sélecteur de projet de la sidebar : projets actifs du compte connecté
 * (tous les projets actifs pour l'admin global).
 */
final class ProjetSelectorExtension extends AbstractExtension
{
    public function __construct(
        private readonly ProjetRepository $projetRepository,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('projets_actifs', [$this, 'projetsActifs']),
        ];
    }

    /**
     * @return list<\App\Entity\Projet>
     */
    public function projetsActifs(): array
    {
        $token = $this->tokenStorage->getToken();
        $user = null !== $token ? $token->getUser() : null;

        if (!$user instanceof Utilisateur) {
            return [];
        }

        if (in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true)) {
            return $this->projetRepository->findBy(['archive' => false], ['id' => 'ASC']);
        }

        return $this->projetRepository->findUtilisateur($user->getId(), false);
    }
}
