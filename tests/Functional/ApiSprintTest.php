<?php

namespace App\Tests\Functional;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Utilisateur;
use App\Service\ProjetService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * API JSON des sprints (/api/sprints) : lecture membre ou admin avec
 * progression, écriture chef ou admin (403 du membre simple), 422 par champ,
 * gardes projet (403 non-membre, 404 archivé et inconnu), suppression avec
 * tâches orphelines comptées.
 */
final class ApiSprintTest extends WebTestCase
{
    use ApiTestTrait;

    private const PASSWORD = 'test-api-sprints';

    protected function setUp(): void
    {
        $this->setUpApiFixtures('ApiS');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * Projet actif avec ses 3 colonnes de kanban ; le chef est chef_projet,
     * le compte membre un membre simple.
     *
     * @return array{0: Projet, 1: Colonne, 2: Colonne, 3: Colonne, 4: Utilisateur}
     */
    private function setupKanban(string $nom): array
    {
        $projet = $this->createProjet($nom, $this->chef);
        $this->createMembreProjet($this->chef, $projet, ProjetService::ROLE_CHEF_PROJET);
        $colonneA = $this->createColonne($projet, 'À faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $colonneB = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $colonneC = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);
        $membre = $this->createUser('Membre', 'ApiSMembre'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');

        return [$projet, $colonneA, $colonneB, $colonneC, $membre];
    }

    public function testListWithoutProjectIdReturns422(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('GET', '/api/sprints');

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(['projetId' => ["Saisissez l'identifiant du projet."]], $this->corpsJson($reponse)['erreurs']);
    }

    public function testListByMemberReturnsSprintsWithProgression(): void
    {
        [$projet, $colonneA, $colonneB, $colonneC, $membre] = $this->setupKanban('Projet Sprint Api '.$this->runId);
        $sprint = $this->createSprint($projet, 'Sprint Progression '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));

        $taches = [
            $this->createTache($colonneA, 'Tache AFaire '.$this->runId, $this->chef),
            $this->createTache($colonneB, 'Tache EnCours '.$this->runId, $this->chef),
            $this->createTache($colonneC, 'Tache Fin '.$this->runId, $this->chef),
        ];
        foreach ($taches as $tache) {
            $tache->setSprint($sprint);
        }
        $this->entityManager()->flush();

        // Un membre simple peut lire les sprints du projet.
        $this->apiLogin($membre->getEmail(), self::PASSWORD);
        $reponse = $this->apiRequest('GET', '/api/sprints?projetId='.$projet->getId());

        $this->assertSame(200, $reponse->getStatusCode());
        $lignes = $this->corpsJson($reponse);
        $this->assertCount(1, $lignes);
        $this->assertSame($sprint->getId(), $lignes[0]['id']);
        $this->assertSame('Sprint Progression '.$this->runId, $lignes[0]['nom']);
        $this->assertSame('2026-10-01', $lignes[0]['dateDebut']);
        $this->assertSame('2026-10-14', $lignes[0]['dateFin']);
        $this->assertSame(1, $lignes[0]['ordre']);
        // Progression par type de colonne, même règle que le board web.
        $this->assertSame(['terminees' => 1, 'enCours' => 1, 'aFaire' => 1], $lignes[0]['progression']);
    }

    public function testListByNonMemberReturns403AndArchivedProjectReturns404(): void
    {
        [$projet] = $this->setupKanban('Projet Sprint Guard '.$this->runId);
        $etranger = $this->createUser('Etranger', 'ApiSEtranger'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->apiLogin($etranger->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('GET', '/api/sprints?projetId='.$projet->getId());
        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));

        // Projet inconnu : 404, aucune fuite d'existence.
        $reponse = $this->apiRequest('GET', '/api/sprints?projetId=9999999');
        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Projet introuvable.'], $this->corpsJson($reponse));

        // Projet archivé (nouvelle fixture, jamais chargée par les requêtes
        // du test) : introuvable pour un membre, garde identique au web.
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);
        // Les fixtures ne sont plus dans l'identity map après une requête.
        $this->chef = $this->refind($this->chef);
        $archive = $this->createProjet('Projet Sprint Archive '.$this->runId, $this->chef, true);
        $this->createMembreProjet($this->chef, $archive, ProjetService::ROLE_CHEF_PROJET);

        $reponse = $this->apiRequest('GET', '/api/sprints?projetId='.$archive->getId());
        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Projet introuvable.'], $this->corpsJson($reponse));
    }

    public function testCreateByChefReturns201WithNullProgression(): void
    {
        [$projet] = $this->setupKanban('Projet Sprint Create '.$this->runId);
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/sprints', [
            'projetId' => $projet->getId(),
            'nom' => 'Sprint Create '.$this->runId,
            'objectif' => 'Objectif create '.$this->runId,
            'dateDebut' => '2026-11-02',
            'dateFin' => '2026-11-13',
        ]);

        $this->assertSame(201, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertIsInt($json['id']);
        $this->assertSame('Sprint Create '.$this->runId, $json['nom']);
        $this->assertSame('Objectif create '.$this->runId, $json['objectif']);
        $this->assertSame('2026-11-02', $json['dateDebut']);
        $this->assertSame('2026-11-13', $json['dateFin']);
        $this->assertSame(1, $json['ordre']);
        $this->assertSame(['terminees' => 0, 'enCours' => 0, 'aFaire' => 0], $json['progression']);
    }

    public function testCreateBySimpleMemberReturns403(): void
    {
        [$projet, , , , $membre] = $this->setupKanban('Projet Sprint 403 '.$this->runId);
        $this->apiLogin($membre->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/sprints', [
            'projetId' => $projet->getId(),
            'nom' => 'Sprint Membre '.$this->runId,
            'dateDebut' => '2026-11-02',
            'dateFin' => '2026-11-13',
        ]);

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
        $this->assertSame(0, $this->entityManager()
            ->createQuery('SELECT COUNT(s.id) FROM App\Entity\Sprint s WHERE s.projet = :projet')
            ->setParameter('projet', $projet->getId())
            ->getSingleScalarResult());
    }

    public function testCreateByAdminReturns201(): void
    {
        [$projet] = $this->setupKanban('Projet Sprint Admin '.$this->runId);
        $admin = $this->createUser('Admin', 'ApiSAdmin'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->apiLogin($admin->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/sprints', [
            'projetId' => $projet->getId(),
            'nom' => 'Sprint Admin '.$this->runId,
            'dateDebut' => '2026-11-02',
            'dateFin' => '2026-11-13',
        ]);

        $this->assertSame(201, $reponse->getStatusCode());
        $this->assertSame('Sprint Admin '.$this->runId, $this->corpsJson($reponse)['nom']);
    }

    public function testCreateForUnknownProjectReturns404(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/sprints', [
            'projetId' => 9999999,
            'nom' => 'Sprint Inconnu '.$this->runId,
            'dateDebut' => '2026-11-02',
            'dateFin' => '2026-11-13',
        ]);

        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Projet introuvable.'], $this->corpsJson($reponse));
    }

    public function testCreateWithInvalidBodyReturns422(): void
    {
        [$projet] = $this->setupKanban('Projet Sprint 422 '.$this->runId);
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        // Nom absent.
        $reponse = $this->apiRequest('POST', '/api/sprints', [
            'projetId' => $projet->getId(),
            'dateDebut' => '2026-11-02',
            'dateFin' => '2026-11-13',
        ]);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Saisissez le nom du sprint.', $this->corpsJson($reponse)['erreurs']['nom']);

        // Dates inversées : fin avant début.
        $reponse = $this->apiRequest('POST', '/api/sprints', [
            'projetId' => $projet->getId(),
            'nom' => 'Sprint Dates '.$this->runId,
            'dateDebut' => '2026-11-13',
            'dateFin' => '2026-11-02',
        ]);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains(
            'La date de fin doit être postérieure ou égale à la date de début.',
            $this->corpsJson($reponse)['erreurs']['dateFin'],
        );

        // projetId absent.
        $reponse = $this->apiRequest('POST', '/api/sprints', [
            'nom' => 'Sprint SansProjet '.$this->runId,
            'dateDebut' => '2026-11-02',
            'dateFin' => '2026-11-13',
        ]);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(["Saisissez l'identifiant du projet."], $this->corpsJson($reponse)['erreurs']['projetId']);

        // projetId boolean : refusé (true serait écrit comme l'identifiant 1).
        $reponse = $this->apiRequest('POST', '/api/sprints', [
            'projetId' => true,
            'nom' => 'Sprint Bool '.$this->runId,
            'dateDebut' => '2026-11-02',
            'dateFin' => '2026-11-13',
        ]);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(["Saisissez l'identifiant du projet."], $this->corpsJson($reponse)['erreurs']['projetId']);
    }

    public function testPutByChefReturns200WithUpdatedSprint(): void
    {
        [$projet, $colonneA, $colonneB, $colonneC] = $this->setupKanban('Projet Sprint Put '.$this->runId);
        $sprint = $this->createSprint($projet, 'Sprint Put '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));
        // Une tâche par colonne, toutes rattachées au sprint : la progression
        // de la réponse PUT doit les compter (même règle que le board web).
        foreach ([$colonneA, $colonneB, $colonneC] as $i => $colonne) {
            $tache = $this->createTache($colonne, 'Tache Progression '.$i.' '.$this->runId, $this->chef);
            $tache->setSprint($sprint);
        }
        $this->entityManager()->flush();
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/sprints/'.$sprint->getId(), [
            'nom' => 'Sprint Renomme '.$this->runId,
            'objectif' => 'Objectif maj '.$this->runId,
            'dateDebut' => '2026-10-02',
            'dateFin' => '2026-10-15',
        ]);

        $this->assertSame(200, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertSame('Sprint Renomme '.$this->runId, $json['nom']);
        $this->assertSame('Objectif maj '.$this->runId, $json['objectif']);
        $this->assertSame('2026-10-02', $json['dateDebut']);
        $this->assertSame('2026-10-15', $json['dateFin']);
        $this->assertSame(['terminees' => 1, 'enCours' => 1, 'aFaire' => 1], $json['progression']);
    }

    public function testPutByMemberReturns403AndUnknownSprintReturns404(): void
    {
        [$projet, , , , $membre] = $this->setupKanban('Projet Sprint Put 403 '.$this->runId);
        $sprint = $this->createSprint($projet, 'Sprint Put 403 '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));
        $this->apiLogin($membre->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/sprints/'.$sprint->getId(), [
            'nom' => 'Sprint Modifie '.$this->runId,
            'dateDebut' => '2026-10-02',
            'dateFin' => '2026-10-15',
        ]);
        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
        $this->assertSame('Sprint Put 403 '.$this->runId, $this->refind($sprint)->getNom());

        $reponse = $this->apiRequest('PUT', '/api/sprints/9999999', [
            'nom' => 'Sprint Inconnu '.$this->runId,
            'dateDebut' => '2026-10-02',
            'dateFin' => '2026-10-15',
        ]);
        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Sprint introuvable.'], $this->corpsJson($reponse));
    }

    public function testDeleteByChefCountsOrphanedTasks(): void
    {
        [$projet, $colonneA, , , ] = $this->setupKanban('Projet Sprint Delete '.$this->runId);
        $sprint = $this->createSprint($projet, 'Sprint Delete '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));

        $taches = [
            $this->createTache($colonneA, 'Tache Orpheline 1 '.$this->runId, $this->chef),
            $this->createTache($colonneA, 'Tache Orpheline 2 '.$this->runId, $this->chef),
            $this->createTache($colonneA, 'Tache Orpheline 3 '.$this->runId, $this->chef),
        ];
        foreach ($taches as $tache) {
            $tache->setSprint($sprint);
        }
        $this->entityManager()->flush();
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('DELETE', '/api/sprints/'.$sprint->getId());

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['orphelines' => 3], $this->corpsJson($reponse));

        // Les tâches sont conservées, leur sprint passe à null.
        $this->assertNull($this->entityManager()->find(Sprint::class, $sprint->getId()));
        foreach ($taches as $tache) {
            $tache = $this->refind($tache);
            $this->assertNull($tache->getSprint());
        }
    }

    public function testDeleteByMemberReturns403AndUnknownSprintReturns404(): void
    {
        [$projet, , , , $membre] = $this->setupKanban('Projet Sprint Delete 403 '.$this->runId);
        $sprint = $this->createSprint($projet, 'Sprint Delete 403 '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));
        $this->apiLogin($membre->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('DELETE', '/api/sprints/'.$sprint->getId());
        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
        $this->assertNotNull($this->refind($sprint));

        $reponse = $this->apiRequest('DELETE', '/api/sprints/9999999');
        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Sprint introuvable.'], $this->corpsJson($reponse));
    }
}
