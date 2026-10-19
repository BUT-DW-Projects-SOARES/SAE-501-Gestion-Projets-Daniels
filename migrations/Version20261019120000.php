<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * RGPD : drop + re-add des 4 FK vers "utilisateur" sans clause ON DELETE (RESTRICT, compte jamais supprimé
 * physiquement, anonymisation côté application); sans mutation de données, les FK createur ne bougent pas.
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
