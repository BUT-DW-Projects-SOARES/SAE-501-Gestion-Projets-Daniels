<?php

namespace App\Tests\Functional\Admin;

use App\Entity\Colonne;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * Admin, gestion des comptes (/admin/users) : listing, 3 actions POST par compte, gardes, 403, base vide.
 * Fixtures rechargées par refind() avant chaque demande HTTP (le kernel réinitialise le Registry Doctrine).
 */
final class AdminUsersTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'test-admin-users';
    private const NEW_PASSWORD = 'nouveau-mot-de-passe-1';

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
     * Lignes SQL brut (tables sans entité ORM) : nettoyées avant les comptes, les FK vers "utilisateur"
     * étant restrictives, une ligne résiduelle bloquerait le nettoyage.
     *
     * @var array<string, list<int>>
     */
    private array $fixtureRawRows = [
        'notification' => [],
        'preference_notification' => [],
    ];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        // Sans ça, le kernel relancé à la 2e demande reconstruirait l'EntityManager : les fixtures seraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Users'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();

        // Lignes brutes d'abord : les utilisateurs sont supprimés en dernier (FK restrictives).
        foreach ($this->fixtureRawRows['notification'] as $id) {
            $em->getConnection()->executeStatement('DELETE FROM notification WHERE id = ?', [$id]);
        }
        foreach ($this->fixtureRawRows['preference_notification'] as $id) {
            $em->getConnection()->executeStatement('DELETE FROM preference_notification WHERE id = ?', [$id]);
        }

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

    public function testAllAccountsAreListedSortedNewestFirstWithTheirActions(): void
    {
        // Dates d'inscription futures et distinctes : ces 3 comptes sont les plus récents, dans l'ordre A, B, C.
        $userA = $this->createUser('Ordre', 'A'.$this->runId, [Utilisateur::ROLE_MEMBRE], new \DateTimeImmutable('+3 days'));
        $userB = $this->createUser('Ordre', 'B'.$this->runId, [Utilisateur::ROLE_ADMIN], new \DateTimeImmutable('+2 days'));
        $userC = $this->createUser('Ordre', 'C'.$this->runId, [Utilisateur::ROLE_MEMBRE], new \DateTimeImmutable('+1 day'));

        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('.admin-empty')->count());

        foreach ([$userA, $userB, $userC] as $user) {
            $ligne = $this->userRow($crawler, $user->getEmail());
            $this->assertSame(1, $ligne->count());
            $this->assertStringContainsString($user->getPrenom().' '.$user->getNom(), $ligne->filter('.admin-user-name')->text());
            $this->assertSame($user->getEmail(), $ligne->filter('.admin-user-email')->text());
            $this->assertSame($user->getDateInscription()->format('d/m/Y'), $ligne->filter('.admin-user-date')->text());
            $this->assertSame('Actif', $ligne->filter('.admin-user-status')->text());
            $this->assertSame(0, $ligne->filter('.admin-user-bloque')->count());
            $this->assertSame(1, $ligne->filter('form.admin-user-toggle-form')->count());
            $this->assertSame(1, $ligne->filter('form.admin-user-reset-form')->count());
            // La suppression est confirmée dans une modale (pas de case en ligne).
            $this->assertSame(1, $ligne->filter('.admin-user-delete-btn[data-bs-toggle="modal"]')->count());
            // La modale vit hors du tableau : on la cherche sur toute la page.
            $this->assertSame(1, $crawler->filter('form#admin-user-'.$user->getId().'-delete')->count());
            $this->assertSame(1, $crawler->filter('#modal-supprimer-'.$user->getId())->count());
        }

        $this->assertSame(1, $this->userRow($crawler, $userA->getEmail())->filter('.admin-user-role-membre')->count());
        $this->assertSame(1, $this->userRow($crawler, $userB->getEmail())->filter('.admin-user-role-admin')->count());
        $this->assertSame(0, $this->userRow($crawler, $userB->getEmail())->filter('.admin-user-role-membre')->count());

        // Tri date_inscription DESC, id DESC : A (+3 j) précède B (+2 j) qui précède C (+1 j).
        $positionA = $this->rowPosition($crawler, $userA->getEmail());
        $positionB = $this->rowPosition($crawler, $userB->getEmail());
        $positionC = $this->rowPosition($crawler, $userC->getEmail());
        $this->assertLessThan($positionB, $positionA);
        $this->assertLessThan($positionC, $positionB);
    }

    public function testProjectRolesAreShownUnderTheGlobalBadges(): void
    {
        $chef = $this->createUser('Ligne', 'Roles'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        // Créés hors ordre alphabétique : la ligne doit être triée par nom de projet.
        $projetB = $this->createProjet('Projet B'.$this->runId, $chef);
        $projetA = $this->createProjet('Projet A'.$this->runId, $chef);
        $projetC = $this->createProjet('Projet C'.$this->runId, $chef);
        $this->createMembreProjet($chef, $projetB, 'chef_projet');
        $this->createMembreProjet($chef, $projetA, 'chef_projet');
        $this->createMembreProjet($chef, $projetC);

        $sansProjet = $this->createUser('Ligne', 'Libre'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertResponseIsSuccessful();

        $ligne = $this->userRow($crawler, $chef->getEmail());
        $this->assertSame(1, $ligne->filter('.admin-user-role-membre')->count());
        $this->assertSame(0, $ligne->filter('.admin-user-role-admin')->count());
        $this->assertSame(1, $ligne->filter('.admin-user-project-role--chef')->count());
        $this->assertStringContainsString(
            'Chef de : Projet A'.$this->runId.', Projet B'.$this->runId,
            $ligne->filter('.admin-user-project-role--chef')->text()
        );
        $this->assertSame(1, $ligne->filter('.admin-user-project-role--membre')->count());
        $this->assertStringContainsString(
            'Membre de : Projet C'.$this->runId,
            $ligne->filter('.admin-user-project-role--membre')->text()
        );

        $ligneLibre = $this->userRow($crawler, $sansProjet->getEmail());
        $this->assertSame(0, $ligneLibre->filter('.admin-user-project-role')->count());
    }

    public function testBlockPreventsNewLoginAndUnblockRestoresIt(): void
    {
        $user = $this->createUser('Bloc', 'Users'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertResponseIsSuccessful();
        $this->submitUserForm($crawler, $user->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/users');

        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertResponseIsSuccessful();
        $ligne = $this->userRow($crawler, $user->getEmail());
        $this->assertStringContainsString('Bloqué', $ligne->filter('.admin-user-status')->text());
        $this->assertSame(1, $ligne->filter('button.admin-user-unblock-btn')->count());
        $this->admin = $this->refind($this->admin);
        $this->assertSame(true, $this->refind($user)->isBloque());

        $this->logout();
        $this->login($user->getEmail(), self::PASSWORD, refuse: true);

        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
        $user = $this->refind($user);
        $crawler = $this->client->request('GET', '/admin/users');
        $this->submitUserForm($crawler, $user->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/users');

        $this->logout();
        $this->login($user->getEmail(), self::PASSWORD);

        // L'admin est reconnecté pour la suite.
        $this->logout();
        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
    }

    public function testSupprimerAnonymisesTheAccountWithoutBreakingForeignKeys(): void
    {
        $user = $this->createUser('Anon', 'Users'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $emailAvant = $user->getEmail();

        // Le compte a créé un projet et est responsable d'une tâche (FK RESTRICT vers utilisateur).
        $projet = $this->createProjet('Fixtures Anonymisation '.$this->runId, $user);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $this->admin = $this->refind($this->admin);
        $this->createTache($colonne, 'Tache anonymisation '.$this->runId, $this->admin, $user);

        $crawler = $this->client->request('GET', '/admin/users');
        $modale = $crawler->filter('#modal-supprimer-'.$user->getId());
        $this->assertSame(1, $modale->count());
        $this->assertSelectorTextContains('.modal-title', 'Supprimer le compte');
        $this->assertStringContainsString('Anon Users', $modale->filter('.modal-body')->text());
        // Le X de la modale suffit pour annuler: pas de bouton "Non".
        $this->assertSame(0, $modale->filter('.admin-user-delete-cancel')->count());
        $this->assertSame(1, $modale->filter('.admin-user-delete-confirm')->count());

        $crawler = $this->client->request('GET', '/admin/users');
        $this->submitUserForm($crawler, $user->getId(), 'delete');
        $this->assertResponseRedirects('/admin/users');

        $user = $this->refind($user);
        $this->assertMatchesRegularExpression(
            '/^supprime-\d+-[0-9a-f]{8}@sae501\.local$/',
            $user->getEmail(),
        );
        $this->assertSame('Utilisateur', $user->getPrenom());
        $this->assertSame('Supprimé', $user->getNom());
        // "ROLE_USER" : rôle par défaut poussé en littéral par getRoles() (pas de constante dans l'entité).
        $this->assertSame(['ROLE_USER'], $user->getRoles());
        $this->assertSame(true, $user->isBloque());

        // Double verrou non réversible : le déblocage du compte anonymisé est refusé; le bouton n'étant plus
        // affiché, on forge le POST du formulaire de blocage (token "submit" lu sur la ligne de l'admin).
        $crawler = $this->client->request('GET', '/admin/users');
        $valeurs = $crawler->filter('#admin-user-'.$this->admin->getId().'-toggle')->form()->getPhpValues();
        $token = $valeurs['utilisateur_'.$this->admin->getId().'_toggle']['_csrf_token'];
        $this->client->request('POST', '/admin/users', [
            'utilisateur_'.$user->getId().'_toggle' => ['_csrf_token' => $token],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(true, $this->refind($user)->isBloque());

        $projet = $this->refind($projet);
        $this->assertSame($user->getId(), $projet->getCreateur()->getId());
        $tache = $this->entityManager()->find('App\Entity\Tache', $this->findTacheIdByTitle('Tache anonymisation '.$this->runId));
        $this->assertNotNull($tache);
        $this->assertSame($user->getId(), $tache->getResponsable()->getId());

        // Le compte reste listé (traçabilité) et n'est plus connectable.
        $crawler = $this->client->request('GET', '/admin/users');
        $ligne = $this->userRow($crawler, $user->getEmail());
        $this->assertSame(1, $ligne->count());
        $this->assertStringContainsString('Utilisateur Supprimé', $ligne->filter('.admin-user-name')->text());
        $this->assertStringContainsString('Bloqué', $ligne->filter('.admin-user-status')->text());

        // Ligne anonymisée : plus aucune action (ni formulaire, ni bouton,
        // ni modale). La modale vit hors du tableau : on la cherche par id.
        $this->assertSame(0, $ligne->filter('form.admin-user-toggle-form, form.admin-user-reset-form, .admin-user-delete-btn')->count());
        $this->assertSame(0, $crawler->filter('#modal-supprimer-'.$user->getId())->count());

        $this->logout();
        $this->login($emailAvant, self::PASSWORD, refuse: true);
        $this->login($user->getEmail(), self::PASSWORD, refuse: true);

        // L'admin est reconnecté pour la suite.
        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
    }

    public function testPhysicalDeletionOfAReferencedUserIsRefusedByRestrictiveForeignKey(): void
    {
        // 1) tâche.id_responsable : ligne référente en isolation, le refus
        // vient de la FK testée, la ligne compte subsiste (anonymisation RGPD).
        $user = $this->createUser('RefFk', 'Tache'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createTache(
            $this->createColonne($this->createProjet('Fixtures FK Tache '.$this->runId, $this->admin), 'A faire', 1),
            'Tache ref fk '.$this->runId,
            $this->admin,
            $user,
        );
        $this->assertSuppressionRefusee($user, 'tache.id_responsable');

        // 2) membre_projet.id_utilisateur
        $user = $this->createUser('RefFk', 'Membre'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($user, $this->createProjet('Fixtures FK Membre '.$this->runId, $this->admin));
        $this->assertSuppressionRefusee($user, 'membre_projet.id_utilisateur');

        // 3) notification.id_utilisateur (table sans entité, SQL brut)
        $user = $this->createUser('RefFk', 'Notif'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->insertNotification($user->getId());
        $this->assertSuppressionRefusee($user, 'notification.id_utilisateur');

        // 4) preference_notification.id_utilisateur (table sans entité, SQL brut)
        $user = $this->createUser('RefFk', 'Pref'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->insertPreferenceNotification($user->getId());
        $this->assertSuppressionRefusee($user, 'preference_notification.id_utilisateur');
    }

    /**
     * @param string $fk libellé pour les messages; le compte est vérifié en SQL brut, un find() ne prouverait
     *                   pas l'existence en base.
     */
    private function assertSuppressionRefusee(Utilisateur $user, string $fk): void
    {
        try {
            $this->entityManager()->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.id = :id')
                ->setParameter('id', $user->getId())
                ->execute();
            $this->fail(sprintf('La suppression physique du compte a réussi malgré la FK restrictive %s.', $fk));
        } catch (ForeignKeyConstraintViolationException) {
            // Refus attendu : la ligne référente bloque le DELETE.
        }

        $this->assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM utilisateur WHERE id = ?',
            [$user->getId()],
        ), sprintf('La ligne compte a disparu malgré le refus de la FK %s.', $fk));
    }

    /**
     * L'action est déduite de l'identité du formulaire soumis, jamais du champ "action" : un POST falsifié
     * ne déclenche que le blocage, pas l'anonymisation.
     */
    public function testForgedActionFieldCannotTriggerTheDeleteAction(): void
    {
        $user = $this->createUser('Forge', 'Users'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $id = $user->getId();
        $avant = [
            'email' => $user->getEmail(),
            'prenom' => $user->getPrenom(),
            'nom' => $user->getNom(),
            'roles' => $user->getRoles(),
        ];

        // POST falsifié : valeurs du formulaire de blocage (token "submit" valide) + champ "action" forgé
        // sous le même nom de formulaire.
        $crawler = $this->client->request('GET', '/admin/users');
        $valeurs = $crawler->filter('#admin-user-'.$id.'-toggle')->form()->getPhpValues();
        $valeurs['utilisateur_'.$id.'_toggle']['action'] = 'supprimer';
        $valeurs['utilisateur_'.$id.'_toggle']['confirmation'] = '1';

        $this->client->request('POST', '/admin/users', $valeurs);
        $this->assertResponseRedirects('/admin/users');

        $user = $this->refind($user);
        $this->assertSame(true, $user->isBloque());

        $this->assertSame($avant['email'], $user->getEmail());
        $this->assertSame($avant['prenom'], $user->getPrenom());
        $this->assertSame($avant['nom'], $user->getNom());
        $this->assertSame($avant['roles'], $user->getRoles());
        $this->assertNull($user->getTokenReinitialisation());
        self::assertEmailCount(0);
    }

    public function testAdminResetSendsTheEmailAndTheLinkAllowsSettingANewPassword(): void
    {
        $user = $this->createUser('Reset', 'Users'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $emailAttendu = $user->getEmail();

        $crawler = $this->client->request('GET', '/admin/users');
        $this->submitUserForm($crawler, $user->getId(), 'reset');
        $this->assertResponseRedirects('/admin/users');

        // Assert avant toute nouvelle demande HTTP : le kernel.reset entre les requêtes vide le journal du mailer.
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailAddressContains($mail, 'to', $emailAttendu);
        self::assertEmailSubjectContains($mail, 'Réinitialisation de votre mot de passe (SAE501)');
        // Expéditeur : la boîte de l'application (paramètre "app.mail_from").
        self::assertEmailHeaderSame($mail, 'From', 'sae501-gestion@soares.etu.mmi-unistra.fr');
        $this->assertTrue(
            preg_match('~(?P<lien>https?://\S+reset-mot-de-passe/(?P<token>[a-f0-9]{64}))~', (string) $mail->getTextBody(), $matches) > 0,
            'L\'e-mail de réinitialisation ne contient pas un lien absolu.',
        );

        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertSelectorTextContains('.flash-message', 'L\'e-mail de réinitialisation a été envoyé à '.$emailAttendu);

        $user = $this->refind($user);
        $this->assertSame($matches['token'], $user->getTokenReinitialisation());
        $expiration = $user->getDateReinitialisationExpiration();
        $this->assertNotNull($expiration);
        // DateInterval::format('%s') rend la composante secondes (0-59), pas la durée totale : on compare les timestamps.
        $ecart = $expiration->getTimestamp() - (new \DateTimeImmutable())->getTimestamp();
        $this->assertGreaterThan(3540, $ecart, 'Le token expire trop tôt.');
        $this->assertLessThan(3660, $ecart, 'Le token expire trop tard.');

        $this->logout();
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$matches['token']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $crawler->filter('form input[type="password"]')->count());

        $this->client->submit($crawler->filter('form')->form(), [
            'plainPassword' => ['first' => self::NEW_PASSWORD, 'second' => self::NEW_PASSWORD],
        ]);
        $this->assertResponseRedirects('/connexion');
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSelectorTextContains('.flash-message', 'Votre mot de passe a été réinitialisé');

        $user = $this->refind($user);
        $this->assertNull($user->getTokenReinitialisation());
        $this->assertNull($user->getDateReinitialisationExpiration());

        $this->login($user->getEmail(), self::PASSWORD, refuse: true);
        $this->login($user->getEmail(), self::NEW_PASSWORD);

        $this->logout();
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$matches['token']);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());

        // L'admin est reconnecté pour la suite.
        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
    }

    public function testAdminCannotActOnHisOwnAccount(): void
    {
        // Précondition : un autre admin existe (sinon la garde "dernier admin" précède "action sur soi").
        if (1 === $this->entityManager()->getRepository(Utilisateur::class)->countByRoles()[Utilisateur::ROLE_ADMIN]) {
            $this->createUser('Autre', 'Admin'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        }

        $this->admin = $this->refind($this->admin);

        foreach (['toggle', 'delete', 'reset'] as $action) {
            $crawler = $this->client->request('GET', '/admin/users');
            $this->assertResponseIsSuccessful();
            $this->submitUserForm($crawler, $this->admin->getId(), $action);

            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('.admin-user-action-error', 'Vous ne pouvez pas agir sur votre propre compte.');
        }

        $this->admin = $this->refind($this->admin);
        $this->assertSame(false, $this->admin->isBloque());
        $this->assertContains(Utilisateur::ROLE_ADMIN, $this->admin->getRoles());
        self::assertEmailCount(0);
        $this->assertNull($this->admin->getTokenReinitialisation());
    }

    public function testLastAdminCannotBeBlockedOrDeleted(): void
    {
        // L'admin du test est le seul ROLE_ADMIN en base (app_test dédiée aux tests).
        $this->deleteDomainRows();
        $this->deleteOtherAdmins();

        $this->admin = $this->refind($this->admin);
        $this->assertSame(1, $this->entityManager()->getRepository(Utilisateur::class)->countByRoles()[Utilisateur::ROLE_ADMIN]);

        // La garde "dernier admin" précède "action sur soi": le compte visé est aussi celui de l'admin connecté.
        foreach (['toggle', 'delete'] as $action) {
            $crawler = $this->client->request('GET', '/admin/users');
            $this->assertResponseIsSuccessful();
            $this->submitUserForm($crawler, $this->admin->getId(), $action);

            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('.admin-user-action-error', 'Le dernier administrateur ne peut pas être');
        }

        $this->admin = $this->refind($this->admin);
        $this->assertSame(false, $this->admin->isBloque());
        $this->assertContains(Utilisateur::ROLE_ADMIN, $this->admin->getRoles());
        $this->assertNotSame('Supprimé', $this->admin->getNom());
    }

    public function testResetEmailIsRefusedForABlockedAccount(): void
    {
        $user = $this->createUser('Bloc', 'Reset'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $crawler = $this->client->request('GET', '/admin/users');
        $this->submitUserForm($crawler, $user->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/users');

        $crawler = $this->client->request('GET', '/admin/users');
        $this->submitUserForm($crawler, $user->getId(), 'reset');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-user-action-error', 'Un compte bloqué ne peut pas recevoir');

        self::assertEmailCount(0);
        $user = $this->refind($user);
        $this->assertNull($user->getTokenReinitialisation());
    }

    public function testNonAdminGets403(): void
    {
        $membre = $this->createUser('Membre', 'Users'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $this->client->request('GET', '/admin/users');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testEmptyBaseShowsNoDataMessage(): void
    {
        // Rendu direct du template (pas de demande HTTP) : sans compte en base, le provider ne rechargerait pas
        // l'admin connecté (302); le layout lit app.request/app.flashes, d'où une vraie Request avec session démarrée.
        $session = new Session();
        $session->start();
        $request = Request::create('/admin/users');
        $request->setSession($session);
        $requestStack = self::getContainer()->get('request_stack');
        $requestStack->push($request);

        try {
            $html = self::getContainer()->get('twig')->render('admin/users.html.twig', [
                'utilisateurs' => [],
                'forms' => [],
            ]);
        } finally {
            $requestStack->pop();
        }

        // Pas d'assertSelector* : ces assertions portent sur le crawler du navigateur, pas sur le Crawler rendu à la main.
        $crawler = new Crawler($html);
        $this->assertSame(0, $crawler->filter('tr.admin-user-row')->count());
        $this->assertSame(1, $crawler->filter('.admin-empty')->count());
        $this->assertSame('Aucune donnée.', $crawler->filter('.admin-empty')->text());
    }

    // Helpers

    private function submitUserForm(Crawler $crawler, int $userId, string $formType, array $values = []): void
    {
        $suffixe = ['toggle' => 'toggle', 'delete' => 'delete', 'reset' => 'reset'][$formType];
        $form = $crawler->filter('#admin-user-'.$userId.'-'.$suffixe)->form();

        $this->client->submit($form, $values);
    }

    private function userRow(Crawler $crawler, string $email): Crawler
    {
        $lignes = $crawler->filter('tr.admin-user-row');
        for ($i = 0; $i < $lignes->count(); ++$i) {
            if (str_contains($lignes->eq($i)->filter('.admin-user-email')->text(), $email)) {
                return $lignes->eq($i);
            }
        }

        $this->fail(sprintf('Aucune ligne du tableau ne porte l\'e-mail "%s".', $email));
    }

    private function rowPosition(Crawler $crawler, string $email): int
    {
        $lignes = $crawler->filter('tr.admin-user-row');
        for ($i = 0; $i < $lignes->count(); ++$i) {
            if (str_contains($lignes->eq($i)->filter('.admin-user-email')->text(), $email)) {
                return $i;
            }
        }

        $this->fail(sprintf('Aucune ligne du tableau ne porte l\'e-mail "%s".', $email));
    }

    /**
     * @param bool $refuse si true, le login doit être refusé (repli sur /connexion)
     */
    private function login(string $email, string $password, bool $refuse = false): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSame(1, $crawler->filter('form')->count());

        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => $email,
            'password' => $password,
        ]);

        $this->assertResponseRedirects();
        $location = $this->client->getResponse()->headers->get('Location');

        if ($refuse) {
            $this->assertStringContainsString('connexion', $location);

            $crawler = $this->client->request('GET', '/connexion');
            $this->assertResponseIsSuccessful();
            $this->assertSelectorExists('.login-error');

            return;
        }

        $this->assertStringContainsString('home', $location);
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

    /**
     * Vide les 5 tables domaine, pour que la suppression des comptes ne heurte pas les FK createur RESTRICT.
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

    private function deleteOtherAdmins(): void
    {
        $em = $this->entityManager();
        $adminId = $this->admin->getId();

        foreach ($em->getRepository(Utilisateur::class)->findAll() as $user) {
            if ($user->getId() !== $adminId && in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true)) {
                $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.id = :id')
                    ->setParameter('id', $user->getId())
                    ->execute();
            }
        }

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
        $user->setMotDePasse($hasher->hashPassword($user, self::PASSWORD));
        $user->setPrenom($prenom);
        $user->setNom($nom);
        $user->setRoles($roles);
        $user->setDateInscription($dateInscription ?? new \DateTimeImmutable());
        $em->persist($user);
        $em->flush();
        $this->fixtureIds['utilisateurs'][] = $user->getId();

        return $user;
    }

    private function createProjet(string $nom, Utilisateur $createur): Projet
    {
        $em = $this->entityManager();

        $projet = new Projet();
        $projet->setNom($nom);
        $projet->setCreateur($createur);
        $projet->setDateCreation(new \DateTimeImmutable());
        $em->persist($projet);
        $em->flush();
        $this->fixtureIds['projets'][] = $projet->getId();

        return $projet;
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

    // Fixtures SQL brut (tables sans entité ORM)

    private function insertNotification(int $utilisateurId): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->insert('notification', [
            'id_utilisateur' => $utilisateurId,
            'type' => 'mention',
            'contenu' => 'Notification fixture '.$this->runId,
            'lue' => 0,
            'date_creation' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $this->fixtureRawRows['notification'][] = (int) $connection->lastInsertId();
    }

    private function insertPreferenceNotification(int $utilisateurId): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->insert('preference_notification', [
            'id_utilisateur' => $utilisateurId,
            'type_evenement' => 't_affectee',
            'canal' => 'les_deux',
            'actif' => 1,
        ]);
        $this->fixtureRawRows['preference_notification'][] = (int) $connection->lastInsertId();
    }

    /**
     * L'identifiant de la tâche portant le titre donné (fixtures du test).
     */
    private function findTacheIdByTitle(string $titre): int
    {
        $em = $this->entityManager();

        $ids = $em->createQuery('SELECT t.id FROM App\Entity\Tache t WHERE t.titre = :titre')
            ->setParameter('titre', $titre)
            ->getSingleScalarResult();

        $this->assertNotNull($ids, sprintf('La tâche "%s" n\'existe plus.', $titre));

        return (int) $ids;
    }
}
