<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bonus — SAE 501 (Gestion de projets collaboratifs).
 *
 * Tables créées : etiquette, tache_etiquette, dependance_tache, commentaire,
 * piece_jointe, preference_notification, historique_activite.
 * Correspond aux fonctionnalités "pour aller plus loin" du sujet
 * (US2.7, US2.8/2.9 exclus car sans table dédiée, US4.4, US5.1, US5.2, US5.3).
 * À exécuter au fur et à mesure du développement de ces fonctionnalités (S3).
 *
 * commentaire porte sur le projet (id_projet) et, optionnellement, sur une
 * tâche de ce projet (id_tache) — sujet §« Collaboration enrichie » :
 * « Commentaires sur les tâches et projets ».
 */
final class Version20260915120200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bonus : etiquette, tache_etiquette, dependance_tache, commentaire (tache ou projet), piece_jointe, preference_notification, historique_activite';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE etiquette (
            id INT AUTO_INCREMENT NOT NULL,
            id_projet INT NOT NULL,
            nom VARCHAR(50) NOT NULL,
            couleur VARCHAR(7) NOT NULL,
            INDEX idx_etiquette_projet (id_projet),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE tache_etiquette (
            id_tache INT NOT NULL,
            id_etiquette INT NOT NULL,
            INDEX idx_tache_etiquette_tache (id_tache),
            INDEX idx_tache_etiquette_etiquette (id_etiquette),
            PRIMARY KEY(id_tache, id_etiquette)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE dependance_tache (
            id_tache INT NOT NULL,
            id_tache_dependance INT NOT NULL,
            INDEX idx_dependance_tache (id_tache),
            INDEX idx_dependance_tache_dependance (id_tache_dependance),
            PRIMARY KEY(id_tache, id_tache_dependance)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE commentaire (
            id INT AUTO_INCREMENT NOT NULL,
            id_projet INT NOT NULL,
            id_tache INT DEFAULT NULL,
            id_auteur INT NOT NULL,
            contenu LONGTEXT NOT NULL,
            date_creation DATETIME NOT NULL,
            INDEX idx_commentaire_projet (id_projet),
            INDEX idx_commentaire_tache (id_tache),
            INDEX idx_commentaire_auteur (id_auteur),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE piece_jointe (
            id INT AUTO_INCREMENT NOT NULL,
            id_tache INT NOT NULL,
            id_auteur INT NOT NULL,
            nom_fichier VARCHAR(255) NOT NULL,
            chemin VARCHAR(255) NOT NULL,
            type_mime VARCHAR(100) NOT NULL,
            taille INT NOT NULL,
            date_ajout DATETIME NOT NULL,
            INDEX idx_piece_jointe_tache (id_tache),
            INDEX idx_piece_jointe_auteur (id_auteur),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE preference_notification (
            id INT AUTO_INCREMENT NOT NULL,
            id_utilisateur INT NOT NULL,
            type_evenement VARCHAR(50) NOT NULL,
            canal VARCHAR(20) NOT NULL DEFAULT \'les_deux\',
            actif TINYINT(1) NOT NULL DEFAULT 1,
            INDEX idx_preference_notification_utilisateur (id_utilisateur),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE historique_activite (
            id INT AUTO_INCREMENT NOT NULL,
            id_projet INT NOT NULL,
            id_utilisateur INT NOT NULL,
            action VARCHAR(50) NOT NULL,
            details JSON DEFAULT NULL,
            date_creation DATETIME NOT NULL,
            INDEX idx_historique_projet (id_projet),
            INDEX idx_historique_utilisateur (id_utilisateur),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE tache_etiquette ADD CONSTRAINT fk_tache_etiquette_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tache_etiquette ADD CONSTRAINT fk_tache_etiquette_etiquette FOREIGN KEY (id_etiquette) REFERENCES etiquette (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE etiquette ADD CONSTRAINT fk_etiquette_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE dependance_tache ADD CONSTRAINT fk_dependance_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE dependance_tache ADD CONSTRAINT fk_dependance_tache_dependance FOREIGN KEY (id_tache_dependance) REFERENCES tache (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_auteur FOREIGN KEY (id_auteur) REFERENCES utilisateur (id)');
        $this->addSql('ALTER TABLE piece_jointe ADD CONSTRAINT fk_piece_jointe_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE piece_jointe ADD CONSTRAINT fk_piece_jointe_auteur FOREIGN KEY (id_auteur) REFERENCES utilisateur (id)');
        $this->addSql('ALTER TABLE preference_notification ADD CONSTRAINT fk_preference_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE historique_activite ADD CONSTRAINT fk_historique_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE historique_activite ADD CONSTRAINT fk_historique_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tache_etiquette DROP FOREIGN KEY fk_tache_etiquette_tache');
        $this->addSql('ALTER TABLE tache_etiquette DROP FOREIGN KEY fk_tache_etiquette_etiquette');
        $this->addSql('ALTER TABLE etiquette DROP FOREIGN KEY fk_etiquette_projet');
        $this->addSql('ALTER TABLE dependance_tache DROP FOREIGN KEY fk_dependance_tache');
        $this->addSql('ALTER TABLE dependance_tache DROP FOREIGN KEY fk_dependance_tache_dependance');
        $this->addSql('ALTER TABLE commentaire DROP FOREIGN KEY fk_commentaire_projet');
        $this->addSql('ALTER TABLE commentaire DROP FOREIGN KEY fk_commentaire_tache');
        $this->addSql('ALTER TABLE commentaire DROP FOREIGN KEY fk_commentaire_auteur');
        $this->addSql('ALTER TABLE piece_jointe DROP FOREIGN KEY fk_piece_jointe_tache');
        $this->addSql('ALTER TABLE piece_jointe DROP FOREIGN KEY fk_piece_jointe_auteur');
        $this->addSql('ALTER TABLE preference_notification DROP FOREIGN KEY fk_preference_notification_utilisateur');
        $this->addSql('ALTER TABLE historique_activite DROP FOREIGN KEY fk_historique_projet');
        $this->addSql('ALTER TABLE historique_activite DROP FOREIGN KEY fk_historique_utilisateur');

        $this->addSql('DROP TABLE tache_etiquette');
        $this->addSql('DROP TABLE dependance_tache');
        $this->addSql('DROP TABLE commentaire');
        $this->addSql('DROP TABLE piece_jointe');
        $this->addSql('DROP TABLE preference_notification');
        $this->addSql('DROP TABLE historique_activite');
        $this->addSql('DROP TABLE etiquette');
    }
}
