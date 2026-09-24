<?php

namespace App\Security;

use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refus des nouveaux logins des comptes bloqués (blocage par un admin ou
 * compte anonymisé — double verrou, la suppression RGPD ne pouvant pas
 * supprimer la ligne à cause des FK createur RESTRICT,
 * projet.id_createur / tache.id_createur).
 *
 * Contrôle à l'accès des comptes non validés (spec-validation-compte) : un
 * compte non validé dont le délai de validation est expiré est supprimé
 * physiquement à la tentative de connexion (secours de la purge planifiée
 * « app:purge-comptes-non-valides ») — « plus de renvoi possible, il faut se
 * réinscrire ». Un compte non validé mais encore dans les temps reste
 * connectable : il est confiné sur la page d'attente
 * (« App\Security\ConfinementListener »).
 *
 * Limite documentée : une session déjà ouverte d'un compte bloqué persiste
 * jusqu'à la déconnexion — seuls les nouveaux logins sont refusés.
 */
final class CompteChecker implements UserCheckerInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof Utilisateur) {
            return;
        }

        if ($user->isBloque()) {
            $exception = new CustomUserMessageAccountStatusException('Le compte est bloqué.');
            $exception->setUser($user);

            throw $exception;
        }

        // Compte non validé expiré : purge de secours (le compte jamais
        // utilisé n'a aucune donnée liée — suppression physique RGPD des
        // inscriptions non confirmées).
        if (!$user->isValide() && null !== $user->getDateValidationExpiration() && $user->getDateValidationExpiration() < new \DateTimeImmutable()) {
            $this->entityManager->remove($user);
            $this->entityManager->flush();

            $exception = new CustomUserMessageAccountStatusException("Ce compte n'a pas été validé dans le délai et a été supprimé. Inscrivez-vous à nouveau.");
            $exception->setUser($user);

            throw $exception;
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
    }
}
