<?php

namespace App\Service\Admin;

use App\Entity\Projet;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Suppression en DQL DELETE dans l'ordre imposé par les FK commitées (les tâches d'abord,
 * RESTRICT sur tache.id_colonne), le reste part en CASCADE DB, jamais de remove() ORM.
 */
final class AdminProjectService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function archiver(Projet $projet): void
    {
        $projet->setArchive(true);
        $this->entityManager->flush();
    }

    public function dearchiver(Projet $projet): void
    {
        $projet->setArchive(false);
        $this->entityManager->flush();
    }

    /**
     * Les 3 instructions partagent une transaction : un échec rétrograde aussi la suppression des tâches.
     *
     * @return int Nombre de tâches supprimées avec le projet (pour le flash).
     */
    public function supprimer(Projet $projet): int
    {
        $id = $projet->getId();

        $tachesSupprimees = $this->entityManager->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($id): int {
            $tachesSupprimees = $entityManager
                ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = :projetId')
                ->setParameter('projetId', $id)
                ->getSingleScalarResult();

            $entityManager
                ->createQuery('DELETE FROM App\Entity\Tache t WHERE t.colonne IN (SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projetId)')
                ->setParameter('projetId', $id)
                ->execute();

            $entityManager
                ->createQuery('DELETE FROM App\Entity\Projet p WHERE p.id = :projetId')
                ->setParameter('projetId', $id)
                ->execute();

            return (int) $tachesSupprimees;
        });

        // Entités mortes : clear() pour ne plus servir de références détachées.
        $this->entityManager->clear();

        return $tachesSupprimees;
    }
}
