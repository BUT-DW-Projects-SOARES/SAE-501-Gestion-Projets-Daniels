<?php

namespace App\Repository;

use App\Entity\PreferenceNotification;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PreferenceNotification>
 */
class PreferenceNotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PreferenceNotification::class);
    }

    /**
     * Lignes de preference d'un utilisateur (une par type d'evenement,
     * couple unique au niveau application, pas de contrainte en base).
     *
     * @return list<PreferenceNotification>
     */
    public function findUtilisateur(int $utilisateurId): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.utilisateur = :utilisateurId')
            ->setParameter('utilisateurId', $utilisateurId)
            ->orderBy('p.typeEvenement', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function findOneUtilisateurType(int $utilisateurId, string $typeEvenement): ?PreferenceNotification
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.utilisateur = :utilisateurId')
            ->andWhere('p.typeEvenement = :typeEvenement')
            ->setParameter('utilisateurId', $utilisateurId)
            ->setParameter('typeEvenement', $typeEvenement)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
