<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notifications (CAP-7) : fenetre d'alerte echeance, defaut par projet
 * (INT NOT NULL DEFAULT 48) et override par utilisateur (INT NULL, NULL =
 * suivre le projet). Tables notification / preference_notification deja en base.
 */
final class Version20261021140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notifications : notification_fenetre_heures sur projet (defaut 48) et utilisateur (NULL)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projet ADD notification_fenetre_heures INT NOT NULL DEFAULT 48');
        $this->addSql('ALTER TABLE utilisateur ADD notification_fenetre_heures INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateur DROP notification_fenetre_heures');
        $this->addSql('ALTER TABLE projet DROP notification_fenetre_heures');
    }
}
