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
     * Sprints en cours : la période couvre aujourd'hui (bornes inclusives).
     *
     * La comparaison s'effectue côté base (CURRENT_DATE) : l'horloge de la
     * base est la référence temporelle unique.
     */
    public function countEnCours(): int
    {
        return $this->countSprints('s.dateDebut <= CURRENT_DATE() AND s.dateFin >= CURRENT_DATE()');
    }

    /**
     * Sprints planifiés : début encore à venir.
     */
    public function countPlanifies(): int
    {
        return $this->countSprints('s.dateDebut > CURRENT_DATE()');
    }

    /**
     * Sprints terminés : fin déjà passée.
     */
    public function countFinis(): int
    {
        return $this->countSprints('s.dateFin < CURRENT_DATE()');
    }

    /**
     * Garde commune aux trois compteurs : le schéma ne pose pas de contrainte
     * CHECK, un sprint peut avoir date_debut > date_fin — il n'entre dans
     * aucun compteur.
     */
    private function countSprints(string $condition): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(s.id) FROM App\Entity\Sprint s WHERE s.dateDebut <= s.dateFin AND '.$condition)
            ->getSingleScalarResult();
    }
}
