<?php

/*
 * Déclencheur de déploiement (CD) — appelé par le webhook GitLab (Push events)
 * du dépôt Main, uniquement pour les pushes vers main.
 *
 * Rôle : vérifier le token partagé, valider le SHA, puis enregistrer une
 * petite "queue" de déploiement. Le travail effectif (téléchargement du
 * code, rsync, composer, cache, migrations) est fait par deploy/deploy-cron.sh,
 * lancé par le cron Plesk — le webhook répond donc immédiatement.
 *
 * Sécurité (OWASP §4d) :
 *  - token comparé en temps constant (hash_equals), stocké HORS docroot
 *    (app-sae501/.deploy-secret, chmod 600) ; en production le token voyage
 *    dans l'URL du webhook (?t=…) sur HTTPS — l'instance GitLab locale ne
 *    supportant pas le secret_token des webhooks (cf plus bas) ;
 *  - SHA validé par regex, ref attendue exacte ;
 *  - aucun appel shell depuis ce script web.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$base       = dirname(__DIR__, 2) . '/app-sae501';
$secretFile = $base . '/.deploy-secret';
$queueFile  = $base . '/.deploy-queue';

if (!is_file($secretFile)) {
    http_response_code(500);
    echo json_encode(['error' => 'secret de deploiement introuvable sur le serveur']);
    exit;
}

$expected = trim((string) file_get_contents($secretFile));
// Le secret arrive soit dans l'URL (mode « ?t=… ») soit dans l'entête
// X-Gitlab-Token. Les deux sont acceptés : le mode URL est celui de prod,
// parce que cette instance GitLab 16.11 n'implante pas le champ
// secret_token des webhooks — le paramètre est silencieusement ignoré à la
// création ET à la mise à jour (vérifié le 21/09 : livraison bien reçue
// mais header X-Gitlab-Token absent, secret_token = None en API). L'entête
// standard reste acceptée pour les instances GitLab saines.
$token    = (string) ($_GET['t'] ?? $_SERVER['HTTP_X_GITLAB_TOKEN'] ?? '');

if ($expected === '' || !hash_equals($expected, $token)) {
    http_response_code(403);
    echo json_encode(['error' => 'token invalide']);
    exit;
}

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) {
    $body = [];
}

$ref = (string) ($body['ref'] ?? '');
$sha = (string) ($body['checkout_sha'] ?? '');

if ($ref !== 'refs/heads/main' || !preg_match('/^[0-9a-f]{40}$/', $sha)) {
    http_response_code(400);
    echo json_encode(['error' => 'payload inattendu (attendu : push vers main)']);
    exit;
}

if (false === file_put_contents($queueFile, "sha=$sha\n", LOCK_EX)) {
    http_response_code(500);
    echo json_encode(['error' => 'echec de la mise en file du deploiement']);
    exit;
}

echo json_encode(['status' => 'queued', 'sha' => substr($sha, 0, 8)]);
