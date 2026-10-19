<?php

namespace App\Tests\Functional;

use App\Entity\Utilisateur;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Dashboard /home : redirection vers le premier projet actif, état vide,
 * données réelles du projet (colonnes, tâches, membres, retards, compteurs,
 * sans nom en dur), 403 pour un non-membre, 404 pour un projet archivé.
 */
final class DashboardTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-dashboard';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Dash');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * /home redirige vers le premier projet actif du compte, id croissant.
     */
    public function testHomeRedirectsToTheFirstActiveProject(): void
    {
        $this->chef = $this->refind($this->chef);
        $premier = $this->createProjet('Projet Dash Premier '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $premier, 'chef_projet');
        $second = $this->createProjet('Projet Dash Second '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $second, 'chef_projet');

        $this->client->request('GET', '/home');
        $this->assertResponseRedirects('/home/'.$premier->getId());

        // Sur /home/{id}, le sélecteur affiche le projet de la page, pas le
        // premier item de la liste.
        $crawler = $this->client->request('GET', '/home/'.$second->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSame('Projet Dash Second '.$this->runId, $this->selectorText($crawler));

        // Dropdown du sélecteur : un item par projet actif, liens vers le dashboard.
        $crawler = $this->client->request('GET', '/projets');
        $this->assertResponseIsSuccessful();
        // Le dropdown doit rester au patron Bootstrap standard (positionné
        // par Popper) : le positionnement statique cassait l'ouverture/fermeture.
        $this->assertSame(0, $crawler->filter('.project-switcher[data-bs-display]')->count());
        // L'ordre du sélecteur est du plus récent au plus ancien : on vérifie
        // le couple lien/nom de chaque item sans supposer d'ordre.
        $items = $crawler->filter('.project-dropdown .dropdown-item');
        $this->assertSame(2, $items->count());
        $paires = [];
        foreach ($items as $node) {
            $paires[$node->getAttribute('href')] = trim((string) $node->nodeValue);
        }
        $this->assertSame('Projet Dash Premier '.$this->runId, $paires['/home/'.$premier->getId()]);
        $this->assertSame('Projet Dash Second '.$this->runId, $paires['/home/'.$second->getId()]);
    }

    /**
     * Admin : /home redirige vers le premier projet actif de la base, id
     * croissant, indépendamment des membres.
     */
    public function testAdminHomeRedirectsToTheFirstActiveProjectInIdOrder(): void
    {
        $this->chef = $this->refind($this->chef);
        $premier = $this->createProjet('Projet Dash Admin A '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $premier, 'chef_projet');
        $second = $this->createProjet('Projet Dash Admin B '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $second, 'chef_projet');

        $admin = $this->createUser('Admin', 'Dash'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);

        $this->client->request('GET', '/home');
        $this->assertResponseRedirects('/home/'.$premier->getId());
    }

    /**
     * Visite anonyme : /home est réservé aux connectés, redirection vers la
     * page de connexion.
     */
    public function testAnonymousHomeRedirectsToLogin(): void
    {
        $this->logout();

        $this->client->request('GET', '/home');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * Compte sans projet actif (ici : un seul projet archivé) : /home rend
     * l'état vide avec l'appel à créer un projet, pas de redirection.
     */
    public function testUserWithoutActiveProjectGetsTheEmptyState(): void
    {
        $bob = $this->createUser('Bob', 'Dash'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $archive = $this->createProjet('Projet Dash Archive '.$this->runId, $bob, true);
        $this->createMembreProjet($bob, $archive, 'chef_projet');

        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home');
        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSelectorTextContains('.dashboard-empty', 'Aucun projet actif');
        $this->assertSame(1, $crawler->filter('.dashboard-empty a[href="/projets"]')->count());
        $this->assertSame('Aucun projet', $this->selectorText($crawler));

        // Dropdown sans projet : item désactivé, pas de lien.
        $this->assertSame(1, $crawler->filter('.project-dropdown .dropdown-item.disabled')->count());
        $this->assertSelectorTextContains('.project-dropdown .dropdown-item.disabled', 'Aucun projet actif');
        $this->assertSame(0, $crawler->filter('.project-dropdown a.dropdown-item')->count());
    }

    /**
     * Le dashboard d'un projet est ouvert à tout membre (rôle " membre " de la
     * ligne membre_projet), pas seulement au chef.
     */
    public function testSimpleMemberCanOpenTheProjectDashboard(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Membre '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Dash'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/'.$projet->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Projet Dash Membre '.$this->runId, $crawler->filter('h1')->text());

        // Retard cumulé : carte au design kanban (fond profond, titre en
        // accent du site), ligne vide centrée sans retard.
        $retardSection = $this->dashboardSection($crawler, 'Retard cumulé');
        $this->assertSame(1, $retardSection->filter('.card .table')->count());
        $vide = $retardSection->filter('.table tbody tr');
        $this->assertSame(1, $vide->count());
        $this->assertSame('Aucune donnée.', $vide->text());
    }

    public function testNonMemberGets403OnForeignProject(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Interdit '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');

        $bob = $this->createUser('Bob', 'Dash'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/'.$projet->getId());
        $this->assertResponseStatusCodeSame(403);
        // La page d'erreur du mode dev expose le code source de l'appelant,
        // donc on verifie le rendu: aucun dashboard ni titre du projet.
        $this->assertSame(0, $crawler->filter('.dashboard-page')->count());
        foreach ($crawler->filter('h1, h2') as $n) {
            $this->assertStringNotContainsString('Projet Dash Interdit', (string) $n->nodeValue);
        }
    }

    public function testAdminCanOpenAProjectWithoutMembership(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Admin '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');

        $admin = $this->createUser('Admin', 'Dash'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/'.$projet->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Projet Dash Admin '.$this->runId, $crawler->filter('h1')->text());
    }

    /**
     * Projet archivé : dashboard en 404, plus de trace du projet dans le
     * sélecteur de la sidebar.
     */
    public function testArchivedProjectDashboardIs404AndGoneFromTheSelector(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash 404 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/projets');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#projet-'.$id.'-archive')->form());
        $this->assertResponseRedirects('/projets');

        $crawler = $this->client->request('GET', '/home/'.$id);
        $this->assertResponseStatusCodeSame(404);
        // Meme principe que le 403: le mode dev expose le code source de
        // l'appelant, on verifie le rendu (pas de dashboard ni de titre).
        $this->assertSame(0, $crawler->filter('.dashboard-page')->count());
        foreach ($crawler->filter('h1, h2') as $n) {
            $this->assertStringNotContainsString('Projet Dash 404', (string) $n->nodeValue);
        }

        $crawler = $this->client->request('GET', '/projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame('Aucun projet', $this->selectorText($crawler));
    }

    /**
     * Données réelles du projet : colonnes et tâches avec les têtes kb-tag
     * d'origine, membres avec badge chef, retard réel en heures, compteurs
     * cohérents, burndown et exports en vitrine, aucun nom d'affichage en dur.
     */
    public function testDashboardShowsTheRealProjectData(): void
    {
        $this->chef = $this->refind($this->chef);
        $membre = $this->createUser('Membre', 'Dash'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $projet = $this->createProjet('Projet Dash Reel '.$this->runId, $this->chef);
        $projet->setDescription('Description dashboard '.$this->runId);
        $projet->setDateDebut(new \DateTimeImmutable('2026-09-01'));
        $projet->setDateFinPrevue(new \DateTimeImmutable('2026-12-01'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createMembreProjet($membre, $projet, 'membre');

        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $enCours = $this->createColonne($projet, 'En cours', 2);
        $terminees = $this->createColonne($projet, 'Terminés', 3);

        $retarde = $this->createTache($aFaire, 'Tache en retard '.$this->runId, $this->chef, $this->chef);
        $retarde->setDateEcheance(new \DateTimeImmutable('-3 days'));
        $this->createTache($enCours, 'Tache en cours '.$this->runId, $this->chef, $membre);
        $this->createTache($terminees, 'Tache terminee '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/'.$projet->getId());
        $this->assertResponseIsSuccessful();

        // Entête : nom et description réels du projet.
        $this->assertStringContainsString('Projet Dash Reel '.$this->runId, $crawler->filter('h1')->text());
        $this->assertSelectorTextContains('.dashboard-subtitle', 'Description dashboard '.$this->runId);

        // Compteurs réels : 3 tâches, 1 terminée, 2 non terminées, 1 en retard.
        $this->assertSame('3', $crawler->filter('.dashboard-counter .dashboard-counter-value')->eq(0)->text());
        $this->assertSame('1', $crawler->filter('.dashboard-counter--terminees .dashboard-counter-value')->text());
        $this->assertSame('2', $crawler->filter('.dashboard-counter--encours .dashboard-counter-value')->text());
        $this->assertSame('Non terminées', $crawler->filter('.dashboard-counter--encours .dashboard-counter-label')->text());
        $this->assertSame('1', $crawler->filter('.dashboard-counter--retard .dashboard-counter-value')->text());

        // Avancement global : les colonnes du projet, têtes kb-tag d'origine
        // mappées par le nom de colonne, tâches réelles.
        $colSection = $this->dashboardSection($crawler, 'Avancement global');
        $colonnes = $colSection->filter('.db-column');
        $this->assertSame(3, $colonnes->count());
        $this->assertStringContainsString('kb-tag--todo', $colonnes->eq(0)->filter('header')->attr('class'));
        $this->assertStringContainsString('kb-tag--doing', $colonnes->eq(1)->filter('header')->attr('class'));
        $this->assertStringContainsString('kb-tag--done', $colonnes->eq(2)->filter('header')->attr('class'));
        $this->assertSame('A faire', $colonnes->eq(0)->filter('header h2')->text());
        $this->assertSame('1', $colonnes->eq(0)->filter('.col-count')->text());
        $this->assertSame('Tache en retard '.$this->runId, $colonnes->eq(0)->filter('.col-card h3')->text());
        $this->assertStringContainsString('Chef Dash', $colonnes->eq(0)->filter('.assignee')->text());
        $this->assertSame('En cours', $colonnes->eq(1)->filter('header h2')->text());
        $this->assertSame('Tache en cours '.$this->runId, $colonnes->eq(1)->filter('.col-card h3')->text());
        $this->assertStringContainsString('Membre Dash', $colonnes->eq(1)->filter('.assignee')->text());
        $this->assertSame('Terminés', $colonnes->eq(2)->filter('header h2')->text());

        // Membres : les deux membres du projet, badge chef sur la bonne carte.
        $membreSection = $this->dashboardSection($crawler, 'Répartition des tâches par membres');
        $membres = $membreSection->filter('.db-column');
        $this->assertSame(2, $membres->count());
        $chefCard = $membreSection->filter('.db-column')->reduce(fn (Crawler $c): bool => $c->filter('.db-role-chef')->count() === 1);
        $this->assertSame(1, $chefCard->count());
        $this->assertStringContainsString('Chef Dash', $chefCard->filter('header h2')->text());
        $this->assertSame(2, (int) $chefCard->filter('.col-count')->text());

        // Retard cumulé en heures : la tâche d'il y a 3 jours, pour 72 heures.
        $retardSection = $this->dashboardSection($crawler, 'Retard cumulé');
        $this->assertSame('72h', $retardSection->filter('.dashboard-delay-total')->text());
        $this->assertStringContainsString('1 tâche en retard au total', (string) $retardSection->filter('.dashboard-delay-total')->attr('aria-label'));
        $ligneRetard = $retardSection->filter('tbody tr');
        $this->assertSame(1, $ligneRetard->count());
        $this->assertStringContainsString('Tache en retard '.$this->runId, $ligneRetard->text());
        $this->assertStringContainsString('72h', $ligneRetard->text());

        // Aucune donnée d'affichage en dur (noms du dashboard factice).
        $textePage = $crawler->filter('body')->text();
        $this->assertStringNotContainsString('SOARES', $textePage);
        $this->assertStringNotContainsString('SEITZ', $textePage);
        $this->assertStringNotContainsString('DUBOIS', $textePage);

        // Burndown et exports : vitrine de l'ancien design, présente sur la page.
        $this->assertSame(1, $crawler->filter('div.db-chart')->count());
        $this->assertSelectorTextContains('.db-chart-title', 'Diagramme de Burndown');
        $boutonsExport = $crawler->filter('.dashboard-export .db-btn');
        $this->assertSame(2, $boutonsExport->count());
        $this->assertSame('CSV', $boutonsExport->eq(0)->text());
        $this->assertSame('PDF', $boutonsExport->eq(1)->text());
    }

    /**
     * Liste des retards : les plus en retard d'abord, 10 lignes max, total
     * réel (compte et heures) porté sur l'intégralité des tâches en retard.
     */
    public function testDelayTableShowsTheMostDelayedFirstCappedAtTenWithTheRealTotal(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Retards '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);

        // 11 tâches en retard, échéances entières : la 11e est la plus en
        // retard, la 1e la moins en retard (masquée par le plafond de 10).
        for ($retard = 11; $retard >= 1; $retard--) {
            $tache = $this->createTache($colonne, 'Tache Retard '.$retard.' '.$this->runId, $this->chef, $this->chef);
            $tache->setDateEcheance(new \DateTimeImmutable('-'.$retard.' hours'));
        }
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/'.$projet->getId());
        $this->assertResponseIsSuccessful();

        $section = $this->dashboardSection($crawler, 'Retard cumulé');
        $lignes = $section->filter('tbody tr');
        $this->assertSame(10, $lignes->count());
        $this->assertStringContainsString('Tache Retard 11 '.$this->runId, $lignes->eq(0)->text());
        $this->assertStringContainsString('Tache Retard 2 '.$this->runId, $lignes->eq(9)->text());
        $this->assertStringNotContainsString('Tache Retard 1 '.$this->runId, $section->text());

        // Total réel sur les 11 tâches (1+2+...+11 = 66h), pas sur les 10
        // lignes affichées (55h) ; le compteur est le total réel, pas 10.
        $this->assertSame('66h', $section->filter('.dashboard-delay-total')->text());
        $this->assertStringContainsString('11 tâches en retard au total', (string) $section->filter('.dashboard-delay-total')->attr('aria-label'));
    }

    // Helpers

    /**
     * Nom affiché dans le sélecteur de projet de la sidebar.
     */
    private function selectorText(Crawler $crawler): string
    {
        return trim($crawler->filter('.project-switcher span')->text());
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
