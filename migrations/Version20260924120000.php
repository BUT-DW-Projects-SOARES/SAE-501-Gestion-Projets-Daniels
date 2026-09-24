<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Administration — gestion des comptes utilisateurs (spec-admin-users).
 *
 * Ajout sur la table « utilisateur » :
 * - « bloque » : compte bloqué par un admin — le user_checker
 *   « App\Security\CompteChecker » refuse les nouveaux logins des comptes
 *   bloqués ; un compte anonymisé (suppression RGPD) est aussi bloqué,
 *   double verrou au login ;
 * - « token_reinitialisation » + « date_reinitialisation_expiration » :
 *   token « mot de passe oublié » (32 octets aléatoires en hexadécimal,
 *   expiration 1 h, usage unique — les deux colonnes sont vidées après
 *   l'usage du lien de réinitialisation).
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
