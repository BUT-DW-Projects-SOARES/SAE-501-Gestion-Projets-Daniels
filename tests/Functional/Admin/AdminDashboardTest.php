<?php

namespace App\Tests\Functional\Admin;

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
 * Tableau de bord admin (/admin) : projets, top 5 retards, compteurs, 5 derniers inscrits, base vide.
 * Fixtures rechargées par refind() avant chaque demande HTTP (le kernel réinitialise le Registry Doctrine).
 */
final class AdminDashboardTest extends WebTestCase
{
    private const ADMIN_PASSWORD = 'test-admin-dashboard';

    private KernelBrowser $client;

    private Utilisateur $admin;

    private string $runId;

    /**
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
        // Sans ça, le kernel relancé à la 2e demande reconstruirait l'EntityManager : les fixtures seraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Dashboard', [Utilisateur::ROLE_ADMIN]);
        $this->login($this->admin->getEmail(), self::ADMIN_PASSWORD);
        $this->admin = $this->refind($this->admin);
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();

        // Ordre FK : tâches, colonnes, sprints, projets (membre_projet en cascade), utilisateurs.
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
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $tachesTermineesAvant = $this->counterValue($crawler, '#admin-count-taches-terminees');
        $tachesTotalAvant = $this->counterValue($crawler, '#admin-count-taches-total');

        $this->admin = $this->refind($this->admin);
        $em = $this->entityManager();

        // 3 membres, 2 tâches dont 1 en "Terminés" (progression 1/2).
        $membre1 = $this->createUser('Alice', 'Projet'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $membre2 = $this->createUser('Bruno', 'Projet'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $chef = $this->createUser('Chloe', 'Projet'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $projet = $this->createProjet('Fixtures Dashboard '.$this->runId, $this->admin);
        $dateDebut = new \DateTimeImmutable('-5 days');
        $dateFinPrevue = new \DateTimeImmutable('+10 days');
        $projet->setDateDebut($dateDebut);
        $projet->setDateFinPrevue($dateFinPrevue);
        $em->flush();
        $this->createMembreProjet($membre1, $projet);
        $this->createMembreProjet($membre2, $projet);
        $this->createMembreProjet($chef, $projet, 'chef_projet');

        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $terminees = $this->createColonne($projet, 'Terminés', 2, Colonne::TYPE_FIN);
        $this->createTache($aFaire, 'Tache en cours '.$this->runId, $this->admin, $membre1);
        $this->createTache($terminees, 'Tache terminee '.$this->runId, $this->admin, $membre2);

        // Projet sans tâche : progression affichée 0 %, pas de division par zéro.
        $this->createProjet('Fixtures Sans Taches '.$this->runId, $this->admin);

        // 1/3 → 33 % : troncature par intdiv, pas d'arrondi à 34 %.
        $projetArrondi = $this->createProjet('Fixtures Arrondi '.$this->runId, $this->admin);
        $arrondiAFaire = $this->createColonne($projetArrondi, 'A faire', 1);
        $arrondiTerminees = $this->createColonne($projetArrondi, 'Terminés', 2, Colonne::TYPE_FIN);
        $this->createTache($arrondiAFaire, 'Tache arrondi 1 '.$this->runId, $this->admin, $membre1);
        $this->createTache($arrondiAFaire, 'Tache arrondi 2 '.$this->runId, $this->admin, $membre2);
        $this->createTache($arrondiTerminees, 'Tache arrondi 3 '.$this->runId, $this->admin, $chef);

        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();

        $lignes = $this->projectRows($crawler, 'Fixtures Dashboard '.$this->runId);
        $this->assertCount(1, $lignes);
        $ligne = $lignes[0];
        $this->assertStringContainsString('Admin Dashboard', $ligne->filter('.admin-project-creator')->text());
        $this->assertSame('3', $ligne->filter('.admin-project-members')->text());

        $this->assertSame($dateDebut->format('d/m/Y'), $ligne->filter('.admin-project-debut')->text());
        $this->assertSame($dateFinPrevue->format('d/m/Y'), $ligne->filter('.admin-project-fin')->text());

        $this->assertSame('1/2', $ligne->filter('.admin-project-progress-label')->text());
        $this->assertStringContainsString('width: 50%', $ligne->filter('.progress-bar')->attr('style'));

        // Compteurs : 2 tâches terminées (fixture + projet arrondi), 5 au total.
        $this->assertSame($tachesTermineesAvant + 2, $this->counterValue($crawler, '#admin-count-taches-terminees'));
        $this->assertSame($tachesTotalAvant + 5, $this->counterValue($crawler, '#admin-count-taches-total'));

        $lignesVides = $this->projectRows($crawler, 'Fixtures Sans Taches '.$this->runId);
        $this->assertCount(1, $lignesVides);
        $this->assertSame('0 %', $lignesVides[0]->filter('.admin-project-progress')->text());
        $this->assertSame('0', $lignesVides[0]->filter('.admin-project-members')->text());

        // Ordre date_creation DESC, id DESC : "Sans Taches" (créé en second) précède "Dashboard".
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

        $lignesArrondies = $this->projectRows($crawler, 'Fixtures Arrondi '.$this->runId);
        $this->assertCount(1, $lignesArrondies);
        $this->assertSame('1/3', $lignesArrondies[0]->filter('.admin-project-progress-label')->text());
        $this->assertStringContainsString('width: 33%', $lignesArrondies[0]->filter('.progress-bar')->attr('style'));
    }

    public function testArchivedProjectIsMarkedAndNotCountedAsActive(): void
    {
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $actifsAvant = $this->counterValue($crawler, '#admin-count-projets-actifs');
        $archivesAvant = $this->counterValue($crawler, '#admin-count-projets-archives');

        $this->admin = $this->refind($this->admin);

        $this->createProjet('Fixtures Actif '.$this->runId, $this->admin);
        $this->createProjet('Fixtures Archive '.$this->runId, $this->admin, true);

        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();

        $lignes = $this->projectRows($crawler, 'Fixtures Archive '.$this->runId);
        $this->assertCount(1, $lignes);
        $this->assertStringContainsString('Archivé', $lignes[0]->filter('.admin-project-archived')->text());

        $lignesActives = $this->projectRows($crawler, 'Fixtures Actif '.$this->runId);
        $this->assertCount(1, $lignesActives);
        $this->assertSame(0, $lignesActives[0]->filter('.admin-project-archived')->count());

        $this->assertSame($actifsAvant + 1, $this->counterValue($crawler, '#admin-count-projets-actifs'));
        $this->assertSame($archivesAvant + 1, $this->counterValue($crawler, '#admin-count-projets-archives'));
    }

    public function testTopFiveOverdueTasksAreListedMostOverdueFirst(): void
    {
        // Pré-nettoyage : un reste de tâche en retard d'un run interrompu décalerait la séquence attendue.
        $this->deleteDomainRows();
        $this->admin = $this->refind($this->admin);

        $projet = $this->createProjet('Fixtures Top5 '.$this->runId, $this->admin);
        $aFaire = $this->createColonne($projet, 'A faire', 1);

        // 6 tâches en retard, échéances distinctes : seules les 5 plus en retard s'affichent.
        $echeances = [];
        for ($i = 1; $i <= 6; ++$i) {
            $echeance = new \DateTimeImmutable(sprintf('-%d days', 30 + $i));
            $echeances[$i] = $echeance;
            $this->createTache($aFaire, sprintf('Tache retard %d %s', $i, $this->runId), $this->admin, $this->admin, $echeance);
        }

        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();

        $items = $crawler->filter('tr.admin-overdue-task');
        $textes = $items->each(fn (Crawler $item): string => $item->text());
        $this->assertCount(5, $textes);

        foreach ([6, 5, 4, 3, 2] as $position => $numero) {
            $this->assertStringContainsString(sprintf('Tache retard %d %s', $numero, $this->runId), $textes[$position]);
        }
        $this->assertStringNotContainsString('Tache retard 1 '.$this->runId, implode("\n", $textes));

        $this->assertStringContainsString('Fixtures Top5 '.$this->runId, $textes[0]);
        $this->assertStringContainsString('Admin Dashboard', $textes[0]);
        $this->assertStringContainsString($echeances[6]->format('d/m/Y H:i'), $textes[0]);
    }

    public function testOnlyOverdueTasksOutsideTheFinishedColumnAreListed(): void
    {
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $retardAvant = $this->counterValue($crawler, '#admin-count-taches-retard');

        $this->admin = $this->refind($this->admin);

        $chef = $this->createUser('Omar', 'Retard'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $projet = $this->createProjet('Fixtures Retards '.$this->runId, $this->admin);
        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $terminees = $this->createColonne($projet, 'Terminés', 2, Colonne::TYPE_FIN);

        $echeance = new \DateTimeImmutable('-30 days');
        $this->createTache($aFaire, 'Tache en retard '.$this->runId, $this->admin, $chef, $echeance);
        // Échéance passée dans "Terminés" : jamais en retard.
        $this->createTache($terminees, 'Tache finie '.$this->runId, $this->admin, $chef, new \DateTimeImmutable('-29 days'));
        // Sans responsable (jamais assignée, rendu en tiret) : les FK vers "utilisateur" étant restrictives,
        // aucun compte n'est supprimé physiquement.
        $this->createTache($aFaire, 'Tache orpheline '.$this->runId, $this->admin, null, new \DateTimeImmutable('-31 days'));
        // Sans échéance (NULL) : jamais en retard.
        $this->createTache($aFaire, 'Tache sans echeance '.$this->runId, $this->admin, $chef, null);

        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();

        $textes = $crawler->filter('tr.admin-overdue-task')->each(fn (Crawler $item): string => $item->text());

        $enRetard = $this->listItemContaining($textes, 'Tache en retard '.$this->runId);
        $this->assertStringContainsString('Fixtures Retards '.$this->runId, $enRetard);
        $this->assertStringContainsString('Omar Retard'.$this->runId, $enRetard);
        $this->assertStringContainsString($echeance->format('d/m/Y H:i'), $enRetard);

        // Sans responsable : la colonne est rendue en tiret.
        $orpheline = $crawler->filter('tr.admin-overdue-task')->reduce(
            fn (Crawler $row): bool => str_contains($row->text(), 'Tache orpheline '.$this->runId),
        )->first();
        $this->assertSame('', $orpheline->filter('td')->eq(2)->text());

        $this->assertStringNotContainsString('Tache finie '.$this->runId, implode("\n", $textes));
        $this->assertStringNotContainsString('Tache sans echeance '.$this->runId, implode("\n", $textes));

        $this->assertSame($retardAvant + 2, $this->counterValue($crawler, '#admin-count-taches-retard'));
    }

    public function testRoleAndSprintCountersAreDrivenByTheDatabase(): void
    {
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $sprintsAvant = [
            'total' => $this->counterValue($crawler, '#admin-count-sprints-total'),
            'afaire' => $this->counterValue($crawler, '#admin-count-sprints-afaire'),
            'cours' => $this->counterValue($crawler, '#admin-count-sprints-cours'),
            'finis' => $this->counterValue($crawler, '#admin-count-sprints-finis'),
            'retard' => $this->counterValue($crawler, '#admin-count-sprints-retard'),
        ];
        $rolesAvant = [
            'admin' => $this->counterValue($crawler, '#admin-count-role-admin'),
            'membre' => $this->counterValue($crawler, '#admin-count-role-membre'),
        ];

        $this->admin = $this->refind($this->admin);

        // 1 admin, 4 membres, 1 multi-rôles (compté par rôle) et 1 rôle inconnu (ignoré).
        $this->createUser('Adel', 'Role'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->createUser('Camille', 'Role'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        foreach (['Un', 'Deux', 'Trois'] as $membre) {
            $this->createUser($membre, 'Role'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        }
        $this->createUser('Multi', 'Role'.$this->runId, [Utilisateur::ROLE_ADMIN, Utilisateur::ROLE_MEMBRE]);
        $this->createUser('Inconnu', 'Role'.$this->runId, ['ROLE_INCONNU']);

        // 4 sprints : en cours (finit aujourd'hui, borne inclusive), planifié, terminé,
        // invalide (début > fin, exclu par la garde).
        $projet = $this->createProjet('Fixtures Sprints '.$this->runId, $this->admin);
        $aujourdhui = new \DateTimeImmutable();
        $this->createSprint($projet, 'Sprint en cours '.$this->runId, $aujourdhui->modify('-2 days'), $aujourdhui);
        $this->createSprint($projet, 'Sprint planifie '.$this->runId, $aujourdhui->modify('+3 days'), $aujourdhui->modify('+10 days'));
        $this->createSprint($projet, 'Sprint termine '.$this->runId, $aujourdhui->modify('-20 days'), $aujourdhui->modify('-10 days'));
        $this->createSprint($projet, 'Sprint invalide '.$this->runId, $aujourdhui->modify('+4 days'), $aujourdhui->modify('+1 day'));

        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();

        $this->assertSame($rolesAvant['admin'] + 2, $this->counterValue($crawler, '#admin-count-role-admin'));
        $this->assertSame($rolesAvant['membre'] + 5, $this->counterValue($crawler, '#admin-count-role-membre'));

        // Le sprint invalide n'entre dans aucun compteur ; les 3 valides se
        // répartissent : 1 à faire, 1 en cours, 1 terminé, 0 en retard.
        $this->assertSame($sprintsAvant['total'] + 3, $this->counterValue($crawler, '#admin-count-sprints-total'));
        $this->assertSame($sprintsAvant['afaire'] + 1, $this->counterValue($crawler, '#admin-count-sprints-afaire'));
        $this->assertSame($sprintsAvant['cours'] + 1, $this->counterValue($crawler, '#admin-count-sprints-cours'));
        $this->assertSame($sprintsAvant['finis'] + 1, $this->counterValue($crawler, '#admin-count-sprints-finis'));
        $this->assertSame($sprintsAvant['retard'], $this->counterValue($crawler, '#admin-count-sprints-retard'));

        // Message "Aucune donnée." : ne se déclenche que si les 5 compteurs sont à 0.
        $carteSprints = $crawler->filter('.card')->reduce(
            fn (Crawler $carte): bool => str_contains((string) $carte->html(), 'admin-count-sprints-cours')
        );
        $this->assertSame(1, $carteSprints->count());
        $this->assertSame(0, $carteSprints->filter('.admin-empty')->count());
    }

    public function testFiveMostRecentUsersAreListedNewestFirst(): void
    {
        // Pré-nettoyage : un compte résidu à date future (run interrompu) décalerait la séquence des 5 plus récents.
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.dateInscription > CURRENT_TIMESTAMP()')
            ->execute();
        $em->clear();

        // 6 comptes à dates futures et distinctes : ils précèdent tous les comptes existants (le 6e est écarté).
        $crees = [];
        for ($i = 1; $i <= 6; ++$i) {
            $crees[] = $this->createUser(
                'Recent'.$i,
                'Dash'.$this->runId,
                [Utilisateur::ROLE_MEMBRE],
                new \DateTimeImmutable(sprintf('+%d days', 13 - $i)),
            );
        }

        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();

        $items = $crawler->filter('tr.admin-recent-user');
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
        $this->deleteDomainRows();

        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();

        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-projets-actifs'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-projets-archives'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-sprints-total'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-sprints-afaire'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-sprints-cours'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-sprints-finis'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-sprints-retard'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-taches-total'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-taches-afaire'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-taches-cours'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-taches-terminees'));
        $this->assertSame(0, $this->counterValue($crawler, '#admin-count-taches-retard'));

        $this->assertSame(4, $crawler->filter('.admin-empty')->count());

        // Le widget utilisateurs est exempté : l'admin du test (inscrit à l'instant) est le plus récent.
        $items = $crawler->filter('tr.admin-recent-user');
        $this->assertGreaterThan(0, $items->count());
        $this->assertStringContainsString('Admin Dashboard', $items->first()->text());
        $this->assertStringContainsString($this->admin->getEmail(), $items->first()->text());
    }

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
     * @template T of object
     * @param T $entite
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

    private function counterValue(Crawler $crawler, string $id): int
    {
        $this->assertSame(1, $crawler->filter($id)->count(), sprintf('Le compteur %s est absent du rendu.', $id));

        preg_match('/\d+/', $crawler->filter($id)->text(), $matches);
        $this->assertNotEmpty($matches, sprintf('Le compteur %s ne contient pas de nombre.', $id));

        return (int) $matches[0];
    }

    /**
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

    private function listItemContaining(array $textes, string $libelle): string
    {
        foreach ($textes as $texte) {
            if (str_contains($texte, $libelle)) {
                return $texte;
            }
        }

        $this->fail(sprintf('Aucun item de la liste ne contient "%s".', $libelle));
    }

    /**
     * Vide les 5 tables domaine (test "base vide" et pré-nettoyage).
     */
    private function deleteDomainRows(): void
    {
        $em = $this->entityManager();

        $em->createQuery('DELETE FROM App\Entity\Tache')->execute();
        $em->createQuery('DELETE FROM App\Entity\Colonne')->execute();
        $em->createQuery('DELETE FROM App\Entity\Sprint')->execute();
        $em->createQuery('DELETE FROM App\Entity\MembreProjet')->execute();
        $em->createQuery('DELETE FROM App\Entity\Projet')->execute();

        $em->clear();
    }

    // Fixtures

    /**
     * Utilisateur de test (email unique par run).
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
        $membre->setUtilisateur($utilisateur);
        $membre->setProjet($projet);
        $membre->setRole($role);
        $membre->setDateAjout(new \DateTimeImmutable());
        $em->persist($membre);
        $em->flush();

        return $membre;
    }

    private function createSprint(Projet $projet, string $nom, \DateTimeInterface $dateDebut, \DateTimeInterface $dateFin): Sprint
    {
        $em = $this->entityManager();

        // Ordre en fin de projet, comme la création par l'app.
        $max = $em->createQuery('SELECT MAX(s.ordre) FROM App\Entity\Sprint s WHERE s.projet = :projet')
            ->setParameter('projet', $projet)
            ->getSingleScalarResult();

        $sprint = new Sprint();
        $sprint->setNom($nom);
        $sprint->setProjet($projet);
        $sprint->setDateDebut($dateDebut);
        $sprint->setDateFin($dateFin);
        $sprint->setOrdre((int) ($max ?? 0) + 1);
        $em->persist($sprint);
        $em->flush();
        $this->fixtureIds['sprints'][] = $sprint->getId();

        return $sprint;
    }

    private function createColonne(Projet $projet, string $nom, int $ordre, ?string $type = null): Colonne
    {
        $em = $this->entityManager();

        $colonne = new Colonne();
        $colonne->setProjet($projet);
        $colonne->setNom($nom);
        $colonne->setOrdre($ordre);
        if (null !== $type) {
            $colonne->setType($type);
        }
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
