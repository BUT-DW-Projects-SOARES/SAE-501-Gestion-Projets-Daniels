# Installation, vérification et livraison

Version 1.0.0 | Mise à jour le 15 décembre 2026

## Git

Avant chaque changement, vérifier `git status -sb`, `git branch -vv` et les distants. Identifier le dépôt de travail autorisé et mettre sa branche `main` à jour avec `git pull --ff-only`. Préserver le travail local et traiter toute divergence avant de continuer.

Vérifier l'identité du contributeur actif avec `git var GIT_AUTHOR_IDENT`. Utiliser la configuration locale pour toute correction confirmée. Après chaque changement, relire `git diff` et `git diff --cached`, exécuter `git diff --cached --check`, committer les seuls changements de la tâche puis pousser directement sur `main` du dépôt de travail autorisé. Ne pas forcer le push. Vérifier le pipeline du bon projet.

## Installation

Suivre le [README](../README.md#installation) pour PHP 8.2 ou supérieur, Composer et MariaDB ou MySQL. Exécuter `composer install` puis `php bin/console importmap:install`. Démarrer avec `symfony server:start` pour servir les ressources AssetMapper en développement. Sous Windows, exécuter les scripts PHP avec `php`, y compris `php bin/phpunit`.

## Tests

Vérifier que l'environnement de test résout une base distincte suffixée `_test` avant toute migration ou insertion. Avec la configuration locale par défaut, le développement utilise `app` et les tests `app_test`. Utiliser `--env=test` pour les commandes Symfony de test. Ne jamais partager la même base entre suites concurrentes.

| Périmètre | Contrôles |
| --- | --- |
| Documentation et outils | Liens, commandes, JSON, chargement des consignes et `git diff --check` |
| PHP et services | `php -l` sur les fichiers PHP modifiés, `php bin/console lint:container --env=test` |
| Twig et interface | `php bin/console lint:twig templates --env=test`, vérifier les vues et la navigation Turbo |
| Doctrine | `php bin/console doctrine:migrations:migrate --env=test --no-interaction` puis `php bin/console doctrine:schema:validate --env=test` |
| Comportements | `php bin/phpunit --filter NomDuTest` puis `php bin/phpunit` |

Organiser les tests par domaine dans `tests/Unit/` et `tests/Functional/` (Api, Admin, Home, Security). Réutiliser `ProjetTestFixturesTrait` quand il s'applique. Garder les contrôles des dépréciations, notices et avertissements de [PHPUnit](../phpunit.dist.xml).

## Démonstration et CI

La migration `Version20260923120000` crée les trois comptes absents. Utiliser `app:seed-users` pour les recréer ou les actualiser et `app:seed-demo` pour le projet de présentation avec ses dates relatives. Réserver `--reset` à une remise à zéro explicitement demandée.

La [CI GitLab](../.gitlab-ci.yml) exécute le job `test` avec PHP 8.3, MariaDB, les migrations présentes et PHPUnit. Seul le `main` du projet groupe `59576` déclenche le déploiement réel. Vérifier le résultat de `deploy` avant d'annoncer la publication. Le transfert rsync vers Plesk précède [deploy.sh](../deploy/deploy.sh) via SSH. Conserver Composer, le cache, les assets, les migrations et la racine web. Préserver la purge quotidienne à 03 h 15 et le traitement des échéances dans `deploy/`.
