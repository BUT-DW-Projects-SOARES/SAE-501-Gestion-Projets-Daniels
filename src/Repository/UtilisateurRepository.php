<?php

namespace App\Repository;

use App\Entity\Utilisateur;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Utilisateur>
 */
class UtilisateurRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Utilisateur::class);
    }

    public function findOneByEmail(string $email): ?Utilisateur
    {
        return $this->findOneBy(['email' => $email]);
    }

    /**
     * Comptage par rôle sur la colonne JSON brute, jamais via getRoles() (qui
     * injecte le rôle virtuel ROLE_USER).
     *
     * @return array<string, int> clés : les trois rôles applicatifs
     */
    public function countByRoles(): array
    {
        $compteurs = [
            Utilisateur::ROLE_MEMBRE => 0,
            Utilisateur::ROLE_CHEF_PROJET => 0,
            Utilisateur::ROLE_ADMIN => 0,
        ];

        // getScalarResult() rend la colonne JSON en chaîne brute : on la décode.
        $lignes = $this->createQueryBuilder('u')
            ->select('u.roles')
            ->getQuery()
            ->getScalarResult();

        foreach ($lignes as $ligne) {
            $rolesLigne = $ligne['roles'];
            if (is_string($rolesLigne)) {
                $rolesLigne = json_decode($rolesLigne, true);
            }

            if (!is_array($rolesLigne)) {
                continue;
            }

            foreach ($rolesLigne as $role) {
                if (isset($compteurs[$role])) {
                    ++$compteurs[$role];
                }
            }
        }

        return $compteurs;
    }

    /**
     * Tous les comptes, plus récent d'abord; les anonymisés restent listés (traçabilité).
     *
     * @return list<Utilisateur>
     */
    public function findAllTriee(): array
    {
        return $this->createQueryBuilder('u')
            ->orderBy('u.dateInscription', \SortDirection::Descending)
            ->addOrderBy('u.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Utilisateur>
     */
    public function findRecent(int $limit): array
    {
        return $this->createQueryBuilder('u')
            ->orderBy('u.dateInscription', \SortDirection::Descending)
            ->addOrderBy('u.id', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
