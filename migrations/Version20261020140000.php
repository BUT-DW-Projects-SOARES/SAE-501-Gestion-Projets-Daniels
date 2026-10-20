<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * G8 (CAP-3) : le rôle est porté par l'invitation, choisi par le gestionnaire
 * à l'invitation (défaut "membre", idem membre_projet.role).
 */
final class Version20261020140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'G8 : ajout de la colonne role a invitation_projet';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invitation_projet ADD role VARCHAR(20) NOT NULL DEFAULT \'membre\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invitation_projet DROP role');
    }
}
