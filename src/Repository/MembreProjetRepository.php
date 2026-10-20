<?php

namespace App\Repository;

use App\Entity\MembreProjet;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MembreProjet>
 */
class MembreProjetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MembreProjet::class);
    }

    /**
     * Membres d'un projet (rôles inclus), triés par nom.
     *
     * @return list<MembreProjet>
     */
    public function findProjet(int $projetId): array
    {
        // Chemin multi-niveau interdit en ORDER BY DQL : jointure explicite.
        return $this->createQueryBuilder('m')
            ->join('m.utilisateur', 'u')
            ->andWhere('m.projet = :projetId')
            ->orderBy('u.nom', \SortDirection::Ascending)
            ->addOrderBy('u.prenom', \SortDirection::Ascending)
            ->setParameter('projetId', $projetId)
            ->getQuery()
            ->getResult();
    }

    /**
     * Ligne membre d'un projet pour un compte précis, ou null si absent.
     */
    public function findMembre(int $projetId, int $utilisateurId): ?MembreProjet
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.projet = :projetId')
            ->andWhere('m.utilisateur = :utilisateurId')
            ->setParameter('projetId', $projetId)
            ->setParameter('utilisateurId', $utilisateurId)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
