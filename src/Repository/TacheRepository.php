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
     * Tâches d'un projet (via les colonnes), colonnes et tâches ordonnées.
     *
     * @return list<Tache>
     */
    public function findProjet(int $projetId): array
    {
        return $this->createQueryBuilder('t')
            ->join('t.colonne', 'c')
            ->andWhere('c.projet = :projetId')
            ->orderBy('c.ordre', \SortDirection::Ascending)
            ->addOrderBy('c.id', \SortDirection::Ascending)
            ->addOrderBy('t.ordre', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->setParameter('projetId', $projetId)
            ->getQuery()
            ->getResult();
    }

    /**
     * Tâches d'une colonne nommée d'un projet (compteurs par statut du
     * dashboard: le nom de colonne est la source de vérité).
     */
    public function countParColonneProjet(int $projetId, string $colonne): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = :projetId AND c.nom = :colonne')
            ->setParameter('projetId', $projetId)
            ->setParameter('colonne', $colonne)
            ->getSingleScalarResult();
    }

    public function countEnRetardProjet(int $projetId, string $colonneTerminees): int
    {
        return (int) $this->getEntityManager()
            ->createQuery(
                'SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c '.
                'WHERE c.projet = :projetId AND t.dateEcheance IS NOT NULL AND t.dateEcheance < CURRENT_TIMESTAMP() AND c.nom <> :colonneTerminees'
            )
            ->setParameter('projetId', $projetId)
            ->setParameter('colonneTerminees', $colonneTerminees)
            ->getSingleScalarResult();
    }

    /**
     * Toutes les tâches en retard d'un projet (mêmes règles que
     * countEnRetardProjet), les plus en retard d'abord, sans plafonnement.
     *
     * @return list<array<string, mixed>>
     */
    public function findEnRetardProjet(int $projetId, string $colonneTerminees): array
    {
        return $this->createQueryBuilder('t')
            ->join('t.colonne', 'c')
            ->leftJoin('t.responsable', 'r')
            ->select('t.id')
            ->addSelect('t.titre')
            ->addSelect('r.prenom AS responsablePrenom')
            ->addSelect('r.nom AS responsableNom')
            ->addSelect('t.dateEcheance')
            ->andWhere('c.projet = :projetId')
            ->andWhere('t.dateEcheance IS NOT NULL')
            ->andWhere('t.dateEcheance < CURRENT_TIMESTAMP()')
            ->andWhere('c.nom <> :colonneTerminees')
            ->orderBy('t.dateEcheance', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->setParameter('projetId', $projetId)
            ->setParameter('colonneTerminees', $colonneTerminees)
            ->getQuery()
            ->getScalarResult();
    }

    public function countTotal(): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t')
            ->getSingleScalarResult();
    }

    public function countParColonne(string $colonne): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.nom = :colonne')
            ->setParameter('colonne', $colonne)
            ->getSingleScalarResult();
    }

    /**
     * Tâches en retard : échéance dépassée et hors colonne "Terminés".
     * Sans échéance (NULL), jamais en retard.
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
     * Top des tâches en retard, les plus en retard d'abord; responsable en
     * jointure gauche (il peut être NULL, jamais supprimé : anonymisation RGPD).
     *
     * @return list<array<string, mixed>>
     */
    public function findTopEnRetard(string $colonneTerminees, int $limit = 5): array
    {
        // addSelect() pour cumuler (select() remplace); le chemin c.projet.nom
        // est interdit en DQL, d'où la jointure sur le projet.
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
            ->orderBy('t.dateEcheance', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->setParameter('colonneTerminees', $colonneTerminees);

        return $qb->getQuery()->getScalarResult();
    }
}
