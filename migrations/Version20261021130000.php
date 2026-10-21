<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Fusion de la priorité "normale" (doublon de "moyenne") dans "moyenne",
 * défaut de la colonne passe à "moyenne".
 */
final class Version20261021130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fusion de la priorité normale dans moyenne + défaut de priorité à moyenne';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE tache SET priorite = 'moyenne' WHERE priorite = 'normale'");
        $this->addSql("ALTER TABLE tache ALTER priorite SET DEFAULT 'moyenne'");
    }

    public function down(Schema $schema): void
    {
        // Le retour en "normale" est impossible: les lignes fusionnées ne
        // sont plus distinguables, seules les lignes "moyenne" seraient
        // reconverties.
        $this->addSql("ALTER TABLE tache ALTER priorite SET DEFAULT 'normale'");
    }
}
