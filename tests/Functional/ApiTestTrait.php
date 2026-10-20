<?php

namespace App\Tests\Functional;

use App\Entity\Utilisateur;
use Symfony\Component\HttpFoundation\Response;

/**
 * Aides communes des tests API JSON : setup du client (sans connexion
 * automatique, l'auth est pilotée en JSON par les tests), login /api/login,
 * requêtes JSON et décodage du corps de réponse.
 */
trait ApiTestTrait
{
    use ProjetTestFixturesTrait;

    /**
     * Client de test (sans reboot du kernel) et compte "chef", sans session :
     * les tests s'authentifient explicitement via POST /api/login.
     */
    private function setUpApiFixtures(string $prefixeNom): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->chef = $this->createUser('Chef', $prefixeNom.$this->runId, [Utilisateur::ROLE_MEMBRE]);
    }

    /**
     * POST /api/login en JSON : 200 + {"ok": true} si valables,
     * 401 + {"erreur": "Identifiants invalides."} sinon.
     */
    private function apiLogin(string $email, string $password): Response
    {
        $this->client->request(
            'POST',
            '/api/login',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['email' => $email, 'password' => $password]),
        );

        return $this->client->getResponse();
    }

    /**
     * Requête JSON vers l'API : corps encodé en JSON quand fourni
     * (GET / DELETE sans corps), content-type application/json.
     */
    private function apiRequest(string $method, string $uri, ?array $corps = null): Response
    {
        $serveur = [];
        $contenu = null;

        if (null !== $corps) {
            $serveur['CONTENT_TYPE'] = 'application/json';
            $contenu = json_encode($corps);
        }

        $this->client->request($method, $uri, [], [], $serveur, $contenu);

        return $this->client->getResponse();
    }

    /**
     * Corps de réponse en tableau associatif (JSON UTF-8).
     *
     * @return array<string, mixed>|mixed
     */
    private function corpsJson(Response $reponse): mixed
    {
        return json_decode((string) $reponse->getContent(), true);
    }
}
