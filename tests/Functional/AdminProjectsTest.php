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
 * Admin — gestion des projets (/admin/projects) : listing de tous les
 * projets (archivés inclus, progression, tri dateCreation DESC, id DESC),
 * 2 actions POST par ligne (archiver/déarchiver, supprimer = cascade
 * complète, option B — flash et modale au singulier pour une tâche),
 * POST forgé cross-site refusé, 403 non-admin (GET et POST destructif),
 * base vide (vraie demande HTTP), POST périmé sur une ligne disparue
 * ignoré silencieusement.
 *
 * La base app_test persiste entre exécututions : les fixtures portent des
 * identifiants uniques par run, les assertions sont en delta et le
 * tearDown nettoie ses propres fixtures dans l'ordre des FK.
 *
 * À chaque demande HTTP, le kernel réinitialise les services ResetInterface
 * (dont le Registry Doctrine, qui vide l'EntityManager) avant de la traiter :
 * toute fixture créée avant une demande doit donc être rechargée par
 * refind() avant d'être réutilisée.
 */
final class AdminProjectsTest extends WebTestCase
{
    private const PASSWORD = 'test-admin-projects';

    private KernelBrowser $client;

    private Utilisateur $admin;

    /**
     * Identifiant de run : identifiants uniques par exécution.
     */
    private string $runId;

    /**
     * Ids des fixtures ORM créées par ce test, nettoyés en tearDown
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

    /**
     * Lignes insérées en SQL brut (tables sans entité ORM), nettoyées en
     * tearDown avant les suppressions DQL.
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
        // Sans ça, le client relancerait le kernel avant chaque demande à
        // partir de la seconde : le conteneur (et l'EntityManager) seraient
        // reconstruits, les fixtures créées ici deviendraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Projects'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->login($this->admin->getEmail(), self::PASSWORD);
        // Les deux demandes de connexion ont vidé l'EntityManager :
        // on recharge l'admin avant de le réutiliser dans les fixtures.
        $this->admin = $this->refind($this->admin);
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();
        $connection = $em->getConnection();

        // Lignes brutes (tables sans entité ORM) d'abord : elles
        // référencent taches/projets, supprimés ensuite en DQL.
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

        // Ordre FK : taches → colonnes → sprints → projets (membre_projet
        // en cascade) → utilisateurs. Les id déjà supprimés par les actions
        // testées ne matching plus de ligne (DELETE sans effet).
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

        // Projet A : actif, créé en premier — 1 membre, dates renseignées,
        // 2 tâches dont 1 en « Terminés » (progression 1/2 = 50 %).
        $projetA = $this->createProjet('Fixtures Projects A '.$this->runId, $this->admin);
        $projetA->setDateDebut(new \DateTimeImmutable('-5 days'));
        $projetA->setDateFinPrevue(new \DateTimeImmutable('+10 days'));
        $em = $this->entityManager();
        $em->flush();
        $this->createMembreProjet($membre, $projetA);
        $aFaire = $this->createColonne($projetA, 'A faire', 1);
        $terminees = $this->createColonne($projetA, 'Terminés', 2);
        $this->createTache($aFaire, 'Tache en cours '.$this->runId, $this->admin, $membre);
        $this->createTache($terminees, 'Tache terminee '.$this->runId, $this->admin, $membre);

        // Projet B : archivé, créé en second, sans tâche.
        $projetB = $this->createProjet('Fixtures Projects B '.$this->runId, $this->admin, true);

        // Projet C : actif, créé en dernier, sans tâche ni dates.
        $projetC = $this->createProjet('Fixtures Projects C '.$this->runId, $this->admin);

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('.admin-empty')->count());

        // Ligne A : nom, créateur, 1 membre, dates d/m/Y, progression 1/2
        // (barre à 50 %), pas de marqueur « Archivé », bouton « Archiver ».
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

        // Ligne B : archivé inclus dans le listing, marqueur « Archivé »,
        // bouton « Déarchiver », progression « — » (aucune tâche).
        $ligneB = $crawler->filter('#admin-project-'.$projetB->getId());
        $this->assertSame(1, $ligneB->count());
        $this->assertStringContainsString('Archivé', $ligneB->filter('.admin-project-archived')->text());
        $this->assertSame(1, $ligneB->filter('button.admin-project-unarchive-btn')->count());
        $this->assertSame('—', $ligneB->filter('.admin-project-progress')->text());

        // Ligne C : sans dates → « — ».
        $ligneC = $crawler->filter('#admin-project-'.$projetC->getId());
        $this->assertSame(1, $ligneC->count());
        $this->assertSame('—', $ligneC->filter('.admin-project-debut')->text());
        $this->assertSame('—', $ligneC->filter('.admin-project-fin')->text());

        // Chaque ligne porte ses 2 formulaires et sa modale de
        // confirmation (bouton « Supprimer » qui l'ouvre).
        foreach ([$ligneA, $ligneB, $ligneC] as $ligne) {
            $this->assertSame(1, $ligne->filter('form.admin-project-toggle-form')->count());
            $this->assertSame(1, $ligne->filter('form.admin-project-delete-form')->count());
            $this->assertSame(1, $ligne->filter('.admin-project-delete-btn[data-bs-toggle="modal"]')->count());
            $this->assertSame(1, $ligne->filter('.admin-project-delete-modal')->count());
        }

        // Tri dateCreation DESC, id DESC : C (créé en dernier) précède B
        // qui précède A.
        $positionA = $this->rowPosition($crawler, $projetA->getId());
        $positionB = $this->rowPosition($crawler, $projetB->getId());
        $positionC = $this->rowPosition($crawler, $projetC->getId());
        $this->assertLessThan($positionB, $positionC);
        $this->assertLessThan($positionA, $positionB);
    }

    public function testArchiveTogglesTheMarkerAndTheDashboardCountersBothWays(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $actifsAvant = $this->counterValue($crawler, '#admin-count-projets-actifs');
        $archivesAvant = $this->counterValue($crawler, '#admin-count-projets-archives');

        // La demande a vidé l'EntityManager : on recharge l'admin.
        $this->admin = $this->refind($this->admin);
        $projet = $this->createProjet('Fixtures Archive '.$this->runId, $this->admin);

        // Archiver : POST du formulaire de la ligne…
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->submitProjectForm($crawler, $projet->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/projects');

        // …PRG + flash, marqueur « Archivé » affiché, bouton « Déarchiver ».
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Archive '.$this->runId.' a été archivé.');
        $ligne = $crawler->filter('#admin-project-'.$projet->getId());
        $this->assertStringContainsString('Archivé', $ligne->filter('.admin-project-archived')->text());
        $this->assertSame(1, $ligne->filter('button.admin-project-unarchive-btn')->count());

        // La colonne « archive » est posée en base, et le compteur
        // « Actifs » de /admin suit (−1), « Archivés » aussi (+1).
        $this->admin = $this->refind($this->admin);
        $this->assertSame(true, $this->refind($projet)->isArchive());
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $this->assertSame($actifsAvant, $this->counterValue($crawler, '#admin-count-projets-actifs'));
        $this->assertSame($archivesAvant + 1, $this->counterValue($crawler, '#admin-count-projets-archives'));

        // Déarchiver : le marqueur disparaît et le compteur « Actifs »
        // remonte (+1), « Archivés » redescend.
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
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $this->assertSame($actifsAvant + 1, $this->counterValue($crawler, '#admin-count-projets-actifs'));
        $this->assertSame($archivesAvant, $this->counterValue($crawler, '#admin-count-projets-archives'));
    }

    public function testDeleteEmptyProjectCascadesWithoutForeignKeyErrors(): void
    {
        $membre = $this->createUser('Bob', 'Projects'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Fixtures Vide '.$this->runId, $this->admin);

        // Tout ce que le schéma attache au projet, sans aucune tâche :
        // colonnes (CASCADE), sprint (CASCADE), membre (CASCADE), et une
        // invitation insérée en SQL brut (invitation_projet, CASCADE —
        // pas d'entité ORM).
        $this->createColonne($projet, 'A faire', 1);
        $this->createColonne($projet, 'Terminés', 2);
        $aujourdhui = new \DateTimeImmutable();
        $this->createSprint($projet, 'Sprint vide '.$this->runId, $aujourdhui->modify('-2 days'), $aujourdhui->modify('+3 days'));
        $this->createMembreProjet($membre, $projet, 'chef_projet');
        $this->insertInvitationProjet($projet->getId(), $this->admin->getId());

        // La confirmation de la suppression est la modale (pas de case en
        // ligne) : titre « Supprimer ? », nom du projet, boutons « Non » /
        // « Supprimer le projet ».
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $modale = $crawler->filter('#modal-supprimer-'.$projet->getId());
        $this->assertSame(1, $modale->count());
        $this->assertStringContainsString('Supprimer ?', $modale->filter('.modal-title')->text());
        $this->assertStringContainsString('Fixtures Vide '.$this->runId, $modale->filter('.modal-body')->text());
        $this->assertSame(1, $modale->filter('.admin-project-delete-cancel')->count());
        $this->assertSame(1, $modale->filter('.admin-project-delete-confirm')->count());

        // Soumission du formulaire de la modale : suppression physique.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->submitProjectForm($crawler, $projet->getId(), 'delete');
        $this->assertResponseRedirects('/admin/projects');

        // PRG + flash (projet sans tâche : aucun nombre de tâches cité).
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Vide '.$this->runId.' a été supprimé.');

        // Projet, colonnes, sprint, membre et invitation disparus —
        // aucune erreur FK (toutes les contraintes entrantes sont en
        // CASCADE DB).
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

        // Plus listé sur la page (si la liste est vide, le message
        // « Aucune donnée. » s'affiche à la place de la table).
        $this->assertSame(0, $crawler->filter('#admin-project-'.$projetId)->count());
        $this->assertStringNotContainsString(
            'Fixtures Vide '.$this->runId,
            $this->projectRowsText($crawler),
        );

        // Le dashboard ne le compte plus non plus.
        $crawler = $this->client->request('GET', '/admin');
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

        // 3 tâches (le sprint est rattaché à l'une d'elles, FK SET NULL) —
        // plus toute leur sous-arborescence en SQL brut : commentaire sur
        // tâche + commentaire sur projet, notification, pièce jointe,
        // dépendance entre tâches, étiquette + tache_etiquette (tout en
        // CASCADE DB).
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

        // Le corps de la modale mentionne le nombre de tâches (option B).
        $modale = $crawler->filter('#modal-supprimer-'.$projet->getId());
        $this->assertStringContainsString('ses 3 tâches', $modale->filter('.modal-body')->text());

        // Soumission du formulaire de la modale : cascade complète.
        $this->submitProjectForm($crawler, $projet->getId(), 'delete');
        $this->assertResponseRedirects('/admin/projects');

        // PRG + flash mentionnant le nombre de tâches supprimées.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Taches '.$this->runId.' a été supprimé, ainsi que ses 3 tâches.');

        // Projet et ses tâches disparus…
        $projetId = $projet->getId();
        $tacheIds = [$tache1->getId(), $tache2->getId(), $tache3->getId()];
        $this->assertSame(null, $this->entityManager()->find(Projet::class, $projetId));
        $this->assertSame(0, $this->countTachesByIds($tacheIds));

        // …ainsi que colonnes, sprint, membres…
        $this->assertSame(0, $this->countByProjetId(Colonne::class, $projetId));
        $this->assertSame(0, $this->countByProjetId(Sprint::class, $projetId));
        $this->assertSame(0, (int) $this->entityManager()
            ->createQuery('SELECT COUNT(m.utilisateur) FROM App\Entity\MembreProjet m WHERE m.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult());

        // …et la sous-arborescence des tâches (CASCADE DB) : commentaires,
        // notifications, pièces jointes, dépendances, étiquettes.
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

        // Plus listé sur la page ni sur le dashboard (liste éventuellement
        // vide : « Aucune donnée. »).
        $this->assertSame(0, $crawler->filter('#admin-project-'.$projetId)->count());
        $this->assertStringNotContainsString('Fixtures Taches '.$this->runId, $this->projectRowsText($crawler));
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('Fixtures Taches '.$this->runId, $this->projectRowsText($crawler));
    }

    /**
     * Suppression d'un projet avec exactement UNE tâche : le corps de la
     * modale et le flash passent au singulier (« sa tâche ? » / « sa
     * tâche. »), et la cascade emporte bien la tâche.
     */
    public function testDeleteProjectWithSingleTaskUsesSingularWording(): void
    {
        $projet = $this->createProjet('Fixtures Une '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache unique '.$this->runId, $this->admin);

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();

        // Corps de la modale au singulier (ni « ses … tâches », ni la
        // variante « sans tâche »).
        $modale = $crawler->filter('#modal-supprimer-'.$projet->getId());
        $this->assertStringContainsString(', ainsi que sa tâche ?', $modale->filter('.modal-body')->text());
        $this->assertStringNotContainsString('ses ', $modale->filter('.modal-body')->text());

        // Soumission du formulaire de la modale : cascade complète.
        $this->submitProjectForm($crawler, $projet->getId(), 'delete');
        $this->assertResponseRedirects('/admin/projects');

        // PRG + flash au singulier.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Fixtures Une '.$this->runId.' a été supprimé, ainsi que sa tâche.');

        // Projet et tâche disparus.
        $this->assertSame(null, $this->entityManager()->find(Projet::class, $projet->getId()));
        $this->assertSame(null, $this->entityManager()->find(Tache::class, $tache->getId()));
    }

    /**
     * POST forgé cross-site : l'application utilise le CSRF stateless
     * « same-origin » (SameOriginCsrfTokenManager, token id « submit ») —
     * la valeur du champ token est un double-submit factice, la protection
     * réelle est l'origine de la demande (Sec-Fetch-Site / Origin /
     * Referer). Le client de test renvoie automatiquement en Referer
     * l'URI de la demande précédente (same-origin : toujours valide) ; on
     * forge donc une vraie requête cross-site (Referer externe) : le
     * formulaire est refusé, aucune action, une erreur de formulaire
     * s'affiche sur la ligne.
     */
    public function testForgedCrossSitePostChangesNothingAndShowsAFormError(): void
    {
        $projetVide = $this->createProjet('Fixtures Forge A '.$this->runId, $this->admin);
        $projetTaches = $this->createProjet('Fixtures Forge B '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projetTaches, 'A faire', 1);
        $this->createTache($colonne, 'Tache forge '.$this->runId, $this->admin);

        $idSupprime = $projetTaches->getId();

        // Valeurs du formulaire « supprimer » de la ligne B rendues par la
        // page (token « submit »), resoumises avec un Referer cross-site :
        // l'origine ne correspond pas à l'application, la validation
        // CSRF échoue, le formulaire est invalide, rien n'est exécuté,
        // l'erreur s'affiche sur la ligne B.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#admin-project-'.$idSupprime.'-delete')->form()->getPhpValues();

        $this->client->request('POST', '/admin/projects', $valeurs, [], ['HTTP_REFERER' => 'https://site-malveillante.example/attaque']);
        $this->assertResponseIsSuccessful();
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('#admin-project-'.$idSupprime.' .admin-project-action-error')->count());

        // Aucun effet : B n'est pas supprimé (ni sa tâche), A non plus.
        $this->admin = $this->refind($this->admin);
        $this->assertNotNull($this->entityManager()->find(Projet::class, $idSupprime));
        $this->assertNotNull($this->entityManager()->find(Projet::class, $projetVide->getId()));
        $this->assertNotNull($this->entityManager()->find(Tache::class, $this->tacheIdByTitle('Tache forge '.$this->runId)));
    }

    /**
     * L'action exécutée est déduite de l'identité du formulaire soumis,
     * jamais de la valeur d'un champ « action » : un POST falsifié (champ
     * « action » forgé à « supprimer » + une « confirmation », sous le nom
     * du formulaire d'archivage de la ligne, avec le token CSRF valide du
     * formulaire rendu) ne déclenche que l'archivage — pas la suppression.
     */
    public function testForgedActionFieldCannotTriggerTheDeleteAction(): void
    {
        $projet = $this->createProjet('Fixtures Forge C '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache forge C '.$this->runId, $this->admin);

        $id = $projet->getId();

        // POST falsifié : les valeurs du formulaire d'archivage rendu
        // (token CSRF « submit » valide) + un champ « action » forgé et une
        // « confirmation » sous le même nom de formulaire — ce que ferait
        // un attaquant reprenant le formulaire d'une page rendue.
        $crawler = $this->client->request('GET', '/admin/projects');
        $valeurs = $crawler->filter('#admin-project-'.$id.'-toggle')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_toggle']['action'] = 'supprimer';
        $valeurs['projet_'.$id.'_toggle']['confirmation'] = '1';

        $this->client->request('POST', '/admin/projects', $valeurs);
        $this->assertResponseRedirects('/admin/projects');

        // L'exécuté reste l'archivage (identité du formulaire soumis) :
        // PRG + projet archivé…
        $projet = $this->refind($projet);
        $this->assertSame(true, $projet->isArchive());

        // …et le projet n'est PAS supprimé : toujours en base, sa tâche
        // aussi.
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
     * 403 non-admin sur un POST destructif (la page est en 403, donc le
     * formulaire n'est pas rendu : le POST est forgé à la main, sous le
     * nom du formulaire « supprimer » d'une ligne, avec la valeur du token
     * « submit » stateless — la valeur n'est pas la borne de sécurité,
     * c'est le contrôle d'origine ; l'access control court-circuite avant
     * le controller). Rien n'est exécuté.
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

        // Aucun effet : le projet et sa tâche sont toujours en base.
        $this->assertNotNull($this->entityManager()->find(Projet::class, $id));
        $this->assertNotNull($this->entityManager()->find(Tache::class, $tache->getId()));
    }

    /**
     * POST périmé : les valeurs du formulaire toggle d'une ligne sont
     * capturées sur une page rendue, le projet disparaît (suppression DQL,
     * même mécanique que l'action), puis les valeurs capturées sont
     * resoumises. La ligne n'existe plus dans la liste de source unique
     * (buildProjets) : aucun formulaire de la page rendue ne correspond au
     * POST — il est ignoré silencieusement (pas d'action, pas de
     * redirection, pas de flash, pas d'erreur de formulaire, rien n'est
     * modifié).
     */
    public function testStalePostOnVanishedRowIsSilentlyIgnored(): void
    {
        $projet = $this->createProjet('Fixtures Stale '.$this->runId, $this->admin);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache stale '.$this->runId, $this->admin);
        $id = $projet->getId();

        // Valeurs du formulaire « toggle » de la ligne telles que rendues.
        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#admin-project-'.$id.'-toggle')->form()->getPhpValues();

        // Le projet disparaît entre le rendu et la soumission (DQL, dans
        // l'ordre FK imposé par le schéma — tâches d'abord, puis projet).
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Tache t WHERE t.colonne IN (SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projetId)')
            ->setParameter('projetId', $id)
            ->execute();
        $em->createQuery('DELETE FROM App\Entity\Projet p WHERE p.id = :projetId')
            ->setParameter('projetId', $id)
            ->execute();
        $em->clear();

        // Resoumission des valeurs capturées : 200 (pas de redirection
        // PRG — aucune action exécutée), page rendue, pas de flash, pas
        // d'erreur sur la ligne (la ligne n'existe plus), plus de projet.
        $this->client->request('POST', '/admin/projects', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $crawler = $this->client->getCrawler();
        $this->assertSame(0, $crawler->filter('.flash-message')->count());
        $this->assertSame(0, $crawler->filter('#admin-project-'.$id.' .admin-project-action-error')->count());
        $this->assertSame(0, $crawler->filter('#admin-project-'.$id)->count());

        // Rien n'a été modifié par le POST : le projet (déjà supprimé par
        // le DQL) n'est pas réapparu, la tâche non plus.
        $this->assertSame(null, $this->entityManager()->find(Projet::class, $id));
        $this->assertSame(null, $this->entityManager()->find(Tache::class, $tache->getId()));
    }

    public function testEmptyBaseShowsNoDataMessage(): void
    {
        // Base sans aucun projet (les fixtures des autres tests sont
        // nettoyées par leur propre tearDown) : l'admin connecté obtient
        // la page réelle (pas de redirection — le provider rechargé par le
        // firewall paresseux trouve le compte créé en setUp), sans table,
        // avec le message « Aucune donnée. ».
        $this->assertSame(0, (int) $this->entityManager()
            ->createQuery('SELECT COUNT(p.id) FROM App\Entity\Projet p')
            ->getSingleScalarResult());

        $crawler = $this->client->request('GET', '/admin/projects');
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('tr.admin-project-row')->count());
        $this->assertSame(1, $crawler->filter('.admin-empty')->count());
        $this->assertSame('Aucune donnée.', $crawler->filter('.admin-empty')->text());
    }

    // --- Helpers ----------------------------------------------------------

    /**
     * Le texte de toutes les lignes « Tous les projets » de la page
     * (vide si la liste est vide — message « Aucune donnée. »).
     */
    private function projectRowsText(Crawler $crawler): string
    {
        $textes = $crawler->filter('tr.admin-project-row')->each(static fn (Crawler $ligne): string => $ligne->text());

        return implode("\n", $textes);
    }

    /**
     * Soumet l'un des 2 formulaires d'une ligne du tableau.
     */
    private function submitProjectForm(Crawler $crawler, int $projectId, string $formType): void
    {
        $suffixe = ['toggle' => 'toggle', 'delete' => 'delete'][$formType];
        $form = $crawler->filter('#admin-project-'.$projectId.'-'.$suffixe)->form();

        $this->client->submit($form);
    }

    /**
     * L'index (0-based) de la ligne du projet portant l'id donné.
     */
    private function rowPosition(Crawler $crawler, int $projectId): int
    {
        $lignes = $crawler->filter('tr.admin-project-row');
        for ($i = 0; $i < $lignes->count(); ++$i) {
            if ('admin-project-'.$projectId === (string) $lignes->eq($i)->attr('id')) {
                return $i;
            }
        }

        $this->fail(sprintf('Aucune ligne du tableau ne porte l\'id « admin-project-%d ».', $projectId));
    }

    /**
     * Nombre de lignes de l'entité donnée rattachées au projet par id.
     */
    private function countByProjetId(string $entite, int $projetId): int
    {
        return (int) $this->entityManager()
            ->createQuery(sprintf('SELECT COUNT(e.id) FROM %1$s e WHERE e.projet = :projetId', $entite))
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult();
    }

    /**
     * Nombre de tâches parmi les ids donnés (0 si toutes supprimées).
     *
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

    /**
     * L'identifiant de la tâche portant le titre donné (fixtures du test).
     */
    private function tacheIdByTitle(string $titre): int
    {
        return (int) $this->entityManager()
            ->createQuery('SELECT t.id FROM App\Entity\Tache t WHERE t.titre = :titre')
            ->setParameter('titre', $titre)
            ->getSingleScalarResult();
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

    /**
     * Déconnecte via le formulaire du header (token CSRF « logout »).
     */
    private function logout(): void
    {
        $crawler = $this->client->request('GET', '/home');
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Se déconnecter')->form());
        $this->assertResponseRedirects();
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

    // --- Fixtures ORM -----------------------------------------------------

    /**
     * Utilisateur de test (email unique par run), enregistré dans les ids à
     * nettoyer. Le mot de passe commun suffit : seuls certains comptes sont
     * connectés via /connexion, les autres ne servent que de données.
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

    // --- Fixtures SQL brut (tables sans entité ORM) -----------------------

    /**
     * Commentaire (sur tâche ou sur projet), en CASCADE DB vers les deux.
     */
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

    /**
     * Étiquette du projet + rattachement à la tâche (toutes deux en
     * CASCADE DB).
     */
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
}
