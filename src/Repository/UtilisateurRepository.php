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
     * Nombre d'utilisateurs par rôle connu, agrégé sur la colonne JSON
     * « roles » (jamais via getRoles(), qui ajoute le rôle virtuel
     * ROLE_USER à chaque utilisateur).
     *
     * @param list<string> $roles rôles à comptabiliser
     *
     * @return array<string, int> chaque rôle donné en paramètre => nombre d'utilisateurs qui l'ont
     */
    public function countByRoles(array $roles): array
    {
        $rows = $this->createQueryBuilder('u')
            ->select('u.roles')
            ->getQuery()
            ->getScalarResult();

        $counts = array_fill_keys($roles, 0);

        foreach ($rows as $row) {
            // ORM 3 : getScalarResult() renvoie la valeur brute (chaîne
            // JSON) de la colonne « roles », d'où le décodage explicite.
            $utilizedRoles = json_decode((string) $row['roles'], true);

            if (! is_array($utilizedRoles)) {
                continue;
            }

            foreach ($utilizedRoles as $role) {
                if (is_string($role) && isset($counts[$role])) {
                    ++$counts[$role];
                }
            }
        }

        return $counts;
    }

    /**
     * Les utilisateurs inscrits le plus récemment
     * (date_inscription DESC, égalité par id DESC).
     *
     * @return list<Utilisateur>
     */
    public function findRecent(int $limit = 5): array
    {
        return $this->createQueryBuilder('u')
            ->select('u')
            ->orderBy('u.dateInscription', 'DESC')
            ->addOrderBy('u.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
