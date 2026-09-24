<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Administration — configuration de l'application (spec-admin-config).
 *
 * Table clé/valeur « parametre » : un réglage par ligne (« cle » UNIQUE /
 * « valeur ») — expéditeur des e-mails, longueur minimale du mot de passe,
 * rôle par défaut des inscriptions, nom de la plateforme. La valeur
 * effective d'un réglage = la valeur en base si elle existe, sinon le
 * défaut d'env/config (service « App\Service\AdminConfigService ») : une
 * seule couche de surcharge, l'écriture va en base, jamais dans les .env.
 */
final class Version20260924150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Admin : table parametre (clé/valeur) pour la configuration de l\'application';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE parametre (
            id INT AUTO_INCREMENT NOT NULL,
            cle VARCHAR(64) NOT NULL,
            valeur VARCHAR(512) NOT NULL,
            UNIQUE INDEX uniq_parametre_cle (cle),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE parametre');
    }
}
