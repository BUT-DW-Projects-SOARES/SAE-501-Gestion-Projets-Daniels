-- ============================================================================
-- Schéma SAE 501 — Gestion de projets collaboratifs (16 tables)
--
-- Copie SQL des migrations de migrations/ :
--   Version20260915120000 (socle)        : utilisateur, projet, membre_projet,
--                                          sprint, colonne, tache
--   Version20260915120100 (collaboration): invitation_projet, notification
--   Version20260915120200 (bonus)        : etiquette, tache_etiquette,
--                                          dependance_tache, commentaire,
--                                          piece_jointe, preference_notification,
--                                          historique_activite
--   Version20260923120000 (données)      : comptes de démo (INSERT, non repris ici)
--   Version20260924090000 (bonus)        : CHECK anti-auto-dépendance
--                                          (dependance_tache)
--   Version20260924120000 (admin)        : utilisateur.bloque + token de
--                                          réinitialisation du mot de passe
--   Version20260924150000 (admin)        : parametre (clé/valeur)
--   Version20260924154500 (inscription)  : utilisateur — validation du compte
--                                          par e-mail
--   Version20261019120000 (RGPD)         : les 4 FK vers utilisateur en
--                                          RESTRICT (membre_projet,
--                                          tache.responsable, notification,
--                                          preference_notification)
--
-- 16 tables, 26 clés étrangères, 1 contrainte CHECK (vérifié sur MariaDB 10.11).
--
-- Source de vérité = les migrations : en production, c'est
-- `doctrine:migrations:migrate` (exécuté par deploy.sh lors du déploiement
-- CI/CD) qui crée le schéma.
-- Ce fichier sert à la revue du groupe et à la vérification manuelle
-- (phpMyAdmin). Ne pas l'exécuter « en plus » des migrations.
--
-- Généré le 2026-09-22, mis à jour le 2026-10-19 — MariaDB (utf8mb4).
-- ============================================================================

-- ----------------------------------------------------------------------------
-- Version20260915120000 — Socle
-- ----------------------------------------------------------------------------

CREATE TABLE utilisateur (
    id INT AUTO_INCREMENT NOT NULL,
    email VARCHAR(180) NOT NULL,
    mot_de_passe VARCHAR(255) NOT NULL,
    nom VARCHAR(100) NOT NULL,
    prenom VARCHAR(100) NOT NULL,
    roles JSON NOT NULL,
    date_inscription DATETIME NOT NULL,
    UNIQUE INDEX uniq_utilisateur_email (email),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE projet (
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
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE membre_projet (
    id_utilisateur INT NOT NULL,
    id_projet INT NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'membre' COMMENT 'chef_projet ou membre (US1.2)',
    date_ajout DATETIME NOT NULL,
    INDEX idx_membre_projet_projet (id_projet),
    INDEX idx_membre_projet_utilisateur (id_utilisateur),
    PRIMARY KEY(id_utilisateur, id_projet)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE sprint (
    id INT AUTO_INCREMENT NOT NULL,
    id_projet INT NOT NULL,
    nom VARCHAR(150) NOT NULL,
    objectif LONGTEXT DEFAULT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'planifie',
    date_debut DATE NOT NULL,
    date_fin DATE NOT NULL,
    INDEX idx_sprint_projet (id_projet),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE colonne (
    id INT AUTO_INCREMENT NOT NULL,
    id_projet INT NOT NULL,
    nom VARCHAR(100) NOT NULL,
    ordre SMALLINT NOT NULL,
    couleur VARCHAR(7) DEFAULT NULL,
    INDEX idx_colonne_projet (id_projet),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE tache (
    id INT AUTO_INCREMENT NOT NULL,
    id_sprint INT DEFAULT NULL,
    id_colonne INT NOT NULL,
    id_responsable INT DEFAULT NULL,
    id_createur INT NOT NULL,
    titre VARCHAR(200) NOT NULL,
    description LONGTEXT DEFAULT NULL,
    priorite VARCHAR(20) NOT NULL DEFAULT 'normale',
    ordre INT NOT NULL DEFAULT 0,
    date_creation DATETIME NOT NULL,
    date_echeance DATETIME DEFAULT NULL,
    INDEX idx_tache_sprint (id_sprint),
    INDEX idx_tache_colonne (id_colonne),
    INDEX idx_tache_responsable (id_responsable),
    INDEX idx_tache_createur (id_createur),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

ALTER TABLE projet ADD CONSTRAINT fk_projet_createur FOREIGN KEY (id_createur) REFERENCES utilisateur (id);
ALTER TABLE membre_projet ADD CONSTRAINT fk_membre_projet_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id);
ALTER TABLE membre_projet ADD CONSTRAINT fk_membre_projet_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE sprint ADD CONSTRAINT fk_sprint_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE colonne ADD CONSTRAINT fk_colonne_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE tache ADD CONSTRAINT fk_tache_sprint FOREIGN KEY (id_sprint) REFERENCES sprint (id) ON DELETE SET NULL;
ALTER TABLE tache ADD CONSTRAINT fk_tache_colonne FOREIGN KEY (id_colonne) REFERENCES colonne (id);
ALTER TABLE tache ADD CONSTRAINT fk_tache_responsable FOREIGN KEY (id_responsable) REFERENCES utilisateur (id);
ALTER TABLE tache ADD CONSTRAINT fk_tache_createur FOREIGN KEY (id_createur) REFERENCES utilisateur (id);

-- ----------------------------------------------------------------------------
-- Version20260915120100 — Collaboration
-- ----------------------------------------------------------------------------

CREATE TABLE invitation_projet (
    id INT AUTO_INCREMENT NOT NULL,
    id_projet INT NOT NULL,
    id_invite_par INT NOT NULL,
    email_invite VARCHAR(180) NOT NULL,
    token VARCHAR(64) NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'en_attente',
    date_creation DATETIME NOT NULL,
    date_expiration DATETIME NOT NULL,
    UNIQUE INDEX uniq_invitation_token (token),
    INDEX idx_invitation_projet (id_projet),
    INDEX idx_invitation_invite_par (id_invite_par),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE notification (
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
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

ALTER TABLE invitation_projet ADD CONSTRAINT fk_invitation_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE invitation_projet ADD CONSTRAINT fk_invitation_invite_par FOREIGN KEY (id_invite_par) REFERENCES utilisateur (id);
ALTER TABLE notification ADD CONSTRAINT fk_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id);
ALTER TABLE notification ADD CONSTRAINT fk_notification_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;

-- ----------------------------------------------------------------------------
-- Version20260915120200 — Bonus
--
-- commentaire : id_projet NOT NULL + id_tache NULL — le commentaire porte
-- toujours sur le projet, optionnellement sur une tâche de ce projet
-- (sujet : « commentaires sur les tâches et projets »).
-- ----------------------------------------------------------------------------

CREATE TABLE etiquette (
    id INT AUTO_INCREMENT NOT NULL,
    id_projet INT NOT NULL,
    nom VARCHAR(50) NOT NULL,
    couleur VARCHAR(7) NOT NULL,
    INDEX idx_etiquette_projet (id_projet),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE tache_etiquette (
    id_tache INT NOT NULL,
    id_etiquette INT NOT NULL,
    INDEX idx_tache_etiquette_tache (id_tache),
    INDEX idx_tache_etiquette_etiquette (id_etiquette),
    PRIMARY KEY(id_tache, id_etiquette)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE dependance_tache (
    id_tache INT NOT NULL,
    id_tache_dependance INT NOT NULL,
    INDEX idx_dependance_tache (id_tache),
    INDEX idx_dependance_tache_dependance (id_tache_dependance),
    PRIMARY KEY(id_tache, id_tache_dependance)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE commentaire (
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
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE piece_jointe (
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
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE preference_notification (
    id INT AUTO_INCREMENT NOT NULL,
    id_utilisateur INT NOT NULL,
    type_evenement VARCHAR(50) NOT NULL,
    canal VARCHAR(20) NOT NULL DEFAULT 'les_deux',
    actif TINYINT(1) NOT NULL DEFAULT 1,
    INDEX idx_preference_notification_utilisateur (id_utilisateur),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE historique_activite (
    id INT AUTO_INCREMENT NOT NULL,
    id_projet INT NOT NULL,
    id_utilisateur INT NOT NULL,
    action VARCHAR(50) NOT NULL,
    details JSON DEFAULT NULL,
    date_creation DATETIME NOT NULL,
    INDEX idx_historique_projet (id_projet),
    INDEX idx_historique_utilisateur (id_utilisateur),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

ALTER TABLE tache_etiquette ADD CONSTRAINT fk_tache_etiquette_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE tache_etiquette ADD CONSTRAINT fk_tache_etiquette_etiquette FOREIGN KEY (id_etiquette) REFERENCES etiquette (id) ON DELETE CASCADE;
ALTER TABLE etiquette ADD CONSTRAINT fk_etiquette_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE dependance_tache ADD CONSTRAINT fk_dependance_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE dependance_tache ADD CONSTRAINT fk_dependance_tache_dependance FOREIGN KEY (id_tache_dependance) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_auteur FOREIGN KEY (id_auteur) REFERENCES utilisateur (id);
ALTER TABLE piece_jointe ADD CONSTRAINT fk_piece_jointe_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE piece_jointe ADD CONSTRAINT fk_piece_jointe_auteur FOREIGN KEY (id_auteur) REFERENCES utilisateur (id);
ALTER TABLE preference_notification ADD CONSTRAINT fk_preference_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id);
ALTER TABLE historique_activite ADD CONSTRAINT fk_historique_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE historique_activite ADD CONSTRAINT fk_historique_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id);

-- ----------------------------------------------------------------------------
-- Version20260923120000 — Comptes de démonstration
--
-- Migration de données (INSERT des 3 comptes de démo si l'e-mail est absent) :
-- pas de changement de structure, non reprise ici.
-- ----------------------------------------------------------------------------

-- ----------------------------------------------------------------------------
-- Version20260924090000 — Bonus : une tâche ne peut pas dépendre d'elle-même
-- ----------------------------------------------------------------------------

ALTER TABLE dependance_tache ADD CONSTRAINT chk_dependance_tache CHECK (id_tache <> id_tache_dependance);

-- ----------------------------------------------------------------------------
-- Version20260924120000 — Admin : blocage + réinitialisation du mot de passe
-- ----------------------------------------------------------------------------

ALTER TABLE utilisateur
    ADD COLUMN bloque TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN token_reinitialisation VARCHAR(64) DEFAULT NULL,
    ADD COLUMN date_reinitialisation_expiration DATETIME DEFAULT NULL;

-- ----------------------------------------------------------------------------
-- Version20260924150000 — Admin : paramètres de l'application (clé/valeur)
-- ----------------------------------------------------------------------------

CREATE TABLE parametre (
    id INT AUTO_INCREMENT NOT NULL,
    cle VARCHAR(64) NOT NULL,
    valeur VARCHAR(512) NOT NULL,
    UNIQUE INDEX uniq_parametre_cle (cle),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

-- ----------------------------------------------------------------------------
-- Version20260924154500 — Inscription : validation du compte par e-mail
--
-- valide DEFAULT 1 : les comptes existants (démo, déjà inscrits) restent
-- valides ; les nouvelles inscriptions sont créées avec valide = 0.
-- ----------------------------------------------------------------------------

ALTER TABLE utilisateur
    ADD COLUMN valide TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN date_validation DATETIME DEFAULT NULL,
    ADD COLUMN token_validation VARCHAR(64) DEFAULT NULL,
    ADD COLUMN date_validation_expiration DATETIME DEFAULT NULL,
    ADD COLUMN date_dernier_renvoi DATETIME DEFAULT NULL;
