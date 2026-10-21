<?php

namespace App\Tests\Functional\Api;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Service\Projet\ProjetService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * API JSON des projets: login, 401 anonyme, listes, création (chef + colonnes), 422 par champ, gardes, update, suppression, corps non JSON.
 */
final class ApiProjetTest extends WebTestCase
{
    use ApiTestTrait;

    private const PASSWORD = 'test-api-projets';

    protected function setUp(): void
    {
        $this->setUpApiFixtures('ApiP');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    public function testLoginOkEstablishesTheJsonSession(): void
    {
        $reponse = $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['ok' => true], $this->corpsJson($reponse));

        // La session établie autorise les routes /api.
        $reponse = $this->apiRequest('GET', '/api/projets');
        $this->assertSame(200, $reponse->getStatusCode());
    }

    public function testLoginErreurReturnsTheSame401MessageWithoutSession(): void
    {
        $attendu = ['erreur' => 'Identifiants invalides.'];

        // Mot de passe faux.
        $reponse = $this->apiLogin($this->chef->getEmail(), 'mot-de-passe-faux');
        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame($attendu, $this->corpsJson($reponse));

        // Email inconnu (message identique, anti-énumération).
        $reponse = $this->apiLogin('inconnu.'.$this->runId.'@example.com', self::PASSWORD);
        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame($attendu, $this->corpsJson($reponse));

        // Compte bloqué (blocage admin, même message).
        $bloque = $this->createUser('Bloque', 'ApiPBloque'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $bloque->setBloque(true);
        $this->entityManager()->flush();

        $reponse = $this->apiLogin($bloque->getEmail(), self::PASSWORD);
        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame($attendu, $this->corpsJson($reponse));

        // Aucun des refus n'établit de session.
        $reponse = $this->apiRequest('GET', '/api/projets');
        $this->assertSame(401, $reponse->getStatusCode());
    }

    public function testAnonymousApiRequestReturnsJson401(): void
    {
        $reponse = $this->apiRequest('GET', '/api/projets');

        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertStringContainsString('json', (string) $reponse->headers->get('Content-Type'));
        $this->assertSame(['erreur' => 'Non authentifié. Connectez-vous via POST /api/login.'], $this->corpsJson($reponse));
    }

    public function testListReturnsTheMembersProjectsWithArchiveFlag(): void
    {
        $projetA = $this->createProjet('Projet Liste A '.$this->runId, $this->chef);
        $projetA->setDescription('Description A '.$this->runId);
        $projetA->setCouleur('#112233');
        $projetA->setDateDebut(new \DateTimeImmutable('2026-09-01'));
        $projetA->setDateFinPrevue(new \DateTimeImmutable('2026-12-01'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projetA, ProjetService::ROLE_CHEF_PROJET);

        $autre = $this->createUser('Autre', 'ApiPAutre'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projetB = $this->createProjet('Projet Liste B '.$this->runId, $autre, true);
        $this->createMembreProjet($this->chef, $projetB, 'membre');

        // Ce projet est invisible pour le chef (ni créateur ni membre).
        $projetC = $this->createProjet('Projet Liste C '.$this->runId, $autre);

        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);
        $reponse = $this->apiRequest('GET', '/api/projets');

        $this->assertSame(200, $reponse->getStatusCode());
        $liste = $this->corpsJson($reponse);
        $this->assertCount(2, $liste);

        $parId = [];
        foreach ($liste as $ligne) {
            $parId[$ligne['id']] = $ligne;
        }

        $this->assertArrayHasKey($projetA->getId(), $parId);
        $this->assertArrayHasKey($projetB->getId(), $parId);
        $this->assertArrayNotHasKey($projetC->getId(), $parId);

        // Champs d'une ligne : valeurs persistées + champ archive.
        $ligneA = $parId[$projetA->getId()];
        $this->assertSame('Projet Liste A '.$this->runId, $ligneA['nom']);
        $this->assertSame('Description A '.$this->runId, $ligneA['description']);
        $this->assertSame('#112233', $ligneA['couleur']);
        $this->assertSame('2026-09-01', $ligneA['dateDebut']);
        $this->assertSame('2026-12-01', $ligneA['dateFinPrevue']);
        $this->assertFalse($ligneA['archive']);
        $this->assertSame([
            'id' => $this->chef->getId(),
            'prenom' => 'Chef',
            'nom' => 'ApiP'.$this->runId,
        ], $ligneA['createur']);
        $this->assertTrue($parId[$projetB->getId()]['archive']);
    }

    public function testAdminListReturnsAllProjects(): void
    {
        $projetA = $this->createProjet('Projet Admin A '.$this->runId, $this->chef);
        $autre = $this->createUser('Autre', 'ApiPAdmin'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projetB = $this->createProjet('Projet Admin B '.$this->runId, $autre);

        $admin = $this->createUser('Admin', 'ApiPAdmin'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->apiLogin($admin->getEmail(), self::PASSWORD);
        $reponse = $this->apiRequest('GET', '/api/projets');

        $this->assertSame(200, $reponse->getStatusCode());
        // Les deux projets sont listes, dont celui d'un autre utilisateur.
        $ids = array_column($this->corpsJson($reponse), 'id');
        $this->assertContains($projetA->getId(), $ids);
        $this->assertContains($projetB->getId(), $ids);
    }

    public function testCreateReturns201WithChefLineAndDefaultColumns(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/projets', [
            'nom' => 'Projet Create '.$this->runId,
            'description' => 'Description create '.$this->runId,
            'couleur' => '#123456',
            'dateDebut' => '2026-09-01',
            'dateFinPrevue' => '2026-12-01',
        ]);

        $this->assertSame(201, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertIsInt($json['id']);
        $this->assertSame('Projet Create '.$this->runId, $json['nom']);
        $this->assertSame('Description create '.$this->runId, $json['description']);
        $this->assertSame('#123456', $json['couleur']);
        $this->assertSame('2026-09-01', $json['dateDebut']);
        $this->assertSame('2026-12-01', $json['dateFinPrevue']);
        $this->assertFalse($json['archive']);
        $this->assertSame($this->chef->getId(), $json['createur']['id']);
        $this->assertSame([
            'id' => $this->chef->getId(),
            'prenom' => 'Chef',
            'nom' => 'ApiP'.$this->runId,
            'role' => ProjetService::ROLE_CHEF_PROJET,
        ], $json['membres'][0]);

        // Colonnes par défaut du kanban (mêmes 3 colonnes que le web).
        $this->assertCount(3, $json['colonnes']);
        $this->assertSame([
            Colonne::TYPE_A_FAIRE,
            Colonne::TYPE_EN_COURS,
            Colonne::TYPE_FIN,
        ], array_column($json['colonnes'], 'type'));

        // Ligne membre chef en base (projet créé par l'app, suivi du nettoyage).
        $membres = $this->entityManager()
            ->createQuery('SELECT mp FROM App\Entity\MembreProjet mp WHERE mp.projet = :projet')
            ->setParameter('projet', $json['id'])
            ->getResult();
        $this->assertCount(1, $membres);
        $this->assertSame(ProjetService::ROLE_CHEF_PROJET, $membres[0]->getRole());
        $this->fixtureIds['projets'][] = $json['id'];
    }

    public function testCreateWithInvalidNameReturns422(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);
        $nbAvant = $this->nbProjets();

        $reponse = $this->apiRequest('POST', '/api/projets', ['nom' => '']);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Saisissez le nom du projet.', $this->corpsJson($reponse)['erreurs']['nom']);

        $reponse = $this->apiRequest('POST', '/api/projets', ['nom' => str_repeat('a', 151)]);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Le nom ne peut pas dépasser 150 caractères.', $this->corpsJson($reponse)['erreurs']['nom']);

        $this->assertSame($nbAvant, $this->nbProjets());
    }

    public function testCreateWithInversedDatesReturns422(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);
        $nbAvant = $this->nbProjets();

        $reponse = $this->apiRequest('POST', '/api/projets', [
            'nom' => 'Projet Dates '.$this->runId,
            'dateDebut' => '2026-12-01',
            'dateFinPrevue' => '2026-09-01',
        ]);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains(
            'La date de fin prévue doit être postérieure à la date de début.',
            $this->corpsJson($reponse)['erreurs']['dateFinPrevue'],
        );

        // Date formellement valide mais impossible (2026-02-30) : le contrôle
        // aller-retour de dateOuNull la refuse avant la base de données.
        $reponse = $this->apiRequest('POST', '/api/projets', [
            'nom' => 'Projet Date Impossible '.$this->runId,
            'dateDebut' => '2026-02-30',
        ]);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Date invalide.', $this->corpsJson($reponse)['erreurs']['dateDebut']);

        // Année 0 : valide en PHP mais hors borne DATE de MariaDB (min
        // 1000-01-01), refusée avant le 500 de la base.
        $reponse = $this->apiRequest('POST', '/api/projets', [
            'nom' => 'Projet Date Annee '.$this->runId,
            'dateDebut' => '0000-01-01',
        ]);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Date invalide.', $this->corpsJson($reponse)['erreurs']['dateDebut']);

        // Aucune ressource créée par les trois refus.
        $this->assertSame($nbAvant, $this->nbProjets());
    }

    public function testCreateWithNonHexColorReturns422(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/projets', [
            'nom' => 'Projet Couleur '.$this->runId,
            'couleur' => 'bleu',
        ]);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('La couleur doit être au format #rrggbb.', $this->corpsJson($reponse)['erreurs']['couleur']);
    }

    public function testGetByNonMemberReturns403(): void
    {
        $autre = $this->createUser('Autre', 'ApiPGuard'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Projet Guard '.$this->runId, $autre);
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('GET', '/api/projets/'.$projet->getId());

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
    }

    public function testGetArchivedOrUnknownProjectReturns404(): void
    {
        $projet = $this->createProjet('Projet Archive '.$this->runId, $this->chef, true);
        $this->createMembreProjet($this->chef, $projet, ProjetService::ROLE_CHEF_PROJET);
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        // Archive : introuvable pour un membre (garde identique au web).
        $reponse = $this->apiRequest('GET', '/api/projets/'.$projet->getId());
        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Projet introuvable.'], $this->corpsJson($reponse));

        // Inconnu : même 404, le projet n'existe pas.
        $reponse = $this->apiRequest('GET', '/api/projets/9999999');
        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Projet introuvable.'], $this->corpsJson($reponse));
    }

    public function testPutByNonChefMemberReturns403AndChangesNothing(): void
    {
        $autre = $this->createUser('Autre', 'ApiPPut'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Projet Put '.$this->runId, $autre);
        $this->createMembreProjet($this->chef, $projet, 'membre');
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/projets/'.$projet->getId(), ['nom' => 'Projet Modifie '.$this->runId]);

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
        $this->assertSame('Projet Put '.$this->runId, $this->refind($projet)->getNom());
    }

    public function testPutByChefReturns200WithUpdatedProject(): void
    {
        $projet = $this->createProjet('Projet Put Chef '.$this->runId, $this->chef);
        $projet->setDescription('Description a effacer '.$this->runId);
        $projet->setDateFinPrevue(new \DateTimeImmutable('2026-12-01'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, ProjetService::ROLE_CHEF_PROJET);
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/projets/'.$projet->getId(), [
            'nom' => 'Projet Renomme '.$this->runId,
            'couleur' => '#ff0000',
            'dateDebut' => '2026-10-01',
        ]);

        $this->assertSame(200, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertSame('Projet Renomme '.$this->runId, $json['nom']);
        $this->assertSame('#ff0000', $json['couleur']);
        $this->assertSame('2026-10-01', $json['dateDebut']);
        // Corps complet : les champs absents reviennent à null.
        $this->assertNull($json['description']);
        $this->assertNull($json['dateFinPrevue']);
    }

    public function testPutWithInvalidBodyReturns422(): void
    {
        $projet = $this->createProjet('Projet Put 422 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, ProjetService::ROLE_CHEF_PROJET);
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/projets/'.$projet->getId(), ['nom' => null]);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Saisissez le nom du projet.', $this->corpsJson($reponse)['erreurs']['nom']);
    }

    public function testDeleteByChefCountsDeletedTasks(): void
    {
        $projet = $this->createProjet('Projet Delete '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, ProjetService::ROLE_CHEF_PROJET);
        $colonneA = $this->createColonne($projet, 'À faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $colonneFin = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);
        $this->createTache($colonneA, 'Tache A '.$this->runId, $this->chef);
        $this->createTache($colonneA, 'Tache B '.$this->runId, $this->chef);
        $this->createTache($colonneFin, 'Tache C '.$this->runId, $this->chef);
        $this->createSprint($projet, 'Sprint Delete '.$this->runId, new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2026-09-14'));
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('DELETE', '/api/projets/'.$projet->getId());

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['supprimees' => ['taches' => 3]], $this->corpsJson($reponse));

        // Cascades identiques au web : projet, colonnes, sprints et tâches partis.
        $em = $this->entityManager();
        $this->assertNull($em->find(Projet::class, $projet->getId()));
        $this->assertSame(0, $em->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = :id')
            ->setParameter('id', $projet->getId())
            ->getSingleScalarResult());
        $this->assertSame(0, $em->createQuery('SELECT COUNT(s.id) FROM App\Entity\Sprint s WHERE s.projet = :id')
            ->setParameter('id', $projet->getId())
            ->getSingleScalarResult());
    }

    public function testDeleteByNonChefMemberReturns403(): void
    {
        $autre = $this->createUser('Autre', 'ApiPDelete'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Projet Delete 403 '.$this->runId, $autre);
        $this->createMembreProjet($this->chef, $projet, 'membre');
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('DELETE', '/api/projets/'.$projet->getId());

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
        $this->assertNotNull($this->refind($projet));
    }

    public function testCreateWithEmptyObjectBodyReturns422(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);
        $nbAvant = $this->nbProjets();

        // Objet JSON vide {} : corps valide (plus de 400), le nom absent
        // renvoie une 422 par champ.
        $this->client->request('POST', '/api/projets', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        $reponse = $this->client->getResponse();

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Saisissez le nom du projet.', $this->corpsJson($reponse)['erreurs']['nom']);

        $this->assertSame($nbAvant, $this->nbProjets());
    }

    public function testCreateWithNonJsonBodyReturns400(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);
        $nbAvant = $this->nbProjets();

        // Corps hors JSON.
        $this->client->request('POST', '/api/projets', [], [], ['CONTENT_TYPE' => 'application/json'], 'nom=Projet&json=casse');
        $reponse = $this->client->getResponse();
        $this->assertSame(400, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Le corps de la requête doit être un JSON valide.'], $this->corpsJson($reponse));

        // Corps JSON sans objet (tableau).
        $this->client->request('POST', '/api/projets', [], [], ['CONTENT_TYPE' => 'application/json'], '[1, 2, 3]');
        $reponse = $this->client->getResponse();
        $this->assertSame(400, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Le corps de la requête doit être un JSON valide.'], $this->corpsJson($reponse));

        $this->assertSame($nbAvant, $this->nbProjets());
    }

    /**
     * Nombre de lignes projet, pour comparer avant/après un refus : la
     * base app_test persiste entre les exécutions.
     */
    private function nbProjets(): int
    {
        return (int) $this->entityManager()->createQuery('SELECT COUNT(p.id) FROM App\Entity\Projet p')->getSingleScalarResult();
    }
}
