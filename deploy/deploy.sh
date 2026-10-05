#!/bin/bash
# ---------------------------------------------------------------------------
# Déploiement serveur (CD) — CI/CD CLASSIQUE, déclenché par le job CI « deploy ».
#
# Le runner rsync le code du commit vers app-sae501/ (job deploy, étape 1),
# puis exécute ce script en SSH (étape 2). La COPIE OPÉRATIONNE du script vit à
# la racine de app-sae501/ (deploy.sh), hors du docroot ; la version sous git
# (deploy/deploy.sh) est la source de vérité et rafraîchit la copie à chaque
# déploiement (job deploy, étape 2 : cp + mv atomique, le script en cours
# d'exécution garde son ancien inode).
#
# Étapes (toutes sur le SERVEUR, PHP/DB locaux) :
#   1. composer install (dépendances prod) ;
#   2. cache:clear + asset-map:compile (env prod — les assets sortent compilés
#      dans public/assets/, sinon les URLs hachées de l'asset-mapper renvoient 404) ;
#   3. doctrine:migrations:migrate (conditionnelle) ;
#   4. rsync public/ → docroot (assets inclus) + front controller (deploy/index.php) ;
#   5. traçabilité : écrit .deployed-sha (SHA du commit déployé).
#
# Toute erreur → sortie non zéro → le job CI « deploy » est rouge (non déployé).
# Le .env de production (app-sae501/.env) n'est JAMAIS touché (exclu du rsync).
# ---------------------------------------------------------------------------
set -eu

SHA="${1:-}"
[ -n "$SHA" ] || { echo "ERREUR: pas de SHA fourni (attendu en 1er argument)"; exit 1; }

VHOST=/var/www/vhosts/soares.etu.mmi-unistra.fr
APP=$VHOST/app-sae501
WEB=$VHOST/httpdocs/SAE-501-Groupe-1
LOG=$APP/deploy.log
export PATH=$VHOST/.phpenv/shims:/usr/local/bin:/usr/bin:/bin

cd "$APP"

# stdout = log du job CI ; append fichier = historique serveur (best-effort).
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
