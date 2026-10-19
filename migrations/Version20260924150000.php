<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Table clé/valeur "parametre" : valeur effective = valeur en base si elle existe, sinon défaut d'env/config;
 * une seule couche de surcharge, l'écriture va en base, jamais dans les .env.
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
