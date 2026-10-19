<?php

namespace App\Repository;

use App\Entity\Colonne;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Colonne>
 */
class ColonneRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Colonne::class);
    }

    /**
     * Colonnes d'un projet, dans l'ordre du kanban.
     *
     * @return list<Colonne>
     */
    public function findProjet(int $projetId): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.projet = :projetId')
            ->orderBy('c.ordre', \SortDirection::Ascending)
            ->addOrderBy('c.id', \SortDirection::Ascending)
            ->setParameter('projetId', $projetId)
            ->getQuery()
            ->getResult();
    }
}
