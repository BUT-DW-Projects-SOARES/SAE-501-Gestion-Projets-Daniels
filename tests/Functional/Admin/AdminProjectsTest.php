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
 * Admin, gestion des projets (/admin/projects) : listing, 2 actions POST par ligne, CSRF cross-site, 403, base vide, POST périmé.
 * Fixtures rechargées par refind() avant chaque demande HTTP (le kernel réinitialise le Registry Doctrine).
 */
final class AdminProjectsTest extends WebTestCase
{
    private const PASSWORD = 'test-admin-projects';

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

    /**
     * Lignes SQL brut (tables sans entité ORM), nettoyées avant les entités.
     *
     * @var array<string, list<int|array{0: int, 1: int}>>
     */
    private array $fixtureRawRows = [
        'commentaire' => [],
        'notification' => [],
        'piece_jointe' => [],
        'etiquette' => [],
        'tache_etiquette' => [],
        'dependance_tache' => [],
        'invitation_projet' => [],
    ];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        // Sans ça, le kernel relancé à la 2e demande reconstruirait l'EntityManager : les fixtures seraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Projects'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();
        $connection = $em->getConnection();

        // Lignes brutes d'abord : elles référencent tâches/projets.
        foreach ($this->fixtureRawRows['commentaire'] as $id) {
            $connection->executeStatement('DELETE FROM commentaire WHERE id = ?', [$id]);
        }
        foreach ($this->fixtureRawRows['notification'] as $id) {
            $connection->executeStatement('DELETE FROM notification WHERE id = ?', [$id]);
        }
        foreach ($this->fixtureRawRows['piece_jointe'] as $id) {
            $connection->executeStatement('DELETE FROM piece_jointe WHERE id = ?', [$id]);
        }
        foreach ($this->fixtureRawRows['tache_etiquette'] as [$idTache, $idEtiquette]) {
            $connection->executeStatement('DELETE FROM tache_etiquette WHERE id_tache = ? AND id_etiquette = ?', [$idTache, $idEtiquette]);
        }
        foreach ($this->fixtureRawRows['dependance_tache'] as [$idTache, $idDependance]) {
            $connection->executeStatement('DELETE FROM dependance_tache WHERE id_tache = ? AND id_tache_dependance = ?', [$idTache, $idDependance]);
        }
        foreach ($this->fixtureRawRows['etiquette'] as $id) {
            $connection->executeStatement('DELETE FROM etiquette WHERE id = ?', [$id]);
        }
        foreach ($this->fixtureRawRows['invitation_projet'] as $id) {
            $connection->executeStatement('DELETE FROM invitation_projet WHERE id = ?', [$id]);
        }

        // Ordre FK : tâches, colonnes, sprints, projets (membre_projet en cascade), utilisateurs; les id déjà supprimés
        // par les actions testées ne matchent plus (DELETE sans effet).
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

    public function testAllProjectsAreListedWithDetailsArchivedIncludedAndSorted(): void
    {
        $membre = $this->createUser('Alice', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        // Projet A : actif, 1 membre, dates renseignées, 2 tâches dont 1 terminée (progression 50 %).
        $projetA = $this->createProjet('Fixtures Projects A '.$this->runId, $this->admin);
        $projetA->setDateDebut(new \DateTimeImmutable('-5 days'));
        $projetA->setDateFinPrevue(new \DateTimeImmutable('+10 days'));
        $em = $this->entityManager();
        $em->flush();
        $this->createMembreProjet($membre, $projetA);
        $aFaire = $this->createColonne($projetA, 'A faire', 1);
        $terminees = $this->createColonne($projetA, 'Terminés', 2, Colonne::TYPE_FIN);
        $this->createTache($aFaire, 'Tache en cours '.$this->runId, $this->admin, $membre);
        $this->createTache($terminees, 'Tache terminee '.$this->runId, $this->admin, $membre);

        $projetB = $this->createProjet('Fixtures Projects B '.$this->runId, $this->admin, true);

        $projetC = $this->createProjet('Fixtures Projects C '.$this->runId, $this->admin);

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('.admin-empty')->count());

        $ligneA = $crawler->filter('#admin-project-'.$projetA->getId());
        $this->assertSame(1, $ligneA->count());
        $this->assertStringContainsString('Fixtures Projects A '.$this->runId, $ligneA->text());
        $this->assertStringContainsString('Admin Projects', $ligneA->filter('.admin-project-creator')->text());
        $this->assertSame('1', $ligneA->filter('.admin-project-members')->text());
        $this->assertSame((new \DateTimeImmutable('-5 days'))->format('d/m/Y'), $ligneA->filter('.admin-project-debut')->text());
        $this->assertSame((new \DateTimeImmutable('+10 days'))->format('d/m/Y'), $ligneA->filter('.admin-project-fin')->text());
        $this->assertSame('1/2', $ligneA->filter('.admin-project-progress-label')->text());
        $this->assertStringContainsString('width: 50%', $ligneA->filter('.progress-bar')->attr('style'));
        $this->assertSame(0, $ligneA->filter('.admin-project-archived')->count());
        $this->assertSame(1, $ligneA->filter('button.admin-project-archive-btn')->count());

        $ligneB = $crawler->filter('#admin-project-'.$projetB->getId());
        $this->assertSame(1, $ligneB->count());
        $this->assertStringContainsString('Archivé', $ligneB->filter('.admin-project-archived')->text());
        $this->assertSame(1, $ligneB->filter('button.admin-project-unarchive-btn')->count());
        $this->assertSame('0 %', $ligneB->filter('.admin-project-progress')->text());

        $ligneC = $crawler->filter('#admin-project-'.$projetC->getId());
        $this->assertSame(1, $ligneC->count());
        $this->assertSame('', $ligneC->filter('.admin-project-debut')->text());
        $this->assertSame('', $ligneC->filter('.admin-project-fin')->text());

        foreach ([$ligneA, $ligneB, $ligneC] as $ligne) {
            // L'id de la ligne est "admin-project-{id}", on en retire le préfixe.
            $idLigne = substr($ligne->attr('id'), strlen('admin-project-'));
            $this->assertSame(1, $ligne->filter('form.admin-project-toggle-form')->count());
            $this->assertSame(1, $ligne->filter('.admin-project-delete-btn[data-bs-toggle="modal"]')->count());
            // Les modales vivent hors du tableau : on les cherche sur toute la page.
            $this->assertSame(1, $crawler->filter('form#admin-project-'.$idLigne.'-delete')->count());
            $this->assertSame(1, $crawler->filter('#modal-supprimer-'.$idLigne)->count());
        }

        // Tri dateCreation DESC, id DESC : C précède B, B précède A.
        $positionA = $this->rowPosition($crawler, $projetA->getId());
        $positionB = $this->rowPosition($crawler, $projetB->getId());
        $positionC = $this->rowPosition($crawler, $projetC->getId());
        $this->assertLessThan($positionB, $positionC);
        $this->assertLessThan($positionA, $positionB);
    }

    public function testArchiveTogglesTheMarkerAndTheDashboardCountersBothWays(): void
    {
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $actifsAvant = $this->counterValue($crawler, '#admin-count-projets-actifs');
        $archivesAvant = $this->counterValue($crawler, '#admin-count-projets-archives');

        $this->admin = $this->refind($this->admin);
        $projet = $this->createProjet('Fixtures Archive '.$this->runId, $this->admin);

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->submitProjectForm($crawler, $projet->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/projects');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Archive '.$this->runId.' a été archivé.');
        $ligne = $crawler->filter('#admin-project-'.$projet->getId());
        $this->assertStringContainsString('Archivé', $ligne->filter('.admin-project-archived')->text());
        $this->assertSame(1, $ligne->filter('button.admin-project-unarchive-btn')->count());

        // Le compteur "Actifs" de /admin suit (−1), "Archivés" (+1).
        $this->admin = $this->refind($this->admin);
        $this->assertSame(true, $this->refind($projet)->isArchive());
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame($actifsAvant, $this->counterValue($crawler, '#admin-count-projets-actifs'));
        $this->assertSame($archivesAvant + 1, $this->counterValue($crawler, '#admin-count-projets-archives'));

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->submitProjectForm($crawler, $projet->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/projects');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Archive '.$this->runId.' a été déarchivé.');
        $this->assertSame(0, $crawler->filter('#admin-project-'.$projet->getId().' .admin-project-archived')->count());
        $this->assertSame(1, $crawler->filter('#admin-project-'.$projet->getId().' button.admin-project-archive-btn')->count());

        $this->admin = $this->refind($this->admin);
        $this->assertSame(false, $this->refind($projet)->isArchive());
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame($actifsAvant + 1, $this->counterValue($crawler, '#admin-count-projets-actifs'));
        $this->assertSame($archivesAvant, $this->counterValue($crawler, '#admin-count-projets-archives'));
    }

    public function testDeleteEmptyProjectCascadesWithoutForeignKeyErrors(): void
    {
        $membre = $this->createUser('Bob', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Fixtures Vide '.$this->runId, $this->admin);

        // Tout ce que le schéma attache au projet (CASCADE), sans tâche, dont une invitation en SQL brut (pas d'entité ORM).
        $this->createColonne($projet, 'A faire', 1);
        $this->createColonne($projet, 'Terminés', 2);
        $aujourdhui = new \DateTimeImmutable();
        $this->createSprint($projet, 'Sprint vide '.$this->runId, $aujourdhui->modify('-2 days'), $aujourdhui->modify('+3 days'));
        $this->createMembreProjet($membre, $projet, 'chef_projet');
        $this->insertInvitationProjet($projet->getId(), $this->admin->getId());

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $modale = $crawler->filter('#modal-supprimer-'.$projet->getId());
        $this->assertSame(1, $modale->count());
        // Le titre de la modale identifie la cible (accessibilite, RGAA 9.4).
        $this->assertStringContainsString('Supprimer le projet Fixtures Vide '.$this->runId, $modale->filter('.modal-title')->text());
        $this->assertStringContainsString('Fixtures Vide '.$this->runId, $modale->filter('.modal-body')->text());
        // Le X de la modale suffit pour annuler: pas de bouton "Non".
        $this->assertSame(0, $modale->filter('.admin-project-delete-cancel')->count());
        $this->assertSame(1, $modale->filter('.admin-project-delete-confirm')->count());

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->submitProjectForm($crawler, $projet->getId(), 'delete');
        $this->assertResponseRedirects('/admin/projects');

        // Sans tâche, le flash ne cite aucun nombre de tâches.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Vide '.$this->runId.' a été supprimé.');

        $projetId = $projet->getId();
        $this->assertSame(null, $this->entityManager()->find(Projet::class, $projetId));
        $this->assertSame(0, $this->countByProjetId(Colonne::class, $projetId));
        $this->assertSame(0, $this->countByProjetId(Sprint::class, $projetId));
        $this->assertSame(0, (int) $this->entityManager()
            ->createQuery('SELECT COUNT(m.utilisateur) FROM App\Entity\MembreProjet m WHERE m.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult());
        $this->assertSame(0, (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM invitation_projet WHERE id_projet = ?', [$projetId]));

        $this->assertSame(0, $crawler->filter('#admin-project-'.$projetId)->count());
        $this->assertStringNotContainsString(
            'Fixtures Vide '.$this->runId,
            $this->projectRowsText($crawler),
        );

        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('Fixtures Vide '.$this->runId, $this->projectRowsText($crawler));
    }

    public function testDeleteProjectWithTasksDeletesTheWholeSubtree(): void
    {
        $membre = $this->createUser('Clara', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Fixtures Taches '.$this->runId, $this->admin);
        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $terminees = $this->createColonne($projet, 'Terminés', 2);
        $sprint = $this->createSprint($projet, 'Sprint taches '.$this->runId, (new \DateTimeImmutable())->modify('-2 days'), (new \DateTimeImmutable())->modify('+3 days'));

        // 3 tâches (sprint rattaché à l'une, FK SET NULL) + sous-arborescence SQL brut (commentaires, notification,
        // pièce jointe, dépendance, étiquette), tout en CASCADE DB.
        $tache1 = $this->createTache($aFaire, 'Tache 1 '.$this->runId, $this->admin, $membre);
        $tache2 = $this->createTache($aFaire, 'Tache 2 '.$this->runId, $this->admin, $membre);
        $tache3 = $this->createTache($terminees, 'Tache 3 '.$this->runId, $this->admin, $membre);
        $tache3->setSprint($sprint);
        $this->entityManager()->flush();
        $this->insertCommentaire($projet->getId(), $tache1->getId());
        $this->insertCommentaire($projet->getId(), null);
        $this->insertNotification($this->admin->getId(), $tache1->getId());
        $this->insertPieceJointe($this->admin->getId(), $tache2->getId());
        $this->insertDependanceTache($tache1->getId(), $tache2->getId());
        $this->insertEtiquette($projet->getId(), $tache3->getId());

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();

        $modale = $crawler->filter('#modal-supprimer-'.$projet->getId());
        $this->assertStringContainsString('ses 3 tâches', $modale->filter('.modal-body')->text());

        $this->submitProjectForm($crawler, $projet->getId(), 'delete');
        $this->assertResponseRedirects('/admin/projects');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Taches '.$this->runId.' a été supprimé, ainsi que ses 3 tâches.');

        $projetId = $projet->getId();
        $tacheIds = [$tache1->getId(), $tache2->getId(), $tache3->getId()];
        $this->assertSame(null, $this->entityManager()->find(Projet::class, $projetId));
        $this->assertSame(0, $this->countTachesByIds($tacheIds));

        $this->assertSame(0, $this->countByProjetId(Colonne::class, $projetId));
        $this->assertSame(0, $this->countByProjetId(Sprint::class, $projetId));
        $this->assertSame(0, (int) $this->entityManager()
            ->createQuery('SELECT COUNT(m.utilisateur) FROM App\Entity\MembreProjet m WHERE m.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult());

        $in = implode(',', $tacheIds);
        $this->assertSame(0, (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM commentaire WHERE id_projet = ? OR id_tache IN ('.$in.')', [$projetId]));
        $this->assertSame(0, (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM notification WHERE id_tache IN ('.$in.')'));
        $this->assertSame(0, (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM piece_jointe WHERE id_tache IN ('.$in.')'));
        $this->assertSame(0, (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM dependance_tache WHERE id_tache IN ('.$in.') OR id_tache_dependance IN ('.$in.')'));
        $this->assertSame(0, (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM tache_etiquette WHERE id_tache IN ('.$in.')'));
        $this->assertSame(0, (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM etiquette WHERE id_projet = ?', [$projetId]));

        $this->assertSame(0, $crawler->filter('#admin-project-'.$projetId)->count());
        $this->assertStringNotContainsString('Fixtures Taches '.$this->runId, $this->projectRowsText($crawler));
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('Fixtures Taches '.$this->runId, $this->projectRowsText($crawler));
    }

    /**
     * Une tâche : la modale et le flash passent au singulier, la cascade emporte la tâche.
     */
    public function testDeleteProjectWithSingleTaskUsesSingularWording(): void
    {
        $projet = $this->createProjet('Fixtures Une '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache unique '.$this->runId, $this->admin);

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();

        $modale = $crawler->filter('#modal-supprimer-'.$projet->getId());
        $this->assertStringContainsString(', ainsi que sa tâche ?', $modale->filter('.modal-body')->text());
        $this->assertStringNotContainsString('ses ', $modale->filter('.modal-body')->text());

        $this->submitProjectForm($crawler, $projet->getId(), 'delete');
        $this->assertResponseRedirects('/admin/projects');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Une '.$this->runId.' a été supprimé, ainsi que sa tâche.');

        $this->assertSame(null, $this->entityManager()->find(Projet::class, $projet->getId()));
        $this->assertSame(null, $this->entityManager()->find(Tache::class, $tache->getId()));
    }

    /**
     * CSRF "same-origin" : la valeur du token est factice, la protection réelle est l'origine de la demande (Referer);
     * le client renvoie toujours un Referer same-origin valide, on forge donc une vraie requête cross-site.
     */
    public function testForgedCrossSitePostChangesNothingAndShowsAFormError(): void
    {
        $projetVide = $this->createProjet('Fixtures Forge A '.$this->runId, $this->admin);
        $projetTaches = $this->createProjet('Fixtures Forge B '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projetTaches, 'A faire', 1);
        $this->createTache($colonne, 'Tache forge '.$this->runId, $this->admin);

        $idSupprime = $projetTaches->getId();

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#admin-project-'.$idSupprime.'-delete')->form()->getPhpValues();

        $this->client->request('POST', '/admin/projects', $valeurs, [], ['HTTP_REFERER' => 'https://site-malveillante.example/attaque']);
        $this->assertResponseIsSuccessful();
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('#admin-project-'.$idSupprime.' .admin-project-action-error')->count());

        $this->admin = $this->refind($this->admin);
        $this->assertNotNull($this->entityManager()->find(Projet::class, $idSupprime));
        $this->assertNotNull($this->entityManager()->find(Projet::class, $projetVide->getId()));
        $this->assertNotNull($this->entityManager()->find(Tache::class, $this->tacheIdByTitle('Tache forge '.$this->runId)));
    }

    /**
     * L'action est déduite de l'identité du formulaire soumis, jamais du champ "action" : un POST falsifié
     * ne déclenche que l'archivage, pas la suppression.
     */
    public function testForgedActionFieldCannotTriggerTheDeleteAction(): void
    {
        $projet = $this->createProjet('Fixtures Forge C '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache forge C '.$this->runId, $this->admin);

        $id = $projet->getId();

        // POST falsifié : valeurs du formulaire d'archivage (token "submit" valide) + champ "action" forgé
        // sous le même nom de formulaire.
        $crawler = $this->client->request('GET', '/admin/projects');
        $valeurs = $crawler->filter('#admin-project-'.$id.'-toggle')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_toggle']['action'] = 'supprimer';
        $valeurs['projet_'.$id.'_toggle']['confirmation'] = '1';

        $this->client->request('POST', '/admin/projects', $valeurs);
        $this->assertResponseRedirects('/admin/projects');

        $projet = $this->refind($projet);
        $this->assertSame(true, $projet->isArchive());

        $this->assertSame('Fixtures Forge C '.$this->runId, $projet->getNom());
        $this->assertNotNull($this->entityManager()->find(Tache::class, $tache->getId()));
    }

    public function testNonAdminGets403(): void
    {
        $membre = $this->createUser('Membre', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $this->client->request('GET', '/admin/projects');
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * POST destructif forgé à la main (la page en 403 ne rend pas le formulaire) : l'access control court-circuite
     * avant le controller, rien n'est exécuté.
     */
    public function testNonAdminDestructivePostGets403AndChangesNothing(): void
    {
        $projet = $this->createProjet('Fixtures NonAdmin '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache nonadmin '.$this->runId, $this->admin);
        $id = $projet->getId();

        $membre = $this->createUser('Membre', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/admin/projects', [
            'projet_'.$id.'_supprimer' => ['_csrf_token' => 'csrf-token'],
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->assertNotNull($this->entityManager()->find(Projet::class, $id));
        $this->assertNotNull($this->entityManager()->find(Tache::class, $tache->getId()));
    }

    /**
     * POST périmé : le projet disparaît entre le rendu et la soumission; aucun formulaire de la page rendue ne
     * correspond au POST, il est ignoré silencieusement (pas d'action, pas de redirection, pas de flash).
     */
    public function testStalePostOnVanishedRowIsSilentlyIgnored(): void
    {
        $projet = $this->createProjet('Fixtures Stale '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache stale '.$this->runId, $this->admin);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#admin-project-'.$id.'-toggle')->form()->getPhpValues();

        // Suppression DQL dans l'ordre FK du schéma : tâches d'abord, puis projet.
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Tache t WHERE t.colonne IN (SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projetId)')
            ->setParameter('projetId', $id)
            ->execute();
        $em->createQuery('DELETE FROM App\Entity\Projet p WHERE p.id = :projetId')
            ->setParameter('projetId', $id)
            ->execute();
        $em->clear();

        $this->client->request('POST', '/admin/projects', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $crawler = $this->client->getCrawler();
        $this->assertSame(0, $crawler->filter('.flash-message')->count());
        $this->assertSame(0, $crawler->filter('#admin-project-'.$id.' .admin-project-action-error')->count());
        $this->assertSame(0, $crawler->filter('#admin-project-'.$id)->count());

        $this->assertSame(null, $this->entityManager()->find(Projet::class, $id));
        $this->assertSame(null, $this->entityManager()->find(Tache::class, $tache->getId()));
    }

    public function testEmptyBaseShowsNoDataMessage(): void
    {
        // Base vide, résidus d'un run interrompu compris.
        $this->viderLignesProjets();
        $this->assertSame(0, (int) $this->entityManager()
            ->createQuery('SELECT COUNT(p.id) FROM App\Entity\Projet p')
            ->getSingleScalarResult());

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('tr.admin-project-row')->count());
        $this->assertSame(1, $crawler->filter('.admin-empty')->count());
        $this->assertSame('Aucune donnée.', $crawler->filter('.admin-empty')->text());
    }

    /**
     * Édition complète (nom, description, couleur, dates) : PRG + flash vert
     * avec le nouveau nom, valeurs re-pré-remplies, flash consommé au F5.
     */
    public function testAdminCanEditAllProjectFieldsWithPrgAndFlash(): void
    {
        $projet = $this->createProjet('Fixtures Edit '.$this->runId, $this->admin);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $ligne = $crawler->filter('#admin-project-'.$id);
        $this->assertSame(1, $ligne->filter('button.admin-project-modifier-btn')->count());
        $this->assertSame(1, $ligne->filter('button.admin-project-membres-btn')->count());

        // La modale d'édition est pré-remplie avec les valeurs courantes (dates et description nulles).
        // Elle vit hors du tableau : on la cherche sur toute la page.
        $this->assertSame('Fixtures Edit '.$this->runId, $crawler->filter('#admin-project-'.$id.'-modifier-nom')->attr('value'));
        $this->assertSame('', $crawler->filter('#admin-project-'.$id.'-modifier-description')->text());
        $this->assertSame('', $crawler->filter('#admin-project-'.$id.'-modifier-date-debut')->attr('value'));

        $form = $crawler->filter('#admin-project-'.$id.'-modifier')->form();
        $this->client->submit($form, [
            'projet_'.$id.'_modifier[nom]' => 'Projet Edité '.$this->runId,
            'projet_'.$id.'_modifier[description]' => 'Description de test',
            'projet_'.$id.'_modifier[couleur]' => '#123abc',
            'projet_'.$id.'_modifier[dateDebut]' => '2026-11-02',
            'projet_'.$id.'_modifier[dateFinPrevue]' => '2026-12-01',
        ]);
        $this->assertResponseRedirects('/admin/projects');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Projet Edité '.$this->runId.' a été modifié.');
        $ligne = $crawler->filter('#admin-project-'.$id);
        $this->assertStringContainsString('Projet Edité '.$this->runId, $ligne->filter('td:first-child')->text());
        $this->assertSame('Projet Edité '.$this->runId, $crawler->filter('#admin-project-'.$id.'-modifier-nom')->attr('value'));
        $this->assertSame('Description de test', $crawler->filter('#admin-project-'.$id.'-modifier-description')->text());
        $this->assertSame('2026-11-02', $crawler->filter('#admin-project-'.$id.'-modifier-date-debut')->attr('value'));
        $this->assertSame('2026-12-01', $crawler->filter('#admin-project-'.$id.'-modifier-date-fin')->attr('value'));

        // F5 : le flash est consommé, il n'apparaît pas deux fois.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('.flash-message')->count());

        $this->admin = $this->refind($this->admin);
        $retrouve = $this->refind($projet);
        $this->assertSame('Projet Edité '.$this->runId, $retrouve->getNom());
        $this->assertSame('Description de test', $retrouve->getDescription());
        $this->assertSame('#123abc', $retrouve->getCouleur());
        $this->assertSame('2026-11-02', $retrouve->getDateDebut()->format('Y-m-d'));
        $this->assertSame('2026-12-01', $retrouve->getDateFinPrevue()->format('Y-m-d'));
    }

    /**
     * Ajout d'un compte en "membre" puis promotion "chef de projet" via le
     * formulaire de rôle de la ligne du membre : rôle persisté dans membre_projet.
     */
    public function testAdminAddMembreThenPromoteToChefDeProjet(): void
    {
        $membre = $this->createUser('Marie', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Fixtures Membres '.$this->runId, $this->admin);
        $id = $projet->getId();
        $idMembre = $membre->getId();

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $modale = $crawler->filter('#modal-membres-'.$id);
        $this->assertSame(1, $modale->count());
        $this->assertSame(0, $modale->filter('tr.admin-project-membre-row')->count());
        $this->assertStringContainsString('Marie Projects'.$this->runId, $modale->filter('.admin-project-membre-ajouter-form')->text());

        $form = $modale->filter('#admin-project-'.$id.'-membre-ajouter')->form();
        $this->client->submit($form, [
            'projet_'.$id.'_membre_ajouter[utilisateur]' => (string) $idMembre,
            'projet_'.$id.'_membre_ajouter[role]' => 'membre',
        ]);
        $this->assertResponseRedirects('/admin/projects');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Marie Projects'.$this->runId.' a été ajouté au projet Fixtures Membres '.$this->runId.' en tant que membre.');

        // La ligne du membre est listée avec son badge de rôle.
        $this->admin = $this->refind($this->admin);
        $ligne = $crawler->filter('#admin-project-'.$id);
        $this->assertSame('1', $ligne->filter('.admin-project-members')->text());
        $ligneMembre = $crawler->filter('#modal-membres-'.$id.' tr.admin-project-membre-row');
        $this->assertSame(1, $ligneMembre->count());
        $this->assertStringContainsString('Marie Projects'.$this->runId, $ligneMembre->filter('.admin-project-membre-nom')->text());
        $this->assertSame('Membre', $ligneMembre->filter('.admin-project-membre-badge')->text());

        // Promotion chef de projet via le formulaire de rôle de la ligne.
        $form = $crawler->filter('#admin-project-'.$id.'-membre-'.$idMembre.'-role')->form();
        $this->client->submit($form, [
            'projet_'.$id.'_membre_'.$idMembre.'_role[role]' => 'chef_projet',
        ]);
        $this->assertResponseRedirects('/admin/projects');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Marie Projects'.$this->runId.' est maintenant chef de projet de Fixtures Membres '.$this->runId.'.');

        $this->admin = $this->refind($this->admin);
        $ligneMembre = $crawler->filter('#modal-membres-'.$id.' tr.admin-project-membre-row');
        $this->assertSame('Chef de projet', $ligneMembre->filter('.admin-project-membre-badge')->text());

        // La base : le rôle est bien chef_projet sur la ligne membre_projet.
        $role = (string) $this->entityManager()
            ->createQuery('SELECT m.role FROM App\Entity\MembreProjet m WHERE m.projet = :projetId AND m.utilisateur = :userId')
            ->setParameter('projetId', $id)
            ->setParameter('userId', $idMembre)
            ->getSingleScalarResult();
        $this->assertSame('chef_projet', $role);
    }

    /**
     * Retrait d'un membre via la modale de confirmation (sœur de la modale
     * membres) : ligne membre_projet supprimée, plus de membre listé.
     */
    public function testAdminRemoveMemberWithConfirmation(): void
    {
        $membre = $this->createUser('Luc', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Fixtures Retrait '.$this->runId, $this->admin);
        $id = $projet->getId();
        $idMembre = $membre->getId();
        $this->createMembreProjet($membre, $projet, 'chef_projet');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        // Confirmation inline dans la modale membres (les modales imbriquees ne
        // sont pas supportees par Bootstrap: ouvrir la confirmation refermerait
        // la modale membres et perdrait le contexte).
        $zone = $crawler->filter('#admin-project-'.$id.'-membre-'.$idMembre.'-retirer-zone');
        $this->assertSame(1, $zone->count());
        $this->assertStringContainsString('Luc Projects'.$this->runId, $zone->text());
        // Le bouton Annuler referme la confirmation sans soumettre.
        $this->assertSame(1, $zone->filter('.admin-project-membre-retirer-annuler')->count());
        $this->assertSame(1, $zone->filter('.admin-project-membre-retirer-confirm')->count());

        $form = $zone->filter('#admin-project-'.$id.'-membre-'.$idMembre.'-retirer')->form();
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/projects');

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Luc Projects'.$this->runId.' a été retiré du projet Fixtures Retrait '.$this->runId.'.');

        $this->admin = $this->refind($this->admin);
        $ligne = $crawler->filter('#admin-project-'.$id);
        $this->assertSame(0, $crawler->filter('#modal-membres-'.$id.' tr.admin-project-membre-row')->count());
        $this->assertStringContainsString('Aucun membre.', $crawler->filter('#modal-membres-'.$id.' .modal-body')->text());
        $this->assertSame('0', $ligne->filter('.admin-project-members')->text());

        $this->assertSame(0, (int) $this->entityManager()
            ->createQuery('SELECT COUNT(m.utilisateur) FROM App\Entity\MembreProjet m WHERE m.projet = :projetId AND m.utilisateur = :userId')
            ->setParameter('projetId', $id)
            ->setParameter('userId', $idMembre)
            ->getSingleScalarResult());
    }

    /**
     * Ajout de membre refusé : compte inconnu (id forgé) et compte déjà membre
     * (id absent du sélecteur) : erreur inline + toast rouge, rien n'est écrit.
     */
    public function testAdminAddMemberInvalidOrExistingUserShowsInlineErrorAndChangesNothing(): void
    {
        $membre = $this->createUser('Chloé', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Fixtures Erreur '.$this->runId, $this->admin);
        $id = $projet->getId();
        $idMembre = $membre->getId();
        $this->createMembreProjet($membre, $projet);

        // (a) Compte inconnu : l'id forgé n'est pas dans le sélecteur.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#admin-project-'.$id.'-membre-ajouter')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_membre_ajouter']['utilisateur'] = '999999';

        $this->client->request('POST', '/admin/projects', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        // Erreur de champ rendue dans la modale membres (form ajouter), pas sur la ligne.
        $this->assertSelectorTextContains('#admin-project-'.$id.'-membre-ajouter', 'Compte introuvable.');
        $this->assertSelectorTextContains('.flash-message', 'Compte introuvable.');

        $this->admin = $this->refind($this->admin);
        $this->assertSame(1, $this->countMembresProjet($id));

        // (b) Compte déjà membre : son id n'est pas proposé, le POST est refusé.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('value="'.$idMembre.'"', $crawler->filter('#admin-project-'.$id.'-membre-ajouter-utilisateur')->html());
        $valeurs = $crawler->filter('#admin-project-'.$id.'-membre-ajouter')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_membre_ajouter']['utilisateur'] = (string) $idMembre;

        $this->client->request('POST', '/admin/projects', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSelectorTextContains('#admin-project-'.$id.'-membre-ajouter', 'Chloé Projects'.$this->runId.' est déjà membre du projet.');
        $this->assertSelectorTextContains('.flash-message', 'Chloé Projects'.$this->runId.' est déjà membre du projet.');

        $this->admin = $this->refind($this->admin);
        $this->assertSame(1, $this->countMembresProjet($id));
    }

    /**
     * Ajout d'un compte anonymisé (RGPD) refusé: pas proposé au sélecteur, POST falsifié refusé
     * (Compte introuvable.), aucune ligne membre_projet écrite.
     */
    public function testAdminAddMemberAnonymizedAccountIsRefused(): void
    {
        $anonyme = $this->createUser('Ghost', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Fixtures Anonyme '.$this->runId, $this->admin);
        $id = $projet->getId();
        $idAnonyme = $anonyme->getId();

        // Suppression = anonymisation : l'e-mail porte le marqueur sae501.local.
        $anonyme->setEmail(sprintf('supprime-%d-%s@sae501.local', $idAnonyme, bin2hex(random_bytes(4))));
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('value="'.$idAnonyme.'"', $crawler->filter('#admin-project-'.$id.'-membre-ajouter-utilisateur')->html());
        $valeurs = $crawler->filter('#admin-project-'.$id.'-membre-ajouter')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_membre_ajouter']['utilisateur'] = (string) $idAnonyme;

        $this->client->request('POST', '/admin/projects', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        // Erreur de champ rendue dans la modale membres (form ajouter), pas sur la ligne.
        $this->assertSelectorTextContains('#admin-project-'.$id.'-membre-ajouter', 'Compte introuvable.');
        $this->assertSelectorTextContains('.flash-message', 'Compte introuvable.');

        $this->admin = $this->refind($this->admin);
        $this->assertSame(0, $this->countMembresProjet($id));
    }

    // Helpers

    private function countMembresProjet(int $projetId): int
    {
        return (int) $this->entityManager()
            ->createQuery('SELECT COUNT(m.utilisateur) FROM App\Entity\MembreProjet m WHERE m.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult();
    }

    private function projectRowsText(Crawler $crawler): string
    {
        $textes = $crawler->filter('tr.admin-project-row')->each(static fn (Crawler $ligne): string => $ligne->text());

        return implode("\n", $textes);
    }

    private function submitProjectForm(Crawler $crawler, int $projectId, string $formType): void
    {
        $suffixe = ['toggle' => 'toggle', 'delete' => 'delete'][$formType];
        $form = $crawler->filter('#admin-project-'.$projectId.'-'.$suffixe)->form();

        $this->client->submit($form);
    }

    private function rowPosition(Crawler $crawler, int $projectId): int
    {
        $lignes = $crawler->filter('tr.admin-project-row');
        for ($i = 0; $i < $lignes->count(); ++$i) {
            if ('admin-project-'.$projectId === (string) $lignes->eq($i)->attr('id')) {
                return $i;
            }
        }

        $this->fail(sprintf('Aucune ligne du tableau ne porte l\'id "admin-project-%d".', $projectId));
    }

    private function countByProjetId(string $entite, int $projetId): int
    {
        return (int) $this->entityManager()
            ->createQuery(sprintf('SELECT COUNT(e.id) FROM %1$s e WHERE e.projet = :projetId', $entite))
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult();
    }

    /**
     * @param list<int> $ids
     */
    private function countTachesByIds(array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }

        $in = implode(',', $ids);

        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM tache WHERE id IN ('.$in.')');
    }

    private function tacheIdByTitle(string $titre): int
    {
        return (int) $this->entityManager()
            ->createQuery('SELECT t.id FROM App\Entity\Tache t WHERE t.titre = :titre')
            ->setParameter('titre', $titre)
            ->getSingleScalarResult();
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

    private function logout(): void
    {
        // Le dashboard peut rediriger vers un projet; le bouton de
        // déconnexion est dans le layout, suivi de la redirection.
        $crawler = $this->client->request('GET', '/home/dashboard');
        while ($this->client->getResponse()->isRedirect()) {
            $crawler = $this->client->followRedirect();
        }
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Se déconnecter')->form());
        $this->assertResponseRedirects();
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

    // Fixtures ORM

    /**
     * Utilisateur de test (email unique par run).
     */
    private function createUser(string $prenom, string $nom, array $roles): Utilisateur
    {
        $em = $this->entityManager();
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $user = new Utilisateur();
        $user->setEmail(sprintf('%s.%s@example.com', $this->runId, bin2hex(random_bytes(4))));
        $user->setMotDePasse($hasher->hashPassword($user, self::PASSWORD));
        $user->setPrenom($prenom);
        $user->setNom($nom);
        $user->setRoles($roles);
        $user->setDateInscription(new \DateTimeImmutable());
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

    private function createTache(Colonne $colonne, string $titre, Utilisateur $createur, ?Utilisateur $responsable = null): Tache
    {
        $em = $this->entityManager();

        $tache = new Tache();
        $tache->setColonne($colonne);
        $tache->setTitre($titre);
        $tache->setCreateur($createur);
        $tache->setResponsable($responsable);
        $tache->setDateCreation(new \DateTimeImmutable());
        $em->persist($tache);
        $em->flush();
        $this->fixtureIds['taches'][] = $tache->getId();

        return $tache;
    }

    // Fixtures SQL brut (tables sans entité ORM)

    private function insertCommentaire(int $projetId, ?int $tacheId): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->insert('commentaire', [
            'id_projet' => $projetId,
            'id_tache' => $tacheId,
            'id_auteur' => $this->admin->getId(),
            'contenu' => 'Commentaire fixture '.$this->runId,
            'date_creation' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $this->fixtureRawRows['commentaire'][] = (int) $connection->lastInsertId();
    }

    private function insertNotification(int $utilisateurId, int $tacheId): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->insert('notification', [
            'id_utilisateur' => $utilisateurId,
            'id_tache' => $tacheId,
            'type' => 'mention',
            'contenu' => 'Notification fixture '.$this->runId,
            'lue' => 0,
            'date_creation' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $this->fixtureRawRows['notification'][] = (int) $connection->lastInsertId();
    }

    private function insertPieceJointe(int $auteurId, int $tacheId): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->insert('piece_jointe', [
            'id_tache' => $tacheId,
            'id_auteur' => $auteurId,
            'nom_fichier' => 'fixture-'.$this->runId.'.txt',
            'chemin' => 'fixtures/'.$this->runId.'.txt',
            'type_mime' => 'text/plain',
            'taille' => 128,
            'date_ajout' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $this->fixtureRawRows['piece_jointe'][] = (int) $connection->lastInsertId();
    }

    private function insertDependanceTache(int $tacheId, int $tacheDependanceId): void
    {
        $this->entityManager()->getConnection()->insert('dependance_tache', [
            'id_tache' => $tacheId,
            'id_tache_dependance' => $tacheDependanceId,
        ]);
        $this->fixtureRawRows['dependance_tache'][] = [$tacheId, $tacheDependanceId];
    }

    private function insertEtiquette(int $projetId, int $tacheId): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->insert('etiquette', [
            'id_projet' => $projetId,
            'nom' => 'Fixture'.$this->runId,
            'couleur' => '#ff0000',
        ]);
        $idEtiquette = (int) $connection->lastInsertId();
        $this->fixtureRawRows['etiquette'][] = $idEtiquette;

        $connection->insert('tache_etiquette', [
            'id_tache' => $tacheId,
            'id_etiquette' => $idEtiquette,
        ]);
        $this->fixtureRawRows['tache_etiquette'][] = [$tacheId, $idEtiquette];
    }

    private function insertInvitationProjet(int $projetId, int $inviteParId): void
    {
        $connection = $this->entityManager()->getConnection();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $connection->insert('invitation_projet', [
            'id_projet' => $projetId,
            'id_invite_par' => $inviteParId,
            'email_invite' => 'invitee.'.$this->runId.'@example.com',
            'token' => bin2hex(random_bytes(32)),
            'statut' => 'en_attente',
            'date_creation' => $now,
            'date_expiration' => (new \DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'),
        ]);
        $this->fixtureRawRows['invitation_projet'][] = (int) $connection->lastInsertId();
    }

    /**
     * Vide toutes les lignes liées aux projets (ordre FK): la base app_test persiste entre les
     * exécutions, un run interrompu laisserait des résidus qui cassent les comptes globaux exacts.
     */
    private function viderLignesProjets(): void
    {
        $connection = $this->entityManager()->getConnection();
        foreach ([
            'tache_etiquette', 'dependance_tache', 'commentaire', 'piece_jointe',
            'notification', 'etiquette', 'invitation_projet', 'historique_activite',
            'tache', 'sprint', 'colonne', 'membre_projet', 'projet',
        ] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }
        $this->entityManager()->clear();
    }
}
