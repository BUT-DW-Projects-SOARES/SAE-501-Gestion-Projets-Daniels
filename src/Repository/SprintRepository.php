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
     * Nombre de sprints en cours : date_debut <= aujourd'hui <= date_fin
     * (bornes inclusives), comparaison côté base (horloge de la base).
     */
    public function countEnCours(): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->where('s.dateDebut <= CURRENT_DATE()')
            ->andWhere('s.dateFin >= CURRENT_DATE()')
            ->andWhere('s.dateDebut <= s.dateFin')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Nombre de sprints planifiés : date_debut strictement après aujourd'hui.
     */
    public function countPlanifies(): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->where('s.dateDebut > CURRENT_DATE()')
            ->andWhere('s.dateDebut <= s.dateFin')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
