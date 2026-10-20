<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Kanban : type de colonne (afaire / encours / fin / libre, defaut libre) ;
 * les compteurs passent du nom de colonne au type. Backfill par nom exact
 * des 3 colonnes par defaut ("À faire", "En cours", "Terminés"), le reste
 * reste libre.
 */
final class Version20261020100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'colonne : colonne type VARCHAR(20) NOT NULL defaut libre + backfill par nom (afaire / encours / fin)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE colonne ADD type VARCHAR(20) NOT NULL DEFAULT \'libre\'');
        $this->addSql("UPDATE colonne SET type = 'afaire' WHERE nom = 'À faire'");
        $this->addSql("UPDATE colonne SET type = 'encours' WHERE nom = 'En cours'");
        $this->addSql("UPDATE colonne SET type = 'fin' WHERE nom = 'Terminés'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE colonne DROP type');
    }
}
