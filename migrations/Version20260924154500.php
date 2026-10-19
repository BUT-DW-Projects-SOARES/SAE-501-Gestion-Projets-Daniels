<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Inscription: validation du compte par e-mail. Ajout sur "utilisateur":
 * valide (défaut 1, seules les nouvelles inscriptions sont non validées),
 * token d'usage unique, date de validation, expiration (jamais prolongée),
 * dernier renvoi (anti-spam).
 */
final class Version20260924154500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Inscription : colonnes de validation du compte par e-mail sur utilisateur';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateur
            ADD COLUMN valide TINYINT(1) NOT NULL DEFAULT 1,
            ADD COLUMN date_validation DATETIME DEFAULT NULL,
            ADD COLUMN token_validation VARCHAR(64) DEFAULT NULL,
            ADD COLUMN date_validation_expiration DATETIME DEFAULT NULL,
            ADD COLUMN date_dernier_renvoi DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateur
            DROP COLUMN valide,
            DROP COLUMN date_validation,
            DROP COLUMN token_validation,
            DROP COLUMN date_validation_expiration,
            DROP COLUMN date_dernier_renvoi');
    }
}
