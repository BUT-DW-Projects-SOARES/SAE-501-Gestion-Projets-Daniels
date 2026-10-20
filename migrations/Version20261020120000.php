<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Rôle global "ROLE_CHEF_PROJET" supprime (le chef est un rôle par projet,
 * membre_projet.role). On l'enlève du JSON de roles; un compte sans aucun
 * rôle redevient ROLE_MEMBRE. En PHP : MariaDB 10.4 sans fonctions JSON.
 */
final class Version20261020120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Suppression du role global ROLE_CHEF_PROJET dans utilisateur.roles (vide redevient ROLE_MEMBRE)";
    }

    public function up(Schema $schema): void
    {
        $lignes = $this->connection->fetchAllAssociative(
            "SELECT id, roles FROM utilisateur WHERE roles LIKE '%ROLE_CHEF_PROJET%'"
        );

        foreach ($lignes as $ligne) {
            $roles = json_decode((string) $ligne['roles'], true);

            if (!\is_array($roles)) {
                continue;
            }

            // On retire le role, on dedoublonne, on repasse en ROLE_MEMBRE si vide.
            $roles = array_values(array_unique(array_filter(
                $roles,
                static fn (string $role): bool => 'ROLE_CHEF_PROJET' !== $role
            )));

            if ([] === $roles) {
                $roles = ['ROLE_MEMBRE'];
            }

            $this->connection->executeStatement(
                'UPDATE utilisateur SET roles = :roles WHERE id = :id',
                ['roles' => json_encode($roles, JSON_THROW_ON_ERROR), 'id' => $ligne['id']],
            );
        }
    }

    public function down(Schema $schema): void
    {
        // Les roles d origine ne sont pas reconstituables, rien a rejouer.
    }
}
