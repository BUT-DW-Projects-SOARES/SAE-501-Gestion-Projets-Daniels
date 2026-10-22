-- Schéma SAE 501 : Gestion de projets collaboratifs (16 tables). Copie SQL des
-- migrations commitées, vérifiée colonne par colonne contre le schéma réel généré
-- par doctrine:migrations:migrate (base locale reconstruite de zéro le 2026-10-22).
-- Source de vérité = les migrations ; ce fichier sert à la revue et à phpMyAdmin :
-- ne pas l'exécuter "en plus" des migrations. MariaDB (utf8mb4), mis à jour le 2026-10-22.

CREATE TABLE utilisateur (
    id INT NOT NULL AUTO_INCREMENT,
    email VARCHAR(180) NOT NULL,
    mot_de_passe VARCHAR(255) NOT NULL,
    nom VARCHAR(100) NOT NULL,
    prenom VARCHAR(100) NOT NULL,
    roles LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(roles)),
    date_inscription DATETIME NOT NULL,
    bloque TINYINT(1) NOT NULL DEFAULT 0,
    token_reinitialisation VARCHAR(64) DEFAULT NULL,
    date_reinitialisation_expiration DATETIME DEFAULT NULL,
    valide TINYINT(1) NOT NULL DEFAULT 1,
    date_validation DATETIME DEFAULT NULL,
    token_validation VARCHAR(64) DEFAULT NULL,
    date_validation_expiration DATETIME DEFAULT NULL,
    date_dernier_renvoi DATETIME DEFAULT NULL,
    notification_fenetre_heures INT DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX uniq_utilisateur_email (email)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE projet (
    id INT NOT NULL AUTO_INCREMENT,
    id_createur INT NOT NULL,
    nom VARCHAR(150) NOT NULL,
    description LONGTEXT DEFAULT NULL,
    couleur VARCHAR(7) DEFAULT NULL,
    archive TINYINT(1) NOT NULL DEFAULT 0,
    date_creation DATETIME NOT NULL,
    date_debut DATE DEFAULT NULL,
    date_fin_prevue DATE DEFAULT NULL,
    notification_fenetre_heures INT NOT NULL DEFAULT 48,
    PRIMARY KEY (id),
    INDEX idx_projet_createur (id_createur)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE membre_projet (
    id_utilisateur INT NOT NULL,
    id_projet INT NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'membre' COMMENT 'chef_projet ou membre (US1.2)',
    date_ajout DATETIME NOT NULL,
    PRIMARY KEY (id_utilisateur,id_projet),
    INDEX idx_membre_projet_projet (id_projet),
    INDEX idx_membre_projet_utilisateur (id_utilisateur)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE sprint (
    id INT NOT NULL AUTO_INCREMENT,
    id_projet INT NOT NULL,
    nom VARCHAR(150) NOT NULL,
    objectif LONGTEXT DEFAULT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'planifie',
    date_debut DATE NOT NULL,
    date_fin DATE NOT NULL,
    ordre SMALLINT(6) NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_sprint_projet (id_projet)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE colonne (
    id INT NOT NULL AUTO_INCREMENT,
    id_projet INT NOT NULL,
    nom VARCHAR(100) NOT NULL,
    ordre SMALLINT(6) NOT NULL,
    couleur VARCHAR(7) DEFAULT NULL,
    icone VARCHAR(50) DEFAULT NULL,
    type VARCHAR(20) NOT NULL DEFAULT 'libre',
    PRIMARY KEY (id),
    INDEX idx_colonne_projet (id_projet)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE tache (
    id INT NOT NULL AUTO_INCREMENT,
    id_sprint INT DEFAULT NULL,
    id_colonne INT NOT NULL,
    id_responsable INT DEFAULT NULL,
    id_createur INT NOT NULL,
    titre VARCHAR(200) NOT NULL,
    description LONGTEXT DEFAULT NULL,
    priorite VARCHAR(20) NOT NULL DEFAULT 'moyenne',
    ordre INT NOT NULL DEFAULT 0,
    date_creation DATETIME NOT NULL,
    date_echeance DATETIME DEFAULT NULL,
    date_terminaison DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    INDEX idx_tache_sprint (id_sprint),
    INDEX idx_tache_colonne (id_colonne),
    INDEX idx_tache_responsable (id_responsable),
    INDEX idx_tache_createur (id_createur)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE invitation_projet (
    id INT NOT NULL AUTO_INCREMENT,
    id_projet INT NOT NULL,
    id_invite_par INT NOT NULL,
    email_invite VARCHAR(180) NOT NULL,
    token VARCHAR(64) NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'en_attente',
    date_creation DATETIME NOT NULL,
    date_expiration DATETIME NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'membre',
    PRIMARY KEY (id),
    UNIQUE INDEX uniq_invitation_token (token),
    INDEX idx_invitation_projet (id_projet),
    INDEX idx_invitation_invite_par (id_invite_par)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE notification (
    id INT NOT NULL AUTO_INCREMENT,
    id_utilisateur INT NOT NULL,
    id_tache INT DEFAULT NULL,
    type VARCHAR(50) NOT NULL,
    contenu VARCHAR(255) NOT NULL,
    lien VARCHAR(255) DEFAULT NULL,
    lue TINYINT(1) NOT NULL DEFAULT 0,
    date_creation DATETIME NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_notification_utilisateur (id_utilisateur),
    INDEX idx_notification_tache (id_tache)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE etiquette (
    id INT NOT NULL AUTO_INCREMENT,
    id_projet INT NOT NULL,
    nom VARCHAR(50) NOT NULL,
    couleur VARCHAR(7) NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_etiquette_projet (id_projet)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE tache_etiquette (
    id_tache INT NOT NULL,
    id_etiquette INT NOT NULL,
    PRIMARY KEY (id_tache,id_etiquette),
    INDEX idx_tache_etiquette_tache (id_tache),
    INDEX idx_tache_etiquette_etiquette (id_etiquette)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE dependance_tache (
    id_tache INT NOT NULL,
    id_tache_dependance INT NOT NULL,
    PRIMARY KEY (id_tache,id_tache_dependance),
    INDEX idx_dependance_tache (id_tache),
    INDEX idx_dependance_tache_dependance (id_tache_dependance)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE commentaire (
    id INT NOT NULL AUTO_INCREMENT,
    id_projet INT NOT NULL,
    id_tache INT DEFAULT NULL,
    id_auteur INT NOT NULL,
    contenu LONGTEXT NOT NULL,
    date_creation DATETIME NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_commentaire_projet (id_projet),
    INDEX idx_commentaire_tache (id_tache),
    INDEX idx_commentaire_auteur (id_auteur)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE piece_jointe (
    id INT NOT NULL AUTO_INCREMENT,
    id_tache INT NOT NULL,
    id_auteur INT NOT NULL,
    nom_fichier VARCHAR(255) NOT NULL,
    chemin VARCHAR(255) NOT NULL,
    type_mime VARCHAR(100) NOT NULL,
    taille INT NOT NULL,
    date_ajout DATETIME NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_piece_jointe_tache (id_tache),
    INDEX idx_piece_jointe_auteur (id_auteur)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE preference_notification (
    id INT NOT NULL AUTO_INCREMENT,
    id_utilisateur INT NOT NULL,
    type_evenement VARCHAR(50) NOT NULL,
    canal VARCHAR(20) NOT NULL DEFAULT 'les_deux',
    actif TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    INDEX idx_preference_notification_utilisateur (id_utilisateur)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE historique_activite (
    id INT NOT NULL AUTO_INCREMENT,
    id_projet INT NOT NULL,
    id_utilisateur INT NOT NULL,
    action VARCHAR(50) NOT NULL,
    details LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(details)),
    date_creation DATETIME NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_historique_projet (id_projet),
    INDEX idx_historique_utilisateur (id_utilisateur)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE parametre (
    id INT NOT NULL AUTO_INCREMENT,
    cle VARCHAR(64) NOT NULL,
    valeur VARCHAR(512) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX uniq_parametre_cle (cle)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

-- Contraintes de référence (FK)
ALTER TABLE projet ADD CONSTRAINT fk_projet_createur FOREIGN KEY (id_createur) REFERENCES utilisateur (id);
ALTER TABLE membre_projet ADD CONSTRAINT fk_membre_projet_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE membre_projet ADD CONSTRAINT fk_membre_projet_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id);
ALTER TABLE sprint ADD CONSTRAINT fk_sprint_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE colonne ADD CONSTRAINT fk_colonne_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE tache ADD CONSTRAINT fk_tache_colonne FOREIGN KEY (id_colonne) REFERENCES colonne (id);
ALTER TABLE tache ADD CONSTRAINT fk_tache_createur FOREIGN KEY (id_createur) REFERENCES utilisateur (id);
ALTER TABLE tache ADD CONSTRAINT fk_tache_responsable FOREIGN KEY (id_responsable) REFERENCES utilisateur (id);
ALTER TABLE tache ADD CONSTRAINT fk_tache_sprint FOREIGN KEY (id_sprint) REFERENCES sprint (id) ON DELETE SET NULL;
ALTER TABLE invitation_projet ADD CONSTRAINT fk_invitation_invite_par FOREIGN KEY (id_invite_par) REFERENCES utilisateur (id);
ALTER TABLE invitation_projet ADD CONSTRAINT fk_invitation_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE notification ADD CONSTRAINT fk_notification_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE notification ADD CONSTRAINT fk_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id);
ALTER TABLE etiquette ADD CONSTRAINT fk_etiquette_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE tache_etiquette ADD CONSTRAINT fk_tache_etiquette_etiquette FOREIGN KEY (id_etiquette) REFERENCES etiquette (id) ON DELETE CASCADE;
ALTER TABLE tache_etiquette ADD CONSTRAINT fk_tache_etiquette_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE dependance_tache ADD CONSTRAINT fk_dependance_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE dependance_tache ADD CONSTRAINT fk_dependance_tache_dependance FOREIGN KEY (id_tache_dependance) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE dependance_tache ADD CONSTRAINT chk_dependance_tache CHECK (id_tache <> id_tache_dependance);
ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_auteur FOREIGN KEY (id_auteur) REFERENCES utilisateur (id);
ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE commentaire ADD CONSTRAINT fk_commentaire_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE piece_jointe ADD CONSTRAINT fk_piece_jointe_auteur FOREIGN KEY (id_auteur) REFERENCES utilisateur (id);
ALTER TABLE piece_jointe ADD CONSTRAINT fk_piece_jointe_tache FOREIGN KEY (id_tache) REFERENCES tache (id) ON DELETE CASCADE;
ALTER TABLE preference_notification ADD CONSTRAINT fk_preference_notification_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id);
ALTER TABLE historique_activite ADD CONSTRAINT fk_historique_projet FOREIGN KEY (id_projet) REFERENCES projet (id) ON DELETE CASCADE;
ALTER TABLE historique_activite ADD CONSTRAINT fk_historique_utilisateur FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id);

