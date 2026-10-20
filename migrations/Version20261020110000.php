<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sprints : ordre de position sur le board (drag-and-drop), SMALLINT par
 * projet. Backfill sur l'ordre d'affichage actuel (date_debut croissante,
 * puis id), rang calculé par projet.
 */
final class Version20261020110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "sprint : colonne ordre SMALLINT NOT NULL + backfill sur l'ordre d'affichage actuel (date_debut, id)";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sprint ADD ordre SMALLINT NOT NULL');
        $this->addSql('UPDATE sprint s JOIN (SELECT id, ROW_NUMBER() OVER (PARTITION BY id_projet ORDER BY date_debut ASC, id ASC) AS rang FROM sprint) r ON r.id = s.id SET s.ordre = r.rang');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sprint DROP ordre');
    }
}
