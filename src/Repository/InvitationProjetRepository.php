<?php

namespace App\Repository;

use App\Entity\InvitationProjet;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<InvitationProjet>
 */
class InvitationProjetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InvitationProjet::class);
    }

    /**
     * Invitation par son jeton, ou null si inconnue.
     */
    public function findOneByToken(string $token): ?InvitationProjet
    {
        return $this->findOneBy(['token' => $token]);
    }

    /**
     * Invitations en attente d'un projet, les plus récentes d'abord
     * (liste en lecture seule de la modale membres).
     *
     * @return list<InvitationProjet>
     */
    public function findEnAttenteProjet(int $projetId): array
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.projet = :projetId')
            ->andWhere('i.statut = :statut')
            ->orderBy('i.dateCreation', \SortDirection::Descending)
            ->addOrderBy('i.id', \SortDirection::Descending)
            ->setParameter('projetId', $projetId)
            ->setParameter('statut', InvitationProjet::STATUT_EN_ATTENTE)
            ->getQuery()
            ->getResult();
    }

    /**
     * Invitation en attente d'un e-mail précis sur un projet (dédoublonnage).
     */
    public function findEnAttenteEmail(int $projetId, string $email): ?InvitationProjet
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.projet = :projetId')
            ->andWhere('i.emailInvite = :email')
            ->andWhere('i.statut = :statut')
            ->setParameter('projetId', $projetId)
            ->setParameter('email', $email)
            ->setParameter('statut', InvitationProjet::STATUT_EN_ATTENTE)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
