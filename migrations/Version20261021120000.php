<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * S3 (CAP-8) : historique de complétion, colonne tache.date_terminaison posée
 * quand la tâche entre dans une colonne de type fin (NULL quand elle en
 * sort), backfill des tâches déjà dans une colonne fin.
 */
final class Version20261021120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'S3 : ajout de la colonne date_terminaison a tache + backfill des taches en colonne fin';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tache ADD date_terminaison DATETIME DEFAULT NULL');
        $this->addSql("UPDATE tache t JOIN colonne c ON c.id = t.id_colonne SET t.date_terminaison = NOW() WHERE c.type = 'fin' AND t.date_terminaison IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tache DROP date_terminaison');
    }
}
