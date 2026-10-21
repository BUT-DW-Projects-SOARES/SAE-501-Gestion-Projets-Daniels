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
     * Tâches des colonnes d'un projet d'un type donné (compteurs par statut
     * du dashboard: le type de colonne est la source de vérité).
     */
    public function countParColonneProjet(int $projetId, string $type): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = :projetId AND c.type = :type')
            ->setParameter('projetId', $projetId)
            ->setParameter('type', $type)
            ->getSingleScalarResult();
    }

    /**
     * Dates de création et de complétion des tâches d'un projet, une seule
     * requête (le burndown calcule les séries par jour dans le contrôleur).
     *
     * @return list<array{dateCreation: string, dateTerminaison: string|null}>
     */
    public function findBurndownProjet(int $projetId): array
    {
        return $this->createQueryBuilder('t')
            ->join('t.colonne', 'c')
            ->select('t.dateCreation')
            ->addSelect('t.dateTerminaison')
            ->andWhere('c.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getQuery()
            ->getScalarResult();
    }

    /**
     * Plus vieille date de création d'un projet (départ de la fenêtre du
     * burndown quand le projet n'a pas de dateDebut), null sans tâche.
     */
    public function findMinDateCreationProjet(int $projetId): ?\DateTimeImmutable
    {
        // SELECT MIN sur un datetime est non fiable en DQL, d'où le tri + limite 1.
        $lignes = $this->createQueryBuilder('t')
            ->join('t.colonne', 'c')
            ->select('t.dateCreation')
            ->andWhere('c.projet = :projetId')
            ->orderBy('t.dateCreation', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->setParameter('projetId', $projetId)
            ->getQuery()
            ->getScalarResult();

        return [] === $lignes ? null : new \DateTimeImmutable((string) $lignes[0]['dateCreation']);
    }

    public function countEnRetardProjet(int $projetId, string $typeFin): int
    {
        return (int) $this->getEntityManager()
            ->createQuery(
                'SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c '.
                'WHERE c.projet = :projetId AND t.dateEcheance IS NOT NULL AND t.dateEcheance < CURRENT_TIMESTAMP() AND c.type <> :typeFin'
            )
            ->setParameter('projetId', $projetId)
            ->setParameter('typeFin', $typeFin)
            ->getSingleScalarResult();
    }

    /**
     * Toutes les tâches en retard d'un projet (mêmes règles que
     * countEnRetardProjet), les plus en retard d'abord, sans plafonnement.
     *
     * @return list<array<string, mixed>>
     */
    public function findEnRetardProjet(int $projetId, string $typeFin): array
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
            ->andWhere('c.type <> :typeFin')
            ->orderBy('t.dateEcheance', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->setParameter('projetId', $projetId)
            ->setParameter('typeFin', $typeFin)
            ->getQuery()
            ->getScalarResult();
    }

    public function countTotal(): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t')
            ->getSingleScalarResult();
    }

    public function countParColonne(string $type): int
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.type = :type')
            ->setParameter('type', $type)
            ->getSingleScalarResult();
    }

    /**
     * Tâches en retard : échéance dépassée et hors colonne de type fin.
     * Sans échéance (NULL), jamais en retard.
     */
    public function countEnRetard(string $typeFin): int
    {
        return (int) $this->getEntityManager()
            ->createQuery(
                'SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c '.
                'WHERE t.dateEcheance IS NOT NULL AND t.dateEcheance < CURRENT_TIMESTAMP() AND c.type <> :typeFin'
            )
            ->setParameter('typeFin', $typeFin)
            ->getSingleScalarResult();
    }

    /**
     * Top des tâches en retard, les plus en retard d'abord; responsable en
     * jointure gauche (il peut être NULL, jamais supprimé : anonymisation RGPD).
     *
     * @return list<array<string, mixed>>
     */
    public function findTopEnRetard(string $typeFin, int $limit = 5): array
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
            ->andWhere('c.type <> :typeFin')
            ->orderBy('t.dateEcheance', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->setParameter('typeFin', $typeFin);

        return $qb->getQuery()->getScalarResult();
    }
}
