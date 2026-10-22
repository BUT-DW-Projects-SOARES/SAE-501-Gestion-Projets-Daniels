<?php

namespace App\Tests\Functional\Home\Dashboard;

use App\Entity\Colonne;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Burndown réel du dashboard : séries calculées sur les dates de création et
 * de complétion des tâches (pas de valeurs en dur), légende, libellés de
 * jours, cas vides, plafond de fenêtre et backfill de la migration.
 */
final class DashboardBurndownTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-burndown';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Burndown');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * Projet daté depuis 6 jours, 3 tâches créées à des jours différents dont
     * une terminée : les deux séries portent les valeurs réelles de la base,
     * la dernière valeur réelle = total - terminées.
     */
    public function testBurndownShowsTheRealSeries(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Burndown Reel '.$this->runId, $this->chef);
        $projet->setDateDebut(new \DateTimeImmutable('-6 days'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $enCours = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $terminees = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);

        $tacheDebut = $this->createTache($aFaire, 'Tache debut '.$this->runId, $this->chef, $this->chef);
        $tacheDebut->setDateCreation(new \DateTimeImmutable('-6 days'));
        $tacheCours = $this->createTache($enCours, 'Tache cours '.$this->runId, $this->chef, $this->chef);
        $tacheCours->setDateCreation(new \DateTimeImmutable('-4 days'));
        $tacheTerminee = $this->createTache($terminees, 'Tache terminee '.$this->runId, $this->chef, $this->chef);
        $tacheTerminee->setDateCreation(new \DateTimeImmutable('-3 days'));
        $tacheTerminee->setDateTerminaison(new \DateTimeImmutable('-2 days'));
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        // Fenêtre du jour de début à aujourd'hui : 7 jours, 2 séries.
        $this->assertSame('Diagramme de burndown sur 7 jours', $crawler->filter('.db-chart svg')->attr('aria-label'));
        $series = $crawler->filter('.db-chart svg polyline');
        $this->assertSame(2, $series->count());
        // Idéale : la seule tâche présente au premier jour (1) vers 0 au
        // dernier (marges 40 px des deux côtés, plot 480 sur 7 jours).
        $this->assertSame('40,197.3 120,197.3 200,197.3 280,197.3 360,290 440,290 520,290', $series->eq(0)->attr('points'));
        // Réelle : le travail restant jour par jour (créées, pas encore
        // terminées), dernière valeur = 3 tâches - 1 terminée = 2.
        $this->assertSame('40,197.3 120,197.3 200,104.7 280,12 360,104.7 440,104.7 520,104.7', $series->eq(1)->attr('points'));

        // Legende en bande haute : un segment + un libelle par serie.
        $legende = $crawler->filter('.db-burndown-legend');
        $this->assertSame(2, $legende->filter('line')->count());
        $this->assertSame(['Charge idéale', 'Charge réelle'], array_map(fn ($n): string => trim((string) $n->nodeValue), iterator_to_array($legende->filter('text'), false)));

        // Libelles des jours: du debut de fenetre (-6 jours) a aujourd'hui.
        $jours = $crawler->filter('.db-chart svg text[text-anchor="middle"]');
        $this->assertCount(7, $jours);
        $attendus = [];
        for ($i = 0; $i < 7; $i++) {
            $attendus[] = (new \DateTimeImmutable('-6 days'))->modify('+'.$i.' days')->format('d/m');
        }
        $this->assertSame($attendus, array_map(fn ($n): string => trim((string) $n->nodeValue), iterator_to_array($jours, false)));
    }

    /**
     * Projet sans tâche : pas de carte du tout (ni en-tête, ni SVG, ni
     * boutons d'export), uniquement le titre de section et le message
     * d'état vide (même style que les autres sections).
     */
    public function testBurndownOfTheEmptyProjectShowsTheEmptyState(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Burndown Vide '.$this->runId, $this->chef);
        $projet->setDateDebut(new \DateTimeImmutable('-2 days'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        $section = $this->dashboardSection($crawler, 'Burndown et répartition des tâches');
        // Pas de carte : ni en-tête, ni SVG, ni exports.
        $this->assertSame(0, $section->filter('div.db-chart')->count());
        $this->assertSame(0, $section->filter('svg')->count());
        $this->assertSame(0, $section->filter('.db-export')->count());
        $this->assertSame(1, $section->filter('h2')->count());
        $this->assertSame('Burndown et répartition des tâches', $section->filter('h2')->text());
        // Le seul corps de la section : le message d'état vide.
        $this->assertSame(1, $section->filter('p.text-muted')->count());
        $this->assertSame('Aucune tâche sur ce projet : le diagramme reste vide.', $section->filter('p.text-muted')->text());
    }

    /**
     * Projet créé aujourd'hui avec 3 tâches (1 en fin) : fenêtre de 1 jour,
     * idéale au total du premier jour (3), réelle au travail restant (2).
     */
    public function testBurndownOfTheBrandNewProject(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Burndown Nouveau '.$this->runId, $this->chef);
        $projet->setDateDebut(new \DateTimeImmutable('today'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $enCours = $this->createColonne($projet, 'En cours', 1, null, null, Colonne::TYPE_EN_COURS);
        $terminees = $this->createColonne($projet, 'Terminés', 2, null, null, Colonne::TYPE_FIN);

        $this->createTache($enCours, 'Tache A '.$this->runId, $this->chef, $this->chef);
        $this->createTache($enCours, 'Tache B '.$this->runId, $this->chef, $this->chef);
        $this->createTache($terminees, 'Tache C '.$this->runId, $this->chef, $this->chef);

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        $this->assertSame('Diagramme de burndown sur 1 jour', $crawler->filter('.db-chart svg')->attr('aria-label'));
        $series = $crawler->filter('.db-chart svg polyline');
        $this->assertSame(2, $series->count());
        // Idéale : 3 tâches présentes au premier jour, aucune au dernier.
        $this->assertSame('40,12', $series->eq(0)->attr('points'));
        // Réelle : 3 - 1 terminée = 2 restant.
        $this->assertSame('40,104.7', $series->eq(1)->attr('points'));
    }

    /**
     * Projet sans dateDebut : la fenêtre part de la date de création de la
     * plus vieille tâche.
     */
    public function testBurndownWithoutADateDebutStartsFromTheOldestTask(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Burndown SansDebut '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $enCours = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);

        $tacheVieille = $this->createTache($aFaire, 'Tache vieille '.$this->runId, $this->chef, $this->chef);
        $tacheVieille->setDateCreation(new \DateTimeImmutable('-3 days'));
        $tacheRecente = $this->createTache($enCours, 'Tache recente '.$this->runId, $this->chef, $this->chef);
        $tacheRecente->setDateCreation(new \DateTimeImmutable('-1 day'));
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        // Fenêtre de la plus vieille tâche à aujourd'hui : 4 jours.
        $this->assertSame('Diagramme de burndown sur 4 jours', $crawler->filter('.db-chart svg')->attr('aria-label'));
        $series = $crawler->filter('.db-chart svg polyline');
        $this->assertSame(2, $series->count());
        // Idéale : 1 tâche présente au premier jour (la récente compte à
        // partir de son jour de création), yMax = 2 (le pic de la réelle).
        $this->assertSame('40,151 200,151 360,290 520,290', $series->eq(0)->attr('points'));
        // Réelle : 1 restant les deux premiers jours, 2 à partir du -1 jour,
        // dernière valeur = 2 - 0 terminée = 2.
        $this->assertSame('40,151 200,151 360,12 520,12', $series->eq(1)->attr('points'));
    }

    /**
     * Fenêtre plus vieille qu'un an: ramenée à l'année la plus récente
     * (plafond d'affichage, le SVG resterait illisible au-delà).
     */
    public function testBurndownWindowIsCappedAtOneYear(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Burndown Vieux '.$this->runId, $this->chef);
        $projet->setDateDebut(new \DateTimeImmutable('-400 days'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);

        $tache = $this->createTache($aFaire, 'Tache vieille '.$this->runId, $this->chef, $this->chef);
        $tache->setDateCreation(new \DateTimeImmutable('-300 days'));
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        // -400 jours clampé à -365 jours: fenêtre de 366 jours, un point par
        // jour et par serie.
        $this->assertSame('Diagramme de burndown sur 366 jours', $crawler->filter('.db-chart svg')->attr('aria-label'));
        $points = explode(' ', $crawler->filter('.db-chart svg polyline')->eq(0)->attr('points'));
        $this->assertCount(366, $points);
    }

    /**
     * Debut futur avec des taches: pas de carte burndown, message d'etat
     * vide, donut et exports affiches comme dans le rapport PDF.
     */
    public function testBurndownOfAFutureProjectShowsTheEmptyState(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Burndown Futur '.$this->runId, $this->chef);
        $projet->setDateDebut(new \DateTimeImmutable('+5 days'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $this->createTache($aFaire, 'Tache futur '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        $section = $this->dashboardSection($crawler, 'Burndown et répartition des tâches');
        $this->assertSame(0, $section->filter('div.db-chart')->count());
        // Le donut reste affiche, seule la carte burndown est vide.
        $this->assertSame(1, $section->filter('.db-donut-card svg')->count());
        $message = 'Le projet démarre le '.(new \DateTimeImmutable('+5 days'))->format('d/m/Y').' : le diagramme de burndown est vide pour l\'instant.';
        $this->assertSame($message, $section->filter('.db-charts > p.text-muted')->text());
    }

    /**
     * Backfill de la migration : les tâches déjà dans une colonne fin avant
     * la migration reçoivent la date de la migration (NOW), pas une date
     * antérieure.
     */
    public function testBackfillDatesTheTasksAlreadyInAFinColumn(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Burndown Backfill '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $fin = $this->createColonne($projet, 'Terminés', 1, null, null, Colonne::TYPE_FIN);

        $tache = $this->createTache($fin, 'Tache backfill '.$this->runId, $this->chef, $this->chef);
        $this->assertNull($tache->getDateTerminaison(), 'La fixture contourne le service : pas de date avant le backfill.');

        $this->rejouerBackfillTerminaison();

        // Lecture directe en base : l'UPDATE brut ne met pas à jour l'entité
        // déjà en cache dans l'EntityManager du test.
        $connexion = self::getContainer()->get('doctrine')->getConnection();
        $brut = $connexion->fetchOne('SELECT date_terminaison FROM tache WHERE id = :id', ['id' => $tache->getId()]);
        $this->assertNotNull($brut, 'Le backfill doit dater les tâches déjà en colonne fin.');
        $date = new \DateTimeImmutable((string) $brut);
        // Le backfill pose NOW : la date est posée au moment de l'exécution,
        // pas replacée sur le passé.
        $this->assertLessThan(3600, abs(time() - $date->getTimestamp()));
    }

    // Helpers

    /**
     * Section du dashboard par son titre : le premier h2 de la section est
     * son propre titre (les h2 des colonnes imbriquées suivent, un nom de
     * membre pourrait contenir le terme cherché).
     */
    private function dashboardSection(Crawler $crawler, string $titre): Crawler
    {
        foreach ($crawler->filter('section.dashboard-section') as $section) {
            $titres = (new Crawler($section))->filter('h2');
            if ($titres->count() > 0 && $titre === trim($titres->first()->text())) {
                return new Crawler($section);
            }
        }

        $this->fail(sprintf('La section %s est absente du dashboard.', $titre));
    }

    /**
     * Rejoue le backfill date_terminaison de Version20261021120000 (UPDATE
     * seule, l'ALTER est déjà appliqué en base de test).
     */
    private function rejouerBackfillTerminaison(): void
    {
        if (false === class_exists(\DoctrineMigrations\Version20261021120000::class)) {
            require self::getContainer()->get('kernel')->getProjectDir().'/migrations/Version20261021120000.php';
        }
        $connexion = self::getContainer()->get('doctrine')->getConnection();
        $migration = new \DoctrineMigrations\Version20261021120000($connexion, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());

        $sqls = [];
        foreach ($migration->getSql() as $query) {
            $instruction = $query->getStatement();
            if (str_starts_with(ltrim($instruction), 'UPDATE')) {
                $sqls[] = $instruction;
            }
        }
        $this->assertCount(1, $sqls, 'Le backfill date_terminaison doit porter une seule instruction UPDATE.');

        $connexion->executeStatement($sqls[0]);
    }
}
