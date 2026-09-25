#!/bin/bash
# ---------------------------------------------------------------------------
# Déploiement serveur (CD) — lancé par le cron Plesk (toutes les minutes).
#
# La COPIE OPÉRATIONNE du script vit à la racine de app-sae501/ (deploy-cron.sh),
# hors du docroot ; la version sous git (deploy/deploy-cron.sh) est la source de
# vérité et met à jour la copie opérationne à chaque déploiement (étape 3bis).
#
# Chaîne :
#   1. lit .deploy-queue (écrite par le webhook GitLab via deploy/deploy.php) ;
#   2. ne déploie que si le JOB CI « test » du commit est VERT (API GitLab
#      publique) — on lit le job, pas le pipeline, qui contient aussi le job
#      deploy (lui-même en attente du déploiement : une porte sur le pipeline
#      serait une boucle vicieuse) :
#        - vert        → enclenche le déploiement ;
#        - rouge       → abandonne, statut 'failed' signalé à GitLab, queue
#                        consommée (le commit n'est PAS déployé) ;
#        - en cours /
#          pas encore  → queue conservée, nouvelle tentative au tick suivant ;
#   3. télécharge l'archive du commit depuis l'API GitLab (repo public, accès
#      anonyme), resynchronise app-sae501 et le docroot (public/), puis
#      composer / cache:clear / migrations (conditionnelles) ;
#   4. signale le statut de prod à GitLab (API Deployments) : chaque commit
#      apparaît dans l'UI GitLab avec son statut de déploiement (running →
#      success / failed), environnement « production ». Chaque déploiement
#      enclenché porte un tag de version deploy-<sha8> dans le dépôt.
#
# En cas d'échec le long du déploiement, la queue est conservée et retentée au
# tick suivant ; l'historique complet est dans deploy.log.
#
# Le fichier .deploy-lock (flock) garantit qu'une seule instance du script
# tourne à la fois : un déploiement long (rsync, composer) peut chevaucher le
# tick suivant, et le planificateur peut en outre déclencher la crontab deux
# fois d'affilée — deux rsync --delete simultanés sur les mêmes arbres
# faisaient échouer le déploiement (fichiers « vanished », code 24).
# ---------------------------------------------------------------------------
set -eu

VHOST=/var/www/vhosts/soares.etu.mmi-unistra.fr
APP=$VHOST/app-sae501
WEB=$VHOST/httpdocs/SAE-501-Groupe-1
GITLAB_API=https://git.unistra.fr/api/v4
PROJECT_ID=59576   # dépôt d'intégration Main
ENV_NAME=production
LOG=$APP/deploy.log
export PATH=$VHOST/.phpenv/shims:/usr/local/bin:/usr/bin:/bin

cd "$APP"

# Verrou : une seule instance à la fois. L'instance concurrente quitte
# immédiatement sans toucher à la queue (le tick suivant reprendra).
exec 9>"$APP/.deploy-lock"
flock -n 9 || exit 0

# --- Helpers ---------------------------------------------------------------

# Token d'API GitLab (créé dans l'UI, stocké HORS du repo — cf .gitlab-token).
GITLAB_TOKEN=""
[ -f .gitlab-token ] && GITLAB_TOKEN=$(tr -d '[:space:]' < .gitlab-token)

log() {
    echo "$1" >> "$LOG"
    echo "$1"
}

# Statut du job « test » du pipeline le plus récent du commit (API publique,
# pas de token requis). C'est le JOB test qui fait foi, pas le pipeline : le
# pipeline inclut le job deploy, lui-même en attente du déploiement — lire la
# porte sur le statut du pipeline serait une boucle vicieuse.
ci_test_status() {
    local pid
    pid=$(curl -fsSL --max-time 15 \
        "$GITLAB_API/projects/$PROJECT_ID/pipelines?sha=$SHA&per_page=1&order_by=id&sort=desc" 2>/dev/null \
        | sed -n 's/^\[{"id":\([0-9]\{1,\}\).*/\1/p' | head -1)
    [ -n "$pid" ] || return 0
    curl -fsSL --max-time 15 \
        "$GITLAB_API/projects/$PROJECT_ID/pipelines/$pid/jobs?per_page=50" 2>/dev/null \
        | sed -n 's/.*"status":"\([a-z]*\)","stage":"test","name":"test".*/\1/p' | head -1
}

# Signale un statut de déploiement à GitLab (API Deployments) — visible dans
# l'UI (Operations > Deployments + environnement production). Un seul
# enregistrement par commit : le POST crée l'enregistrement (statut initial)
# et son id est conservé dans .deploy-id (hors repo, exclu du rsync) pour les
# mises à jour suivantes du même commit (running → success / failed). Pas de
# recherche côté API : le filtre external_id n'est pas fiable sur cette
# instance (il renvoyait toute la liste).
# Best-effort : token absent ou API injoignable = avertissement dans le log,
# le déploiement lui-même n'est JAMAIS bloqué pour cela.
report_deployment() {
    local status="$1"
    if [ -z "$GITLAB_TOKEN" ]; then
        log "INFO: pas de token GitLab API (.gitlab-token) — statut '$status' non signale."
        return 0
    fi
    local id="" fsha="" fid=""
    if [ -f .deploy-id ]; then
        read -r fsha fid < .deploy-id
        if [ "$fsha" = "$SHA" ]; then
            id="$fid"
        fi
    fi
    if [ -n "$id" ]; then
        curl -fsSL --max-time 15 -X PUT -H "Authorization: Bearer $GITLAB_TOKEN" \
            -d "status=$status" -d "force_external_status=true" \
            "$GITLAB_API/projects/$PROJECT_ID/deployments/$id" >/dev/null 2>&1 \
            || log "WARN: mise a jour du statut GitLab (id $id) echouee (deploiement non bloque)."
    else
        local resp refname tagbool
        if [ "$status" = "running" ]; then
            # Deploiement en cours : on versionne le commit par un tag
            # deploy-<sha8> (traçabilité dans GitLab) et on reference le
            # deployment dessus. Creation de tag idempotente : s'il existe
            # deja (retente), l'erreur est tolerée.
            refname="deploy-${SHA:0:8}"
            tagbool=true
            curl -fsSL --max-time 15 -X POST -H "Authorization: Bearer $GITLAB_TOKEN" \
                -d "tag_name=$refname" -d "ref=main" \
                -d "message=Deployment prod de ${SHA:0:8} (CD webhook)" \
                "$GITLAB_API/projects/$PROJECT_ID/repository/tags" >/dev/null 2>&1 || true
        else
            # Statut 'failed' avant tout deploiement (pipeline rouge) :
            # pas de tag, le deployment pointe sur main.
            refname="main"
            tagbool=false
        fi
        # API GitLab : 'ref' = nom de la branche OU du tag, 'tag' = boolean
        # (true si le ref est un tag) — les deux sont obligatoires.
        resp=$(curl -fsSL --max-time 15 -X POST -H "Authorization: Bearer $GITLAB_TOKEN" \
            -d "sha=$SHA" -d "ref=$refname" -d "tag=$tagbool" -d "status=$status" \
            -d "environment=$ENV_NAME" -d "external_id=$SHA" \
            -d "force_external_status=true" \
            "$GITLAB_API/projects/$PROJECT_ID/deployments" 2>/dev/null) \
            || { log "WARN: creation du statut GitLab echouee (deploiement non bloque)."; return 0; }
        # Le id du deployment est le PREMIER "id" de la reponse JSON : on
        # ancre au debut de l'objet (un sed '.*' glouton capturait le
        # dernier id — celui de l'objet environnement imbrique).
        id=$(printf '%s' "$resp" | sed -n 's/^\s*{"id":\([0-9]\{1,\}\).*/\1/p')
        if [ -n "$id" ]; then
            printf '%s %s\n' "$SHA" "$id" > .deploy-id
        else
            log "WARN: reponse GitLab sans id — statut '$status' peut-etre non enregistre (deploiement non bloque)."
        fi
    fi
}

# Si le deploiement casse en cours, on signale 'failed' a GitLab
# (la queue est conservée → nouvelle tentative au tick suivant).
DEPLOY_ANNOUNCED=0
handle_error() {
    trap - ERR
    if [ "$DEPLOY_ANNOUNCED" -eq 1 ]; then
        report_deployment failed
        log "ERREUR: deploiement de $SHA a echoue en cours — statut 'failed' signale, queue conservee (nouvelle tentative au prochain tick)."
    fi
}
trap handle_error ERR

# --- File de déploiement ---------------------------------------------------

# Pas de demande en attente ? Rien à faire.
[ -f .deploy-queue ] || exit 0
SHA=$(sed -n 's/^sha=\([0-9a-f]\{40\}\)$/\1/p' .deploy-queue | head -1)
if [ -z "$SHA" ]; then
    rm -f .deploy-queue
    exit 0
fi

# Déjà déployé ? On consomme la queue.
LAST=$(cat .deployed-sha 2>/dev/null || echo none)
if [ "$SHA" = "$LAST" ]; then
    rm -f .deploy-queue
    exit 0
fi

# --- Porte CI : on ne déploie que si le pipeline du commit est vert --------

PS=$(ci_test_status)
case "$PS" in
    success)
        log "Job CI 'test' vert pour $SHA : deploiement enclenche."
        ;;
    failed|canceled)
        log "Job CI 'test' '$PS' pour $SHA : deploiement ABANDONNE (commit non deploye)."
        report_deployment failed
        rm -f .deploy-queue
        exit 0
        ;;
    "")
        log "Job CI 'test' pas encore visible pour $SHA : nouvelle tentative au prochain tick."
        exit 0
        ;;
    *)
        log "Job CI 'test' '$PS' pour $SHA : nouvelle tentative au prochain tick."
        exit 0
        ;;
esac

# --- Déploiement -----------------------------------------------------------

report_deployment running
DEPLOY_ANNOUNCED=1
{
    echo "=== $(date '+%Y-%m-%d %H:%M:%S') deploiement de $SHA ==="

    # 1. Archive du commit depuis l'API GitLab (dépôt public, accès anonyme).
    TMP=$(mktemp -d)
    trap 'rm -rf "$TMP"' EXIT
    curl -fsSL "$GITLAB_API/projects/$PROJECT_ID/repository/archive.tar.gz?sha=$SHA" -o "$TMP/app.tar.gz"
    tar -xzf "$TMP/app.tar.gz" -C "$TMP"
    # Le nom du dossier extrait varie selon la version de GitLab
    # (ex. <projet>-<sha>-<sha>) : on le cherche au lieu de le supposer.
    SRC=$(find "$TMP" -mindepth 1 -maxdepth 1 -type d -print -quit)
    [ -n "$SRC" ] && [ -f "$SRC/composer.json" ] || { echo "ERREUR: archive GitLab inattendue"; exit 1; }

    # 2. Application (sans .env ni var/ — les fichiers d'état du déploiement
    #    sont exclus pour survivre à la synchronisation. /deploy-cron.sh ancré
    #    à la racine : c'est la COPIE OPÉRATIONNE du script, hors de deploy/ —
    #    le rsync ne doit ni la remplacer ni la supprimer).
    rsync -a --delete \
        --exclude var/ --exclude .env \
        --exclude .deploy-queue --exclude .deployed-sha --exclude .deploy-secret \
        --exclude .deploy-id --exclude .gitlab-token --exclude deploy.log \
        --exclude .deploy-lock \
        --exclude /deploy-cron.sh \
        --exclude /purge-cron.sh \
        "$SRC/" "$APP/"

    # 3. Mise à jour de la copie opérationne du script (à la racine de
    #    APP, exclue du rsync) depuis la version du commit. mv = rename
    #    atomique : le script en cours d'exécution garde son ancien inode.
    #    Idem pour le script de purge des comptes non validés
    #    (spec-validation-compte), exécuté par son propre cron quotidien.
    cp "$APP/deploy/deploy-cron.sh" "$APP/deploy-cron.sh.new"
    mv "$APP/deploy-cron.sh.new" "$APP/deploy-cron.sh"
    cp "$APP/deploy/purge-cron.sh" "$APP/purge-cron.sh.new"
    mv "$APP/purge-cron.sh.new" "$APP/purge-cron.sh"

    # 4. Dépendances + cache + assets + migrations.
    #    Les assets (JS/CSS) sont servis compilés en prod : sans ce build, les
    #    URLs hachées de l'asset-mapper renvoient 404 (l'asset-mapper ne sert
    #    que virtuellement en dev). Les fichiers sortent dans public/assets/
    #    et sont copiés dans le docroot par le rsync de l'étape 5.
    #    Pas de --quiet : incident du 25/09 — un cache:clear qui échouait
    #    (variable d'env MAILER_DSN manquante en prod) restait invisible dans
    #    deploy.log à cause de ce flag, le déploiement a tourné en échec 15 h
    #    sans qu'on voie l'erreur.
    composer install --no-dev --no-interaction
    php bin/console cache:clear --env=prod
    php bin/console asset-map:compile --env=prod --no-interaction
    if [ -n "$(ls migrations/*.php 2>/dev/null)" ]; then
        php bin/console doctrine:migrations:migrate --no-interaction --env=prod
    else
        echo "Aucune migration commitée : étape passée."
    fi

    # 5. Docroot : public/ (assets compilés inclus) + front controller +
    #    déclencheur web.
    rsync -a --delete "$APP/public/" "$WEB/"
    cp "$APP/deploy/index.php" "$WEB/index.php"
    cp "$APP/deploy/deploy.php" "$WEB/deploy.php"

    echo "$SHA" > .deployed-sha
    report_deployment success
    echo "DEPLOIEMENT OK ($SHA) -> $WEB"
} >> "$LOG" 2>&1

# Succès : on consomme la queue. (Échec : le script est sorti avant —
# la queue restera en place pour le tick suivant.)
rm -f .deploy-queue
