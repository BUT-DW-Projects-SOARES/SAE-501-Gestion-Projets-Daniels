<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Kanban : icône optionnelle des colonnes, nom Bootstrap Icons (ex "bi-pencil"),
 * null = repli sur l'icône par défaut de l'en-tête (mapping par nom de colonne).
 */
final class Version20261019140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'colonne : colonne icone VARCHAR(50) NULL (nom Bootstrap Icons, picker dans la modale kanban)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE colonne ADD icone VARCHAR(50) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE colonne DROP icone');
    }
}
