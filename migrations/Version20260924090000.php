<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bonus — SAE 501 (Gestion de projets collaboratifs).
 *
 * Contrainte CHECK du schéma validé manquante dans Version20260915120200 :
 * une tâche ne peut pas dépendre d'elle-même (id_tache <>
 * id_tache_dependance). En l'absence d'entité « dependance_tache », la
 * règle est portée par la BDD (MariaDB ≥ 10.2.1 applique les CHECK).
 */
final class Version20260924090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bonus : contrainte CHECK anti-dépendance de tâche sur elle-même (dependance_tache)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dependance_tache ADD CONSTRAINT chk_dependance_tache CHECK (id_tache <> id_tache_dependance)');
    }

    public function down(Schema $schema): void
    {
        // Syntaxe MariaDB : DROP CONSTRAINT (la syntaxe MySQL DROP CHECK
        // échoue sur MariaDB, vérifié sur 10.4.32).
        $this->addSql('ALTER TABLE dependance_tache DROP CONSTRAINT chk_dependance_tache');
    }
}
