<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * RGPD (sujet §4c, AGENTS.md) : toutes les FK vers « utilisateur »
 * restrictives.
 *
 * Les migrations du socle/collaboration/bonus avaient commité 4 FK vers
 * « utilisateur » non restrictives, contraires à la politique du dépôt
 * (un compte référencé n'est jamais supprimé physiquement — la
 * « suppression » d'un compte est une anonymisation côté application,
 * seuls les comptes non validés expirés sont purgés — d'où l'interdiction
 * de « ON DELETE SET NULL » et des CASCADE) :
 * - membre_projet.id_utilisateur : ON DELETE CASCADE ;
 * - tache.id_responsable : ON DELETE SET NULL ;
 * - notification.id_utilisateur : ON DELETE CASCADE (table sans entité,
 *   hors schema_filter) ;
 * - preference_notification.id_utilisateur : ON DELETE CASCADE (table sans
 *   entité, hors schema_filter).
 *
 * Drop + re-add des 4 contraintes sans clause ON DELETE (comportement
 * RESTRICT — même forme que les FK createur existantes), sans mutation de
 * données. Les FK createur déjà restrictives (projet.id_createur,
 * tache.id_createur, invitation_projet.id_invite_par,
 * commentaire.id_auteur, piece_jointe.id_auteur,
 * historique_activite.id_utilisateur) ne bougent pas.
 */
final class Version20261019120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'RGPD : les 4 FK vers utilisateur en RESTRICT (membre_projet, tache.responsable, notification, preference_notification)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE membre_projet DROP FOREIGN KEY fk_membre_projet_utilisateur');
        $this->addSql('ALTER TABLE membre_projet ADD CONSTRAINT fk_membre_projet_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id)');
        $this->addSql('ALTER TABLE tache DROP FOREIGN KEY fk_tache_responsable');
        $this->addSql('ALTER TABLE tache ADD CONSTRAINT fk_tache_responsable FOREIGN KEY (id_responsable) REFERENCES utilisateur (id)');
        $this->addSql('ALTER TABLE notification DROP FOREIGN KEY fk_notification_utilisateur');
        $this->addSql('ALTER TABLE notification ADD CONSTRAINT fk_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id)');
        $this->addSql('ALTER TABLE preference_notification DROP FOREIGN KEY fk_preference_notification_utilisateur');
        $this->addSql('ALTER TABLE preference_notification ADD CONSTRAINT fk_preference_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id)');
    }

    public function down(Schema $schema): void
    {
        // Clauses d'origine : CASCADE ×3, SET NULL ×1.
        $this->addSql('ALTER TABLE preference_notification DROP FOREIGN KEY fk_preference_notification_utilisateur');
        $this->addSql('ALTER TABLE preference_notification ADD CONSTRAINT fk_preference_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE notification DROP FOREIGN KEY fk_notification_utilisateur');
        $this->addSql('ALTER TABLE notification ADD CONSTRAINT fk_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tache DROP FOREIGN KEY fk_tache_responsable');
        $this->addSql('ALTER TABLE tache ADD CONSTRAINT fk_tache_responsable FOREIGN KEY (id_responsable) REFERENCES utilisateur (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE membre_projet DROP FOREIGN KEY fk_membre_projet_utilisateur');
        $this->addSql('ALTER TABLE membre_projet ADD CONSTRAINT fk_membre_projet_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id) ON DELETE CASCADE');
    }
}
