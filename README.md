# Gestion de projets collaboratifs

Application web de **gestion de projets collaboratifs** (SAÉ 501 « Développer pour le web », BUT MMI S5, Université de Strasbourg).

Une plateforme permettant à une équipe de créer et suivre des projets sous forme de **tableau kanban** : sprints, tâches, priorités, membres, invitations, commentaires, pièces jointes, notifications et historique d'activité.

[Ouvrir l’application](https://soares.etu.mmi-unistra.fr/SAE-501-Groupe-1/connexion) · [Installer](#installation) · [Tester](#tests) · [Liens utiles](#liens-utiles) · [Participer](#participer)

## Dépôts et espace de travail

Le [groupe 1](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1) développe deux applications indépendantes. Le [workspace SAE 501](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace) rassemble leurs guides et les outils communs.

| Dépôt principal | Fork de Daniels | Fork de Florian | Autre application |
| --- | --- | --- | --- |
| [Main](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/application-de-gestion-de-projets-collaboratifs-main) | [Daniels](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/application-de-gestion-de-projets-collaboratifs-daniels) | [Florian](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/application-de-gestion-de-projets-collaboratifs-florian) | [UniShare](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/Plateforme-de-covoiturage-des-enseignants-main) |

## Fonctionnalités

### Périmètre fonctionnel

- **Utilisateurs** : inscription (`/inscription`, rôle `ROLE_MEMBRE` par défaut, connexion immédiate) + authentification (connexion / déconnexion, case « Se souvenir de moi » pour une session persistante de 1 an, entité `Utilisateur`, rôles globaux `ROLE_ADMIN` / `ROLE_MEMBRE`, le chef de projet est un rôle par projet)
- **Projets** : création, description, couleur, archivage, dates de début / fin prévue
- **Membres** : ajout de membres à un projet, rôles `chef_projet` / `membre`
- **Invitations** : invitations par e-mail avec jeton et date d'expiration (acceptation sur `/invitation/{token}`, lien envoyé à l'invité, validité de 7 jours, rôle choisi par le gestionnaire)
- **Sprints** : planification avec objectif et statut
- **Kanban** : colonnes ordonnées, tâches avec titre, description, priorité, échéance, ordre, responsable
- **Tâches enrichies** : étiquettes, dépendances entre tâches, commentaires, pièces jointes
- **Notifications** : notifications par utilisateur, préférences de canaux, historique d'activité du projet

### Technologies

| Brique | Choix |
|---|---|
| Langage | PHP >= 8.2 |
| Framework | [Symfony 7.4](https://symfony.com) |
| Templates | Twig |
| ORM | Doctrine ORM 3 + migrations |
| Base de données | MySQL / MariaDB (XAMPP ou Plesk) |
| Front | Symfony UX (Turbo + Stimulus), Asset Mapper + Importmap |
| UI / Composants | Bootstrap 5 (CSS + JS chargés en global via le CDN jsDelivr dans `layout.html.twig`) + police bootstrap-icons |
| Asynchrone | Symfony Messenger |
| E-mails | Symfony Mailer |
| Tests | PHPUnit 11 |
| Squelette de code | Symfony Maker Bundle |

## Structure du projet

```
├── assets/
│   ├── data/            # Données front (bootstrap-icons)
│   ├── images/          # Images (logo)
│   ├── js/
│   │   ├── app.js       # Entrée Importmap ("app"), importe les features et les partiels CSS
│   │   ├── core/        # Socle applicatif (bootstrap Stimulus, coquille)
│   │   ├── controllers/ # Contrôleurs Stimulus (controllers.json à la racine de js/)
│   │   └── features/    # Scripts par feature (DnD kanban / sprints, position tâche, drag-scroll, pick d'icônes)
│   ├── vendor/      # Dépendances JS générées
│   └── styles/          # Partiels CSS par zone, importés depuis app.js
├── bin/             # bin/console (CLI Symfony)
├── config/          # Configuration (bundles, services, packages, routing ; Stimulus dans packages/stimulus.yaml)
├── deploy/          # Publication et tâches Plesk
├── docs/            # Documentation et schéma SQL
├── migrations/      # Migrations Doctrine versionnées
├── public/          # Racine web (index.php)
├── rules/           # Consignes du dépôt
├── src/
│   ├── Api/         # DTO de l'API (entrées)
│   ├── Command/     # Commandes console
│   ├── Controller/
│   │   ├── Admin/   # /admin/*
│   │   ├── Api/     # /api/* : ApiBaseController + un sous-dossier par ressource (Projet/, Sprint/, Tache/, Login/)
│   │   ├── Home/    # /home/* : HomeController + BoardController (base abstraite des boards kanban/sprints) + un sous-dossier par feature (Kanban/, Sprints/, Roadmap/, Projets/, Invitation/, Notifications/)
│   │   ├── Security/ # Connexion / inscription / validation / réinitialisation
│   │   └── Site/    # /sitemap, /mentions-legales
│   ├── Entity/      # Entités Doctrine
│   ├── Repository/  # Repositories
│   ├── Security/    # Listeners / checkers de sécurité
│   ├── Service/
│   │   ├── Admin/   # Services admin (+ sous-dossier Exception/)
│   │   ├── Api/     # Handlers de login API (entry point, succès, échec)
│   │   ├── Board/   # Boards kanban/sprints : données, formulaires, soumissions (services + objets board + résultat)
│   │   ├── Common/
│   │   ├── Dashboard/
│   │   ├── Notification/
│   │   ├── Invitation/ # Invitations + exception
│   │   ├── Mail/    # Transport e-mail configurable
│   │   ├── Projet/  # Règles projet
│   │   ├── Sprint/  # Règles sprint
│   │   └── Tache/   # Règles tâche
│   └── Twig/        # Extensions Twig
├── templates/       # Templates Twig (layout.html.twig commun + base par section, partiels de home/ dans home/partials/)
├── tests/
│   ├── Unit/
│   └── Functional/  # Un module par zone : Api/, Admin/, Home/ (sous-dossiers par feature), Security/
├── translations/    # Fichiers de traduction
└── var/             # Cache, logs, données (généré, ignoré par Git)
```

## Installation

### Prérequis

- PHP >= 8.2 avec ctype, iconv, PDO MySQL et GD avec FreeType pour les graphiques
- [Composer](https://getcomposer.org/)
- MySQL / MariaDB en local via XAMPP ou Plesk (serveur par défaut : `127.0.0.1:3306`)
- [Symfony CLI](https://symfony.com/download) pour le serveur de développement

### 1. Choisir le dossier de travail

**Dans le workspace**, suivre le [guide d’installation](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/README.md#installer-lespace-de-travail) puis ouvrir le dossier suivant depuis la racine `SAE 501`. Si le fork existe déjà sous un autre nom, utiliser son chemin réel.

```bash
cd "SAE501 - Gestion de Projet - Groupe 1/gestion-projets"
```

**En installation autonome**, cloner le Main pour consulter le projet ou son fork pour contribuer.

Dans GitLab, ouvrir le dépôt de travail autorisé et copier son URL HTTPS depuis le menu **Code**. Remplacer `<URL_DU_DEPOT>` par cette URL.

```bash
git clone "<URL_DU_DEPOT>" gestion-projets
cd gestion-projets
```

### 2. Installer les dépendances PHP

```bash
composer install
```

Les scripts automatiques (`cache:clear`, `assets:install`, `importmap:install`) s'exécutent à la fin : les dépendances JS (Turbo, Stimulus) sont téléchargées dans `assets/vendor/`.

### 3. Configurer l'environnement

Adapter les valeurs de `.env` dans `.env.local` pour le développement local.

```env
APP_SECRET=<générer une chaîne aléatoire>
DATABASE_URL="mysql://app:!ChangeMe!@127.0.0.1:3306/app?serverVersion=10.4.32-MariaDB&charset=utf8mb4"
```

> Les overrides locaux sans commit se font dans `.env.local` (déjà ignoré par Git).

Générer un secret :

```bash
php -r "echo bin2hex(random_bytes(16)), PHP_EOL;"
```

Créer les bases et attribuer les droits selon [Bases de données](#bases-de-données).

### 4. Initialiser la base de données

Le schéma (16 tables) est porté par les migrations commitées de `migrations/` :

```bash
php bin/console doctrine:migrations:migrate
```

Quand de nouvelles entités seront ajoutées :

```bash
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

> Le modèle de données de référence est documenté dans le [diagramme dbdiagram.io](https://dbdiagram.io/d/SAE-501-6aa947c1fe722b4a39f78d6b) (cf. dossier `BDD/` du projet de groupe).

### 5. Lancer l'application

Avec Symfony CLI (recommandé) :

```bash
symfony server:start
```

Le serveur écoute par défaut sur `https://127.0.0.1:8000` (certificat auto-signé ; `--no-tls` pour du http).

> En dev, aucun build d'assets n'est nécessaire : le serveur du CLI sert les assets Asset Mapper **à la volée**. Pour la production, ils sont compilés par le pipeline de déploiement (`asset-map:compile`, voir `.gitlab-ci.yml`).

Sous XAMPP, il suffit de pointer un virtual host / la racine du site vers le dossier `public/` de l'application (le reste du projet doit rester hors de la racine web pour des raisons de sécurité).

L'application est accessible sur <http://127.0.0.1:8000/home/dashboard> (ou <https://127.0.0.1:8000/home/dashboard> avec le CLI).

## Commandes utiles

| Commande | Rôle |
|---|---|
| `php bin/console make:entity <Nom>` | Créer une entité Doctrine |
| `php bin/console make:migration` | Générer une migration |
| `php bin/console doctrine:migrations:migrate` | Appliquer les migrations |
| `php bin/console make:controller <Nom>` | Créer un contrôleur + template |
| `php bin/console debug:router` | Lister les routes |
| `php bin/console cache:clear` | Purger le cache |
| `php bin/console messenger:consume` | Lancer le worker de messages |
| `php bin/console app:seed-users` | Créer / mettre à jour les comptes de démo |
| `php bin/console app:seed-demo` | Créer le projet de démonstration (colonnes, sprints, tâches), `--reset` pour le recréer |
| `php bin/console app:notify-echeances` | Émettre les alertes d'échéance des notifications (proche / retard), `--dry-run` pour lister sans écrire |
| `php bin/phpunit` | Lancer les tests |

## Tâches planifiées (cron Plesk)

Deux scripts dans `deploy/` (source de vérité) sont copiés à la racine de `app-sae501/` par le déploiement et journalisent dans leur `.log` :

- `purge-cron.sh` (03:15) : purge des comptes non validés expirés → `app:purge-comptes-non-valides`
- `echeances-cron.sh` (07:00) : alertes d'échéance des notifications → `app:notify-echeances` (tâches ayant un responsable, hors colonnes `fin` ; fenêtre « imminente » par projet, override possible par utilisateur sur `/home/notifications`)

L'entrée cron Plesk est installée manuellement par l’utilisateur (cette page n'est pas pilotée par le déploiement).

## Bases de données

L'application s'attend à une MariaDB locale (cf. `DATABASE_URL` du `.env`) :

- `app` : base de développement
- `app_test` : base de test. Le suffixe `_test` est appliqué automatiquement en environnement de test (`when@test` de `config/packages/doctrine.yaml`)

À créer une fois par machine (MariaDB XAMPP), avec le compte du `.env` :

```sql
CREATE DATABASE app CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE DATABASE app_test CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'app'@'localhost' IDENTIFIED BY '!ChangeMe!';
CREATE USER 'app'@'127.0.0.1' IDENTIFIED BY '!ChangeMe!';
GRANT ALL PRIVILEGES ON app.* TO 'app'@'localhost';
GRANT ALL PRIVILEGES ON app_test.* TO 'app'@'localhost';
GRANT ALL PRIVILEGES ON app.* TO 'app'@'127.0.0.1';
GRANT ALL PRIVILEGES ON app_test.* TO 'app'@'127.0.0.1';
```

Le schéma (16 tables) est porté par les migrations de `migrations/` ; une copie SQL de vérification est dans `docs/sql/schema.sql`.

> En production, la base est sur le serveur Plesk : le `DATABASE_URL` du `.env` de production (hors dépôt) pointe vers `localhost:3306` côté serveur, et le déploiement (job CI « deploy » → `deploy.sh`) exécute `doctrine:migrations:migrate` à chaque déploiement. L'application est accessible sur <https://soares.etu.mmi-unistra.fr/SAE-501-Groupe-1/connexion>.

## Comptes de démonstration

Trois comptes pour tester l'application et la présentation (parcours n°1 du CDC) :

| E-mail | Rôle |
|---|---|
| `florian.seitz@sae501.fr` | `ROLE_MEMBRE` |
| `daniels.soares@sae501.fr` | `ROLE_MEMBRE` |
| `admin@sae501.fr` | `ROLE_ADMIN` (seul rôle autorisé sur `/admin`) |

Ils sont créés par la migration `migrations/Version20260923120000.php`, qui les insère uniquement si l'adresse e-mail est absente : tout environnement où le schéma est appliqué (base de développement, CI, serveur de production) dispose donc de ces comptes sans commande supplémentaire. La commande `php bin/console app:seed-users` (idempotente) recrée ou met à jour ces mêmes comptes sur une base existante (mot de passe + rôles). Cette commande est utile en développement.

Le projet de démonstration (kanban, sprints, tâches sur le parcours « Refonte du site e-commerce LUMEN ») est créé par `php bin/console app:seed-demo` sur ces mêmes comptes : ses dates sont calculées relativement au jour d'exécution (sprint en cours, sprint planifié, échéances passées, burndown sur 3 semaines). Quand les dates sont devenues obsolètes (par ex. avant une démonstration), relancer la commande avec `--reset` supprime et recrée le projet.

Mot de passe commun : `demo1234`. Ce mot de passe est volontairement simple pour la démonstration ; en production, il faudra le remplacer. L'inscription (`/inscription`) est en place : tout nouveau compte reçoit le rôle `ROLE_MEMBRE` (les rôles « chef de projet » et « admin » s'acquièrent ensuite dans l'application).

## API

API JSON couvrant projets, sprints et tâches, dans la même application que l'interface web : mêmes services et mêmes règles métier (permissions, cascades), corps en JSON UTF-8, noms de champs français des entités (`nom`, `priorite`, `dateEcheance`, ...). L'authentification est la même que le web : un `POST /api/login` en JSON (framework `json_login`) établit la **même session** que l'interface. L’API n’utilise ni JWT ni jeton CSRF.

### Connexion

```bash
# Connexion : la réponse 200 porte le cookie de session (ici enregistré dans cookies.txt)
curl -X POST -H "Content-Type: application/json" \
     -d '{"email":"florian.seitz@sae501.fr","password":"demo1234"}' \
     -c cookies.txt http://localhost/api/login
# → 200 {"ok": true}

# Identifiants invalides : même message pour mot de passe faux, email inconnu ou compte bloqué
# → 401 {"erreur": "Identifiants invalides."}

# Toute route /api/* sans session
# → 401 {"erreur": "Non authentifié. Connectez-vous via POST /api/login."}
```

Le web et l’API de Gestion de projets partagent la session `GESTIONSESSID`. Le changement de nom des cookies nécessite une nouvelle connexion.

Côté web, la case « Se souvenir de moi » du formulaire `/connexion` pose un cookie `GESTION_REMEMBERME` signé (1 an, sans table en base) : l'utilisateur reste connecté après fermeture du navigateur. Si la case est décochée ou si l’utilisateur se déconnecte, Gestion efface uniquement son cookie persistant `GESTION_REMEMBERME`. Les cookies des autres applications restent intacts.

Les requêtes suivantes réutilisent la session : `-b cookies.txt`.

### Endpoints

| Route | Méthodes | Accès |
|---|---|---|
| `/api/login` | POST | public |
| `/api/projets` | GET | connecté (créateur ou membre ; admin : tous les projets) |
| `/api/projets` | POST | connecté (le créateur devient `chef_projet`) |
| `/api/projets/{id}` | GET | membre du projet ou admin (archivé → 404) |
| `/api/projets/{id}` | PUT / DELETE | `chef_projet` du projet ou admin |
| `/api/sprints?projetId={id}` | GET | membre du projet ou admin |
| `/api/sprints` | POST | `chef_projet` du projet ou admin (`projetId` requis au corps) |
| `/api/sprints/{id}` | PUT / DELETE | `chef_projet` du projet ou admin |
| `/api/taches?projetId={id}` | GET | membre du projet ou admin |
| `/api/taches` | POST | membre du projet ou admin (`projetId` requis au corps) |
| `/api/taches/{id}` | PUT | `chef_projet`, admin ou responsable de la tâche |
| `/api/taches/{id}` | DELETE | `chef_projet`, admin ou créateur de la tâche |

### Codes d'erreur

| Code | Réponse |
|---|---|
| 200 / 201 | succès (`201` à la création, la ressource créée est renvoyée) |
| 400 | `{"erreur": "Le corps de la requête doit être un JSON valide."}` |
| 401 | session absente ou expirée (voir « Connexion ») |
| 403 | `{"erreur": "Action non autorisée."}` |
| 404 | `{"erreur": "... introuvable."}` (inconnu ou archivé) |
| 422 | `{"erreurs": {"champ": ["message", ...]}}` (validation, messages identiques aux formulaires web) |

### Exemples

```bash
# Liste des projets du compte (actifs + archives, champ "archive")
curl -b cookies.txt http://localhost/api/projets

# Créer un projet (le créateur devient chef_projet, 3 colonnes kanban par défaut)
curl -b cookies.txt -X POST -H "Content-Type: application/json" \
     -d '{"nom":"Mon projet","description":"...","couleur":"#123456","dateDebut":"2026-09-01","dateFinPrevue":"2026-12-01"}' \
     http://localhost/api/projets
# → 201 {"id": 1, "nom": "Mon projet", ..., "membres": [...], "colonnes": [...]}

# Détail d'un projet (avec membres et colonnes)
curl -b cookies.txt http://localhost/api/projets/1

# Modifier un projet (état complet : les champs absents repassent à null)
curl -b cookies.txt -X PUT -H "Content-Type: application/json" \
     -d '{"nom":"Mon projet (maj)","couleur":"#ff0000"}' http://localhost/api/projets/1

# Supprimer un projet (cascades tâches / sprints / colonnes)
curl -b cookies.txt -X DELETE http://localhost/api/projets/1
# → 200 {"supprimees": {"taches": 3}}

# Sprints d'un projet (avec progression terminé / en cours / à faire)
curl -b cookies.txt "http://localhost/api/sprints?projetId=1"

# Créer un sprint
curl -b cookies.txt -X POST -H "Content-Type: application/json" \
     -d '{"projetId":1,"nom":"Sprint 1","objectif":"...","dateDebut":"2026-09-01","dateFin":"2026-09-14"}' \
     http://localhost/api/sprints
# → 201 {"id": 1, ..., "progression": {"terminees": 0, "enCours": 0, "aFaire": 0}}

# Supprimer un sprint (les tâches sont conservées, orphelines)
curl -b cookies.txt -X DELETE http://localhost/api/sprints/1
# → 200 {"orphelines": 3}

# Tâches d'un projet
curl -b cookies.txt "http://localhost/api/taches?projetId=1"

# Créer une tâche (défauts : priorite "moyenne", première colonne du projet, ordre en fin de colonne)
curl -b cookies.txt -X POST -H "Content-Type: application/json" \
     -d '{"projetId":1,"titre":"Ma tâche","responsableId":2,"colonneId":2,"sprintId":1}' \
     http://localhost/api/taches
# → 201 {"id": 1, "titre": "Ma tâche", "priorite": "moyenne", ...}

# Mettre à jour une tâche (partiel : un champ absent conserve sa valeur ; null efface description / dateEcheance / responsableId / sprintId, mais pas priorite / colonneId, obligatoires)
curl -b cookies.txt -X PUT -H "Content-Type: application/json" \
     -d '{"titre":"Ma tâche (maj)"}' http://localhost/api/taches/1

# Supprimer une tâche
curl -b cookies.txt -X DELETE http://localhost/api/taches/1
# → 200 {"ok": true}
```

À noter :

- `responsableId` doit être un utilisateur existant membre du projet, et `sprintId` / `colonneId` appartenir au projet, sinon 422 ; sans `colonneId`, la première colonne du projet est utilisée (défaut du board web).
- La suppression d'un sprint conserve ses tâches (orphelines, comptées dans la réponse) ; celle d'un projet supprime ses tâches (comptées dans `supprimees`), mêmes cascades que le web.
- Les tests fonctionnels de l'API : `tests/Functional/Api/ApiProjetTest.php`, `ApiSprintTest.php`, `ApiTacheTest.php`.

## Tests

Vérifier que la connexion en environnement de test désigne `app_test` avec la configuration par défaut. Doctrine ajoute le suffixe automatiquement. Préparer la base dédiée avant d’exécuter les suites unitaires et fonctionnelles de [PHPUnit](phpunit.dist.xml).

```bash
php bin/console doctrine:database:create --env=test --if-not-exists
php bin/console doctrine:migrations:migrate --env=test --no-interaction
php bin/phpunit
```

## Liens utiles

| Ressource | Lien |
| --- | --- |
| Sujet de la SAÉ | [Seafile](https://seafile.unistra.fr/f/12f859b7410a41998445/) |
| Consignes | [Moodle](https://moodle.unistra.fr/mod/page/view.php?id=924629) |
| Compétence Développer | [Moodle](https://moodle.unistra.fr/mod/page/view.php?id=924692) |
| Tableau du groupe | [Trello](https://trello.com/b/rvSxCZmB/sae-501-groupe-1) |
| Maquettes | [Figma](https://www.figma.com/design/btTY0XbJEY0HtzCngseaqy/SAE-501) |
| Personas et scénarios | [Canva](https://canva.link/9s4ph4zigrlclda) |
| Parcours utilisateurs | [Miro](https://miro.com/app/board/uXjVHnARO1Q=/) |
| Documents du groupe | [Google Drive](https://drive.google.com/drive/folders/1u6xIXo0MVPop1kf2Vjhb-7gQ2f5RB7kk) |
| Cahier des charges | [Google Docs](https://docs.google.com/document/d/1Nz-hKygZUWogb7L0bw-gSiB2TXUpg1CK5swkZ9rbiVg/edit) |
| Documentation technique | [Google Docs](https://docs.google.com/document/d/173DL7AQIPCEOXJeA089kEc1s14l__VvHqAguPhTLsxk/edit) |
| Application en ligne | [Plesk](https://soares.etu.mmi-unistra.fr/SAE-501-Groupe-1/connexion) |
| Dépôts du groupe | [GitLab](https://git.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1) |
| Diagramme BDD | [dbdiagram.io](https://dbdiagram.io/d/SAE-501-6aa947c1fe722b4a39f78d6b) |
| Schéma versionné | [SQL](docs/sql/schema.sql) |
| Documentation livrée | [PDF](docs/SAE501_Doc_Groupe_1.pdf) |

## Assistants de développement et BMAD

Les assistants sont facultatifs. Ouvrir la racine du [workspace](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace) pour utiliser BMAD 7 en mode `polyrepo`. Suivre [l’installation commune](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/README.md#assistants-de-développement-et-bmad) une seule fois pour les deux applications.

| Assistant | Compétences à la racine du workspace |
| --- | --- |
| Codex, Antigravity et OpenCode | `.agents/skills/` |
| Claude Code | `.claude/skills/` |

Lire le [guide du projet](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/SAE501%20-%20Gestion%20de%20Projet%20-%20Groupe%201/AGENTS.md), puis [AGENTS.md](AGENTS.md) et les [sept règles locales](rules/). En ouverture autonome, [OpenCode](opencode.json) charge ces consignes. Vérifier les sources avec `opencode debug config` depuis le dépôt.

### Réglages locaux et BMAD Loop

Depuis la racine du workspace, vérifier `npx bmad-method status`. Les préférences personnelles vont dans `_bmad/custom/config.user.toml`. Les travaux de cette application vont dans `_bmad-output/gestion-projet/`. Pour BMAD Loop sous Codex, suivre `bmad-loop-setup`, contrôler `bmad-loop validate` et respecter les [validations humaines](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/sae-501-workspace/-/blob/main/AGENTS.md#bmad-loop).

## Participer

Lire le [guide de contribution](CONTRIBUTING.md) et le [code de conduite](CODE_OF_CONDUCT.md). Pour une difficulté d'installation, consulter [l'aide](SUPPORT.md). Pour un incident sensible, utiliser la [procédure de sécurité](SECURITY.md).

Synchroniser le fork autorisé avec `git pull --ff-only` et publier sur son `main` après validation. Vérifier les tests PHP. Ouvrir une merge request vers le [Main](https://gitlab.unistra.fr/BUT-DW-Projects-SOARES/sae-501-groupe-1/application-de-gestion-de-projets-collaboratifs-main) du groupe. Seul son `main` déclenche le déploiement sur Plesk. Contrôler le job `deploy` dans la [CI GitLab](.gitlab-ci.yml), puis ouvrir [l’application](https://soares.etu.mmi-unistra.fr/SAE-501-Groupe-1/connexion).

## Contributeurs

Groupe 1 (SAÉ 501)

- Florian SEITZ
- Daniels SOARES

## Licence

Travail étudiant réalisé à l’IUT de Haguenau, Université de Strasbourg. [Tous droits réservés](LICENSE). Les composants tiers conservent leurs licences respectives.
