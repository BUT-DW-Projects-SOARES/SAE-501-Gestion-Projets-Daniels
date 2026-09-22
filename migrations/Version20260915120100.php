<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Collaboration — SAE 501 (Gestion de projets collaboratifs).
 *
 * Tables créées : invitation_projet (US1.4/1.5), notification (US4.1/4.2).
 * Ces deux tables font partie du minimum du sujet (pas du bonus) mais
 * arrivent dans une 2e migration car elles ne sont pas nécessaires pour
 * démarrer le développement (users/projets/sprints/tâches/Kanban).
 */
final class Version20260915120100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Collaboration : invitation_projet, notification';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE invitation_projet (
            id INT AUTO_INCREMENT NOT NULL,
            id_projet INT NOT NULL,
            id_invite_par INT NOT NULL,
            email_invite VARCHAR(180) NOT NULL,
            token VARCHAR(64) NOT NULL,
            statut VARCHAR(20) NOT NULL DEFAULT \'en_attente\',
            date_creation DATETIME NOT NULL,
            date_expiration DATETIME NOT NULL,
            UNIQUE INDEX uniq_invitation_token (token),
            INDEX idx_invitation_projet (id_projet),
            INDEX idx_invitation_invite_par (id_invite_par),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE notification (
            id INT AUTO_INCREMENT NOT NULL,
            id_utilisateur INT NOT NULL,
            id_tache INT DEFAULT NULL,
            type VARCHAR(50) NOT NULL,
            contenu VARCHAR(255) NOT NULL,
            lien VARCHAR(255) DEFAULT NULL,
            lue TINYINT(1) NOT NULL DEFAULT 0,
            date_creation DATETIME NOT NULL,
            INDEX idx_notification_utilisateur (id_utilisateur),
            INDEX idx_notification_tache (id_tache),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE invitation_projet ADD CONSTRAINT fk_invitation_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE invitation_projet ADD CONSTRAINT fk_invitation_invite_par FOREIGN KEY (id_invite_par) REFERENCES utilisateur (id)');
        $this->addSql('ALTER TABLE notification ADD CONSTRAINT fk_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE notification ADD CONSTRAINT fk_notification_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notification DROP FOREIGN KEY fk_notification_utilisateur');
        $this->addSql('ALTER TABLE notification DROP FOREIGN KEY fk_notification_tache');
        $this->addSql('ALTER TABLE invitation_projet DROP FOREIGN KEY fk_invitation_projet');
        $this->addSql('ALTER TABLE invitation_projet DROP FOREIGN KEY fk_invitation_invite_par');

        $this->addSql('DROP TABLE notification');
        $this->addSql('DROP TABLE invitation_projet');
    }
}
