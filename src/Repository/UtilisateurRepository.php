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

    /**
     * Chargement d'un utilisateur par son email (identifiant de connexion).
     */
    public function findOneByEmail(string $email): ?Utilisateur
    {
        return $this->findOneBy(['email' => $email]);
    }

    /**
     * Nombre d'utilisateurs par rôle applicatif, agrégé sur la colonne JSON
     * « roles » de la BDD — jamais via getRoles(), qui injecte le rôle
     * virtuel ROLE_USER pour tous les utilisateurs. Les rôles inconnus (hors
     * les trois rôles applicatifs) ne sont pas comptés ; un utilisateur
     * multi-rôles compte sur chaque rôle correspondant.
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

        // getScalarResult() rend la colonne JSON en chaîne brute (sans
        // conversion) : on la décode pour obtenir le tableau de rôles.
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
     * Tous les comptes, du plus récent au plus ancien (l'égalité est
     * tranchée par l'identifiant) — listing /admin/users, sans pagination
     * ni recherche (échelle SAE : dizaine de comptes). Les comptes
     * anonymisés restent listés (traçabilité).
     *
     * @return list<Utilisateur>
     */
    public function findAllTriee(): array
    {
        return $this->createQueryBuilder('u')
            ->orderBy('u.dateInscription', 'DESC')
            ->addOrderBy('u.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Les derniers inscrits, du plus récent au plus ancien (l'égalité est
     * tranchée par l'identifiant).
     *
     * @return list<Utilisateur>
     */
    public function findRecent(int $limit): array
    {
        return $this->createQueryBuilder('u')
            ->orderBy('u.dateInscription', 'DESC')
            ->addOrderBy('u.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
