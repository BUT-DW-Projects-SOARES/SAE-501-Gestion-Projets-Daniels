<?php

namespace App\Repository;

use App\Entity\Tache;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Tache>
 */
class TacheRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Tache::class);
    }

    /**
     * Nombre total de tâches.
     */
    public function countTotal(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Nombre de tâches terminées : tâches dans la colonne au libellé donné.
     */
    public function countTerminees(string $colonneTerminee): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->innerJoin('t.idColonne', 'c')
            ->where('c.nom = :colonneTerminee')
            ->setParameter('colonneTerminee', $colonneTerminee)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Nombre de tâches en retard : échéance strictement avant l'instant
     * courant de la base (horloge de la base) ET tâche hors de la colonne
     * donnée (colonne « terminée »). Une tâche sans échéance (NULL)
     * n'est jamais en retard (la comparaison NULL est exclue).
     */
    public function countEnRetard(string $colonneTerminee): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->innerJoin('t.idColonne', 'c')
            ->where('t.dateEcheance < CURRENT_TIMESTAMP()')
            ->andWhere('c.nom <> :colonneTerminee')
            ->setParameter('colonneTerminee', $colonneTerminee)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Top des tâches en retard (même définition que countEnRetard) :
     * tri par échéance croissante, égalité par id, au maximum $limit tâches.
     *
     * @return list<Tache>
     */
    public function findTopEnRetard(string $colonneTerminee, int $limit = 5): array
    {
        return $this->createQueryBuilder('t')
            ->select('t')
            ->innerJoin('t.idColonne', 'c')
            ->where('t.dateEcheance < CURRENT_TIMESTAMP()')
            ->andWhere('c.nom <> :colonneTerminee')
            ->orderBy('t.dateEcheance', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('colonneTerminee', $colonneTerminee)
            ->getQuery()
            ->getResult();
    }
}
