<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Comptes de démonstration — SAE 501 (Gestion de projets collaboratifs).
 *
 * Insère les trois comptes de démo (chef de projet, membre, admin) du
 * parcours n°1 du CDC. Le mot de passe commun est documenté dans le README ;
 * son hash argon2id est statique (généré une seule fois, compatible avec le
 * hasher « auto » de `config/packages/security.yaml`).
 *
 * Chaque insertion est conditionnée par l'absence de l'adresse e-mail : la
 * commande `app:seed-users` peut avoir déjà créé ces comptes (base de
 * développement notamment), et l'index unique sur `email` bloquerait un
 * INSERT simple. La commande reste utile pour mettre à jour mot de passe et
 * rôles existants.
 */
final class Version20260923120000 extends AbstractMigration
{
    // Hash argon2id de « demo1234 » (time_cost 4, memory_cost 65536, threads 1 —
    // défauts du hasher Symfony en environnement de production/développement).
    private const PASSWORD_HASH = '$argon2id$v=19$m=65536,t=4,p=1$M0pSc3BpcEV6ejcvZ0oxZg$BuaYDx0cmXedRgTuxFpCowuIgWTD82Oq2u+GCjOaHxQ';

    /**
     * Les comptes de démo (mêmes valeurs que la commande `app:seed-users`).
     */
    private const ACCOUNTS = [
        ['email' => 'florian.seitz@sae501.fr', 'prenom' => 'Florian', 'nom' => 'SEITZ', 'roles' => ['ROLE_CHEF_PROJET']],
        ['email' => 'daniels.soares@sae501.fr', 'prenom' => 'Daniels', 'nom' => 'SOARES', 'roles' => ['ROLE_MEMBRE']],
        ['email' => 'admin@sae501.fr', 'prenom' => 'Admin', 'nom' => 'Groupe 1', 'roles' => ['ROLE_ADMIN']],
    ];

    public function getDescription(): string
    {
        return 'Comptes de démonstration : chef de projet, membre, admin (parcours n°1 du CDC)';
    }

    public function up(Schema $schema): void
    {
        $connection = $this->connection;

        foreach (self::ACCOUNTS as $account) {
            // fetchOne() renvoie false (pas null) quand aucune ligne n'est trouvée :
            // on n'insère que si le compte n'existe pas encore.
            $exists = $connection->fetchOne(
                'SELECT 1 FROM utilisateur WHERE email = ?',
                [$account['email']],
            );

            // Compte déjà présent (commande `app:seed-users` exécutée en amont) :
            // rien à faire, l'index unique sur email ne sera pas violé.
            if (false !== $exists) {
                continue;
            }

            $connection->executeStatement(
                'INSERT INTO utilisateur (email, mot_de_passe, nom, prenom, roles, date_inscription)
                 VALUES (?, ?, ?, ?, ?, NOW())',
                [
                    $account['email'],
                    self::PASSWORD_HASH,
                    $account['nom'],
                    $account['prenom'],
                    json_encode($account['roles'], JSON_THROW_ON_ERROR),
                ],
            );
        }
    }

    public function down(Schema $schema): void
    {
        // Les FK RESTRICT vers `projet` / `tache` / `invitation_projet` bloquent
        // la suppression si un compte a créé des données : vider celles-ci en
        // amont dans ce cas. Les autres utilisateurs (inscriptions) sont
        // conservés.
        $this->addSql("DELETE FROM utilisateur WHERE email IN ('florian.seitz@sae501.fr', 'daniels.soares@sae501.fr', 'admin@sae501.fr')");
    }
}
