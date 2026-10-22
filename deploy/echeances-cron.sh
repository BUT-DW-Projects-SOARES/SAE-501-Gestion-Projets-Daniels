#!/bin/bash
# Alertes echeance quotidiennes (cron Plesk, 07:00) : echeance_proche dans la
# fenetre effective du responsable (override utilisateur, sinon fenetre du
# projet) et echeance_retard au-dela ; one-shot par (tache, type). Copie
# operationnelle a la racine de app-sae501/, installee a chaque deploiement;
# deploy/echeances-cron.sh est la source de verite. Journalisation dans
# echeances.log (a cote de deploy.log / purge.log).
set -eu

VHOST=/var/www/vhosts/soares.etu.mmi-unistra.fr
APP=$VHOST/app-sae501
LOG=$APP/echeances.log
export PATH=$VHOST/.phpenv/shims:/usr/local/bin:/usr/bin:/bin

# Base publique de l'app (host + sous-dossier) : contexte de generation des
# URLs en CLI (routeur sans requete web), liens des notifications.
export DEFAULT_URI='https://soares.etu.mmi-unistra.fr/SAE-501-Groupe-1'

cd "$APP"

{
    echo "=== $(date '+%Y-%m-%d %H:%M:%S') alertes echeances ==="
    php bin/console app:notify-echeances --no-interaction --env=prod
} >> "$LOG" 2>&1
