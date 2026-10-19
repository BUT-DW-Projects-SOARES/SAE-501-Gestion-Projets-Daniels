<?php

namespace App\Security;

use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refuse les nouveaux logins des comptes bloqués (double verrou : les FK RESTRICT
 * interdisent le DELETE) et supprime à la connexion les non validés expirés.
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

        // Purge de secours RGPD : le compte jamais utilisé n'a aucune donnée liée.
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
