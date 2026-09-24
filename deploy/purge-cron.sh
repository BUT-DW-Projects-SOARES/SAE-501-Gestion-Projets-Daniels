#!/bin/bash
# ---------------------------------------------------------------------------
# Purge des comptes non validés expirés (spec-validation-compte) — cron Plesk.
#
# La purge est d'abord PLANIFIÉE (cette commande, tous les jours) ; le
# contrôle à l'accès (user_checker « CompteChecker » + listener
# « ConfinementListener ») n'en est que le secours entre deux ticks.
#
# Comptes visés : comptes d'inscription jamais validés par e-mail dans le
# délai (date_validation_expiration passée) — suppression PHYSIQUE (compte
# confiné, jamais utilisé : aucune donnée liée ; purge RGPD des
# inscriptions non confirmées). Après purge, il faut se réinscrire.
#
# Entrée cron Plesk (quotidien, tôt le matin) à ajouter sur le serveur —
# la COPIE OPÉRATIONNELLE vit à la racine de app-sae501/ (purge-cron.sh),
# hors du docroot ; la version sous git (deploy/purge-cron.sh) est la source
# de vérité et la copie opérationnelle est installée à chaque déploiement
# (deploy/deploy-cron.sh, étape 3bis) :
#   15 3 * * * /var/www/vhosts/soares.etu.mmi-unistra.fr/app-sae501/purge-cron.sh
#
# La journalisation rejoint purge.log (à côté de deploy.log).
# ---------------------------------------------------------------------------
set -eu

VHOST=/var/www/vhosts/soares.etu.mmi-unistra.fr
APP=$VHOST/app-sae501
LOG=$APP/purge.log
export PATH=$VHOST/.phpenv/shims:/usr/local/bin:/usr/bin:/bin

cd "$APP"

{
    echo "=== $(date '+%Y-%m-%d %H:%M:%S') purge des comptes non valides ==="
    php bin/console app:purge-comptes-non-valides --no-interaction --env=prod
} >> "$LOG" 2>&1
