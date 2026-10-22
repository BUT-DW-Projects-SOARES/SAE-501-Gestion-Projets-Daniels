<?php

namespace App\Tests\Functional\Home\Dashboard;

use App\Entity\Colonne;
use App\Entity\Utilisateur;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Dashboard: /home/dashboard rend le premier projet actif, /home/dashboard/projet-{id} les données réelles
 * (pas de nom en dur), / et /home en 404, 403 non-membre, 404 archivé.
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
     * /home/dashboard redirige vers le premier projet actif du compte
     * (id croissant); l'état vide ne se rend que sans projet.
     */
    public function testDashboardRedirectsToTheFirstActiveProject(): void
    {
        $this->chef = $this->refind($this->chef);
        $premier = $this->createProjet('Projet Dash Premier '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $premier, 'chef_projet');
        $second = $this->createProjet('Projet Dash Second '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $second, 'chef_projet');

        $this->client->request('GET', '/home/dashboard');
        $this->assertResponseRedirects('/home/dashboard/projet-'.$premier->getId());

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Projet Dash Premier '.$this->runId, $crawler->filter('h1')->text());

        // Sur /home/dashboard/projet-{id}, le sélecteur affiche le projet de
        // la page, pas le premier item de la liste.
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$second->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSame('Projet Dash Second '.$this->runId, $this->selectorText($crawler));

        // Dropdown du sélecteur : un item par projet actif, liens vers le
        // dashboard du projet.
        $crawler = $this->client->request('GET', '/home/gestion-projets');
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
        $this->assertSame('Projet Dash Premier '.$this->runId, $paires['/home/dashboard/projet-'.$premier->getId()]);
        $this->assertSame('Projet Dash Second '.$this->runId, $paires['/home/dashboard/projet-'.$second->getId()]);
    }

    /**
     * Anciennes URLs retirées sans redirection : /, /home, /home/{id} et
     * /projet/{id} tombent en 404.
     */
    public function testOldRootAndHomeUrlsAreGone(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Ancien '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        foreach (['/', '/home', '/home/'.$id, '/projet/'.$id] as $chemin) {
            $this->client->request('GET', $chemin);
            $this->assertResponseStatusCodeSame(404, sprintf('%s doit être un 404.', $chemin));
        }
    }

    /**
     * Navigation vers les pages Sprints et Kanban : le menu sidebar, seul
     * point d'entrée (le dashboard ne contient plus de boutons).
     */
    public function testSidebarMenuLinksToTheSprintsAndKanbanPages(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Liens '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Le menu suit le projet courant : liens vers les variantes projet-{id}.
        $sprints = $crawler->filter('.menu-item[href="/home/sprints/projet-'.$id.'"]');
        $this->assertSame(1, $sprints->count());
        $this->assertSame('Sprints', $sprints->text());
        $kanban = $crawler->filter('.menu-item[href="/home/kanban/projet-'.$id.'"]');
        $this->assertSame(1, $kanban->count());
        $this->assertSame('Kanban', $kanban->text());
        // Le dashboard garde son layout, sans boutons d'entrée.
        $this->assertSame(0, $crawler->filter('.dashboard-actions')->count());
    }

    /**
     * Admin : /home/dashboard redirige vers le premier projet actif de la
     * base, id croissant, indépendamment des membres.
     */
    public function testAdminDashboardRedirectsToTheFirstActiveProjectInIdOrder(): void
    {
        $this->chef = $this->refind($this->chef);
        $premier = $this->createProjet('Projet Dash Admin A '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $premier, 'chef_projet');
        $second = $this->createProjet('Projet Dash Admin B '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $second, 'chef_projet');

        $admin = $this->createUser('Admin', 'Dash'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);

        $this->client->request('GET', '/home/dashboard');
        $this->assertResponseRedirects('/home/dashboard/projet-'.$premier->getId());

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Projet Dash Admin A '.$this->runId, $crawler->filter('h1')->text());
    }

    /**
     * Post-login : la redirection atterrit sur /home/dashboard, la landing
     * par défaut (l'ancienne cible /home n'existe plus).
     */
    public function testPostLoginRedirectsToTheDashboard(): void
    {
        $this->logout();

        $this->client->request('GET', '/home/dashboard');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/connexion', (string) $this->client->getResponse()->headers->get('Location'));

        $this->client->followRedirect();
        $crawler = $this->client->getCrawler();
        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => $this->chef->getEmail(),
            'password' => self::PASSWORD,
        ]);
        $this->assertResponseRedirects('/home/dashboard');
    }

    /**
     * Visite anonyme : /home/dashboard est réservé aux connectés,
     * redirection vers la page de connexion.
     */
    public function testAnonymousDashboardRedirectsToLogin(): void
    {
        $this->logout();

        $this->client->request('GET', '/home/dashboard');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * Compte sans projet actif (un seul archivé): /home/dashboard rend l'état vide avec l'appel à
     * créer un projet, pas de redirection, pas de projet-id dans l'URL.
     */
    public function testUserWithoutActiveProjectGetsTheEmptyState(): void
    {
        $bob = $this->createUser('Bob', 'Dash'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $archive = $this->createProjet('Projet Dash Archive '.$this->runId, $bob, true);
        $this->createMembreProjet($bob, $archive, 'chef_projet');

        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSelectorTextContains('.dashboard-empty', 'Aucun projet actif');
        $this->assertSame(1, $crawler->filter('.dashboard-empty a[href="/home/gestion-projets"]')->count());
        $this->assertSame('Aucun projet', $this->selectorText($crawler));
        // Pas de projet-id dans l'URL de l'état vide.
        $this->assertSame('/home/dashboard', $this->client->getRequest()->getRequestUri());

        // Dropdown sans projet : item désactivé, pas de lien.
        $this->assertSame(1, $crawler->filter('.project-dropdown .dropdown-item.disabled')->count());
        $this->assertSelectorTextContains('.project-dropdown .dropdown-item.disabled', 'Aucun projet actif');
        $this->assertSame(0, $crawler->filter('.project-dropdown a.dropdown-item')->count());
    }

    /**
     * Le dashboard d'un projet est ouvert à tout membre (rôle "membre" de
     * la ligne membre_projet), pas seulement au chef.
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

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Projet Dash Membre '.$this->runId, $crawler->filter('h1')->text());

        // Retards : état vide, simple ligne sous le titre, sans carte ni
        // tableau ni compteur d'heures.
        $retardSection = $this->dashboardSection($crawler, 'Retards');
        $this->assertSame(0, $retardSection->filter('.card .table')->count());
        $this->assertSame(0, $retardSection->filter('.dashboard-delay-total')->count());
        $this->assertSame('Aucune donnée.', $retardSection->filter('p')->text());
    }

    public function testNonMemberGets403OnForeignProject(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Interdit '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');

        $bob = $this->createUser('Bob', 'Dash'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseStatusCodeSame(403);
        // La page d'erreur du mode dev expose le code source de l'appelant,
        // donc on vérifie le rendu: aucun dashboard ni titre du projet.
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

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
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

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#projet-'.$id.'-archive')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseStatusCodeSame(404);
        // Même principe que le 403: le mode dev expose le code source de
        // l'appelant, on vérifie le rendu (pas de dashboard ni de titre).
        $this->assertSame(0, $crawler->filter('.dashboard-page')->count());
        foreach ($crawler->filter('h1, h2') as $n) {
            $this->assertStringNotContainsString('Projet Dash 404', (string) $n->nodeValue);
        }

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame('Aucun projet', $this->selectorText($crawler));
    }

    /**
     * Données réelles du projet : têtes kb-tag d'origine, badge chef, retard
     * réel en heures, compteurs cohérents, aucun nom d'affichage en dur.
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
        $enCours = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $terminees = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);

        $retarde = $this->createTache($aFaire, 'Tache en retard '.$this->runId, $this->chef, $this->chef);
        $retarde->setDateEcheance(new \DateTimeImmutable('-3 days'));
        $this->createTache($enCours, 'Tache en cours '.$this->runId, $this->chef, $membre);
        $this->createTache($terminees, 'Tache terminee '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        // Entête : nom et description réels du projet.
        $this->assertStringContainsString('Projet Dash Reel '.$this->runId, $crawler->filter('h1')->text());
        $this->assertSelectorTextContains('.dashboard-subtitle', 'Description dashboard '.$this->runId);

        // Compteurs réels, rangée tâches: 3 au total, 0 à faire (la colonne "A faire" est de type libre,
        // pas afaire), 1 en cours, 1 terminée, 1 en retard. Rangée sprints: 5 zéros.
        $compteurs = $this->dashboardSection($crawler, 'Statistiques')->filter('.dashboard-counters');
        $rangéeTaches = $compteurs->first();
        $this->assertSame('3', $rangéeTaches->filter('.dashboard-counter .dashboard-counter-value')->eq(0)->text());
        $this->assertSame('1', $rangéeTaches->filter('.dashboard-counter--terminees .dashboard-counter-value')->text());
        $this->assertSame('1', $rangéeTaches->filter('.dashboard-counter--encours .dashboard-counter-value')->text());
        $this->assertSame('En cours', $rangéeTaches->filter('.dashboard-counter--encours .dashboard-counter-label')->text());
        $this->assertSame('1', $rangéeTaches->filter('.dashboard-counter--retard .dashboard-counter-value')->text());
        foreach ($compteurs->eq(1)->filter('.dashboard-counter-value') as $valeur) {
            $this->assertSame('0', trim((string) $valeur->nodeValue));
        }

        // Avancement global : les colonnes du projet, têtes kb-tag d'origine
        // mappées par le nom de colonne, tâches réelles.
        $colSection = $this->dashboardSection($crawler, 'Avancement global');
        $colonnes = $colSection->filter('.db-column');
        $this->assertSame(3, $colonnes->count());
        $this->assertStringContainsString('kb-tag--todo', $colonnes->eq(0)->filter('header')->attr('class'));
        $this->assertStringContainsString('kb-tag--doing', $colonnes->eq(1)->filter('header')->attr('class'));
        $this->assertStringContainsString('kb-tag--done', $colonnes->eq(2)->filter('header')->attr('class'));
        $this->assertSame('A faire', $colonnes->eq(0)->filter('header h2')->text());
        $this->assertSame('1 tâches', $colonnes->eq(0)->filter('.col-count')->text());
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
        $this->assertSame('72h, 1 tâche en retard au total', $retardSection->filter('.dashboard-delay-total')->text());
        $this->assertSame(', 1 tâche en retard au total', $retardSection->filter('.dashboard-delay-total .visually-hidden')->text());
        $ligneRetard = $retardSection->filter('tbody tr');
        $this->assertSame(1, $ligneRetard->count());
        $this->assertStringContainsString('Tache en retard '.$this->runId, $ligneRetard->text());
        $this->assertStringContainsString('72h', $ligneRetard->text());

        // Aucune donnée d'affichage en dur (noms du dashboard factice).
        $textePage = $crawler->filter('body')->text();
        $this->assertStringNotContainsString('SOARES', $textePage);
        $this->assertStringNotContainsString('SEITZ', $textePage);
        $this->assertStringNotContainsString('DUBOIS', $textePage);

        // Burndown et exports : données réelles du projet, les deux boutons
        // sont des liens vers les exports CSV et PDF du projet.
        $this->assertSame(1, $crawler->filter('div.db-chart')->count());
        $this->assertSelectorTextContains('.db-chart-title', 'Diagramme de Burndown');
        $seriesBurndown = $crawler->filter('.db-chart svg polyline');
        $this->assertSame(2, $seriesBurndown->count());
        // Un point (cercle) par jour et par série, les cercles sont des
        // frères des polylines dans le SVG, pas des enfants.
        $cercles = $crawler->filter('.db-chart svg circle');
        $this->assertGreaterThan(2, (int) $cercles->count());
        $this->assertSame(0, $cercles->count() % 2, 'Deux séries sur la même fenêtre de jours, nombre de points pair.');
        $liensExport = $crawler->filter('.db-export a.db-btn');
        $this->assertSame(2, $liensExport->count());
        $this->assertSame(0, $crawler->filter('.db-export button.db-btn')->count());
        $this->assertSelectorTextContains('.db-export h3', 'Exporter');
        $this->assertSame('CSV', $liensExport->eq(0)->text());
        $this->assertSame('PDF', $liensExport->eq(1)->text());
        $this->assertSame('/home/dashboard/projet-'.$projet->getId().'/export/csv', $liensExport->eq(0)->attr('href'));
        $this->assertSame('/home/dashboard/projet-'.$projet->getId().'/export/pdf', $liensExport->eq(1)->attr('href'));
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

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        $section = $this->dashboardSection($crawler, 'Retard cumulé');
        $lignes = $section->filter('tbody tr');
        $this->assertSame(10, $lignes->count());
        $this->assertStringContainsString('Tache Retard 11 '.$this->runId, $lignes->eq(0)->text());
        $this->assertStringContainsString('Tache Retard 2 '.$this->runId, $lignes->eq(9)->text());
        $this->assertStringNotContainsString('Tache Retard 1 '.$this->runId, $section->text());

        // Total réel sur les 11 tâches (1+2+...+11 = 66h), pas sur les 10
        // lignes affichées (55h). Le compteur est le total réel, pas 10.
        $this->assertSame('66h, 11 tâches en retard au total', $section->filter('.dashboard-delay-total')->text());
        $this->assertSame(', 11 tâches en retard au total', $section->filter('.dashboard-delay-total .visually-hidden')->text());
    }

    /**
     * Les 5 compteurs tâches du dashboard correspondent aux deltas de la carte admin; la tâche à
     * échéance passée compte en retard des deux côtés et alimente la section Retards, hors colonne Terminés.
     */
    public function testTaskCountersMatchTheAdminDashboard(): void
    {
        $this->chef = $this->refind($this->chef);
        $admin = $this->createUser('Admin', 'Dash'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $projet = $this->createProjet('Projet Dash Compteurs '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonneAFaire = $this->createColonne($projet, 'À faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $colonneEnCours = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $colonneTerminees = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);
        $colonneBac = $this->createColonne($projet, 'Bac', 4);
        $id = $projet->getId();

        // Admin : valeurs de départ des 5 compteurs tâches (globales).
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $avant = [
            'total' => (int) $crawler->filter('#admin-count-taches-total')->text(),
            'afaire' => (int) $crawler->filter('#admin-count-taches-afaire')->text(),
            'cours' => (int) $crawler->filter('#admin-count-taches-cours')->text(),
            'terminees' => (int) $crawler->filter('#admin-count-taches-terminees')->text(),
            'retard' => (int) $crawler->filter('#admin-count-taches-retard')->text(),
        ];

        // 4 tâches, une par colonne; seules Terminés et le Bac ont une échéance (passée), la première ne compte pas en retard.
        // Les requêtes kernel ont vidangé le gestionnaire: on recharge les fixtures (sinon Doctrine les voit comme de nouvelles entités).
        $this->logout();
        $this->login($this->chef->getEmail(), self::PASSWORD);
        $this->chef = $this->refind($this->chef);
        $projet = $this->refind($projet);
        $colonneAFaire = $this->refind($colonneAFaire);
        $colonneEnCours = $this->refind($colonneEnCours);
        $colonneTerminees = $this->refind($colonneTerminees);
        $colonneBac = $this->refind($colonneBac);
        $this->createTache($colonneAFaire, 'Tache AF '.$this->runId, $this->chef, $this->chef);
        $this->createTache($colonneEnCours, 'Tache EC '.$this->runId, $this->chef, $this->chef);
        $tacheTerminee = $this->createTache($colonneTerminees, 'Tache TT '.$this->runId, $this->chef, $this->chef);
        $tacheTerminee->setDateEcheance(new \DateTimeImmutable('-3 days'));
        $tacheRetardee = $this->createTache($colonneBac, 'Tache Retard '.$this->runId, $this->chef, $this->chef);
        $tacheRetardee->setDateEcheance(new \DateTimeImmutable('-3 days'));
        $this->entityManager()->flush();

        // Dashboard : la tâche terminée est exclue des retards, celle du Bac
        // les alimente pour 72 heures.
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $rangéeTaches = $this->dashboardSection($crawler, 'Statistiques')->filter('.dashboard-counters')->first();
        $this->assertSame('4', $rangéeTaches->filter('.dashboard-counter .dashboard-counter-value')->eq(0)->text());
        $this->assertSame('1', $rangéeTaches->filter('.dashboard-counter--afaire .dashboard-counter-value')->text());
        $this->assertSame('1', $rangéeTaches->filter('.dashboard-counter--encours .dashboard-counter-value')->text());
        $this->assertSame('1', $rangéeTaches->filter('.dashboard-counter--terminees .dashboard-counter-value')->text());
        $this->assertSame('1', $rangéeTaches->filter('.dashboard-counter--retard .dashboard-counter-value')->text());
        $retardSection = $this->dashboardSection($crawler, 'Retard cumulé');
        $this->assertSame('72h, 1 tâche en retard au total', $retardSection->filter('.dashboard-delay-total')->text());
        $lignes = $retardSection->filter('tbody tr');
        $this->assertSame(1, $lignes->count());
        $this->assertStringContainsString('Tache Retard '.$this->runId, $lignes->text());

        // Admin : deltas égaux aux valeurs du dashboard.
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame($avant['total'] + 4, (int) $crawler->filter('#admin-count-taches-total')->text());
        $this->assertSame($avant['afaire'] + 1, (int) $crawler->filter('#admin-count-taches-afaire')->text());
        $this->assertSame($avant['cours'] + 1, (int) $crawler->filter('#admin-count-taches-cours')->text());
        $this->assertSame($avant['terminees'] + 1, (int) $crawler->filter('#admin-count-taches-terminees')->text());
        $this->assertSame($avant['retard'] + 1, (int) $crawler->filter('#admin-count-taches-retard')->text());
    }

    /**
     * Donut de répartition par statut : rendu cohérent avec les compteurs
     * (4 segments, le retard est un surcroît), mis à jour après une tâche
     * ajoutée, total du projet au centre.
     */
    public function testDonutShowsTheDistributionByStatusAndFollowsTheTaskChanges(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Donut '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $enCours = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $terminees = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);

        $retarde = $this->createTache($aFaire, 'Tache donut retard '.$this->runId, $this->chef, $this->chef);
        $retarde->setDateEcheance(new \DateTimeImmutable('-3 days'));
        $this->createTache($enCours, 'Tache donut cours '.$this->runId, $this->chef, $this->chef);
        $this->createTache($terminees, 'Tache donut fin '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        // Layout : diagramme à gauche, donut à droite, les deux cartes dans
        // la section Burndown, titre du donut dans la card-header comme les
        // autres cartes.
        $section = $this->dashboardSection($crawler, 'Burndown');
        $this->assertSame(2, $section->filter('.db-charts > .card')->count());
        $this->assertSelectorTextContains('.db-donut-card .card-header', 'Répartition des tâches par statut');

        // SVG accessible : role img, aria-label avec les valeurs réelles.
        $svg = $section->filter('.db-donut-card svg');
        $this->assertSame(1, $svg->count());
        $this->assertSame('img', $svg->attr('role'));
        $aria = $svg->attr('aria-label');
        $this->assertStringContainsString('Répartition des tâches par statut', $aria);
        foreach (['À faire 1', 'En cours 1', 'Terminées 1', 'En retard 1', ', total 3 tâches'] as $partie) {
            $this->assertStringContainsString($partie, $aria);
        }

        // 4 segments (le retard est un surcroît, pas un statut exclusif),
        // légende lisible sans couleur : libellé + valeur + pourcentage.
        $this->assertSame(4, $svg->filter('circle')->count());
        $items = $section->filter('.db-donut-legende-item');
        $this->assertSame(4, $items->count());
        $libelles = [];
        foreach ($items as $item) {
            $libelles[] = (new Crawler($item))->filter('.db-donut-legende-libelle')->text();
        }
        $this->assertSame(['À faire', 'En cours', 'Terminées', 'En retard'], $libelles);
        foreach ($items as $index => $item) {
            $this->assertSame('1 (25%)', (new Crawler($item))->filter('.db-donut-legende-valeur')->text());
        }

        // Valeurs de la légende cohérentes avec les 5 compteurs du projet.
        $compteurs = $this->dashboardSection($crawler, 'Statistiques')->filter('.dashboard-counters')->first();
        $valeurs = [
            $compteurs->filter('.dashboard-counter--afaire .dashboard-counter-value')->text(),
            $compteurs->filter('.dashboard-counter--encours .dashboard-counter-value')->text(),
            $compteurs->filter('.dashboard-counter--terminees .dashboard-counter-value')->text(),
            $compteurs->filter('.dashboard-counter--retard .dashboard-counter-value')->text(),
        ];
        foreach ($items as $index => $item) {
            $this->assertStringStartsWith($valeurs[$index].' (', (new Crawler($item))->filter('.db-donut-legende-valeur')->text());
        }

        // Total du projet au centre du donut.
        $this->assertSame('3', $section->filter('.db-donut-total')->text());

        // Nouvelle tâche à faire : la répartition suit les compteurs
        // (2 sur 5 = 40 %, les autres 1 sur 5 = 20 %).
        $this->chef = $this->refind($this->chef);
        $aFaire = $this->refind($aFaire);
        $this->createTache($aFaire, 'Tache donut af2 '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();
        $section = $this->dashboardSection($crawler, 'Burndown');
        $this->assertStringContainsString(', total 4 tâches', $section->filter('.db-donut-card svg')->attr('aria-label'));
        $items = $section->filter('.db-donut-legende-item');
        $this->assertSame(4, $items->count());
        $this->assertSame('À faire', $items->eq(0)->filter('.db-donut-legende-libelle')->text());
        $this->assertSame('2 (40%)', $items->eq(0)->filter('.db-donut-legende-valeur')->text());
        $this->assertSame('1 (20%)', $items->eq(1)->filter('.db-donut-legende-valeur')->text());
        $this->assertSame('4', $section->filter('.db-donut-total')->text());
    }

    /**
     * Projet sans tâche : pas de donut (ni SVG, ni légende), état vide
     * comme les autres sections.
     */
    public function testDonutOfTheEmptyProjectIsAbsent(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Donut Vide '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        // Pas de carte donut ni de SVG, état vide unique de la section
        // Burndown (le message du burndown couvre l'absence de tâche).
        $section = $this->dashboardSection($crawler, 'Burndown');
        $this->assertSame(0, $section->filter('.db-donut-card')->count());
        $this->assertSame(0, $section->filter('svg')->count());
        $this->assertSame('Aucune tâche sur ce projet : le diagramme reste vide.', $section->filter('p.text-muted')->text());
    }

    /**
     * Fenêtre burndown vide (début du projet dans le futur) : le message
     * remplace la carte burndown, donut et bloc exports restent rendus.
     */
    public function testDonutAndExportsStayWhenTheBurndownWindowIsEmpty(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Donut Futur '.$this->runId, $this->chef);
        $debut = new \DateTimeImmutable('+5 days');
        $projet->setDateDebut($debut);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $this->createTache($aFaire, 'Tache donut futur '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        $section = $this->dashboardSection($crawler, 'Burndown');
        // Pas de carte burndown : son message prend sa place dans .db-charts.
        $this->assertSame(0, $section->filter('.db-chart')->count());
        $message = 'Le projet démarre le '.$debut->format('d/m/Y').' : le diagramme de burndown est vide pour l\'instant.';
        $this->assertSame($message, $section->filter('.db-charts > p.text-muted')->text());
        // Donut toujours rendu : carte, SVG, le seul segment non nul, total
        // singulier dans l'aria-label.
        $this->assertSame(1, $section->filter('.db-donut-card')->count());
        $this->assertSame(1, $section->filter('.db-donut-card svg')->count());
        $this->assertSame(1, $section->filter('.db-donut-card svg circle')->count());
        $this->assertStringEndsWith(', total 1 tâche', $section->filter('.db-donut-card svg')->attr('aria-label'));
        // Bloc exports toujours rendu.
        $this->assertSame(1, $section->filter('.db-export')->count());
        $this->assertSame('Exporter', $section->filter('.db-export h3')->text());
    }

    /**
     * Tâches toutes hors des colonnes de statut (colonne libre) : pas de
     * SVG donut, message de la carte, le burndown reste rendu.
     */
    public function testDonutShowsTheEmptyMessageWhenNoTaskIsInAStatusColumn(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Donut Libre '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $libre = $this->createColonne($projet, 'Bac', 1);
        $this->createTache($libre, 'Tache donut libre '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        $section = $this->dashboardSection($crawler, 'Burndown');
        // Le burndown reste rendu (fenêtre depuis la plus vieille tâche).
        $this->assertSame(1, $section->filter('.db-chart')->count());
        // Donut sans segment : carte avec message, pas de SVG.
        $this->assertSame(1, $section->filter('.db-donut-card')->count());
        $this->assertSame(0, $section->filter('.db-donut-card svg')->count());
        $this->assertSame('Aucune tâche dans les colonnes de statut.', $section->filter('.db-donut-card p.text-muted')->text());
    }

    /**
     * État vide combiné : début du projet dans le futur et tâche seulement
     * dans une colonne libre : les deux messages vides sont rendus.
     */
    public function testEmptyBurndownWindowAndNoStatusColumnShowBothEmptyMessages(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Dash Donut Double Vide '.$this->runId, $this->chef);
        $debut = new \DateTimeImmutable('+5 days');
        $projet->setDateDebut($debut);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $libre = $this->createColonne($projet, 'Bac', 1);
        $this->createTache($libre, 'Tache donut double vide '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();

        $section = $this->dashboardSection($crawler, 'Burndown');
        // Pas de carte burndown : son message est dans .db-charts.
        $this->assertSame(0, $section->filter('.db-chart')->count());
        $message = 'Le projet démarre le '.$debut->format('d/m/Y').' : le diagramme de burndown est vide pour l\'instant.';
        $this->assertSame($message, $section->filter('.db-charts > p.text-muted')->text());
        // Donut sans segment : carte avec son message, pas de SVG.
        $this->assertSame(1, $section->filter('.db-donut-card')->count());
        $this->assertSame(0, $section->filter('.db-donut-card svg')->count());
        $this->assertSame('Aucune tâche dans les colonnes de statut.', $section->filter('.db-donut-card p.text-muted')->text());
        // Bloc exports toujours rendu.
        $this->assertSame(1, $section->filter('.db-export')->count());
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
