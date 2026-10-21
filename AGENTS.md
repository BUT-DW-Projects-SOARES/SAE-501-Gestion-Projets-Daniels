<!-- bmad:context -->
<!-- Verified 2026-10-21 against dd8e48b. Managed by bmad-project-context; edits inside this block are replaced on refresh. Keep anything you want preserved outside the markers. -->

## Gestion de projets collaboratifs (SAE 501)

Application web de gestion de projets collaboratifs (sprints, kanban, tâches) — SAE 501 BUT MMI, Université de Strasbourg. Symfony 7.4, PHP ≥ 8.2, Twig, Doctrine 3, MariaDB, Turbo + Stimulus, Messenger, Bootstrap 5 (CSS + JS via CDN, global dans le layout). Sujet, modèle de données (dbdiagram), maquettes (Figma) et backlog (Trello) : section « Liens utiles » du README.

## Policy

- Cycle de travail : avant chaque changement, `git pull` pour mettre le dépôt à jour ; après chaque changement, commit puis push direct sur `main` (le job CI `test` est la porte, `deploy` déploie sur `main`).
- RGPD (sujet §4c) : ne collecter que les données personnelles strictement nécessaires ; suppression d'un utilisateur = anonymisation côté application (les FK vers `utilisateur` restent restreintes, pas de `ON DELETE SET NULL`) ; sécurité alignée sur le top 10 OWASP (§4d).

## Where things are

- Reference contract: 
  - _bmad-output/specs/spec-gestion-projets-collaboratifs/SPEC.md (CAP-4)
  - its companions : user-flows.md, permissions.md, personas.md,
    stretch-features.md (to read in context)
- Routes (aucune route à la racine) : `/home/dashboard` (`app_dashboard`, redirige vers le premier projet actif) + `/home/dashboard/projet-{id}`, `/home/kanban` (+ `projet-{id}` + POST de déplacement), `/home/gestion-projets`, `/home/sprints` + `/home/roadmap` (+ `projet-{id}` + POST de déplacement), `/home/notifications` (page notifications in-app + réglages, CAP-7), `/connexion` + `/inscription` + `/deconnexion` (`app_security_*`, form_login + formulaire Symfony, mot de passe oublié / réinitialisation, validation de compte), `/invitation/{token}`, `/admin/*` (dashboard, users, projects, notifications, config ; `ROLE_ADMIN`), `/sitemap` + `/mentions-legales` (`app_site_*`), `/api/*` (login, projets, sprints, taches ; section « API » du README) ; 16 tables en `migrations/` commitées (socle/collaboration/bonus).
- Structure du code (rangement 2026-10) : `src/Controller/` en `Admin/`, `Api/` (ApiBaseController à la racine + un sous-dossier par ressource `Projet/`, `Sprint/`, `Tache/`, `Login/`), `Home/` (HomeController + BoardController, base des boards kanban/sprints, à la racine + un sous-dossier par feature `Kanban/`, `Sprints/`, `Roadmap/`, `Projets/`, `Invitation/`, `Notifications/`), `Security/`, `Site/` ; `src/Service/` en `Admin/` (+ `Exception/`), `Api/`, `Board/`, `Common/`, `Dashboard/`, `Invitation/`, `Mail/`, `Notification/`, `Projet/`, `Sprint/`, `Tache/` ; `tests/Functional/` en `Api/`, `Admin/`, `Home/` (sous-dossiers par feature, `ProjetTestFixturesTrait` à la racine de `Functional/`), `Security/` ; JS dans `assets/js/` (entrée `app.js` + `core/` + `features/` + `controllers/` avec `controllers.json`), CSS découpé en partiels par zone dans `assets/styles/` importés depuis l'entrée, Stimulus branché par `config/packages/stimulus.yaml`.
- Référence du modèle de données : dbdiagram.io (lien README) — caler entités et migrations dessus, ne pas inventer de schéma divergent.
- Sécurité : provider entité (`Utilisateur`, identifiant `email`), form_login `/connexion` (champ `email`, token CSRF `authenticate`), déconnexion `/deconnexion` (token `logout`), inscription `/inscription` (formulaire Symfony, token `submit`, rôle `ROLE_MEMBRE` + connexion immédiate) ; `access_control` : `/admin` → `ROLE_ADMIN`, `/api/` → `IS_AUTHENTICATED_FULLY`, app → `IS_AUTHENTICATED_REMEMBERED` (session ou cookie « Se souvenir de moi », remember-me signé sans table), le reste public. Comptes de démo : créés par la migration `migrations/Version20260923120000` (insertion uniquement si l'e-mail est absent) ; `php bin/console app:seed-users` pour les recréer / mettre à jour sur une base existante (mot de passe documenté dans le README). Le projet de démonstration (colonnes, sprints, tâches) est créé par `php bin/console app:seed-demo` sur ces mêmes comptes ; ses dates sont relatives au jour d'exécution, le relancer avec `--reset` pour rajeunir le burndown, les sprints et les retards (par ex. avant une présentation).
- Scripts de déploiement : `deploy/` — CI/CD classique (job CI « deploy » : rsync du code vers le serveur Plesk, puis `deploy.sh` en SSH : composer / cache / assets / migrations / docroot) + purge quotidienne par cron Plesk (`purge-cron.sh`, 03:15) ; les copies opérationnelles (racine de `app-sae501/`) sont resynchronisées à chaque déploiement.

## Running and verifying

- Windows : `php bin/phpunit` — `bin/phpunit` est un wrapper PHP sans `.bat` ; de même `php bin/console …`.
- Serveur de dev : `symfony server:start` (CLI Symfony, alias `serve`) ; avec le simple `php -S`, les assets Asset Mapper ne sont pas servis en dev (page sans CSS/JS).
- CI GitLab : le job `test` (php 8.3 + MariaDB, `migrate` conditionnelle, puis `php bin/phpunit`) est la porte CI ; le job `deploy` déploie **vraiment** (rsync du code vers le serveur Plesk + `deploy.sh` en SSH : composer / cache / assets / migrations / docroot) mais uniquement sur le `main` du dépôt Main (gate `$CI_PROJECT_ID == "59576"` — détails dans les commentaires de `.gitlab-ci.yml`). Job deploy vert = déployé, rouge = non déployé.
- `phpunit.dist.xml` fait échouer toute dépréciation, notice ou warning dans `src/`.
- Bases locales : `app` (dev) + `app_test` (test, suffixe `_test` via `when@test`), compte `app` du `.env` — SQL de création dans le README (« Bases de données »). BDD prod sur le serveur Plesk (`.env` hors dépôt, `localhost:3306` côté serveur).

## Conventions that differ from defaults

- Le CSS est chargé par le JS : importer les nouvelles feuilles de style dans l'entrée `assets/js/app.js` (asset mapper, strict en dev) ; le CSS d'appli est découpé en partiels par zone dans `assets/styles/` (importés depuis l'entrée) — pas de `<link>` de CSS d'appli dans les templates, sauf les CDN dans le `head` de `layout.html.twig` : police bootstrap-icons + Bootstrap 5 (CSS avant le bundle, JS bundle après l'importmap — les composants Bootstrap s'utilisent via les attributs `data-bs-*`, pas de toggle maison).
- Formulaires et Turbo utilisent le CSRF stateless : conserver les token ids `submit`/`authenticate`/`logout` (`config/packages/csrf.yaml`) à la création des formulaires.

<!-- /bmad:context -->

## Style des commentaires

Convention groupe (2026-10-19) : dans les commentaires et docblocks du code, jamais de long tiret (« — ») ; phrases courtes, ponctuation simple (deux-points, virgule, parenthèses). Pas de mentions de specs (type « spec-admin-config ») dans les commentaires. Commentaires très courts : 1 à 2 lignes max par commentaire, docblock de classe en 1 phrase, on supprime ce qui reprend le code ou l'évidence, on garde uniquement le « pourquoi » non évident (RGPD, sécurité, piège ORM). Typographie dans les commentaires : guillemets droits ("), jamais de guillemets français (« ») ; pas d'espace avant ; ni avant , (un ; ou une virgule selon le cas) ; pas de points de suspension (…).
