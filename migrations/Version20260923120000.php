<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Comptes de démo (chef de projet, membre, admin), hash argon2id statique documenté dans le README;
 * INSERT IGNORE (un compte existant est ignoré) et addSql pour un dry-run / write-sql fidèles.
 */
final class Version20260923120000 extends AbstractMigration
{
    // Hash argon2id de "demo1234" (paramètres par défaut du hasher Symfony).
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
        foreach (self::ACCOUNTS as $account) {
            $this->addSql(sprintf(
                "INSERT IGNORE INTO utilisateur (email, mot_de_passe, nom, prenom, roles, date_inscription)
                 VALUES ('%s', '%s', '%s', '%s', '%s', NOW())",
                $account['email'],
                self::PASSWORD_HASH,
                $account['nom'],
                $account['prenom'],
                json_encode($account['roles'], JSON_THROW_ON_ERROR),
            ));
        }
    }

    public function down(Schema $schema): void
    {
        // Les FK RESTRICT bloquent la suppression si un compte a créé des données : vider celles-ci en amont.
        $this->addSql("DELETE FROM utilisateur WHERE email IN ('florian.seitz@sae501.fr', 'daniels.soares@sae501.fr', 'admin@sae501.fr')");
    }
}
