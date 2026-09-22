<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Socle de la base de données — SAE 501 (Gestion de projets collaboratifs).
 *
 * Tables créées : utilisateur, projet, membre_projet, sprint, colonne, tache.
 * Les tables d'extension (étiquette, commentaire, pièce jointe, notification,
 * historique, dépendance entre tâches) seront ajoutées dans une migration
 * ultérieure, au fur et à mesure du développement des fonctionnalités bonus.
 */
final class Version20260915120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Socle : utilisateur, projet, membre_projet, sprint, colonne, tache';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE utilisateur (
            id INT AUTO_INCREMENT NOT NULL,
            email VARCHAR(180) NOT NULL,
            mot_de_passe VARCHAR(255) NOT NULL,
            nom VARCHAR(100) NOT NULL,
            prenom VARCHAR(100) NOT NULL,
            roles JSON NOT NULL,
            date_inscription DATETIME NOT NULL,
            UNIQUE INDEX uniq_utilisateur_email (email),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE projet (
            id INT AUTO_INCREMENT NOT NULL,
            id_createur INT NOT NULL,
            nom VARCHAR(150) NOT NULL,
            description LONGTEXT DEFAULT NULL,
            couleur VARCHAR(7) DEFAULT NULL,
            archive TINYINT(1) NOT NULL DEFAULT 0,
            date_creation DATETIME NOT NULL,
            date_debut DATE DEFAULT NULL,
            date_fin_prevue DATE DEFAULT NULL,
            INDEX idx_projet_createur (id_createur),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE membre_projet (
            id_utilisateur INT NOT NULL,
            id_projet INT NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT \'membre\' COMMENT \'chef_projet ou membre (US1.2)\',
            date_ajout DATETIME NOT NULL,
            INDEX idx_membre_projet_projet (id_projet),
            INDEX idx_membre_projet_utilisateur (id_utilisateur),
            PRIMARY KEY(id_utilisateur, id_projet)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE sprint (
            id INT AUTO_INCREMENT NOT NULL,
            id_projet INT NOT NULL,
            nom VARCHAR(150) NOT NULL,
            objectif LONGTEXT DEFAULT NULL,
            statut VARCHAR(20) NOT NULL DEFAULT \'planifie\',
            date_debut DATE NOT NULL,
            date_fin DATE NOT NULL,
            INDEX idx_sprint_projet (id_projet),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE colonne (
            id INT AUTO_INCREMENT NOT NULL,
            id_projet INT NOT NULL,
            nom VARCHAR(100) NOT NULL,
            ordre SMALLINT NOT NULL,
            couleur VARCHAR(7) DEFAULT NULL,
            INDEX idx_colonne_projet (id_projet),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE tache (
            id INT AUTO_INCREMENT NOT NULL,
            id_sprint INT DEFAULT NULL,
            id_colonne INT NOT NULL,
            id_responsable INT DEFAULT NULL,
            id_createur INT NOT NULL,
            titre VARCHAR(200) NOT NULL,
            description LONGTEXT DEFAULT NULL,
            priorite VARCHAR(20) NOT NULL DEFAULT \'normale\',
            ordre INT NOT NULL DEFAULT 0,
            date_creation DATETIME NOT NULL,
            date_echeance DATETIME DEFAULT NULL,
            INDEX idx_tache_sprint (id_sprint),
            INDEX idx_tache_colonne (id_colonne),
            INDEX idx_tache_responsable (id_responsable),
            INDEX idx_tache_createur (id_createur),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE projet ADD CONSTRAINT fk_projet_createur FOREIGN KEY (id_createur) REFERENCES utilisateur (id)');
        $this->addSql('ALTER TABLE membre_projet ADD CONSTRAINT fk_membre_projet_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE membre_projet ADD CONSTRAINT fk_membre_projet_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sprint ADD CONSTRAINT fk_sprint_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE colonne ADD CONSTRAINT fk_colonne_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tache ADD CONSTRAINT fk_tache_sprint FOREIGN KEY (id_sprint) REFERENCES sprint (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE tache ADD CONSTRAINT fk_tache_colonne FOREIGN KEY (id_colonne) REFERENCES colonne (id)');
        $this->addSql('ALTER TABLE tache ADD CONSTRAINT fk_tache_responsable FOREIGN KEY (id_responsable) REFERENCES utilisateur (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE tache ADD CONSTRAINT fk_tache_createur FOREIGN KEY (id_createur) REFERENCES utilisateur (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tache DROP FOREIGN KEY fk_tache_sprint');
        $this->addSql('ALTER TABLE tache DROP FOREIGN KEY fk_tache_colonne');
        $this->addSql('ALTER TABLE tache DROP FOREIGN KEY fk_tache_responsable');
        $this->addSql('ALTER TABLE tache DROP FOREIGN KEY fk_tache_createur');
        $this->addSql('ALTER TABLE colonne DROP FOREIGN KEY fk_colonne_projet');
        $this->addSql('ALTER TABLE sprint DROP FOREIGN KEY fk_sprint_projet');
        $this->addSql('ALTER TABLE membre_projet DROP FOREIGN KEY fk_membre_projet_utilisateur');
        $this->addSql('ALTER TABLE membre_projet DROP FOREIGN KEY fk_membre_projet_projet');
        $this->addSql('ALTER TABLE projet DROP FOREIGN KEY fk_projet_createur');

        $this->addSql('DROP TABLE tache');
        $this->addSql('DROP TABLE colonne');
        $this->addSql('DROP TABLE sprint');
        $this->addSql('DROP TABLE membre_projet');
        $this->addSql('DROP TABLE projet');
        $this->addSql('DROP TABLE utilisateur');
    }
}
