#!/bin/bash
# Déploiement serveur (CD), exécuté en SSH par le job CI "deploy" après le
# rsync du code vers app-sae501/. La copie opérationnelle vit à la racine de
# app-sae501/, hors du docroot; deploy/deploy.sh (sous git) est la source de
# vérité, recopiée à chaque déploiement. Étapes (serveur): composer, cache +
# assets, migrations, rsync public/ -> docroot, écrit de .deployed-sha. Erreur
# = code non zéro (job rouge = non déployé). Le .env de production n'est jamais
# touché (exclu du rsync).
set -eu

SHA="${1:-}"
[ -n "$SHA" ] || { echo "ERREUR: pas de SHA fourni (attendu en 1er argument)"; exit 1; }

VHOST=/var/www/vhosts/soares.etu.mmi-unistra.fr
APP=$VHOST/app-sae501
WEB=$VHOST/httpdocs/SAE-501-Groupe-1
LOG=$APP/deploy.log
export PATH=$VHOST/.phpenv/shims:/usr/local/bin:/usr/bin:/bin

cd "$APP"

# stdout = log du job CI; append fichier = historique serveur (best-effort).
log() {
    local m="[$(date '+%Y-%m-%d %H:%M:%S')] $1"
    echo "$m"
    echo "$m" >> "$LOG" 2>/dev/null || true
}

log "=== deploiement de $SHA (runner -> SSH) ==="

# 1. Dépendances de production.
composer install --no-dev --no-interaction

# 2. Cache + assets (compilés en prod).
php bin/console cache:clear --env=prod
php bin/console asset-map:compile --env=prod --no-interaction

# 3. Migrations (conditionnelles).
if [ -n "$(ls migrations/*.php 2>/dev/null)" ]; then
    php bin/console doctrine:migrations:migrate --no-interaction --env=prod
else
    log "Aucune migration commitée : étape passée."
fi

# 4. Docroot : public/ (assets compilés inclus) + front controller.
#    Le --delete retire les fichiers orphelins du docroot (ex. l'ancien
#    deploy.php, endpoint du webhook retiré lors de la bascule CI/CD).
rsync -a --delete "$APP/public/" "$WEB/"
cp "$APP/deploy/index.php" "$WEB/index.php"

# 5. Traçabilité.
echo "$SHA" > "$APP/.deployed-sha"
log "DEPLOIEMENT OK ($SHA) -> $WEB"
