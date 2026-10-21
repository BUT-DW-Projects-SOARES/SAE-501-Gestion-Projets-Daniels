<?php

namespace App\Tests\Functional\Home\Dashboard;

use App\Entity\Colonne;
use App\Entity\Tache;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Pose et vide de tache.date_terminaison (historique de complétion du
 * burndown) : drag-and-drop kanban, création directe dans une colonne fin,
 * retype de colonne, changement de colonne par l'API.
 */
final class TacheTerminaisonTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-terminaison';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Term');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * Drop dans une colonne fin : la date est posée (l'heure actuelle), le
     * compteur "Terminées" et le pourcentage suivent. Retour hors fin : la
     * date est vidée, la tâche n'est plus comptée comme terminée.
     */
    public function testDndIntoAFinColumnSetsTheDateAndOutClearsIt(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Term Dnd '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $enCours = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $fin = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);
        $tache = $this->createTache($aFaire, 'Tâche dnd '.$this->runId, $this->chef, $this->chef);
        $id = $projet->getId();
        $jeton = $this->jetonBoard($id);

        // Drop vers "Terminés" : 204, la date de complétion est posée.
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tache->getId().'/deplacer', [
            'tache_'.$tache->getId().'_deplacer' => ['colonne' => (string) $fin->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $refind = $this->refind($tache);
        $this->assertSame($fin->getId(), $refind->getColonne()->getId());
        $date = $refind->getDateTerminaison();
        $this->assertNotNull($date, 'Le drop dans une colonne fin doit poser date_terminaison.');
        $this->assertLessThan(300, abs(time() - $date->getTimestamp()), 'La date doit être posée à l instant du drop.');

        // Le compteur "Terminées" suit au rechargement.
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame('1', $this->dashboardSection($crawler, 'Statistiques')->filter('.dashboard-counter--terminees .dashboard-counter-value')->text());

        // Retour vers "En cours" : la date est vidée.
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tache->getId().'/deplacer', [
            'tache_'.$tache->getId().'_deplacer' => ['colonne' => (string) $enCours->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $this->assertNull($this->refind($tache)->getDateTerminaison(), 'Le retour hors colonne fin doit vider date_terminaison.');
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame('0', $this->dashboardSection($crawler, 'Statistiques')->filter('.dashboard-counter--terminees .dashboard-counter-value')->text());
    }

    /**
     * Tâche créée directement dans une colonne fin (formulaire kanban) :
     * la date est posée à la création, pas après coup.
     */
    public function testCreatingATaskDirectlyInAFinColumnSetsTheDate(): void
    {
        $this->chef = $this->refind($this->chef);
        $membre = $this->createUser('Membre', 'Term'.$this->runId, ['ROLE_MEMBRE']);
        $projet = $this->createProjet('Projet Term Creer '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createMembreProjet($membre, $projet, 'membre');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $fin = $this->createColonne($projet, 'Terminés', 2, null, null, Colonne::TYPE_FIN);
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$aFaire->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$aFaire->getId()]['titre'] = 'Tâche fin '.$this->runId;
        $valeurs['tache_creer_colonne_'.$aFaire->getId()]['colonne'] = (string) $fin->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $tache = $this->tacheParTitre('Tâche fin '.$this->runId);
        $this->assertSame($fin->getId(), $tache->getColonne()->getId());
        $date = $tache->getDateTerminaison();
        $this->assertNotNull($date, 'La création dans une colonne fin doit poser date_terminaison.');
        $this->assertLessThan(300, abs(time() - $date->getTimestamp()));
    }

    /**
     * Retype d'une colonne libre en fin : les tâches de la colonne reçoivent
     * la date (celles déjà datées conservent la leur), retype en libre :
     * les dates sont vidées.
     */
    public function testRetypingAColonneSyncsTheTasksDates(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Term Retype '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $libres = $this->createColonne($projet, 'Libres', 1, null, null, Colonne::TYPE_LIBRE);
        $id = $projet->getId();

        $tacheNouveau = $this->createTache($libres, 'Tâche retype '.$this->runId, $this->chef, $this->chef);
        $tacheDatee = $this->createTache($libres, 'Tâche retype datee '.$this->runId, $this->chef, $this->chef);
        // Minuit sans microsecondes : la colonne DATETIME perd la précision
        // sub-seconde au retour de base.
        $dateAncienne = new \DateTimeImmutable('-7 days 00:00:00');
        $tacheDatee->setDateTerminaison($dateAncienne);
        $this->entityManager()->flush();

        // Retype "Libres" -> "Terminée" (formulaire de la colonne).
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-'.$libres->getId().'-modifier')->form()->getPhpValues();
        $valeurs['colonne_'.$libres->getId().'_modifier']['type'] = Colonne::TYPE_FIN;
        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        // L'EntityManager est vidé après chaque requête : les objets de
        // fixture sont détachés, on re-charge par refind.
        $libres = $this->refind($libres);
        $this->assertSame(Colonne::TYPE_FIN, $libres->getType());
        $date = $this->refind($tacheNouveau)->getDateTerminaison();
        $this->assertNotNull($date, 'Le retype en fin doit dater les tâches de la colonne.');
        $this->assertLessThan(300, abs(time() - $date->getTimestamp()));
        // La tâche déjà datée conserve sa date, pas celle du retype.
        $this->assertEquals($dateAncienne, $this->refind($tacheDatee)->getDateTerminaison());

        // Retype retour en "Libre" : les dates sont vidées.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-'.$libres->getId().'-modifier')->form()->getPhpValues();
        $valeurs['colonne_'.$libres->getId().'_modifier']['type'] = Colonne::TYPE_LIBRE;
        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $this->assertNull($this->refind($tacheNouveau)->getDateTerminaison(), 'Le retype hors fin doit vider les dates.');
        $this->assertNull($this->refind($tacheDatee)->getDateTerminaison());
    }

    /**
     * Changement de colonne par l'API (PUT /api/taches/{id} avec colonneId) :
     * la date est posée, comme pour le kanban (même service).
     */
    public function testApiChangeOfColumnIntoAFinColumnSetsTheDate(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Term Api '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $fin = $this->createColonne($projet, 'Terminés', 2, null, null, Colonne::TYPE_FIN);
        $tache = $this->createTache($aFaire, 'Tâche api '.$this->runId, $this->chef, $this->chef);
        $id = $projet->getId();

        $this->logout();
        $this->login($this->chef->getEmail(), self::PASSWORD);
        $this->client->request(
            'PUT',
            '/api/taches/'.$tache->getId(),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['colonneId' => $fin->getId()]),
        );
        $this->assertResponseIsSuccessful();

        $refind = $this->refind($tache);
        $this->assertSame($fin->getId(), $refind->getColonne()->getId());
        $date = $refind->getDateTerminaison();
        $this->assertNotNull($date, 'Le changement de colonne par l API doit poser date_terminaison.');
        $this->assertLessThan(300, abs(time() - $date->getTimestamp()));
    }

    // Helpers

    /**
     * Tâche du projet par son titre (fixtures propres au test, le titre est
     * unique par runId).
     */
    private function tacheParTitre(string $titre): Tache
    {
        $tache = $this->entityManager()->getRepository(Tache::class)->findOneBy(['titre' => $titre]);
        $this->assertNotNull($tache, sprintf('La tâche %s est absente de la base de test.', $titre));

        return $tache;
    }

    /**
     * Jeton CSRF du board (attribut data-csrf-token, jeton stateless
     * "submit"), rendu par le kanban du projet.
     */
    private function jetonBoard(int $projetId): string
    {
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$projetId);
        $this->assertResponseIsSuccessful();

        return (string) $crawler->filter('.kanban-board')->attr('data-csrf-token');
    }

    /**
     * Section du dashboard par le texte de son h2.
     */
    private function dashboardSection(Crawler $crawler, string $titre): Crawler
    {
        foreach ($crawler->filter('section.dashboard-section') as $section) {
            if (str_contains(trim((string) $section->nodeValue), $titre)) {
                return new Crawler($section);
            }
        }

        $this->fail(sprintf('La section %s est absente du dashboard.', $titre));
    }
}
