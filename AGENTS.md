<!-- bmad:context -->
<!-- Verified 2026-09-21 against 701b055. Managed by bmad-project-context; edits inside this block are replaced on refresh. Keep anything you want preserved outside the markers. -->

## Gestion de projets collaboratifs (SAE 501)

Application web de gestion de projets collaboratifs (sprints, kanban, tâches) — SAE 501 BUT MMI, Université de Strasbourg. Symfony 7.4, PHP ≥ 8.2, Twig, Doctrine 3, MariaDB, Turbo + Stimulus, Messenger. Sujet, modèle de données (dbdiagram), maquettes (Figma) et backlog (Trello) : section « Liens utiles » du README.

## Policy

- Push direct sur main ; `git pull` avant de travailler — le clone local était en retard d'un commit sur origin/main à la vérification.
- Pas de CI pour l'instant (le sujet l'exige, `.gitlab-ci.yml` à venir) — lancer `php bin/phpunit` avant de pousser.
- RGPD (sujet §4c) : ne collecter que les données personnelles strictement nécessaires ; sécurité alignée sur le top 10 OWASP (§4d).

## Where things are

- Squelette : unique route `app_home` sur `/home` (`src/Controller/HomeController.php`) ; aucune entité, migration ni test pour l'instant.
- Référence du modèle de données : dbdiagram.io (lien README) — caler entités et migrations dessus, ne pas inventer de schéma divergent.
- Sécurité en place holder : provider `users_in_memory`, `access_control` commentée (`config/packages/security.yaml`) — à remplacer dès le premier vrai User.

## Running and verifying

- Windows : `php bin/phpunit` — `bin/phpunit` est un wrapper PHP sans `.bat` ; de même `php bin/console …`.
- Serveur du groupe : `symfony server:run` (README liste aussi `php -S` et XAMPP).
- `phpunit.dist.xml` fait échouer toute dépréciation, notice ou warning dans `src/`.
- Les tests fonctionnels frappent une base au suffixe `_test` (`when@test` de doctrine.yaml) ; cette base n'existe pas encore — la créer avant d'écrire des tests fonctionnels.

## Conventions that differ from defaults

- Le CSS est chargé par le JS : importer les nouvelles feuilles de style dans `assets/app.js` — pas de balise stylesheet dans `base.html.twig`, et l'asset mapper est strict en dev.
- Formulaires et Turbo utilisent le CSRF stateless : conserver les token ids `submit`/`authenticate`/`logout` (`config/packages/csrf.yaml`) à la création des formulaires.

<!-- /bmad:context -->
