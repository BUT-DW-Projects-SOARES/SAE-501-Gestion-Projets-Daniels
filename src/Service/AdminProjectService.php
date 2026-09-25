<?php

namespace App\Service;

use App\Entity\Projet;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Actions d'administration des projets (/admin/projects) — archivage,
 * déarchivage, suppression (cascade complète, option B).
 *
 * La suppression est en DQL DELETE, pas en remove() ORM : c'est le schéma
 * commité qui fait le nettoyage (les contraintes ON DELETE CASCADE), un
 * remove() seul les contournerait. Le seul bloqueur d'un DELETE projet
 * direct est « tache.id_colonne → colonne » (RESTRICT) : les tâches du
 * projet partent donc d'abord (leur sous-arborescence CASCADE DB :
 * notifications, commentaires, pièces jointes, étiquettes, dépendances),
 * puis le projet (colonnes, sprints, membres, invitations, étiquettes,
 * historique, commentaires projet en CASCADE DB).
 */
final class AdminProjectService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Archive un projet : il n'est plus compté comme actif
     * (compteur « Actifs » du tableau de bord /admin).
     */
    public function archiver(Projet $projet): void
    {
        $projet->setArchive(true);
        $this->entityManager->flush();
    }

    /**
     * Déarchive un projet : il est re-compté comme actif.
     */
    public function dearchiver(Projet $projet): void
    {
        $projet->setArchive(false);
        $this->entityManager->flush();
    }

    /**
     * Supprime physiquement le projet dans l'ordre imposé par les FK
     * commitées : d'abord ses tâches (leur sous-arborescence part en
     * CASCADE DB), puis le projet (ses sprints, colonnes, membres,
     * invitations, étiquettes, historique d'activité et commentaires
     * partent en CASCADE DB). Aucune erreur FK possible.
     *
     * Les 3 instructions tournent dans la même transaction : un échec de
     * la suppression du projet rétrograde aussi celle de ses tâches
     * (aucun projet n'est laissé écorché, sans ses tâches).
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

        // Les entités en mémoire (projet, tâches, colonnes…) sont mortes :
        // vider l'EntityManager pour ne plus servir de références détachées.
        $this->entityManager->clear();

        return $tachesSupprimees;
    }
}
