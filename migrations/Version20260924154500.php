<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Inscription — validation du compte par e-mail (spec-validation-compte).
 *
 * Ajout sur la table « utilisateur » :
 * - « valide » : compte validé par le lien de l'e-mail de validation. Défaut
 *   « validé » (1) : les comptes créés avant ce parcours (démo, seed,
 *   inscriptions de l'ancien flux) restent utilisables ; seules les nouvelles
 *   inscriptions sont créées non validées (SecurityController::register pose
 *   valide = 0) ;
 * - « token_validation » : token du lien /valider/{token} (32 octets
 *   aléatoires en hexadécimal, usage unique — vidé à la validation, remplacé
 *   à chaque renvoi) ;
 * - « date_validation » : date de validation du compte ;
 * - « date_validation_expiration » : fin du délai de validation
 *   (date_inscription + « validation_delai_jours » — table « parametre »,
 *   14 j par défaut), fixée à l'inscription et jamais prolongée par un
 *   renvoi ;
 * - « date_dernier_renvoi » : dernier renvoi de l'e-mail de validation
 *   (anti-spam « validation_renvoi_cooldown » — table « parametre », 60 s
 *   par défaut).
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
