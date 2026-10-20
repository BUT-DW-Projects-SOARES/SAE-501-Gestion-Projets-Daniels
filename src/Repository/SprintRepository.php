<?php

namespace App\Repository;

use App\Entity\Sprint;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Sprint>
 */
class SprintRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Sprint::class);
    }

    /**
     * Total sprints : même garde que les autres compteurs, le total est la
     * somme de À faire + En cours + Terminés + En retard.
     */
    public function countTotal(): int
    {
        return $this->countSprints('s.id IS NOT NULL');
    }

    /**
     * Sprints à faire : début dans le futur.
     */
    public function countAFaire(): int
    {
        return $this->countSprints('s.dateDebut > CURRENT_DATE()');
    }

    /**
     * Sprints en cours : la période couvre aujourd'hui, bornes inclusives.
     */
    public function countEnCours(): int
    {
        return $this->countSprints('s.dateDebut <= CURRENT_DATE() AND s.dateFin >= CURRENT_DATE()');
    }

    /**
     * Sprints en retard : fin passée, au moins une tâche hors des colonnes
     * de type fin. Exclusif de countFinis, qui ne compte que le complément.
     */
    public function countEnRetard(string $typeFin): int
    {
        return (int) $this->getEntityManager()
            ->createQuery(
                'SELECT COUNT(s.id) FROM App\Entity\Sprint s '.
                'WHERE s.dateFin < CURRENT_DATE() AND s.dateDebut <= s.dateFin '.
                'AND EXISTS (SELECT t.id FROM App\Entity\Tache t JOIN t.colonne c '.
                'WHERE t.sprint = s AND c.type <> :typeFin)'
            )
            ->setParameter('typeFin', $typeFin)
            ->getSingleScalarResult();
    }

    /**
     * Sprints terminés : fin passée, aucune tâche hors des colonnes de type
     * fin (un sprint sans tâche est terminé).
     */
    public function countFinis(string $typeFin): int
    {
        return (int) $this->getEntityManager()
            ->createQuery(
                'SELECT COUNT(s.id) FROM App\Entity\Sprint s '.
                'WHERE s.dateFin < CURRENT_DATE() AND s.dateDebut <= s.dateFin '.
                'AND NOT EXISTS (SELECT t.id FROM App\Entity\Tache t JOIN t.colonne c '.
                'WHERE t.sprint = s AND c.type <> :typeFin)'
            )
            ->setParameter('typeFin', $typeFin)
            ->getSingleScalarResult();
    }

    /**
     * Sprints d'un projet, position du board croissante (drag-and-drop),
     * chacun avec le compteur de ses tâches par type de colonne: "fait"
     * (type fin), "en cours" (type encours), "à faire" (le reste).
     *
     * @return list<array{ 'sprint': Sprint, 'terminees': int, 'enCours': int, 'aFaire': int }>
     */
    public function findProjet(int $projetId, string $typeTerminees, string $typeEnCours): array
    {
        $sprints = $this->createQueryBuilder('s')
            ->andWhere('s.projet = :projetId')
            ->orderBy('s.ordre', \SortDirection::Ascending)
            ->addOrderBy('s.id', \SortDirection::Ascending)
            ->setParameter('projetId', $projetId)
            ->getQuery()
            ->getResult();

        // Une seule requête de comptage. Agrégation côté PHP: DQL n'autorise
        // pas de SELECT ni de GROUP BY sur une association de l'entité racine.
        // Le JOIN interne sur t.sprint exclut les tâches sans sprint.
        $lignes = $this->getEntityManager()
            ->createQuery(
                'SELECT s.id AS sprint, c.type AS type FROM App\Entity\Tache t '.
                'JOIN t.sprint s JOIN t.colonne c WHERE c.projet = :projetId'
            )
            ->setParameter('projetId', $projetId)
            ->getScalarResult();

        $parSprintType = [];
        $totaux = [];
        foreach ($lignes as $ligne) {
            $parSprintType[$ligne['sprint']][$ligne['type']] = ($parSprintType[$ligne['sprint']][$ligne['type']] ?? 0) + 1;
            $totaux[$ligne['sprint']] = ($totaux[$ligne['sprint']] ?? 0) + 1;
        }

        $resultat = [];
        foreach ($sprints as $sprint) {
            $id = $sprint->getId();
            $terminees = $parSprintType[$id][$typeTerminees] ?? 0;
            $enCours = $parSprintType[$id][$typeEnCours] ?? 0;

            $resultat[] = [
                'sprint' => $sprint,
                'terminees' => $terminees,
                'enCours' => $enCours,
                'aFaire' => ($totaux[$id] ?? 0) - $terminees - $enCours,
            ];
        }

        return $resultat;
    }

    /**
     * Garde commune : sans contrainte CHECK, un sprint peut avoir
     * date_debut > date_fin, il n'entre alors dans aucun compteur.
     */
    private function countSprints(string $condition): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(s.id) FROM App\Entity\Sprint s WHERE s.dateDebut <= s.dateFin AND '.$condition)
            ->getSingleScalarResult();
    }
}
