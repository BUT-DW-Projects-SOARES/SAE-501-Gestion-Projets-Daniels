<?php

namespace App\Tests\Functional;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Service\ProjetService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * API JSON des tâches (/api/taches) : création par un membre (défauts :
 * priorité normale, colonne par défaut, ordre fin de colonne), 422 par champ
 * (titre, priorité inconnue, responsable/sprint/colonne hors projet), 403 du
 * non-membre, édition par le responsable (403 pour un étranger), suppression
 * par le créateur (pas par le responsable seul), sprint compté dans la
 * progression, corps non JSON.
 */
final class ApiTacheTest extends WebTestCase
{
    use ApiTestTrait;

    private const PASSWORD = 'test-api-taches';

    protected function setUp(): void
    {
        $this->setUpApiFixtures('ApiT');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * Projet actif avec ses 3 colonnes de kanban ; le chef est chef_projet,
     * membre, responsable et étranger sont membres simples.
     *
     * @return array{0: Projet, 1: Colonne, 2: Colonne, 3: Colonne, 4: Utilisateur, 5: Utilisateur, 6: Utilisateur}
     */
    private function setupKanban(string $nom): array
    {
        $projet = $this->createProjet($nom, $this->chef);
        $this->createMembreProjet($this->chef, $projet, ProjetService::ROLE_CHEF_PROJET);
        $colonneA = $this->createColonne($projet, 'À faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $colonneB = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $colonneC = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);
        $membre = $this->createUser('Membre', 'ApiTMembre'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $responsable = $this->createUser('Responsable', 'ApiTResponsable'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($responsable, $projet, 'membre');
        $etranger = $this->createUser('Etranger', 'ApiTEtranger'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($etranger, $projet, 'membre');

        return [$projet, $colonneA, $colonneB, $colonneC, $membre, $responsable, $etranger];
    }

    public function testListWithoutProjectIdReturns422(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('GET', '/api/taches');

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(['projetId' => ["Saisissez l'identifiant du projet."]], $this->corpsJson($reponse)['erreurs']);
    }

    public function testListByMemberReturnsTasks(): void
    {
        [$projet, $colonneA, , , , , $etranger] = $this->setupKanban('Projet Tache Api '.$this->runId);
        $tache = $this->createTache($colonneA, 'Tache Liste '.$this->runId, $this->chef);
        $tache->setDescription('Description liste '.$this->runId);
        $tache->setDateEcheance(new \DateTimeImmutable('2026-11-30 09:30:00'));
        $this->entityManager()->flush();

        $this->apiLogin($etranger->getEmail(), self::PASSWORD);
        $reponse = $this->apiRequest('GET', '/api/taches?projetId='.$projet->getId());

        $this->assertSame(200, $reponse->getStatusCode());
        $lignes = $this->corpsJson($reponse);
        $this->assertCount(1, $lignes);
        $this->assertSame([
            'id' => $tache->getId(),
            'titre' => 'Tache Liste '.$this->runId,
            'description' => 'Description liste '.$this->runId,
            'priorite' => 'normale',
            'dateEcheance' => '2026-11-30 09:30:00',
            'ordre' => 0,
            'responsableId' => null,
            'colonneId' => $colonneA->getId(),
            'sprintId' => null,
            'createurId' => $this->chef->getId(),
            'projetId' => $projet->getId(),
        ], $lignes[0]);
    }

    public function testCreateByMemberReturns201WithDefaultsAndColumnEndOrder(): void
    {
        [$projet, $colonneA, , , $membre] = $this->setupKanban('Projet Tache Create '.$this->runId);
        // Une tâche préexistante : la nouvelle part en fin de colonne.
        $this->createTache($colonneA, 'Tache Existant '.$this->runId, $this->chef, ordre: 1);
        $this->apiLogin($membre->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/taches', [
            'projetId' => $projet->getId(),
            'titre' => 'Tache Create '.$this->runId,
        ]);

        $this->assertSame(201, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertIsInt($json['id']);
        $this->assertSame('Tache Create '.$this->runId, $json['titre']);
        $this->assertNull($json['description']);
        // Défauts : priorité normale, première colonne du projet, pas de
        // responsable ni de sprint, créateur = auteur.
        $this->assertSame('normale', $json['priorite']);
        $this->assertNull($json['dateEcheance']);
        $this->assertNull($json['responsableId']);
        $this->assertNull($json['sprintId']);
        $this->assertSame($membre->getId(), $json['createurId']);
        $this->assertSame($projet->getId(), $json['projetId']);
        $this->assertSame($colonneA->getId(), $json['colonneId']);
        $this->assertSame(2, $json['ordre']);
    }

    public function testCreateWithSprintCountsInProgression(): void
    {
        [$projet, , $colonneB, , , $membre, $responsable] = $this->setupKanban('Projet Tache Sprint '.$this->runId);
        $sprint = $this->createSprint($projet, 'Sprint Affecte '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));
        $this->apiLogin($membre->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/taches', [
            'projetId' => $projet->getId(),
            'titre' => 'Tache Affectee '.$this->runId,
            'colonneId' => $colonneB->getId(),
            'sprintId' => $sprint->getId(),
            'responsableId' => $responsable->getId(),
        ]);

        $this->assertSame(201, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertSame($colonneB->getId(), $json['colonneId']);
        $this->assertSame($sprint->getId(), $json['sprintId']);
        $this->assertSame($responsable->getId(), $json['responsableId']);

        // La tâche compte dans la progression du sprint (colonne en cours).
        $reponse = $this->apiRequest('GET', '/api/sprints?projetId='.$projet->getId());
        $this->assertSame(['terminees' => 0, 'enCours' => 1, 'aFaire' => 0], $this->corpsJson($reponse)[0]['progression']);
    }

    public function testCreateWithInvalidBodyReturns422(): void
    {
        [$projet, , , , $membre] = $this->setupKanban('Projet Tache 422 '.$this->runId);
        $autre = $this->createUser('Autre', 'ApiTAutre'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $autreProjet = $this->createProjet('Projet Tache 422 B '.$this->runId, $autre);
        $autreColonne = $this->createColonne($autreProjet, 'À faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $autreSprint = $this->createSprint($autreProjet, 'Sprint 422 '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));
        $this->apiLogin($membre->getEmail(), self::PASSWORD);

        // Titre vide.
        $reponse = $this->apiRequest('POST', '/api/taches', ['projetId' => $projet->getId(), 'titre' => '']);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Saisissez le titre de la tâche.', $this->corpsJson($reponse)['erreurs']['titre']);

        // Priorité inconnue.
        $reponse = $this->apiRequest('POST', '/api/taches', [
            'projetId' => $projet->getId(),
            'titre' => 'Tache Priorite '.$this->runId,
            'priorite' => 'express',
        ]);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Priorité inconnue.', $this->corpsJson($reponse)['erreurs']['priorite']);

        // Responsable hors projet (membre d'aucun projet ici).
        $reponse = $this->apiRequest('POST', '/api/taches', [
            'projetId' => $projet->getId(),
            'titre' => 'Tache Responsable '.$this->runId,
            'responsableId' => $autre->getId(),
        ]);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Le responsable doit être membre du projet.', $this->corpsJson($reponse)['erreurs']['responsableId']);

        // Sprint et colonne d'un autre projet.
        $reponse = $this->apiRequest('POST', '/api/taches', [
            'projetId' => $projet->getId(),
            'titre' => 'Tache HorsProjet '.$this->runId,
            'sprintId' => $autreSprint->getId(),
            'colonneId' => $autreColonne->getId(),
        ]);
        $this->assertSame(422, $reponse->getStatusCode());
        $erreurs = $this->corpsJson($reponse)['erreurs'];
        $this->assertContains('Le sprint doit appartenir au projet.', $erreurs['sprintId']);
        $this->assertContains('La colonne doit appartenir au projet.', $erreurs['colonneId']);

        // Aucune tâche créée.
        $this->assertSame(0, $this->entityManager()
            ->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = :projet')
            ->setParameter('projet', $projet->getId())
            ->getSingleScalarResult());
    }

    public function testCreateByNonMemberReturns403(): void
    {
        [$projet] = $this->setupKanban('Projet Tache 403 '.$this->runId);
        $enDehors = $this->createUser('EnDehors', 'ApiTEnDehors'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->apiLogin($enDehors->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('POST', '/api/taches', [
            'projetId' => $projet->getId(),
            'titre' => 'Tache HorsProjet '.$this->runId,
        ]);

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
    }

    public function testCreateWithNonJsonBodyReturns400(): void
    {
        [$projet] = $this->setupKanban('Projet Tache 400 '.$this->runId);
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/api/taches', [], [], ['CONTENT_TYPE' => 'application/json'], 'titre=Tache&json=casse');
        $reponse = $this->client->getResponse();
        $this->assertSame(400, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Le corps de la requête doit être un JSON valide.'], $this->corpsJson($reponse));
    }

    public function testPutByResponsableReturns200WithPartialUpdate(): void
    {
        [$projet, $colonneA, , , , $responsable] = $this->setupKanban('Projet Tache Put '.$this->runId);
        $tache = $this->createTache($colonneA, 'Tache Put '.$this->runId, $this->chef, $responsable);
        $tache->setDescription('Description a conserver '.$this->runId);
        $tache->setDateEcheance(new \DateTimeImmutable('2026-11-30 09:30:00'));
        $this->entityManager()->flush();
        $this->apiLogin($responsable->getEmail(), self::PASSWORD);

        // Le responsable est le seul acteur autorisé ici : un corps partiel
        // ne touche que les champs présents.
        $reponse = $this->apiRequest('PUT', '/api/taches/'.$tache->getId(), ['titre' => 'Tache Modifiee '.$this->runId]);

        $this->assertSame(200, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertSame('Tache Modifiee '.$this->runId, $json['titre']);
        $this->assertSame('Description a conserver '.$this->runId, $json['description']);
        $this->assertSame('2026-11-30 09:30:00', $json['dateEcheance']);
        $this->assertSame('normale', $json['priorite']);
        $this->assertSame($responsable->getId(), $json['responsableId']);
    }

    public function testPutWithEmptyTitleReturns422(): void
    {
        // Édition : chef, admin ou responsable ; le membre n'a le droit que
        // s'il est responsable de la tâche.
        [$projet, $colonneA, , , $membre] = $this->setupKanban('Projet Tache Put 422 '.$this->runId);
        $tache = $this->createTache($colonneA, 'Tache Put 422 '.$this->runId, $this->chef, $membre);
        $this->apiLogin($membre->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/taches/'.$tache->getId(), ['titre' => '']);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains('Saisissez le titre de la tâche.', $this->corpsJson($reponse)['erreurs']['titre']);
        $this->assertSame('Tache Put 422 '.$this->runId, $this->refind($tache)->getTitre());
    }

    public function testPutByStrangerReturns403(): void
    {
        // La tâche est créée par le chef, responsable = un compte du projet :
        // un autre membre (ni chef, ni responsable) est refusé.
        [$projet, $colonneA, , , , $responsable, $etranger] = $this->setupKanban('Projet Tache Put 403 '.$this->runId);
        $tache = $this->createTache($colonneA, 'Tache Put 403 '.$this->runId, $this->chef, $responsable);
        $this->apiLogin($etranger->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/taches/'.$tache->getId(), ['titre' => 'Tache Modifiee '.$this->runId]);

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
        $this->assertSame('Tache Put 403 '.$this->runId, $this->refind($tache)->getTitre());
    }

    public function testPutByChefReturns200AndUnknownTaskReturns404(): void
    {
        [$projet, $colonneA, , , $membre] = $this->setupKanban('Projet Tache Put Chef '.$this->runId);
        $tache = $this->createTache($colonneA, 'Tache Put Chef '.$this->runId, $membre);
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/taches/'.$tache->getId(), [
            'titre' => 'Tache Chef '.$this->runId,
            'priorite' => 'urgente',
        ]);
        $this->assertSame(200, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertSame('Tache Chef '.$this->runId, $json['titre']);
        $this->assertSame('urgente', $json['priorite']);

        $reponse = $this->apiRequest('PUT', '/api/taches/9999999', ['titre' => 'Tache Inconnue '.$this->runId]);
        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Tâche introuvable.'], $this->corpsJson($reponse));
    }

    public function testPutByChefMovesColumnAndReassignsSprintAndResponsable(): void
    {
        [$projet, $colonneA, $colonneB, , $membre, $responsable] = $this->setupKanban('Projet Tache Put Rel '.$this->runId);
        $sprintA = $this->createSprint($projet, 'Sprint Rel A '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));
        $sprintB = $this->createSprint($projet, 'Sprint Rel B '.$this->runId, new \DateTimeImmutable('2026-10-20'), new \DateTimeImmutable('2026-11-01'));
        // La tâche démarre dans la colonne A, avec un sprint et un
        // responsable : le PUT change les deux, plus la colonne.
        $tache = $this->createTache($colonneA, 'Tache Put Rel '.$this->runId, $this->chef, $responsable);
        $tache->setSprint($sprintA);
        $this->entityManager()->flush();
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('PUT', '/api/taches/'.$tache->getId(), [
            'colonneId' => $colonneB->getId(),
            'sprintId' => $sprintB->getId(),
            'responsableId' => $membre->getId(),
        ]);

        $this->assertSame(200, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertSame($colonneB->getId(), $json['colonneId']);
        // Changement de colonne sans position : fin de colonne cible
        // (colonne vide, ordre 1).
        $this->assertSame(1, $json['ordre']);
        $this->assertSame($sprintB->getId(), $json['sprintId']);
        $this->assertSame($membre->getId(), $json['responsableId']);
    }

    public function testPutClearsDateEcheanceResponsableAndSprintWithNull(): void
    {
        [$projet, $colonneA, , , , $responsable] = $this->setupKanban('Projet Tache Put Null '.$this->runId);
        $sprint = $this->createSprint($projet, 'Sprint Put Null '.$this->runId, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-14'));
        $tache = $this->createTache($colonneA, 'Tache Put Null '.$this->runId, $this->chef, $responsable);
        $tache->setSprint($sprint);
        $tache->setDateEcheance(new \DateTimeImmutable('2026-11-30 09:30:00'));
        $this->entityManager()->flush();
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        // Un null explicite efface les champs optionnels, les champs absents
        // du corps (titre, priorite, colonne) conservent leur valeur.
        $reponse = $this->apiRequest('PUT', '/api/taches/'.$tache->getId(), [
            'dateEcheance' => null,
            'responsableId' => null,
            'sprintId' => null,
        ]);

        $this->assertSame(200, $reponse->getStatusCode());
        $json = $this->corpsJson($reponse);
        $this->assertNull($json['dateEcheance']);
        $this->assertNull($json['responsableId']);
        $this->assertNull($json['sprintId']);
        $this->assertSame('Tache Put Null '.$this->runId, $json['titre']);
        $this->assertSame('normale', $json['priorite']);
        $this->assertSame($colonneA->getId(), $json['colonneId']);
    }

    public function testDeleteByCreatorReturns200(): void
    {
        [$projet, $colonneA, , , $membre] = $this->setupKanban('Projet Tache Delete '.$this->runId);
        $tache = $this->createTache($colonneA, 'Tache Delete '.$this->runId, $membre);
        $this->apiLogin($membre->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('DELETE', '/api/taches/'.$tache->getId());

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['ok' => true], $this->corpsJson($reponse));
        $this->assertNull($this->entityManager()->find(Tache::class, $tache->getId()));
    }

    public function testDeleteByOtherMemberReturns403(): void
    {
        // Un autre membre (ni chef, ni créateur) ne supprime pas.
        [$projet, $colonneA, , , , , $etranger] = $this->setupKanban('Projet Tache Delete 403 '.$this->runId);
        $tache = $this->createTache($colonneA, 'Tache Delete 403 '.$this->runId, $this->chef);
        $this->apiLogin($etranger->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('DELETE', '/api/taches/'.$tache->getId());

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));
        $this->assertNotNull($this->refind($tache));
    }

    public function testDeleteByResponsableOnlyReturns403AndByChefReturns200(): void
    {
        // Le responsable n'est pas le créateur : pas le droit de supprimer,
        // mais le chef le peut.
        [$projet, $colonneA, , , , $responsable] = $this->setupKanban('Projet Tache Delete Resp '.$this->runId);
        $tache = $this->createTache($colonneA, 'Tache Delete Resp '.$this->runId, $this->chef, $responsable);

        $this->apiLogin($responsable->getEmail(), self::PASSWORD);
        $reponse = $this->apiRequest('DELETE', '/api/taches/'.$tache->getId());
        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Action non autorisée.'], $this->corpsJson($reponse));

        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);
        $reponse = $this->apiRequest('DELETE', '/api/taches/'.$tache->getId());
        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['ok' => true], $this->corpsJson($reponse));
        $this->assertNull($this->entityManager()->find(Tache::class, $tache->getId()));
    }

    public function testDeleteUnknownTaskReturns404(): void
    {
        $this->apiLogin($this->chef->getEmail(), self::PASSWORD);

        $reponse = $this->apiRequest('DELETE', '/api/taches/9999999');

        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame(['erreur' => 'Tâche introuvable.'], $this->corpsJson($reponse));
    }
}
