#!/bin/bash
# Purge quotidienne (cron Plesk, 03:15) des comptes non validés expirés:
# suppression physique (compte confiné, aucune donnée liée, RGPD). Le contrôle
# à l'accès n'en est que le secours entre deux ticks. Copie opérationnelle à
# la racine de app-sae501/, installée à chaque déploiement; deploy/purge-cron.sh
# est la source de vérité. Journalisation dans purge.log (à côté de deploy.log).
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
