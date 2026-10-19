<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Colonne "bloque" (le user_checker refuse les logins des comptes bloqués, double verrou avec l'anonymisation RGPD)
 * + token "mot de passe oublié" (1 h, usage unique, colonnes vidées après usage).
 */
final class Version20260924120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Admin : colonne bloque + token de réinitialisation du mot de passe sur utilisateur';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateur
            ADD COLUMN bloque TINYINT(1) NOT NULL DEFAULT 0,
            ADD COLUMN token_reinitialisation VARCHAR(64) DEFAULT NULL,
            ADD COLUMN date_reinitialisation_expiration DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateur
            DROP COLUMN bloque,
            DROP COLUMN token_reinitialisation,
            DROP COLUMN date_reinitialisation_expiration');
    }
}
