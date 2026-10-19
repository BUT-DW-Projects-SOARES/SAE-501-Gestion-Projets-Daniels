<?php

namespace App\Tests\Functional;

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
 * Admin — gestion des comptes (/admin/users) : listing trié, 3 actions POST
 * par compte (bloquer/débloquer, supprimer = anonymisation RGPD,
 * réinitialiser = envoi de l'e-mail), gardes (action sur soi, dernier
 * admin, compte bloqué), 403 non-admin, base vide.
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
final class AdminUsersTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'test-admin-users';
    private const NEW_PASSWORD = 'nouveau-mot-de-passe-1';

    private KernelBrowser $client;

    private Utilisateur $admin;

    /**
     * Identifiant de run : identifiants uniques par exécution.
     */
    private string $runId;

    /**
     * Ids des fixtures créées par ce test, nettoyés en tearDown
     * (ordre FK : taches, colonnes, sprints, projets, utilisateurs).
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
     * tearDown AVANT les suppressions DQL — les FK vers « utilisateur »
     * sont restrictives : une ligne référente résiduelle bloquerait le
     * nettoyage du compte.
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
        // Sans ça, le client relancerait le kernel avant chaque demande à
        // partir de la seconde : le conteneur (et l'EntityManager) seraient
        // reconstruits, les fixtures créées ici deviendraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Users'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->login($this->admin->getEmail(), self::PASSWORD);
        // Les deux demandes de connexion ont vidé l'EntityManager :
        // on recharge l'admin avant de le réutiliser dans les fixtures.
        $this->admin = $this->refind($this->admin);
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();

        // Lignes brutes (tables sans entité ORM) d'abord : elles référencent
        // les utilisateurs, supprimés en dernier (FK restrictives).
        foreach ($this->fixtureRawRows['notification'] as $id) {
            $em->getConnection()->executeStatement('DELETE FROM notification WHERE id = ?', [$id]);
        }
        foreach ($this->fixtureRawRows['preference_notification'] as $id) {
            $em->getConnection()->executeStatement('DELETE FROM preference_notification WHERE id = ?', [$id]);
        }

        // Ordre FK : taches → colonnes → sprints → projets (membre_projet
        // en cascade) → utilisateurs. Les comptes anonymisés conservent leur
        // ligne : les FK vers la ligne cible restent valides.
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
        // 3 comptes à dates d'inscription futures et distinctes : ils sont
        // forcément les 3 plus récents, dans l'ordre A, B, C.
        $userA = $this->createUser('Ordre', 'A'.$this->runId, [Utilisateur::ROLE_MEMBRE], new \DateTimeImmutable('+3 days'));
        $userB = $this->createUser('Ordre', 'B'.$this->runId, [Utilisateur::ROLE_CHEF_PROJET], new \DateTimeImmutable('+2 days'));
        $userC = $this->createUser('Ordre', 'C'.$this->runId, [Utilisateur::ROLE_MEMBRE], new \DateTimeImmutable('+1 day'));

        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('.admin-empty')->count());

        // Chaque compte est listé avec nom, e-mail, rôles en badges, date
        // et statut, et porte ses 3 formulaires d'action.
        foreach ([$userA, $userB, $userC] as $user) {
            $ligne = $this->userRow($crawler, $user->getEmail());
            $this->assertSame(1, $ligne->count());
            $this->assertStringContainsString($user->getPrenom().' '.$user->getNom(), $ligne->filter('.admin-user-name')->text());
            $this->assertSame($user->getEmail(), $ligne->filter('.admin-user-email')->text());
            $this->assertSame($user->getDateInscription()->format('d/m/Y'), $ligne->filter('.admin-user-date')->text());
            $this->assertStringContainsString('—', $ligne->filter('.admin-user-status')->text());
            $this->assertSame(0, $ligne->filter('.admin-user-bloque')->count());
            $this->assertSame(1, $ligne->filter('form.admin-user-toggle-form')->count());
            $this->assertSame(1, $ligne->filter('form.admin-user-delete-form')->count());
            $this->assertSame(1, $ligne->filter('form.admin-user-reset-form')->count());
            // Le bouton « Supprimer » ouvre la modale de confirmation
            // (pas de case en ligne) ; le formulaire de suppression vit
            // dans la modale.
            $this->assertSame(1, $ligne->filter('.admin-user-delete-btn[data-bs-toggle="modal"]')->count());
            $this->assertSame(1, $ligne->filter('.admin-user-delete-modal')->count());
        }

        // Badges de rôles : membre / chef de projet.
        $this->assertSame(1, $this->userRow($crawler, $userA->getEmail())->filter('.admin-user-role-membre')->count());
        $this->assertSame(1, $this->userRow($crawler, $userB->getEmail())->filter('.admin-user-role-chef-projet')->count());
        $this->assertSame(0, $this->userRow($crawler, $userB->getEmail())->filter('.admin-user-role-membre')->count());

        // Tri date_inscription DESC, id DESC : A (+3 j) précède B (+2 j)
        // qui précède C (+1 j).
        $positionA = $this->rowPosition($crawler, $userA->getEmail());
        $positionB = $this->rowPosition($crawler, $userB->getEmail());
        $positionC = $this->rowPosition($crawler, $userC->getEmail());
        $this->assertLessThan($positionB, $positionA);
        $this->assertLessThan($positionC, $positionB);
    }

    public function testBlockPreventsNewLoginAndUnblockRestoresIt(): void
    {
        $user = $this->createUser('Bloc', 'Users'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        // Blocage : le compte actif porte un formulaire « Bloquer ».
        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertResponseIsSuccessful();
        $this->submitUserForm($crawler, $user->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/users');

        // La ligne affiche le badge « Bloqué » et le bouton « Débloquer » ;
        // le compte est bloqué en base.
        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertResponseIsSuccessful();
        $ligne = $this->userRow($crawler, $user->getEmail());
        $this->assertStringContainsString('Bloqué', $ligne->filter('.admin-user-status')->text());
        $this->assertSame(1, $ligne->filter('button.admin-user-unblock-btn')->count());
        $this->admin = $this->refind($this->admin);
        $this->assertSame(true, $this->refind($user)->isBloque());

        // Nouveau login du compte bloqué : refus avec le message dédié.
        $this->logout();
        $this->login($user->getEmail(), self::PASSWORD, refuse: true);

        // Déblocage : le compte se reconnecte.
        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
        $user = $this->refind($user);
        $crawler = $this->client->request('GET', '/admin/users');
        $this->submitUserForm($crawler, $user->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/users');

        $this->logout();
        $this->login($user->getEmail(), self::PASSWORD);

        // L'admin est reconnecté (la suite de tests a besoin de sa session).
        $this->logout();
        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
    }

    public function testSupprimerAnonymisesTheAccountWithoutBreakingForeignKeys(): void
    {
        $user = $this->createUser('Anon', 'Users'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $emailAvant = $user->getEmail();

        // Le compte a créé un projet et est responsable d'une tâche : les
        // FK createur RESTRICT vers `utilisateur` doivent rester intactes.
        $projet = $this->createProjet('Fixtures Anonymisation '.$this->runId, $user);
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $this->admin = $this->refind($this->admin);
        $this->createTache($colonne, 'Tache anonymisation '.$this->runId, $this->admin, $user);

        // La confirmation de la suppression est la modale (pas de case en
        // ligne) : titre « Supprimer ? », nom du compte, boutons « Non » /
        // « Supprimer le compte ».
        $crawler = $this->client->request('GET', '/admin/users');
        $modale = $crawler->filter('#modal-supprimer-'.$user->getId());
        $this->assertSame(1, $modale->count());
        $this->assertSelectorTextContains('.modal-title', 'Supprimer ?');
        $this->assertStringContainsString('Anon Users', $modale->filter('.modal-body')->text());
        $this->assertSame(1, $modale->filter('.admin-user-delete-cancel')->count());
        $this->assertSame(1, $modale->filter('.admin-user-delete-confirm')->count());

        // Soumission du formulaire de la modale : anonymisation RGPD.
        $crawler = $this->client->request('GET', '/admin/users');
        $this->submitUserForm($crawler, $user->getId(), 'delete');
        $this->assertResponseRedirects('/admin/users');

        // Ligne conservée (FK createur RESTRICT) mais anonymisée : e-mail
        // unique non réutilisable, nom générique, rôles vidés, compte
        // bloqué.
        $user = $this->refind($user);
        $this->assertMatchesRegularExpression(
            '/^supprime-\d+-[0-9a-f]{8}@sae501\.local$/',
            $user->getEmail(),
        );
        $this->assertSame('Utilisateur', $user->getPrenom());
        $this->assertSame('Supprimé', $user->getNom());
        // 'ROLE_USER' est le rôle par défaut Symfony poussé en littéral par
        // getRoles() (l'entité n'a pas de constante associée).
        $this->assertSame(['ROLE_USER'], $user->getRoles());
        $this->assertSame(true, $user->isBloque());

        // Le double verrou n'est pas réversible : le déblocage du compte
        // anonymisé est refusé par la garde du service. Le bouton n'étant
        // plus affiché sur la ligne anonymisée, on forge le POST du
        // formulaire de blocage (token CSRF « submit » lu sur le formulaire
        // rendu de la ligne de l'admin) : aucune action, pas de PRG, le
        // compte reste bloqué.
        $crawler = $this->client->request('GET', '/admin/users');
        $valeurs = $crawler->filter('#admin-user-'.$this->admin->getId().'-toggle')->form()->getPhpValues();
        $token = $valeurs['utilisateur_'.$this->admin->getId().'_toggle']['_csrf_token'];
        $this->client->request('POST', '/admin/users', [
            'utilisateur_'.$user->getId().'_toggle' => ['_csrf_token' => $token],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(true, $this->refind($user)->isBloque());

        // Aucune erreur de FK : le projet et la tâche existent toujours,
        // liés au compte anonymisé.
        $projet = $this->refind($projet);
        $this->assertSame($user->getId(), $projet->getCreateur()->getId());
        $tache = $this->entityManager()->find('App\Entity\Tache', $this->findTacheIdByTitle('Tache anonymisation '.$this->runId));
        $this->assertNotNull($tache);
        $this->assertSame($user->getId(), $tache->getResponsable()->getId());

        // Le compte est toujours listé (traçabilité), identifiable au nom
        // générique et à l'e-mail de suppression, et plus connectable
        // (ancien e-mail inconnu ; e-mail anonymisé + ancien mdp refusés).
        $crawler = $this->client->request('GET', '/admin/users');
        $ligne = $this->userRow($crawler, $user->getEmail());
        $this->assertSame(1, $ligne->count());
        $this->assertStringContainsString('Utilisateur Supprimé', $ligne->filter('.admin-user-name')->text());
        $this->assertStringContainsString('Bloqué', $ligne->filter('.admin-user-status')->text());

        // Ligne anonymisée : plus aucune action (ni formulaire, ni bouton,
        // ni modale) — rien n'est possible dessus.
        $this->assertSame(0, $ligne->filter('form.admin-user-toggle-form, form.admin-user-delete-form, form.admin-user-reset-form, .admin-user-delete-btn, .admin-user-delete-modal')->count());

        $this->logout();
        $this->login($emailAvant, self::PASSWORD, refuse: true);
        $this->login($user->getEmail(), self::PASSWORD, refuse: true);

        // L'admin est reconnecté pour la suite.
        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
    }

    public function testPhysicalDeletionOfAReferencedUserIsRefusedByRestrictiveForeignKey(): void
    {
        // La suppression physique d'un compte référencé est refusée par les
        // 4 FK restrictives (aucune clause ON DELETE, migration
        // Version20261019120000) : une ligne référente par FK, chacune en
        // isolation — le refus vient bien de la FK testée, et la ligne
        // compte subsiste (un compte référencé n'est jamais supprimé
        // physiquement : la « suppression » est une anonymisation RGPD).
        // 1) tache.id_responsable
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

        // 3) notification.id_utilisateur (table sans entité — SQL brut)
        $user = $this->createUser('RefFk', 'Notif'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->insertNotification($user->getId());
        $this->assertSuppressionRefusee($user, 'notification.id_utilisateur');

        // 4) preference_notification.id_utilisateur (table sans entité — SQL brut)
        $user = $this->createUser('RefFk', 'Pref'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->insertPreferenceNotification($user->getId());
        $this->assertSuppressionRefusee($user, 'preference_notification.id_utilisateur');
    }

    /**
     * La suppression physique du compte (DELETE DQL) est refusée par la FK
     * restrictive nommée — et la ligne compte subsiste (compte en SQL brut :
     * l'entité est encore gérée par l'EntityManager, un find() ne prouverait
     * pas l'existence en base).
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
     * L'action exécutée est déduite de l'identité du formulaire soumis,
     * jamais de la valeur d'un champ « action » : un POST falsifié (champ
     * « action » forgé à « supprimer » + une « confirmation », sous le nom
     * du formulaire de blocage, avec le token CSRF valide du formulaire
     * rendu) ne déclenche que le blocage — pas l'anonymisation.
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

        // POST falsifié : les valeurs du formulaire de blocage rendu
        // (token CSRF « submit » valide) + un champ « action » forgé et
        // une « confirmation » sous le même nom de formulaire — ce que
        // ferait un attaquant reprenant le formulaire d'une page rendue.
        $crawler = $this->client->request('GET', '/admin/users');
        $valeurs = $crawler->filter('#admin-user-'.$id.'-toggle')->form()->getPhpValues();
        $valeurs['utilisateur_'.$id.'_toggle']['action'] = 'supprimer';
        $valeurs['utilisateur_'.$id.'_toggle']['confirmation'] = '1';

        $this->client->request('POST', '/admin/users', $valeurs);
        $this->assertResponseRedirects('/admin/users');

        // L'exécuté reste le blocage (identité du formulaire soumis) :
        // PRG + compte bloqué…
        $user = $this->refind($user);
        $this->assertSame(true, $user->isBloque());

        // …et le compte n'est PAS anonymisé : e-mail, prénoms, rôles
        // inchangés, pas de token, aucun e-mail.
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

        // L'e-mail de réinitialisation est parti : l'assert se fait avant la
        // moindre nouvelle demande HTTP — avant chaque requête, le kernel
        // relance ses services tagués kernel.reset, et le listener
        // MailerAssertions y perd ses e-mails enregistrés.
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailAddressContains($mail, 'to', $emailAttendu);
        self::assertEmailSubjectContains($mail, 'Réinitialisation de votre mot de passe — SAE501');
        // Expéditeur : la boîte Plesk de l'application (paramètre
        // « app.mail_from », services.yaml).
        self::assertEmailHeaderSame($mail, 'From', 'sae501-gestion@soares.etu.mmi-unistra.fr');
        // Le lien doit être absolu (spec) : le regex exige donc un schéma
        // http(s):// — le groupe « lien » capture l'URL complète, le groupe
        // « token » le token (64 hex).
        $this->assertTrue(
            preg_match('~(?P<lien>https?://\S+reset-mot-de-passe/(?P<token>[a-f0-9]{64}))~', (string) $mail->getTextBody(), $matches) > 0,
            'L\'e-mail de réinitialisation ne contient pas un lien absolu.',
        );

        // PRG + flash (la demande qui suit a vidé le listener : c'est
        // trop tard pour compter les e-mails d'ici).
        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertSelectorTextContains('.flash-message', 'L\'e-mail de réinitialisation a été envoyé à '.$emailAttendu);

        // Token de 32 octets (64 hex) posé en base, expiration ≈ +1 h.
        $user = $this->refind($user);
        $this->assertSame($matches['token'], $user->getTokenReinitialisation());
        $expiration = $user->getDateReinitialisationExpiration();
        $this->assertNotNull($expiration);
        // DateInterval::format('%s') ne rend que la composante secondes
        // (0-59), pas la durée totale : la différence en secondes se
        // calcule sur les timestamps.
        $ecart = $expiration->getTimestamp() - (new \DateTimeImmutable())->getTimestamp();
        $this->assertGreaterThan(3540, $ecart, 'Le token expire trop tôt.');
        $this->assertLessThan(3660, $ecart, 'Le token expire trop tard.');

        // Via le lien, l'utilisateur pose son nouveau mot de passe.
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

        // Token vidé en base (usage unique) : l'ancien mdp est refusé, le
        // nouveau est accepté, et le lien d'origine est mort.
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
        // Précondition du scénario « action sur soi » : un autre admin
        // existe en base (sinon la garde « dernier admin » précède la
        // garde « action sur soi » — testée dans l'autre test).
        if (1 === $this->entityManager()->getRepository(Utilisateur::class)->countByRoles()[Utilisateur::ROLE_ADMIN]) {
            $this->createUser('Autre', 'Admin'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        }

        $this->admin = $this->refind($this->admin);

        // Bloquer, supprimer et réinitialiser son propre compte : refus
        // (erreur de formulaire), aucun effet de bord, aucun e-mail.
        foreach (['toggle', 'delete', 'reset'] as $action) {
            $crawler = $this->client->request('GET', '/admin/users');
            $this->assertResponseIsSuccessful();
            $this->submitUserForm($crawler, $this->admin->getId(), $action);

            // Pas de PRG : la page se re-rend avec l'erreur de formulaire.
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('.admin-user-action-error', 'Vous ne pouvez pas agir sur votre propre compte.');
        }

        // Aucune action n'a eu lieu : compte intact.
        $this->admin = $this->refind($this->admin);
        $this->assertSame(false, $this->admin->isBloque());
        $this->assertContains(Utilisateur::ROLE_ADMIN, $this->admin->getRoles());
        self::assertEmailCount(0);
        $this->assertNull($this->admin->getTokenReinitialisation());
    }

    public function testLastAdminCannotBeBlockedOrDeleted(): void
    {
        // Précondition : l'admin du test est le SEUL ROLE_ADMIN en base
        // (les fixtures des autres classes et les comptes de démo sont
        // nettoyés ; la base app_test est dédiée aux tests).
        $this->deleteDomainRows();
        $this->deleteOtherAdmins();

        $this->admin = $this->refind($this->admin);
        $this->assertSame(1, $this->entityManager()->getRepository(Utilisateur::class)->countByRoles()[Utilisateur::ROLE_ADMIN]);

        // Bloquer puis supprimer le dernier admin : refus, sans effet de
        // bord (la garde « dernier admin » précède la garde « action sur
        // soi » : le compte visé est aussi celui de l'admin connecté).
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

        // Bloquer le compte d'abord…
        $crawler = $this->client->request('GET', '/admin/users');
        $this->submitUserForm($crawler, $user->getId(), 'toggle');
        $this->assertResponseRedirects('/admin/users');

        // …puis demander la réinitialisation : refus, aucun e-mail, aucun
        // token posé.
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
        // Le branchement « liste vide » est vérifié en rendant directement
        // le template du controller, sans demande HTTP : si tous les
        // comptes sont supprimés de la base, le firewall paresseux ne peut
        // plus recharger l'admin connecté depuis le provider (la session
        // ne conserve que l'identifiant), et la requête renvoie une 302
        // vers /connexion avant le rendu de la page.
        // Le controller transmet simplement la liste du repository (ici
        // vide) : le branchement rendu est celui qu'afficherait la page
        // sur une base sans aucun compte. Le layout lit app.request
        // (attribut _route) et app.flashes (session) : on pousse donc une
        // vraie HttpFoundation\Request (celle du client est un
        // BrowserKit\Request, de type différent) avec une session démarrée
        // (pas de service 'session' dans le conteneur de test : l'extension
        // Twig retombe sur la session de la requête ; app.user est null,
        // ce qui rend le branchement « connecté » du header, sans effet
        // sur le branchement « liste vide » de la page).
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

        // Pas d'assertSelector* ici : ces assertions du trait
        // DomCrawlerAssertions portent sur le crawler du navigateur statique
        // (dernière demande HTTP du client), pas sur le Crawler rendu à la
        // main ci-dessus.
        $crawler = new Crawler($html);
        $this->assertSame(0, $crawler->filter('tr.admin-user-row')->count());
        $this->assertSame(1, $crawler->filter('.admin-empty')->count());
        $this->assertSame('Aucune donnée.', $crawler->filter('.admin-empty')->text());
    }

    // --- Helpers ----------------------------------------------------------

    /**
     * Soumet l'un des 3 formulaires d'une ligne du tableau.
     */
    private function submitUserForm(Crawler $crawler, int $userId, string $formType, array $values = []): void
    {
        $suffixe = ['toggle' => 'toggle', 'delete' => 'delete', 'reset' => 'reset'][$formType];
        $form = $crawler->filter('#admin-user-'.$userId.'-'.$suffixe)->form();

        $this->client->submit($form, $values);
    }

    /**
     * La ligne du tableau portant l'e-mail (assert s'il n'y en a pas un).
     */
    private function userRow(Crawler $crawler, string $email): Crawler
    {
        $lignes = $crawler->filter('tr.admin-user-row');
        for ($i = 0; $i < $lignes->count(); ++$i) {
            if (str_contains($lignes->eq($i)->filter('.admin-user-email')->text(), $email)) {
                return $lignes->eq($i);
            }
        }

        $this->fail(sprintf('Aucune ligne du tableau ne porte l\'e-mail « %s ».', $email));
    }

    /**
     * L'index (0-based) de la ligne portant l'e-mail.
     */
    private function rowPosition(Crawler $crawler, string $email): int
    {
        $lignes = $crawler->filter('tr.admin-user-row');
        for ($i = 0; $i < $lignes->count(); ++$i) {
            if (str_contains($lignes->eq($i)->filter('.admin-user-email')->text(), $email)) {
                return $i;
            }
        }

        $this->fail(sprintf('Aucune ligne du tableau ne porte l\'e-mail « %s ».', $email));
    }

    /**
     * Connecte l'utilisateur donné avec le formulaire de /connexion.
     *
     * @param bool $refuse si true, le login doit être refusé (repli sur
     *                     /connexion avec le message d'erreur)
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
     * Vide les 5 tables domaine de la base de test (la base app_test est
     * dédiée aux tests) — évite les FK createur RESTRICT quand un test
     * doit supprimer des comptes qui ont créé des données.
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

    /**
     * Supprime tous les comptes ROLE_ADMIN sauf l'admin du test (préparation
     * du scénario « dernier admin »).
     */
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

    private function createMembreProjet(Utilisateur $utilisateur, Projet $projet): MembreProjet
    {
        $em = $this->entityManager();

        $membre = new MembreProjet();
        $membre->setUtilisateur($utilisateur);
        $membre->setProjet($projet);
        $membre->setDateAjout(new \DateTimeImmutable());
        $em->persist($membre);
        $em->flush();

        return $membre;
    }

    // --- Fixtures SQL brut (tables sans entité ORM) ------------------------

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

        $this->assertNotNull($ids, sprintf('La tâche « %s » n\'existe plus.', $titre));

        return (int) $ids;
    }
}
