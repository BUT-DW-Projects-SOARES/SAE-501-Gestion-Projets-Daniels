<?php

namespace App\Tests\Functional;

use App\Entity\Colonne;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tableau de bord admin (/admin) — données réelles en lecture seule.
 *
 * Couvre les AC de la spec : table « Tous les projets » (membres,
 * progression, archivé), top 5 des tâches en retard (hors « Terminés »,
 * responsable supprimé, échéance NULL), compteurs de rôles/sprints
 * (deltas avant/après, bornes inclusives, sprint invalide exclu),
 * 5 derniers inscrits (séquence complète), base domaine vide (compteurs à 0,
 * messages « Aucune donnée. » sur les 4 widgets domaine).
 *
 * La base app_test persiste entre exécututions : les fixtures portent des
 * identifiants uniques par run, les assertions sont en delta (jamais en
 * absolu, jamais auto-référentielles) et le tearDown nettoie ses propres
 * fixtures dans l'ordre des FK.
 *
 * À chaque demande HTTP, le kernel réinitialise les services ResetInterface
 * (dont le Registry Doctrine, qui vide l'EntityManager) avant de la traiter :
 * toute fixture créée avant une demande doit donc être rechargée par
 * refind() avant d'être réutilisée en référence d'association.
 */
final class AdminDashboardTest extends WebTestCase
{
    private const ADMIN_PASSWORD = 'test-admin-dashboard';

    private KernelBrowser $client;

    private Utilisateur $admin;

    /**
     * Identifiant de run : identifiants uniques par exécution.
     */
    private string $runId;

    /**
     * Ids des fixtures créées par ce test, nettoyés en tearDown
     * (ordre FK : taches, colonnes, sprints, projets, utilisateurs —
     * membre_projet est en cascade).
     *
     * @var array<string, list<int>>
     */
    private array $fixtureIds = [
        'taches' => [],
        'colonnes' => [],
        'sprints' => [],
        'projets' => [],
        'utilisateurs' => [],
    ];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        // Sans ça, le client relancerait le kernel avant chaque demande à
        // partir de la seconde : le conteneur (et l'EntityManager) seraient
        // reconstruits, les fixtures créées ici deviendraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Dashboard', [Utilisateur::ROLE_ADMIN]);
        $this->login($this->admin->getEmail(), self::ADMIN_PASSWORD);
        // Les deux demandes de connexion ont vidé l'EntityManager :
        // on recharge l'admin avant de le réutiliser dans les fixtures.
        $this->admin = $this->refind($this->admin);
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();

        // Ordre FK : taches → colonnes → sprints → projets (membre_projet
        // en cascade) → utilisateurs.
        foreach ($this->fixtureIds['taches'] as $id) {
            $em->createQuery('DELETE FROM App\Entity\Tache t WHERE t.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }
        foreach ($this->fixtureIds['colonnes'] as $id) {
            $em->createQuery('DELETE FROM App\Entity\Colonne c WHERE c.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }
        foreach ($this->fixtureIds['sprints'] as $id) {
            $em->createQuery('DELETE FROM App\Entity\Sprint s WHERE s.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }
        foreach ($this->fixtureIds['projets'] as $id) {
            $em->createQuery('DELETE FROM App\Entity\Projet p WHERE p.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }
        foreach ($this->fixtureIds['utilisateurs'] as $id) {
            $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }

        $em->clear();
    }

    public function testProjectWithMembersAndProgressionAppearsInTheProjectsTable(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $tachesTermineesAvant = $this->counterValue($crawler, '#admin-count-taches-terminees');
        $tachesTotalAvant = $this->counterValue($crawler, '#admin-count-taches-total');

        // La demande a vidé l'EntityManager : on recharge l'admin.
        $this->admin = $this->refind($this->admin);
        $em = $this->entityManager();

        // Projet de l'AC : 3 membres en membre_projet, 2 tâches dont 1 en « Terminés ».
        $membre1 = $this->createUser('Alice', 'Projet'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $membre2 = $this->createUser('Bruno', 'Projet'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $chef = $this->createUser('Chloe', 'Projet'.$this->runId, [Utilisateur::ROLE_CHEF_PROJET]);

        $projet = $this->createProjet('Fixtures Dashboard '.$this->runId, $this->admin);
        // Dates renseignées : les cellules « Début » / « Fin prévue » doivent
        // les afficher au format d/m/Y (et non « — »).
        $dateDebut = new \DateTimeImmutable('-5 days');
        $dateFinPrevue = new \DateTimeImmutable('+10 days');
        $projet->setDateDebut($dateDebut);
        $projet->setDateFinPrevue($dateFinPrevue);
        $em->flush();
        $this->createMembreProjet($membre1, $projet);
        $this->createMembreProjet($membre2, $projet);
        $this->createMembreProjet($chef, $projet, 'chef_projet');

        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $terminees = $this->createColonne($projet, 'Terminés', 2);
        $this->createTache($aFaire, 'Tache en cours '.$this->runId, $this->admin, $membre1);
        $this->createTache($terminees, 'Tache terminee '.$this->runId, $this->admin, $membre2);

        // Projet sans aucune tâche : listé à progression « — », sans erreur de division.
        $this->createProjet('Fixtures Sans Taches '.$this->runId, $this->admin);

        // Arrondi de la progression : 1 tâche terminée sur 3 → 33 %
        // (troncature par intdiv, pas 34 %).
        $projetArrondi = $this->createProjet('Fixtures Arrondi '.$this->runId, $this->admin);
        $arrondiAFaire = $this->createColonne($projetArrondi, 'A faire', 1);
        $arrondiTerminees = $this->createColonne($projetArrondi, 'Terminés', 2);
        $this->createTache($arrondiAFaire, 'Tache arrondi 1 '.$this->runId, $this->admin, $membre1);
        $this->createTache($arrondiAFaire, 'Tache arrondi 2 '.$this->runId, $this->admin, $membre2);
        $this->createTache($arrondiTerminees, 'Tache arrondi 3 '.$this->runId, $this->admin, $chef);

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Le projet apparaît dans « Tous les projets » avec son créateur et ses 3 membres…
        $lignes = $this->projectRows($crawler, 'Fixtures Dashboard '.$this->runId);
        $this->assertCount(1, $lignes);
        $ligne = $lignes[0];
        $this->assertStringContainsString('Admin Dashboard', $ligne->filter('.admin-project-creator')->text());
        $this->assertSame('3', $ligne->filter('.admin-project-members')->text());

        // …ses dates « Début » / « Fin prévue » au format d/m/Y…
        $this->assertSame($dateDebut->format('d/m/Y'), $ligne->filter('.admin-project-debut')->text());
        $this->assertSame($dateFinPrevue->format('d/m/Y'), $ligne->filter('.admin-project-fin')->text());

        // …et sa progression : 1 tâche terminée sur 2.
        $this->assertSame('1/2', $ligne->filter('.admin-project-progress-label')->text());
        $this->assertStringContainsString('width: 50%', $ligne->filter('.progress-bar')->attr('style'));

        // Le compteur de tâches terminées l'inclut (comme le compteur total) :
        // 2 tâches terminées (la fixture principale + celle du projet arrondi)
        // et 5 tâches au total (2 + 3).
        $this->assertSame($tachesTermineesAvant + 2, $this->counterValue($crawler, '#admin-count-taches-terminees'));
        $this->assertSame($tachesTotalAvant + 5, $this->counterValue($crawler, '#admin-count-taches-total'));

        // Le projet sans tâche est listé avec une progression « — ».
        $lignesVides = $this->projectRows($crawler, 'Fixtures Sans Taches '.$this->runId);
        $this->assertCount(1, $lignesVides);
        $this->assertSame('—', $lignesVides[0]->filter('.admin-project-progress')->text());
        $this->assertSame('0', $lignesVides[0]->filter('.admin-project-members')->text());

        // L'ordre de la table est « du plus récent au plus ancien »
        // (date_creation DESC, id DESC) : « Fixtures Sans Taches » (créé en
        // seconde) précède « Fixtures Dashboard » (créé en première).
        $indices = [];
        $toutesLesLignes = $crawler->filter('tr.admin-project-row');
        for ($i = 0; $i < $toutesLesLignes->count(); ++$i) {
            $texteLigne = $toutesLesLignes->eq($i)->text();
            if (str_contains($texteLigne, 'Fixtures Sans Taches '.$this->runId)) {
                $indices['sansTaches'] = $i;
            }
            if (str_contains($texteLigne, 'Fixtures Dashboard '.$this->runId)) {
                $indices['dashboard'] = $i;
            }
        }
        $this->assertArrayHasKey('sansTaches', $indices);
        $this->assertArrayHasKey('dashboard', $indices);
        $this->assertLessThan($indices['dashboard'], $indices['sansTaches']);

        // L'arrondi de la progression est une troncature : 1/3 → 33 % (pas 34 %).
        $lignesArrondies = $this->projectRows($crawler, 'Fixtures Arrondi '.$this->runId);
        $this->assertCount(1, $lignesArrondies);
        $this->assertSame('1/3', $lignesArrondies[0]->filter('.admin-project-progress-label')->text());
        $this->assertStringContainsString('width: 33%', $lignesArrondies[0]->filter('.progress-bar')->attr('style'));
    }

    public function testArchivedProjectIsMarkedAndNotCountedAsActive(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $actifsAvant = $this->counterValue($crawler, '#admin-count-projets-actifs');
        $archivesAvant = $this->counterValue($crawler, '#admin-count-projets-archives');

        // La demande a vidé l'EntityManager : on recharge l'admin.
        $this->admin = $this->refind($this->admin);

        $this->createProjet('Fixtures Actif '.$this->runId, $this->admin);
        $this->createProjet('Fixtures Archive '.$this->runId, $this->admin, true);

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // L'archivé est listé avec son marqueur…
        $lignes = $this->projectRows($crawler, 'Fixtures Archive '.$this->runId);
        $this->assertCount(1, $lignes);
        $this->assertStringContainsString('Archivé', $lignes[0]->filter('.admin-project-archived')->text());

        // …sans marqueur pour l'actif, et n'entre pas dans le compteur actif.
        $lignesActives = $this->projectRows($crawler, 'Fixtures Actif '.$this->runId);
        $this->assertCount(1, $lignesActives);
        $this->assertSame(0, $lignesActives[0]->filter('.admin-project-archived')->count());

        $this->assertSame($actifsAvant + 1, $this->counterValue($crawler, '#admin-count-projets-actifs'));
        $this->assertSame($archivesAvant + 1, $this->counterValue($crawler, '#admin-count-projets-archives'));
    }

    public function testTopFiveOverdueTasksAreListedMostOverdueFirst(): void
    {
        // Garde de pré-nettoyage : un reste de tâche en retard d'un run
        // interrompu (échéance plus ancienne que les fixtures) décalerait la
        // séquence attendue (même principe que le setup du test base vide).
        $this->deleteDomainRows();
        $this->admin = $this->refind($this->admin);

        $projet = $this->createProjet('Fixtures Top5 '.$this->runId, $this->admin);
        $aFaire = $this->createColonne($projet, 'A faire', 1);

        // 6 tâches en retard à échéances distinctes (passées) : seules les
        // 5 plus en retard s'affichent, la plus en retard en premier.
        $echeances = [];
        for ($i = 1; $i <= 6; ++$i) {
            $echeance = new \DateTimeImmutable(sprintf('-%d days', 30 + $i));
            $echeances[$i] = $echeance;
            $this->createTache($aFaire, sprintf('Tache retard %d %s', $i, $this->runId), $this->admin, $this->admin, $echeance);
        }

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        $items = $crawler->filter('li.admin-overdue-task');
        $textes = $items->each(fn (Crawler $item): string => $item->text());
        $this->assertCount(5, $textes);

        // Séquence complète : de la plus en retard (-36 jours) à la moins
        // en retard affichée (-32 jours) ; la -31e est écartée par la limite.
        foreach ([6, 5, 4, 3, 2] as $position => $numero) {
            $this->assertStringContainsString(sprintf('Tache retard %d %s', $numero, $this->runId), $textes[$position]);
        }
        $this->assertStringNotContainsString('Tache retard 1 '.$this->runId, implode("\n", $textes));

        // La première ligne porte bien titre, projet, responsable et échéance.
        $this->assertStringContainsString('Fixtures Top5 '.$this->runId, $textes[0]);
        $this->assertStringContainsString('Admin Dashboard', $textes[0]);
        $this->assertStringContainsString($echeances[6]->format('d/m/Y H:i'), $textes[0]);
    }

    public function testOnlyOverdueTasksOutsideTheFinishedColumnAreListed(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $retardAvant = $this->counterValue($crawler, '#admin-count-taches-retard');

        // La demande a vidé l'EntityManager : on recharge l'admin.
        $this->admin = $this->refind($this->admin);

        $chef = $this->createUser('Omar', 'Retard'.$this->runId, [Utilisateur::ROLE_CHEF_PROJET]);
        $supprime = $this->createUser('Selin', 'Retard'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $projet = $this->createProjet('Fixtures Retards '.$this->runId, $this->admin);
        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $terminees = $this->createColonne($projet, 'Terminés', 2);

        // En retard : échéance passée dans une colonne autre que « Terminés ».
        $echeance = new \DateTimeImmutable('-30 days');
        $this->createTache($aFaire, 'Tache en retard '.$this->runId, $this->admin, $chef, $echeance);
        // Échéance passée mais dans « Terminés » : jamais « en retard ».
        $this->createTache($terminees, 'Tache finie '.$this->runId, $this->admin, $chef, new \DateTimeImmutable('-29 days'));
        // En retard sans responsable : le compte est supprimé (FK ON DELETE SET NULL).
        $this->createTache($aFaire, 'Tache orpheline '.$this->runId, $this->admin, $supprime, new \DateTimeImmutable('-31 days'));
        // Sans échéance (NULL) : jamais « en retard ».
        $this->createTache($aFaire, 'Tache sans echeance '.$this->runId, $this->admin, $chef, null);

        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.id = :id')
            ->setParameter('id', $supprime->getId())
            ->execute();
        $em->clear();
        $this->fixtureIds['utilisateurs'] = array_values(array_diff($this->fixtureIds['utilisateurs'], [$supprime->getId()]));

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        $textes = $crawler->filter('li.admin-overdue-task')->each(fn (Crawler $item): string => $item->text());

        // La tâche en retard figure dans le top 5 avec titre, projet, responsable et échéance…
        $enRetard = $this->listItemContaining($textes, 'Tache en retard '.$this->runId);
        $this->assertStringContainsString('Fixtures Retards '.$this->runId, $enRetard);
        $this->assertStringContainsString('Omar Retard'.$this->runId, $enRetard);
        $this->assertStringContainsString($echeance->format('d/m/Y H:i'), $enRetard);

        // …la tâche orpheline s'affiche avec « — » pour responsable…
        $orpheline = $this->listItemContaining($textes, 'Tache orpheline '.$this->runId);
        $this->assertStringContainsString('Responsable : —', $orpheline);

        // …celle de « Terminés » et celle sans échéance n'y figurent pas.
        $this->assertStringNotContainsString('Tache finie '.$this->runId, implode("\n", $textes));
        $this->assertStringNotContainsString('Tache sans echeance '.$this->runId, implode("\n", $textes));

        // Le compteur « En retard » : seules les 2 tâches en retard d'« A
        // faire » sont comptées (la tâche de « Terminés » et celle sans
        // échéance non).
        $this->assertSame($retardAvant + 2, $this->counterValue($crawler, '#admin-count-taches-retard'));
    }

    public function testRoleAndSprintCountersAreDrivenByTheDatabase(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $sprintsAvant = [
            'cours' => $this->counterValue($crawler, '#admin-count-sprints-cours'),
            'planifies' => $this->counterValue($crawler, '#admin-count-sprints-planifies'),
            'finis' => $this->counterValue($crawler, '#admin-count-sprints-finis'),
        ];
        $rolesAvant = [
            'admin' => $this->counterValue($crawler, '#admin-count-role-admin'),
            'chef' => $this->counterValue($crawler, '#admin-count-role-chef-projet'),
            'membre' => $this->counterValue($crawler, '#admin-count-role-membre'),
        ];

        // La demande a vidé l'EntityManager : on recharge l'admin.
        $this->admin = $this->refind($this->admin);

        // Comptes aux rôles connus : 1 admin, 1 chef, 3 membres, plus un
        // compte multi-rôles (compté une fois par rôle correspondant) et un
        // compte à rôle inconnu (ignoré par tous les compteurs).
        $this->createUser('Adel', 'Role'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->createUser('Camille', 'Role'.$this->runId, [Utilisateur::ROLE_CHEF_PROJET]);
        foreach (['Un', 'Deux', 'Trois'] as $membre) {
            $this->createUser($membre, 'Role'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        }
        $this->createUser('Multi', 'Role'.$this->runId, [Utilisateur::ROLE_ADMIN, Utilisateur::ROLE_CHEF_PROJET]);
        $this->createUser('Inconnu', 'Role'.$this->runId, ['ROLE_INCONNU']);

        // 4 sprints sur un projet fixture :
        // - en cours, sa période couvre aujourd'hui et il finit aujourd'hui
        //   (borne inclusive : compté en cours, pas en terminé) ;
        // - planifié (démarrage futur) ;
        // - terminé (fin passée) ;
        // - invalide (date_debut > date_fin : nulle part, grâce à la garde).
        $projet = $this->createProjet('Fixtures Sprints '.$this->runId, $this->admin);
        $aujourdhui = new \DateTimeImmutable();
        $this->createSprint($projet, 'Sprint en cours '.$this->runId, $aujourdhui->modify('-2 days'), $aujourdhui);
        $this->createSprint($projet, 'Sprint planifie '.$this->runId, $aujourdhui->modify('+3 days'), $aujourdhui->modify('+10 days'));
        $this->createSprint($projet, 'Sprint termine '.$this->runId, $aujourdhui->modify('-20 days'), $aujourdhui->modify('-10 days'));
        $this->createSprint($projet, 'Sprint invalide '.$this->runId, $aujourdhui->modify('+4 days'), $aujourdhui->modify('+1 day'));

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Deltas de rôles (jamais d'assertion absolue) : le compte multi-rôles
        // compte une fois par rôle correspondant, le rôle inconnu n'augmente
        // aucun compteur.
        $this->assertSame($rolesAvant['admin'] + 2, $this->counterValue($crawler, '#admin-count-role-admin'));
        $this->assertSame($rolesAvant['chef'] + 2, $this->counterValue($crawler, '#admin-count-role-chef-projet'));
        $this->assertSame($rolesAvant['membre'] + 3, $this->counterValue($crawler, '#admin-count-role-membre'));

        // Deltas sprints : +1 en cours (le sprint finissant aujourd'hui est
        // compté en cours), +1 planifié, +1 terminé ; le sprint invalide
        // n'entre dans aucun compteur (sans garde, il gonflerait « planifiés »).
        $this->assertSame($sprintsAvant['cours'] + 1, $this->counterValue($crawler, '#admin-count-sprints-cours'));
        $this->assertSame($sprintsAvant['planifies'] + 1, $this->counterValue($crawler, '#admin-count-sprints-planifies'));
        $this->assertSame($sprintsAvant['finis'] + 1, $this->counterValue($crawler, '#admin-count-sprints-finis'));

        // La carte Sprints ne porte plus de message « Aucune donnée. » : le
        // message ne se déclenche que si les trois compteurs sont à 0.
        $carteSprints = $crawler->filter('.card')->reduce(
            fn (Crawler $carte): bool => str_contains((string) $carte->html(), 'admin-count-sprints-cours')
        );
        $this->assertSame(1, $carteSprints->count());
        $this->assertSame(0, $carteSprints->filter('.admin-empty')->count());
    }

    public function testFiveMostRecentUsersAreListedNewestFirst(): void
    {
        // Garde de pré-nettoyage : un compte résidu à date d'inscription
        // future (run interrompu) plus récent que la fixture la plus ancienne
        // décalerait la séquence ; les fixtures ci-dessous sont les seuls
        // comptes à date future d'app_test.
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.dateInscription > CURRENT_TIMESTAMP()')
            ->execute();
        $em->clear();

        // 6 comptes à dates d'inscription distinctes, toutes postérieures à
        // celles des comptes existants (base app_test persistante) : les 5
        // plus récents affichés sont forcément ceux-ci.
        $crees = [];
        for ($i = 1; $i <= 6; ++$i) {
            $crees[] = $this->createUser(
                'Recent'.$i,
                'Dash'.$this->runId,
                [Utilisateur::ROLE_MEMBRE],
                new \DateTimeImmutable(sprintf('+%d days', 13 - $i)),
            );
        }

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Le widget affiche exactement 5 utilisateurs, du plus récent au plus
        // ancien (le 6e compte est écarté), chacun avec prénom, nom, e-mail
        // et date d'inscription.
        $items = $crawler->filter('li.admin-recent-user');
        $this->assertSame(5, $items->count());

        foreach ($crees as $position => $utilisateur) {
            if (5 <= $position) {
                continue;
            }

            $texte = $items->eq($position)->text();
            $this->assertStringContainsString($utilisateur->getPrenom().' '.$utilisateur->getNom(), $texte);
            $this->assertStringContainsString($utilisateur->getEmail(), $texte);
            $this->assertStringContainsString('Inscrit le '.$utilisateur->getDateInscription()->format('d/m/Y'), $texte);
        }

        $this->assertStringNotContainsString($crees[5]->getEmail(), $items->last()->text());
    }

    public function testEmptyDomainBaseRendersZeroCountersAndEmptyMessages(): void
    {
        // Base sans aucune ligne domaine : la méthode supprime les lignes
        // existantes (la base app_test est dédiée aux tests).
        $this->deleteDomainRows();

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Compteurs domaine à 0…
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-projets-actifs'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-projets-archives'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-sprints-cours'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-sprints-planifies'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-sprints-finis'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-taches-total'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-taches-terminees'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-taches-retard'));

        // …et le message « Aucune donnée. » sur les 4 widgets domaine uniquement.
        $this->assertSame(4, $crawler->filter('.admin-empty')->count());

        // Le widget utilisateurs affiche les comptes réellement présents
        // (aucun message « aucune donnée. ») : l'admin de ce test, inscrit
        // à l'instant, est le plus récent.
        $items = $crawler->filter('li.admin-recent-user');
        $this->assertGreaterThan(0, $items->count());
        $this->assertStringContainsString('Admin Dashboard', $items->first()->text());
        $this->assertStringContainsString($this->admin->getEmail(), $items->first()->text());
    }

    /**
     * Connecte l'utilisateur donné avec le formulaire de /connexion.
     */
    private function login(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSame(1, $crawler->filter('form')->count());

        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => $email,
            'password' => $password,
        ]);

        $this->assertResponseRedirects();
        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    /**
     * Recharge une fixture par son identifiant dans l'EntityManager courant.
     *
     * Chaque demande HTTP vide l'EntityManager (réinitialisation des services
     * ResetInterface — dont le Registry Doctrine — au boot de la demande) :
     * une entité créée avant une demande doit être rechargée avant d'être
     * réutilisée en référence d'association.
     *
     * @template T of object
     *
     * @param T $entite
     *
     * @return T
     */
    private function refind(object $entite): object
    {
        $em = $this->entityManager();
        $classe = $entite::class;
        $ids = $em->getClassMetadata($classe)->getIdentifierValues($entite);

        $retrouvee = $em->find($classe, $ids);
        $this->assertNotNull($retrouvee, sprintf('La fixture %s a disparu de la base de test.', $classe));

        return $retrouvee;
    }

    /**
     * Lit la valeur d'un compteur du dashboard par son id de hook.
     */
    private function counterValue(Crawler $crawler, string $id): int
    {
        $this->assertSame(1, $crawler->filter($id)->count(), sprintf('Le compteur %s est absent du rendu.', $id));

        preg_match('/\d+/', $crawler->filter($id)->text(), $matches);
        $this->assertNotEmpty($matches, sprintf('Le compteur %s ne contient pas de nombre.', $id));

        return (int) $matches[0];
    }

    /**
     * Les lignes « Tous les projets » dont le texte contient le libellé.
     *
     * @return list<Crawler>
     */
    private function projectRows(Crawler $crawler, string $libelle): array
    {
        $lignes = $crawler->filter('tr.admin-project-row');
        $concordances = [];
        for ($i = 0; $i < $lignes->count(); ++$i) {
            if (str_contains($lignes->eq($i)->text(), $libelle)) {
                $concordances[] = $lignes->eq($i);
            }
        }

        return $concordances;
    }

    /**
     * Le texte de l'item de liste contenant le libellé (assert s'il est absent).
     */
    private function listItemContaining(array $textes, string $libelle): string
    {
        foreach ($textes as $texte) {
            if (str_contains($texte, $libelle)) {
                return $texte;
            }
        }

        $this->fail(sprintf('Aucun item de la liste ne contient « %s ».', $libelle));
    }

    /**
     * Vide les 5 tables domaine de la base de test (la base app_test est
     * dédiée aux tests) — utilisé par le test « base vide ».
     */
    private function deleteDomainRows(): void
    {
        $em = $this->entityManager();

        // Ordre FK : tache (FK colonne RESTRICT) → colonne / sprint /
        // membre_projet → projet.
        $em->createQuery('DELETE FROM App\Entity\Tache')->execute();
        $em->createQuery('DELETE FROM App\Entity\Colonne')->execute();
        $em->createQuery('DELETE FROM App\Entity\Sprint')->execute();
        $em->createQuery('DELETE FROM App\Entity\MembreProjet')->execute();
        $em->createQuery('DELETE FROM App\Entity\Projet')->execute();

        $em->clear();
    }

    // --- Fixtures ---------------------------------------------------------

    /**
     * Utilisateur de test (email unique par run), enregistré dans les ids à
     * nettoyer. Le mot de passe commun suffit : seuls certains comptes sont
     * connectés via /connexion, les autres ne servent que de données.
     */
    private function createUser(string $prenom, string $nom, array $roles, ?\DateTimeImmutable $dateInscription = null): Utilisateur
    {
        $em = $this->entityManager();
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $user = new Utilisateur();
        $user->setEmail(sprintf('%s.%s@example.com', $this->runId, bin2hex(random_bytes(4))));
        $user->setMotDePasse($hasher->hashPassword($user, self::ADMIN_PASSWORD));
        $user->setPrenom($prenom);
        $user->setNom($nom);
        $user->setRoles($roles);
        $user->setDateInscription($dateInscription ?? new \DateTimeImmutable());
        $em->persist($user);
        $em->flush();
        $this->fixtureIds['utilisateurs'][] = $user->getId();

        return $user;
    }

    private function createProjet(string $nom, Utilisateur $createur, bool $archive = false): Projet
    {
        $em = $this->entityManager();

        $projet = new Projet();
        $projet->setNom($nom);
        $projet->setCreateur($createur);
        $projet->setArchive($archive);
        $projet->setDateCreation(new \DateTimeImmutable());
        $em->persist($projet);
        $em->flush();
        $this->fixtureIds['projets'][] = $projet->getId();

        return $projet;
    }

    private function createMembreProjet(Utilisateur $utilisateur, Projet $projet, string $role = 'membre'): MembreProjet
    {
        $em = $this->entityManager();

        $membre = new MembreProjet();
        $membre->setIdUtilisateur($utilisateur->getId());
        $membre->setIdProjet($projet->getId());
        $membre->setRole($role);
        $membre->setDateAjout(new \DateTimeImmutable());
        $em->persist($membre);
        $em->flush();

        return $membre;
    }

    private function createSprint(Projet $projet, string $nom, \DateTimeInterface $dateDebut, \DateTimeInterface $dateFin): Sprint
    {
        $em = $this->entityManager();

        $sprint = new Sprint();
        $sprint->setNom($nom);
        $sprint->setProjet($projet);
        $sprint->setDateDebut($dateDebut);
        $sprint->setDateFin($dateFin);
        $em->persist($sprint);
        $em->flush();
        $this->fixtureIds['sprints'][] = $sprint->getId();

        return $sprint;
    }

    private function createColonne(Projet $projet, string $nom, int $ordre): Colonne
    {
        $em = $this->entityManager();

        $colonne = new Colonne();
        $colonne->setProjet($projet);
        $colonne->setNom($nom);
        $colonne->setOrdre($ordre);
        $em->persist($colonne);
        $em->flush();
        $this->fixtureIds['colonnes'][] = $colonne->getId();

        return $colonne;
    }

    private function createTache(Colonne $colonne, string $titre, Utilisateur $createur, ?Utilisateur $responsable = null, ?\DateTimeImmutable $dateEcheance = null): Tache
    {
        $em = $this->entityManager();

        $tache = new Tache();
        $tache->setColonne($colonne);
        $tache->setTitre($titre);
        $tache->setCreateur($createur);
        $tache->setResponsable($responsable);
        $tache->setDateCreation(new \DateTimeImmutable());
        $tache->setDateEcheance($dateEcheance);
        $em->persist($tache);
        $em->flush();
        $this->fixtureIds['taches'][] = $tache->getId();

        return $tache;
    }
}
