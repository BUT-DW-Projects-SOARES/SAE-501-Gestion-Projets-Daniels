<?php

namespace App\Security;

use App\Entity\Utilisateur;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refus des nouveaux logins des comptes bloqués (blocage par un admin ou
 * compte anonymisé — double verrou, la suppression RGPD ne pouvant pas
 * supprimer la ligne à cause des FK createur RESTRICT,
 * projet.id_createur / tache.id_createur).
 *
 * Limite documentée : une session déjà ouverte persiste jusqu'à la
 * déconnexion — seuls les nouveaux logins sont refusés.
 */
final class CompteChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof Utilisateur && $user->isBloque()) {
            $exception = new CustomUserMessageAccountStatusException('Le compte est bloqué.');
            $exception->setUser($user);

            throw $exception;
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
    }
}
