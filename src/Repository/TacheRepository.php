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
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t')
            ->getSingleScalarResult();
    }

    /**
     * Nombre de tâches terminées (tâches de la colonne « Terminés »).
     */
    public function countTerminees(string $colonneTerminees): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.nom = :colonneTerminees')
            ->setParameter('colonneTerminees', $colonneTerminees)
            ->getSingleScalarResult();
    }

    /**
     * Nombre de tâches en retard : échéance dépassée (référence temporelle :
     * l'horloge de la base, côté SQL) et colonne autre que « Terminés ».
     * Une tâche sans échéance (NULL) n'est jamais en retard.
     */
    public function countEnRetard(string $colonneTerminees): int
    {
        return (int) $this->getEntityManager()
            ->createQuery(
                'SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c '.
                'WHERE t.dateEcheance IS NOT NULL AND t.dateEcheance < CURRENT_TIMESTAMP() AND c.nom <> :colonneTerminees'
            )
            ->setParameter('colonneTerminees', $colonneTerminees)
            ->getSingleScalarResult();
    }

    /**
     * Top des tâches en retard : les plus en retard d'abord (échéance la
     * plus ancienne, égalité tranchée par l'identifiant), projet et
     * responsable inclus (le responsable peut être NULL : tâche jamais
     * assignée — la « suppression » d'un compte est une anonymisation qui
     * conserve la ligne, jamais un DELETE — jointure gauche).
     *
     * @return list<array<string, mixed>>
     */
    public function findTopEnRetard(string $colonneTerminees, int $limit = 5): array
    {
        // select() remplace, addSelect() ajoute : sans addSelect, seule la
        // dernière expression serait retenue dans le SELECT. Le chemin
        // multi-niveaux c.projet.nom est interdit dans le SELECT DQL : on
        // joint le projet de la colonne pour sélectionner son nom.
        $qb = $this->createQueryBuilder('t')
            ->join('t.colonne', 'c')
            ->join('c.projet', 'pr')
            ->leftJoin('t.responsable', 'r')
            ->select('t.titre')
            ->addSelect('pr.nom AS projetNom')
            ->addSelect('r.prenom AS responsablePrenom')
            ->addSelect('r.nom AS responsableNom')
            ->addSelect('t.dateEcheance')
            ->andWhere('t.dateEcheance IS NOT NULL')
            ->andWhere('t.dateEcheance < CURRENT_TIMESTAMP()')
            ->andWhere('c.nom <> :colonneTerminees')
            ->orderBy('t.dateEcheance', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('colonneTerminees', $colonneTerminees);

        return $qb->getQuery()->getScalarResult();
    }
}
