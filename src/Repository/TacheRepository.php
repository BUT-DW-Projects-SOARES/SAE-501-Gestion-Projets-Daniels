<?php

namespace App\Repository;

use App\Entity\Colonne;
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
     * Tâches d'un projet filtrées (recherche kanban et sprints): les critères
     * sont cumulés en ET, une valeur absente ou vide n'applique rien, les
     * jokers de LIKE sont cherchés littéralement, les tâches sans échéance
     * arrivent en fin de liste (puis par titre).
     *
     * @param array<string, mixed> $filtres Clés q, responsable, priorite,
     *     statut, colonne, sprint, echeanceDu, echeanceAu, enRetard; la
     *     valeur "sans" cherche responsable/sprint NULL.
     *
     * @return list<Tache>
     */
    public function findFiltreesProjet(int $projetId, array $filtres): array
    {
        $qb = $this->createQueryBuilder('t')
            ->join('t.colonne', 'c')
            ->leftJoin('t.sprint', 'sp')
            ->leftJoin('t.responsable', 'r')
            ->andWhere('c.projet = :projetId')
            ->setParameter('projetId', $projetId);

        if (isset($filtres['q']) && '' !== ($mots = trim((string) $filtres['q']))) {
            // Jokers échappés: "%" ou "_" soumis ne doivent pas ouvrir de joker.
            $motif = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $mots).'%';
            $qb->andWhere('(t.titre LIKE :q OR t.description LIKE :q)')
                ->setParameter('q', $motif);
        }

        if (isset($filtres['responsable'])) {
            if ('sans' === (string) $filtres['responsable']) {
                $qb->andWhere('r.id IS NULL');
            } elseif (is_numeric($filtres['responsable'])) {
                $qb->andWhere('r.id = :responsable')->setParameter('responsable', (int) $filtres['responsable']);
            }
        }

        if (isset($filtres['priorite']) && '' !== (string) $filtres['priorite']) {
            $qb->andWhere('t.priorite = :priorite')->setParameter('priorite', (string) $filtres['priorite']);
        }

        if (isset($filtres['statut']) && '' !== (string) $filtres['statut']) {
            $qb->andWhere('c.type = :statut')->setParameter('statut', (string) $filtres['statut']);
        }

        if (isset($filtres['colonne']) && is_numeric($filtres['colonne'])) {
            $qb->andWhere('c.id = :colonne')->setParameter('colonne', (int) $filtres['colonne']);
        }

        if (isset($filtres['sprint'])) {
            if ('sans' === (string) $filtres['sprint']) {
                $qb->andWhere('sp.id IS NULL');
            } elseif (is_numeric($filtres['sprint'])) {
                $qb->andWhere('sp.id = :sprint')->setParameter('sprint', (int) $filtres['sprint']);
            }
        }

        if (isset($filtres['echeanceDu']) && $filtres['echeanceDu'] instanceof \DateTimeImmutable) {
            $qb->andWhere('t.dateEcheance >= :echeanceDu')->setParameter('echeanceDu', $filtres['echeanceDu']);
        }

        if (isset($filtres['echeanceAu']) && $filtres['echeanceAu'] instanceof \DateTimeImmutable) {
            $qb->andWhere('t.dateEcheance <= :echeanceAu')->setParameter('echeanceAu', $filtres['echeanceAu']);
        }

        if (!empty($filtres['enRetard'])) {
            // Même sémantique que countEnRetardProjet: échéance dépassée et
            // colonne hors type fin.
            $qb->andWhere('t.dateEcheance IS NOT NULL')
                ->andWhere('t.dateEcheance < CURRENT_TIMESTAMP()')
                ->andWhere('c.type <> :typeFin')
                ->setParameter('typeFin', Colonne::TYPE_FIN);
        }

        // MySQL classe les NULL en tête en ASC: le CASE pousse les tâches
        // sans échéance en fin de liste.
        return $qb
            ->orderBy('CASE WHEN t.dateEcheance IS NULL THEN 1 ELSE 0 END', \SortDirection::Ascending)
            ->addOrderBy('t.dateEcheance', \SortDirection::Ascending)
            ->addOrderBy('t.titre', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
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

    /**
     * Balayage d'alertes echeance (commande app:notify-echeances) : toutes
     * les taches avec un responsable et une echeance, hors colonnes de type
     * fin ; le tri par echeance rapproche les alertes imminentes en premier.
     *
     * @return list<Tache>
     */
    public function findPourAlertesEcheance(): array
    {
        return $this->createQueryBuilder('t')
            ->join('t.colonne', 'c')
            ->andWhere('t.responsable IS NOT NULL')
            ->andWhere('t.dateEcheance IS NOT NULL')
            ->andWhere('c.type <> :typeFin')
            ->setParameter('typeFin', Colonne::TYPE_FIN)
            ->orderBy('t.dateEcheance', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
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
