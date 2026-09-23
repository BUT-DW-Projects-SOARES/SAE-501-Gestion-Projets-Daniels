<?php

namespace App\Tests\Functional;

use App\Entity\Colonne;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Service\AdminDashboardService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tableau de bord admin sur données réelles (index /admin) : compteurs
 * (rôles, projets, sprints, tâches), table « Tous les projets » avec
 * progression, 5 derniers inscrits, top 5 des tâches en retard.
 *
 * Les fixtures sont créées via l'EM avec des identifiants uniques par
 * exécution ; le tearDown supprime uniquement les lignes créées par le
 * test courant (ordre FK : tache → colonne/sprint → membre_projet →
 * projet → utilisateur).
 */
final class AdminDashboardTest extends WebTestCase
{
    private const ADMIN_EMAIL = 'dashboard.admin@example.com';
    private const ADMIN_PASSWORD = 'test-dashboard-admin';

    private KernelBrowser $client;

    /** Ids des projets créés par le test courant. */
    private array $fixtureProjectIds = [];

    /** Ids des utilisateurs créés par le test courant. */
    private array $fixtureUserIds = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        $this->fixtureProjectIds = [];
        $this->fixtureUserIds = [];

        $this->ensureDashboardAdmin();
    }

    protected function tearDown(): void
    {
        $this->cleanupFixtures();

        parent::tearDown();
    }

    public function testProjectRowShowsMemberCountAndTaskProgression(): void
    {
        $createur = $this->createUser('Alice', 'Fixtures', [Utilisateur::ROLE_MEMBRE]);
        $membre2 = $this->createUser('Bob', 'Membre', [Utilisateur::ROLE_MEMBRE]);
        $membre3 = $this->createUser('Chloe', 'Membre', [Utilisateur::ROLE_MEMBRE]);

        $projet = $this->createProjet($createur, 'Fixtures Dashboard '.bin2hex(random_bytes(2)));
        $this->createMembreProjet($createur, $projet, 'chef_projet');
        $this->createMembreProjet($membre2, $projet);
        $this->createMembreProjet($membre3, $projet);

        $aFaire = $this->createColonne($projet, 'À faire', 0);
        $terminees = $this->createColonne($projet, AdminDashboardService::COLONNE_TERMINEES, 1);

        $tacheRepository = self::em()->getRepository(Tache::class);
        $termineesAvant = $tacheRepository->countTerminees(AdminDashboardService::COLONNE_TERMINEES);

        $this->createTache($aFaire, $createur, 'Tâche en cours '.bin2hex(random_bytes(2)));
        $this->createTache($terminees, $createur, 'Tâche finie '.bin2hex(random_bytes(2)));

        // Le compteur terminées a bien inclus la tâche fixture.
        $termineesApres = $tacheRepository->countTerminees(AdminDashboardService::COLONNE_TERMINEES);
        $this->assertSame($termineesAvant + 1, $termineesApres);

        $this->loginAdmin();
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Le projet apparaît dans la table « Tous les projets »…
        $row = $this->findProjectRow($crawler, $projet->getNom());
        $this->assertNotNull($row, 'Le projet fixture est absent de la table « Tous les projets ».');

        // …avec son nombre de membres (3) et sa progression (1/2).
        $cells = $row->filter('td, th');
        $this->assertSame('3', trim($cells->eq(2)->text()));
        $this->assertStringContainsString('1/2', $cells->eq(3)->text());

        // Le compteur de tâches terminées est cohérent avec la base.
        $this->assertSame((string) $termineesApres, trim($crawler->filter('#admin-count-taches-terminees')->text()));
    }

    public function testOverdueTasksAreListedAndDoneTasksAreNot(): void
    {
        $createur = $this->createUser('Alice', 'Retard', [Utilisateur::ROLE_MEMBRE]);
        $responsable = $this->createUser('Bob', 'Responsable', [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet($createur, 'Fixtures Retard '.bin2hex(random_bytes(2)));

        $aFaire = $this->createColonne($projet, 'À faire', 0);
        $enCours = $this->createColonne($projet, 'En cours', 1);
        $terminees = $this->createColonne($projet, AdminDashboardService::COLONNE_TERMINEES, 2);

        // Nombre de tâches en retard en base, avant les fixtures.
        $retardsAvant = self::em()->getRepository(Tache::class)->countEnRetard(AdminDashboardService::COLONNE_TERMINEES);

        $hier = (new \DateTimeImmutable())->modify('-1 day');
        $enRetard = 'En retard visible '.bin2hex(random_bytes(2));
        $enRetardTerminee = 'En retard terminee '.bin2hex(random_bytes(2));
        $sansEcheance = 'Sans echeance '.bin2hex(random_bytes(2));
        $enAvance = 'En avance '.bin2hex(random_bytes(2));

        $this->createTache($aFaire, $createur, $enRetard, $hier, $responsable);
        $this->createTache($terminees, $createur, $enRetardTerminee, $hier, $responsable);
        $this->createTache($enCours, $createur, $sansEcheance, null, $responsable);
        $this->createTache($aFaire, $createur, $enAvance, (new \DateTimeImmutable())->modify('+1 day'), $responsable);

        // Tâche en retard dont le responsable a été supprimé
        // (FK « id_responsable » ON DELETE SET NULL).
        $ephemere = $this->createUser('Temp', 'Responsable', [Utilisateur::ROLE_MEMBRE]);
        $responsableSupprime = 'Responsable supprime '.bin2hex(random_bytes(2));
        $this->createTache($aFaire, $createur, $responsableSupprime, (new \DateTimeImmutable())->modify('-2 days'), $ephemere);

        $em = self::em();
        $em->remove($ephemere);
        $em->flush();

        $this->loginAdmin();
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        $liste = $crawler->filter('.admin-overdue-tasks')->text();
        $this->assertStringContainsString($enRetard, $liste);
        $this->assertStringContainsString($responsableSupprime, $liste);
        $this->assertStringNotContainsString($enRetardTerminee, $liste);
        $this->assertStringNotContainsString($sansEcheance, $liste);
        $this->assertStringNotContainsString($enAvance, $liste);

        // Le responsable supprimé s'affiche comme « — ».
        $this->assertStringContainsString('Responsable : —', $liste);

        // Le compteur en retard a bien inclus les 2 tâches fixture.
        $this->assertSame((string) ($retardsAvant + 2), trim($crawler->filter('#admin-count-taches-en-retard')->text()));
    }

    public function testArchivedProjectIsMarkedAndNotCountedAsActive(): void
    {
        $projetRepository = self::em()->getRepository(Projet::class);
        $actifsAvant = $projetRepository->countActive();
        $archivesAvant = $projetRepository->countArchived();

        $createur = $this->createUser('Alice', 'Archive', [Utilisateur::ROLE_MEMBRE]);
        $actif = $this->createProjet($createur, 'Fixtures Actif '.bin2hex(random_bytes(2)));
        $archive = $this->createProjet($createur, 'Fixtures Archive '.bin2hex(random_bytes(2)), true);

        // Le compteur actif n'augmente que d'un (le projet actif) :
        // l'archivé n'y figure pas…
        $this->assertSame($actifsAvant + 1, $projetRepository->countActive());
        // …et le compteur archivé n'augmente que d'un (l'archivé).
        $archivesApres = $projetRepository->countArchived();
        $this->assertSame($archivesAvant + 1, $archivesApres);

        $this->loginAdmin();
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Le projet archivé est listé avec le marqueur « Archivé ».
        $row = $this->findProjectRow($crawler, $archive->getNom());
        $this->assertNotNull($row, 'Le projet archivé est absent de la table « Tous les projets ».');
        $this->assertStringContainsString('Archivé', $row->text());

        // Le projet actif sans aucune tâche est listé avec une progression
        // « — » (lignes I/O EMPTY_PROJECT : pas de division par zéro).
        $rowActif = $this->findProjectRow($crawler, $actif->getNom());
        $this->assertNotNull($rowActif, 'Le projet actif est absent de la table « Tous les projets ».');
        $this->assertSame('—', trim($rowActif->filter('td, th')->eq(3)->text()));

        $this->assertSame((string) ($actifsAvant + 1), trim($crawler->filter('#admin-count-projets-actifs')->text()));
        $this->assertSame((string) $archivesApres, trim($crawler->filter('#admin-count-projets-archives')->text()));
    }

    public function testRoleAndSprintCountersMatchTheDatabase(): void
    {
        $this->createUser('Une', 'Admin', [Utilisateur::ROLE_ADMIN]);
        $this->createUser('Un', 'Chef', [Utilisateur::ROLE_CHEF_PROJET]);
        $this->createUser('Lune', 'Membre', [Utilisateur::ROLE_MEMBRE]);
        $this->createUser('Lautre', 'Membre', [Utilisateur::ROLE_MEMBRE]);

        $proprietaire = $this->createUser('Lun', 'Proprietaire', [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet($proprietaire, 'Fixtures Sprints '.bin2hex(random_bytes(2)));

        $aujourdHui = new \DateTimeImmutable();
        $this->createSprint($projet, 'Sprint en cours '.bin2hex(random_bytes(2)), $aujourdHui->modify('-1 day'), $aujourdHui->modify('+1 day'));
        $this->createSprint($projet, 'Sprint planifie '.bin2hex(random_bytes(2)), $aujourdHui->modify('+7 days'), $aujourdHui->modify('+10 days'));

        // Valeurs réellement présentes en base, calculées avant le rendu.
        $rolesAttendus = self::em()->getRepository(Utilisateur::class)->countByRoles([
            Utilisateur::ROLE_ADMIN,
            Utilisateur::ROLE_CHEF_PROJET,
            Utilisateur::ROLE_MEMBRE,
        ]);
        $sprintRepository = self::em()->getRepository(Sprint::class);
        $enCours = $sprintRepository->countEnCours();
        $planifies = $sprintRepository->countPlanifies();

        $this->loginAdmin();
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Les cartes rôles affichent les valeurs de la base.
        $this->assertSame((string) $rolesAttendus[Utilisateur::ROLE_ADMIN], trim($crawler->filter('#admin-count-role-admin')->text()));
        $this->assertSame((string) $rolesAttendus[Utilisateur::ROLE_CHEF_PROJET], trim($crawler->filter('#admin-count-role-chef-projet')->text()));
        $this->assertSame((string) $rolesAttendus[Utilisateur::ROLE_MEMBRE], trim($crawler->filter('#admin-count-role-membre')->text()));

        // Les cartes sprints affichent 1 en cours et 1 planifié.
        $this->assertSame('1', trim($crawler->filter('#admin-count-sprints-en-cours')->text()));
        $this->assertSame('1', trim($crawler->filter('#admin-count-sprints-planifies')->text()));
        $this->assertSame(1, $enCours);
        $this->assertSame(1, $planifies);
    }

    public function testRecentUsersWidgetShowsFiveMostRecent(): void
    {
        // 6 utilisateurs de test aux dates d'inscription futures et
        // distinctes : ils sont garantis plus récents que les comptes
        // démo déjà présents en base.
        $base = new \DateTimeImmutable('+1 day');
        $users = [];
        for ($i = 1; $i <= 6; ++$i) {
            $users[$i] = $this->createUser('R'.(7 - $i), 'Recent', [Utilisateur::ROLE_MEMBRE], $base->modify('+'.$i.' hours'));
        }

        $this->loginAdmin();
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Le widget affiche exactement 5 utilisateurs, le plus récent en premier.
        $items = $crawler->filter('.admin-recent-users li');
        $this->assertCount(5, $items);
        $this->assertStringContainsString($users[6]->getEmail(), $items->eq(0)->text());

        // Le plus ancien des 6 ne figure pas dans le widget.
        $this->assertStringNotContainsString($users[1]->getEmail(), $items->text());

        // L'item le plus récent porte prénom, nom, e-mail et date d'inscription.
        $first = $items->eq(0)->text();
        $this->assertStringContainsString($users[6]->getPrenom(), $first);
        $this->assertStringContainsString($users[6]->getNom(), $first);
        $this->assertStringContainsString($users[6]->getEmail(), $first);
        $this->assertStringContainsString($users[6]->getDateInscription()->format('d/m/Y H:i'), $first);
    }

    public function testEmptyDomainBaseShowsZeroCountersAndEmptyMessages(): void
    {
        // Scénario « base vide » : la test method supprime les lignes
        // domaine existantes en setup, avant le rendu.
        $this->deleteDomainRows();

        $this->loginAdmin();
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Compteurs domaine à zéro.
        $this->assertSame('0', trim($crawler->filter('#admin-count-projets-actifs')->text()));
        $this->assertSame('0', trim($crawler->filter('#admin-count-projets-archives')->text()));
        $this->assertSame('0', trim($crawler->filter('#admin-count-sprints-en-cours')->text()));
        $this->assertSame('0', trim($crawler->filter('#admin-count-sprints-planifies')->text()));
        $this->assertSame('0', trim($crawler->filter('#admin-count-taches-total')->text()));
        $this->assertSame('0', trim($crawler->filter('#admin-count-taches-terminees')->text()));
        $this->assertSame('0', trim($crawler->filter('#admin-count-taches-en-retard')->text()));

        // « Aucune donnée » sur les 4 widgets domaine uniquement.
        $this->assertCount(4, $crawler->filter('.admin-empty'));
        $this->assertSame('Aucune donnée.', trim($crawler->filter('.admin-empty')->first()->text()));

        // Le widget utilisateurs affiche les comptes réellement présents.
        $this->assertGreaterThanOrEqual(1, (int) trim($crawler->filter('#admin-count-role-admin')->text()));
    }

    /**
     * Utilisateur admin du dashboard, créé une seule fois (la base
     * app_test est dédiée aux tests) — pattern de SecurityTest.
     */
    private function ensureDashboardAdmin(): void
    {
        $em = self::em();
        $repo = $em->getRepository(Utilisateur::class);

        if (null !== $repo->findOneByEmail(self::ADMIN_EMAIL)) {
            return;
        }

        $user = new Utilisateur();
        $user->setEmail(self::ADMIN_EMAIL);
        $user->setMotDePasse(self::hasher()->hashPassword($user, self::ADMIN_PASSWORD));
        $user->setNom('Dashboard');
        $user->setPrenom('Admin');
        $user->setRoles([Utilisateur::ROLE_ADMIN]);
        $user->setDateInscription(new \DateTimeImmutable());

        $em->persist($user);
        $em->flush();
    }

    /**
     * Connecte l'admin du dashboard avec le formulaire /connexion.
     */
    private function loginAdmin(): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSame(1, $crawler->filter('form')->count());

        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => self::ADMIN_EMAIL,
            'password' => self::ADMIN_PASSWORD,
        ]);

        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));
    }

    private static function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    private static function hasher(): object
    {
        return self::getContainer()->get('security.user_password_hasher');
    }

    /**
     * Crée un utilisateur de test à email unique par exécution.
     */
    private function createUser(string $prenom, string $nom, array $roles, ?\DateTimeImmutable $dateInscription = null): Utilisateur
    {
        $user = new Utilisateur();
        $user->setEmail('dash.'.bin2hex(random_bytes(4)).'@example.com');
        $user->setMotDePasse(self::hasher()->hashPassword($user, 'fixture-dashboard'));
        $user->setPrenom($prenom);
        $user->setNom($nom);
        $user->setRoles($roles);
        $user->setDateInscription($dateInscription ?? new \DateTimeImmutable());

        $em = self::em();
        $em->persist($user);
        $em->flush();

        $this->fixtureUserIds[] = $user->getId();

        return $user;
    }

    private function createProjet(Utilisateur $createur, string $nom, bool $archive = false): Projet
    {
        $projet = new Projet();
        $projet->setIdCreateur($createur);
        $projet->setNom($nom);
        $projet->setArchive($archive);
        $projet->setDateCreation(new \DateTimeImmutable());

        $em = self::em();
        $em->persist($projet);
        $em->flush();

        $this->fixtureProjectIds[] = $projet->getId();

        return $projet;
    }

    private function createMembreProjet(Utilisateur $utilisateur, Projet $projet, string $role = 'membre'): MembreProjet
    {
        $membre = new MembreProjet();
        $membre->setIdUtilisateur($utilisateur);
        $membre->setIdProjet($projet);
        $membre->setRole($role);
        $membre->setDateAjout(new \DateTimeImmutable());

        $em = self::em();
        $em->persist($membre);
        $em->flush();

        return $membre;
    }

    private function createColonne(Projet $projet, string $nom, int $ordre): Colonne
    {
        $colonne = new Colonne();
        $colonne->setIdProjet($projet);
        $colonne->setNom($nom);
        $colonne->setOrdre($ordre);

        $em = self::em();
        $em->persist($colonne);
        $em->flush();

        return $colonne;
    }

    private function createSprint(Projet $projet, string $nom, \DateTimeImmutable $dateDebut, \DateTimeImmutable $dateFin): Sprint
    {
        $sprint = new Sprint();
        $sprint->setIdProjet($projet);
        $sprint->setNom($nom);
        $sprint->setDateDebut($dateDebut);
        $sprint->setDateFin($dateFin);

        $em = self::em();
        $em->persist($sprint);
        $em->flush();

        return $sprint;
    }

    private function createTache(Colonne $colonne, Utilisateur $createur, string $titre, ?\DateTimeImmutable $dateEcheance = null, ?Utilisateur $responsable = null): Tache
    {
        $tache = new Tache();
        $tache->setIdColonne($colonne);
        $tache->setIdCreateur($createur);
        $tache->setTitre($titre);
        if (null !== $dateEcheance) {
            $tache->setDateEcheance($dateEcheance);
        }
        if (null !== $responsable) {
            $tache->setIdResponsable($responsable);
        }
        $tache->setDateCreation(new \DateTimeImmutable());

        $em = self::em();
        $em->persist($tache);
        $em->flush();

        return $tache;
    }

    /**
     * Trouve la ligne de la table « Tous les projets » contenant le nom
     * donné (null si le projet n'est pas listé).
     */
    private function findProjectRow(Crawler $crawler, string $nomProjet): ?Crawler
    {
        foreach ($crawler->filter('#admin-projects .admin-project-row') as $row) {
            if (str_contains($row->textContent, $nomProjet)) {
                return new Crawler($row);
            }
        }

        return null;
    }

    /**
     * Supprime toutes les lignes des 5 tables domaine (FK respectées).
     */
    private function deleteDomainRows(): void
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();

        foreach (['tache', 'colonne', 'sprint', 'membre_projet', 'projet'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }
    }

    /**
     * Nettoie les fixtures du test courant dans l'ordre des FK :
     * taches (colonnes/sprints des projets) → colonnes → sprints →
     * adhésions → projets → utilisateurs.
     */
    private function cleanupFixtures(): void
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();

        if ([] !== $this->fixtureProjectIds) {
            $placeholders = implode(', ', array_fill(0, count($this->fixtureProjectIds), '?'));

            $connection->executeStatement(
                sprintf(
                    'DELETE FROM tache
                     WHERE id_colonne IN (SELECT id FROM colonne WHERE id_projet IN (%1$s))
                        OR id_sprint IN (SELECT id FROM sprint WHERE id_projet IN (%2$s))',
                    $placeholders,
                    $placeholders,
                ),
                [...$this->fixtureProjectIds, ...$this->fixtureProjectIds],
            );
            $connection->executeStatement(sprintf('DELETE FROM colonne WHERE id_projet IN (%s)', $placeholders), $this->fixtureProjectIds);
            $connection->executeStatement(sprintf('DELETE FROM sprint WHERE id_projet IN (%s)', $placeholders), $this->fixtureProjectIds);
            $connection->executeStatement(sprintf('DELETE FROM membre_projet WHERE id_projet IN (%s)', $placeholders), $this->fixtureProjectIds);
            $connection->executeStatement(sprintf('DELETE FROM projet WHERE id IN (%s)', $placeholders), $this->fixtureProjectIds);
        }

        if ([] !== $this->fixtureUserIds) {
            $placeholders = implode(', ', array_fill(0, count($this->fixtureUserIds), '?'));
            $connection->executeStatement(sprintf('DELETE FROM utilisateur WHERE id IN (%s)', $placeholders), $this->fixtureUserIds);
        }
    }
}
