<?php

namespace App\Tests\Functional\Home\Taches;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Utilisateur;
use App\Tests\Functional\ProjetTestFixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Recherche de tâches (loupe kanban et sprints): filtres GET cumulés en ET,
 * jokers échappés, bornes de dates, en retard, tri, état vide, 403/404.
 * Les lignes de critères couvrent les deux boards (kanban et sprints).
 */
final class TachesRechercheTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-recherche';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('TachesRecherche');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * Les deux boards portent la recherche: préfixe d'URL et sélecteur du board.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function providerBoards(): iterable
    {
        yield 'kanban' => ['/home/kanban/projet-', '.kanban-board'];
        yield 'sprints' => ['/home/sprints/projet-', '.sprint-board'];
    }

    /**
     * Projet de test: chef + membre, 4 colonnes (un type chacune), 2 sprints.
     *
     * @return array{0: Projet, 1: Utilisateur, 2: Colonne, 3: Colonne, 4: Colonne, 5: Colonne, 6: Sprint, 7: Sprint}
     */
    private function fixtureProjet(): array
    {
        $projet = $this->createProjet('Projet Recherche '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Rech'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');

        $aFaire = $this->createColonne($projet, 'A faire '.$this->runId, 1, null, null, Colonne::TYPE_A_FAIRE);
        $enCours = $this->createColonne($projet, 'En cours '.$this->runId, 2, null, null, Colonne::TYPE_EN_COURS);
        $terminees = $this->createColonne($projet, 'Terminees '.$this->runId, 3, null, null, Colonne::TYPE_FIN);
        $libre = $this->createColonne($projet, 'Libre '.$this->runId, 4, null, null, Colonne::TYPE_LIBRE);

        $maintenant = new \DateTimeImmutable();
        $sprintA = $this->createSprint($projet, 'Sprint A '.$this->runId, $maintenant->modify('-7 days'), $maintenant->modify('-1 days'));
        $sprintB = $this->createSprint($projet, 'Sprint B '.$this->runId, $maintenant->modify('+1 days'), $maintenant->modify('+7 days'));

        return [$projet, $membre, $aFaire, $enCours, $terminees, $libre, $sprintA, $sprintB];
    }

    /**
     * GET du board avec paramètres de recherche, page attendue en 200.
     */
    private function pageRecherche(string $board, int $projetId, array $params): Crawler
    {
        $crawler = $this->client->request('GET', $board.$projetId, $params);
        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * Titres des lignes du tableau de résultats, dans l'ordre rendu.
     */
    private function titresResultats(Crawler $crawler): array
    {
        $titres = [];
        $crawler->filter('.taches-recherche-resultats tr')->each(function ($n) use (&$titres): void {
            $titres[] = trim($n->filter('td:first-child')->text());
        });

        return $titres;
    }

    /**
     * LOUPE: bouton loupe présent, modale fermée (pas d'ouverture auto),
     * board et drag-and-drop inchangés.
     */
    #[DataProvider('providerBoards')]
    public function testLoupePresenteEtModaleFermeeParDefaut(string $board, string $selecteurBoard): void
    {
        [$projet, $membre] = $this->fixtureProjet();
        $id = $projet->getId();

        $crawler = $this->client->request('GET', $board.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('button.taches-recherche-btn')->count());
        // Modale rendue dans le DOM mais fermée, pas de script d'ouverture ni
        // d'attribut de garde.
        $this->assertSame(1, $crawler->filter('#modal-taches-recherche.modal:not(.show)')->count());
        $this->assertStringNotContainsString("getElementById('modal-taches-recherche')", (string) $this->client->getResponse()->getContent());
        $this->assertStringNotContainsString('data-taches-recherche-ouverte', (string) $this->client->getResponse()->getContent());
        // Les sélecteurs sont déjà remplis (choix chargés hors paramètre
        // recherche): le formulaire est utilisable au premier clic.
        $this->assertStringContainsString($membre->getPrenom().' '.$membre->getNom(), (string) $crawler->filter('#taches-recherche-responsable')->text());
        $this->assertStringContainsString('A faire '.$this->runId, (string) $crawler->filter('#taches-recherche-colonne')->text());
        $this->assertStringContainsString('Sprint A '.$this->runId, (string) $crawler->filter('#taches-recherche-sprint')->text());
        // Le tableau de résultats n'est pas rendu.
        $this->assertSame(0, $crawler->filter('.taches-recherche-resultats')->count());
        // Le board est intact (cible du drag-and-drop conservée).
        $this->assertSame(1, $crawler->filter($selecteurBoard)->count());
        $this->assertNotNull($crawler->filter($selecteurBoard)->attr('data-url-base'));
    }

    /**
     * HIGHLIGHT: recherche active, la carte du board correspondant aux
     * critères porte la classe de surbrillance, les autres non; sans
     * paramètre recherche, aucune carte surbrillannée.
     */
    #[DataProvider('providerBoards')]
    public function testSurbrillanceDesCartesCorrespondantes(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire, $enCours] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'Design du site '.$this->runId, $this->chef);
        $this->createTache($enCours, 'Refonte du module '.$this->runId, $this->chef, null, null, 'basse');

        // Sans paramètre recherche: les deux cartes sont rendues, aucune
        // n'est surbrillonnée.
        $crawler = $this->client->request('GET', $board.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $crawler->filter('.col-card')->count());
        $this->assertSame(0, $crawler->filter('.taches-recherche-match')->count());

        // Recherche active: seule la carte correspondante est surbrillonnée.
        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'priorite' => 'basse']);
        $this->assertSame(2, $crawler->filter('.col-card')->count());
        $this->assertSame(1, $crawler->filter('.col-card.taches-recherche-match')->count());
        $this->assertStringContainsString('Refonte du module '.$this->runId, (string) $crawler->filter('.col-card.taches-recherche-match')->text());
        // Le board est intact derrière la surbrillance.
        $this->assertSame(1, $crawler->filter($selecteurBoard)->count());
    }

    /**
     * MODALE_INITIALE + TRI: ?recherche=1 sans critère ouvre la modale avec
     * toutes les tâches du projet, tri échéance (sans échéance en dernier)
     * puis titre.
     */
    #[DataProvider('providerBoards')]
    public function testRechercheSansCritereListeToutLeProjetTrie(string $board, string $selecteurBoard): void
    {
        [$projet, $membre, $aFaire, , $terminees, $libre] = $this->fixtureProjet();
        $id = $projet->getId();

        $retard = new \DateTimeImmutable('-3 days');
        $futur = new \DateTimeImmutable('+3 days');
        $this->createTache($aFaire, 'T Retard '.$this->runId, $this->chef, $membre, null, 'basse', $retard);
        $this->createTache($aFaire, 'T Futur A '.$this->runId, $this->chef, null, null, 'urgente', $futur);
        $this->createTache($libre, 'T Futur B '.$this->runId, $this->chef, null, null, 'moyenne', $futur);
        $this->createTache($terminees, 'T Sans Echeance '.$this->runId, $this->chef);

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1']);
        // La modale s'ouvre automatiquement au rendu: l'attribut de garde est
        // rendu dans le markup, le script le vérifie, sur l'event turbo:load,
        // avant l'appel Bootstrap (pinné des deux côtés).
        $this->assertStringContainsString("getElementById('modal-taches-recherche')", (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('data-taches-recherche-ouverte', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString("hasAttribute('data-taches-recherche-ouverte')", (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString("addEventListener('turbo:load'", (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('bootstrap.Modal.getOrCreateInstance', (string) $this->client->getResponse()->getContent());
        $this->assertSame([
            'T Retard '.$this->runId,
            'T Futur A '.$this->runId,
            'T Futur B '.$this->runId,
            'T Sans Echeance '.$this->runId,
        ], $this->titresResultats($crawler));
        // Le board reste affiché derrière la modale.
        $this->assertSame(1, $crawler->filter($selecteurBoard)->count());
    }

    /**
     * ACCES_403 / ACCES_404: garde du board sur l'URL de recherche, rien
     * n'est affiché; l'admin global (non-membre) a accès.
     */
    #[DataProvider('providerBoards')]
    public function testAccesRefuse403EtProjetArchiveOuInconnu404(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire] = $this->fixtureProjet();
        $id = $projet->getId();
        $this->createTache($aFaire, 'T Secret '.$this->runId, $this->chef);

        // Membre (chef): accès normal, la tâche est dans les résultats.
        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1']);
        $this->assertSame(['T Secret '.$this->runId], $this->titresResultats($crawler));

        // Non-membre non-admin: 403, aucune tâche affichée.
        $intrus = $this->createUser('Intrus', 'Rech'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($intrus->getEmail(), self::PASSWORD);
        $this->client->request('GET', $board.$id, ['recherche' => '1', 'statut' => 'afaire']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringNotContainsString('T Secret '.$this->runId, (string) $this->client->getResponse()->getContent());

        // Admin global (non-membre): accès autorisé (garde du board).
        $admin = $this->createUser('Admin', 'Rech'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);
        $this->client->request('GET', $board.$id, ['recherche' => '1']);
        $this->assertResponseIsSuccessful();

        // Projet archivé: 404 même pour le chef (refind: les requêtes de login
        // ont vidé l'identité map, le chef est détaché).
        $this->chef = $this->refind($this->chef);
        $archive = $this->createProjet('Projet Recherche Archive '.$this->runId, $this->chef, true);
        $this->createMembreProjet($this->chef, $archive, 'chef_projet');
        $this->client->request('GET', $board.$archive->getId(), ['recherche' => '1']);
        $this->assertResponseStatusCodeSame(404);

        // Projet inconnu: 404.
        $this->client->request('GET', $board.'999999', ['recherche' => '1']);
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * Q_TITRE / Q_DESCRIPTION: LIKE insensible à la casse sur titre et
     * description, les deux regroupés dans un seul critère.
     */
    #[DataProvider('providerBoards')]
    public function testMotCleTitreEtDescriptionInsensibleACasse(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'Design du site '.$this->runId, $this->chef);
        $this->createTache($aFaire, 'Refactorisation '.$this->runId, $this->chef);
        $sansMot = $this->createTache($aFaire, 'Tache Sans Mot '.$this->runId, $this->chef);
        $sansMot->setDescription('Le design doit être revisite '.$this->runId);
        $this->entityManager()->flush();

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'q' => 'design']);
        $this->assertSame([
            'Design du site '.$this->runId,
            'Tache Sans Mot '.$this->runId,
        ], $this->titresResultats($crawler));

        // Même résultat en casse différente.
        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'q' => 'DESIGN']);
        $this->assertCount(2, $this->titresResultats($crawler));
    }

    /**
     * Q_JOKERS: "%", "_" et le backslash sont échappés, recherche littérale
     * (jamais toute la table).
     */
    #[DataProvider('providerBoards')]
    public function testMotCleJokersEchapes(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'A \ B '.$this->runId, $this->chef);
        $this->createTache($aFaire, 'A % B '.$this->runId, $this->chef);
        $this->createTache($aFaire, 'C _ D '.$this->runId, $this->chef);
        $this->createTache($aFaire, 'Ordinaire '.$this->runId, $this->chef);

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'q' => '%']);
        $this->assertSame(['A % B '.$this->runId], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'q' => '_']);
        $this->assertSame(['C _ D '.$this->runId], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'q' => 'A \ B']);
        $this->assertSame(['A \ B '.$this->runId], $this->titresResultats($crawler));
    }

    /**
     * Garde de parsing: une valeur mal formée (priorite inconnue, colonne
     * non numerique) est ignorée, critere non applique, liste complete.
     */
    #[DataProvider('providerBoards')]
    public function testCriteresInvalidesIgnorees(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire, $enCours] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'T Un '.$this->runId, $this->chef);
        $this->createTache($enCours, 'T Deux '.$this->runId, $this->chef);

        $complet = [
            'T Deux '.$this->runId,
            'T Un '.$this->runId,
        ];

        // Priorite inconnue: critere non applique.
        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'priorite' => 'xxx']);
        $this->assertSame($complet, $this->titresResultats($crawler));

        // Colonne non numerique: critere non applique.
        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'colonne' => 'abc']);
        $this->assertSame($complet, $this->titresResultats($crawler));
    }

    /**
     * RESP_MEMBRE / RESP_AUCUN: filtre par responsable (id de membre) ou
     * "sans responsable".
     */
    #[DataProvider('providerBoards')]
    public function testResponsableMembreEtSansResponsable(string $board, string $selecteurBoard): void
    {
        [$projet, $membre, $aFaire] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'T Membre '.$this->runId, $this->chef, $membre);
        $this->createTache($aFaire, 'T Chef '.$this->runId, $this->chef, $this->chef);
        $this->createTache($aFaire, 'T Sans Resp '.$this->runId, $this->chef);

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'responsable' => (string) $membre->getId()]);
        $this->assertSame(['T Membre '.$this->runId], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'responsable' => (string) $this->chef->getId()]);
        $this->assertSame(['T Chef '.$this->runId], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'responsable' => 'sans']);
        $this->assertSame(['T Sans Resp '.$this->runId], $this->titresResultats($crawler));
    }

    /**
     * PRIO: filtre par priorité (valeurs de TacheService::PRIORITES).
     */
    #[DataProvider('providerBoards')]
    public function testPriorite(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'T Basse '.$this->runId, $this->chef, null, null, 'basse');
        $this->createTache($aFaire, 'T Moyenne '.$this->runId, $this->chef, null, null, 'moyenne');
        $this->createTache($aFaire, 'T Urgente '.$this->runId, $this->chef, null, null, 'urgente');

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'priorite' => 'urgente']);
        $this->assertSame(['T Urgente '.$this->runId], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'priorite' => 'basse']);
        $this->assertSame(['T Basse '.$this->runId], $this->titresResultats($crawler));
    }

    /**
     * STATUT: filtre sur le type de colonne (source de vérité des compteurs),
     * jamais sur le nom de la colonne.
     */
    #[DataProvider('providerBoards')]
    public function testStatut(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire, , , $libre] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'T Statut A '.$this->runId, $this->chef);
        $this->createTache($aFaire, 'T Statut B '.$this->runId, $this->chef);
        $this->createTache($libre, 'T Statut C '.$this->runId, $this->chef);

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'statut' => 'afaire']);
        $this->assertSame([
            'T Statut A '.$this->runId,
            'T Statut B '.$this->runId,
        ], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'statut' => 'libre']);
        $this->assertSame(['T Statut C '.$this->runId], $this->titresResultats($crawler));
    }

    /**
     * COLONNE: id d'une colonne du projet filtre, id d'une colonne d'un
     * autre projet renvoie vide (état vide affiché).
     */
    #[DataProvider('providerBoards')]
    public function testColonnePropreEtColonneEtrangere(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire, $enCours] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'T A '.$this->runId, $this->chef);
        $this->createTache($enCours, 'T B '.$this->runId, $this->chef);

        $autre = $this->createProjet('Projet Recherche Autre '.$this->runId, $this->chef);
        $colonneEtrangere = $this->createColonne($autre, 'Colonne Etrangere '.$this->runId, 1);

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'colonne' => (string) $aFaire->getId()]);
        $this->assertSame(['T A '.$this->runId], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'colonne' => (string) $colonneEtrangere->getId()]);
        $this->assertSame(0, $crawler->filter('.taches-recherche-resultats tr')->count());
        $this->assertSelectorTextContains('.taches-recherche-vide', 'Aucune tâche ne correspond aux critères.');
    }

    /**
     * SPRINT: id d'un sprint du projet filtre, "sans sprint" cherche NULL,
     * id d'un sprint d'un autre projet renvoie vide.
     */
    #[DataProvider('providerBoards')]
    public function testSprintEtSansSprint(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire, , , , $sprintA] = $this->fixtureProjet();
        $id = $projet->getId();

        $this->createTache($aFaire, 'T Sprint A '.$this->runId, $this->chef, null, null, 'basse', null, $sprintA);
        $this->createTache($aFaire, 'T Sans Sprint '.$this->runId, $this->chef);

        $autre = $this->createProjet('Projet Recherche Sprint '.$this->runId, $this->chef);
        $maintenant = new \DateTimeImmutable();
        $sprintEtranger = $this->createSprint($autre, 'Sprint Etranger '.$this->runId, $maintenant->modify('-1 days'), $maintenant->modify('+1 days'));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'sprint' => (string) $sprintA->getId()]);
        $this->assertSame(['T Sprint A '.$this->runId], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'sprint' => 'sans']);
        $this->assertSame(['T Sans Sprint '.$this->runId], $this->titresResultats($crawler));

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'sprint' => (string) $sprintEtranger->getId()]);
        $this->assertSame(0, $crawler->filter('.taches-recherche-resultats tr')->count());
    }

    /**
     * DATE_PLAGE: bornes incluses (BETWEEN), tâches sans échéance exclues
     * dès qu'une borne est posée, borne invalide ignorée.
     */
    #[DataProvider('providerBoards')]
    public function testPlageEcheance(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire] = $this->fixtureProjet();
        $id = $projet->getId();

        $maintenant = new \DateTimeImmutable();
        $this->createTache($aFaire, 'T Passe '.$this->runId, $this->chef, null, null, 'basse', $maintenant->modify('-5 days'));
        $this->createTache($aFaire, 'T AujourdHui '.$this->runId, $this->chef, null, null, 'basse', $maintenant->modify('today 12:00'));
        $this->createTache($aFaire, 'T Futur '.$this->runId, $this->chef, null, null, 'basse', $maintenant->modify('+5 days'));
        $this->createTache($aFaire, 'T Sans Date '.$this->runId, $this->chef);

        // Les deux bornes posées: seule l'échéance d'aujourd'hui est dans
        // la plage, les tâches sans échéance sont exclues.
        $crawler = $this->pageRecherche($board, $id, [
            'recherche' => '1',
            'echeanceDu' => $maintenant->modify('-3 days')->format('Y-m-d'),
            'echeanceAu' => $maintenant->modify('+3 days')->format('Y-m-d'),
        ]);
        $this->assertSame(['T AujourdHui '.$this->runId], $this->titresResultats($crawler));

        // Borne unique: "au" seule garde les échéances passées.
        $crawler = $this->pageRecherche($board, $id, [
            'recherche' => '1',
            'echeanceAu' => $maintenant->modify('+3 days')->format('Y-m-d'),
        ]);
        $this->assertSame(['T Passe '.$this->runId, 'T AujourdHui '.$this->runId], $this->titresResultats($crawler));

        // Borne unique: "du" seul garde les échéances futures.
        $crawler = $this->pageRecherche($board, $id, [
            'recherche' => '1',
            'echeanceDu' => $maintenant->modify('-1 day')->format('Y-m-d'),
        ]);
        $this->assertSame(['T AujourdHui '.$this->runId, 'T Futur '.$this->runId], $this->titresResultats($crawler));

        // Bornes invalides: critères ignorés, toutes les tâches (sans date en dernier).
        $crawler = $this->pageRecherche($board, $id, [
            'recherche' => '1',
            'echeanceDu' => 'abc',
            'echeanceAu' => '2026-02-30',
        ]);
        $this->assertSame([
            'T Passe '.$this->runId,
            'T AujourdHui '.$this->runId,
            'T Futur '.$this->runId,
            'T Sans Date '.$this->runId,
        ], $this->titresResultats($crawler));
    }

    /**
     * RETARD: même sémantique que les compteurs du dashboard (échéance
     * passée ET colonne hors type fin).
     */
    #[DataProvider('providerBoards')]
    public function testEnRetard(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire, $enCours, $terminees, $libre] = $this->fixtureProjet();
        $id = $projet->getId();

        $maintenant = new \DateTimeImmutable();
        $this->createTache($aFaire, 'T Retard Afaire '.$this->runId, $this->chef, null, null, 'basse', $maintenant->modify('-3 days'));
        $this->createTache($enCours, 'T Retard Encours '.$this->runId, $this->chef, null, null, 'basse', $maintenant->modify('-2 days'));
        $this->createTache($terminees, 'T Retard Fin '.$this->runId, $this->chef, null, null, 'basse', $maintenant->modify('-3 days'));
        $this->createTache($libre, 'T Retard Libre '.$this->runId, $this->chef, null, null, 'basse', $maintenant->modify('-2 days'));
        $this->createTache($aFaire, 'T Pas Encore '.$this->runId, $this->chef, null, null, 'basse', $maintenant->modify('+2 days'));
        $this->createTache($aFaire, 'T Sans Date '.$this->runId, $this->chef);

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'enRetard' => '1']);
        $this->assertSame([
            'T Retard Afaire '.$this->runId,
            'T Retard Encours '.$this->runId,
            'T Retard Libre '.$this->runId,
        ], $this->titresResultats($crawler));
    }

    /**
     * COMBINE: intersection (ET) de trois critères, critères visibles dans
     * l'URL.
     */
    #[DataProvider('providerBoards')]
    public function testCombinaisonDeCriteres(string $board, string $selecteurBoard): void
    {
        [$projet, $membre, $aFaire, , , , $sprintA] = $this->fixtureProjet();
        $id = $projet->getId();

        $maintenant = new \DateTimeImmutable();
        $this->createTache($aFaire, 'Design du site '.$this->runId, $this->chef, $membre, null, 'urgente', $maintenant->modify('+2 days'), $sprintA);
        $this->createTache($aFaire, 'Design mobile '.$this->runId, $this->chef, null, null, 'urgente', $maintenant->modify('+2 days'), $sprintA);
        $this->createTache($aFaire, 'Design web '.$this->runId, $this->chef, $membre, null, 'basse', $maintenant->modify('+2 days'), $sprintA);
        $this->createTache($aFaire, 'Refonte du site '.$this->runId, $this->chef, $membre, null, 'urgente', $maintenant->modify('+2 days'), $sprintA);

        $this->client->request('GET', $board.$id, [
            'recherche' => '1',
            'q' => 'design',
            'priorite' => 'urgente',
            'responsable' => (string) $membre->getId(),
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['Design du site '.$this->runId], $this->titresResultats($this->client->getCrawler()));

        // Les critères sont visibles dans l'URL.
        $queryString = (string) $this->client->getRequest()->getQueryString();
        $this->assertStringContainsString('q=design', $queryString);
        $this->assertStringContainsString('priorite=urgente', $queryString);
        $this->assertStringContainsString('responsable='.$membre->getId(), $queryString);
        $this->assertStringContainsString('recherche=1', $queryString);
    }

    /**
     * VIDE: aucun résultat, message d'état vide + bouton de réinitialisation
     * vers l'URL du board sans paramètre.
     */
    #[DataProvider('providerBoards')]
    public function testEtatVideAvecReinitialisation(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire] = $this->fixtureProjet();
        $id = $projet->getId();
        $this->createTache($aFaire, 'T Unique '.$this->runId, $this->chef);

        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'q' => 'introuvable'.$this->runId]);
        $this->assertSame(0, $crawler->filter('.taches-recherche-resultats tr')->count());
        $this->assertSelectorTextContains('.taches-recherche-vide', 'Aucune tâche ne correspond aux critères.');
        $this->assertSame($board.$id, (string) $crawler->filter('.taches-recherche-vide a.taches-recherche-reset')->attr('href'));
    }

    /**
     * FERMER: lien réinitialiser (URL du board sans paramètre), board affiché
     * normalement, modale fermée, critères retirés de l'URL.
     */
    #[DataProvider('providerBoards')]
    public function testFermetureRetourneAuBoardNormal(string $board, string $selecteurBoard): void
    {
        [$projet, , $aFaire] = $this->fixtureProjet();
        $id = $projet->getId();
        $this->createTache($aFaire, 'T Unique '.$this->runId, $this->chef);

        // Modale ouverte avec un résultat...
        $crawler = $this->pageRecherche($board, $id, ['recherche' => '1', 'q' => 'unique']);
        $this->assertCount(1, $this->titresResultats($crawler));
        // ...le lien réinitialiser pointe vers l'URL du board sans paramètre.
        $this->assertSame($board.$id, (string) $crawler->filter('a.taches-recherche-reinitialiser')->attr('href'));

        $crawler = $this->client->request('GET', $board.$id);
        $this->assertResponseIsSuccessful();
        // Board normal, modale fermée, plus de critère dans l'URL.
        $this->assertStringNotContainsString("getElementById('modal-taches-recherche')", (string) $this->client->getResponse()->getContent());
        $this->assertSame(1, $crawler->filter($selecteurBoard)->count());
        $this->assertNull($this->client->getRequest()->query->get('recherche'));
    }
}
