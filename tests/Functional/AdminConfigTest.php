<?php

namespace App\Tests\Functional;

use App\Entity\Parametre;
use App\Entity\Utilisateur;
use App\Service\AdminConfigException;
use App\Service\AdminConfigService;
use App\Service\ConfigurableMailerTransport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;

/**
 * Admin — configuration de l'application (/admin/config) : accès
 * admin/non-admin, 3 sections + transport masqué + 4 formulaires,
 * enregistrement par section (e-mails, sécurité, général), e-mail de test
 * vers le compte de l'admin, application des réglages sécurité aux
 * inscriptions/réinitialisations futures, champ forgé ignoré, valeurs
 * refusées (bornes, rôle, e-mail, nom), transport masqué — matrice I/O de
 * spec-admin-config. V2 : connexion SMTP (enregistrée, mot de passe
 * write-only, utilisée à l'envoi, bornes du port) et apparence (couleur,
 * logo, accueil/signature appliqués au thème et à l'e-mail).
 *
 * La base app_test persiste entre exécututions : les fixtures portent des
 * identifiants uniques par run, les assertions sont en delta et le
 * tearDown nettoie ses propres fixtures. Le tearDown supprime aussi les
 * lignes « parametre » touchées : la valeur effective retombe sur son
 * défaut d'env/config (les autres classes de tests comptent dessus).
 *
 * À chaque demande HTTP, le kernel réinitialise les services ResetInterface
 * (dont le Registry Doctrine, qui vide l'EntityManager) avant de la traiter :
 * toute fixture créée avant une demande doit donc être rechargée par
 * refind() avant d'être réutilisée.
 */
final class AdminConfigTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'test-admin-config';

    /**
     * Clés de réglage manipulées par ce test (nettoyées en tearDown).
     */
    private const CLES = [
        AdminConfigService::CLE_MAIL_FROM,
        AdminConfigService::CLE_LONGUEUR_MOT_DE_PASSE,
        AdminConfigService::CLE_ROLE_DEFAUT,
        AdminConfigService::CLE_NOM_PLATEFORME,
        AdminConfigService::CLE_MAIL_HOST,
        AdminConfigService::CLE_MAIL_PORT,
        AdminConfigService::CLE_MAIL_USER,
        AdminConfigService::CLE_MAIL_MOT_DE_PASSE,
        AdminConfigService::CLE_COULEUR,
        AdminConfigService::CLE_LOGO,
        AdminConfigService::CLE_ACCUEIL,
        AdminConfigService::CLE_SIGNATURE,
    ];

    private KernelBrowser $client;

    private Utilisateur $admin;

    /**
     * Identifiant de run : identifiants uniques par exécution.
     */
    private string $runId;

    /**
     * Ids des comptes créés par ce test (cleanup en tearDown).
     *
     * @var list<int>
     */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        // Sans ça, le client relancerait le kernel avant chaque demande à
        // partir de la seconde : le conteneur (et l'EntityManager) seraient
        // reconstruits, les fixtures créées ici deviendraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Config'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->login($this->admin->getEmail(), self::PASSWORD);
        // Les demandes de connexion ont vidé l'EntityManager : on recharge
        // l'admin avant de le réutiliser dans les fixtures.
        $this->admin = $this->refind($this->admin);
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();

        foreach ($this->userIds as $id) {
            $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }

        // Les réglages touchés sont remis à l'état « absent » : les valeurs
        // effectives retombent sur leurs défauts d'env/config (les autres
        // classes de tests comptent sur ces défauts).
        foreach (self::CLES as $cle) {
            $em->createQuery('DELETE FROM App\Entity\Parametre p WHERE p.cle = :cle')
                ->setParameter('cle', $cle)
                ->execute();
        }

        $em->clear();
    }

    public function testNonAdminIsRefused(): void
    {
        $membre = $this->createUser('Membre', 'Config'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $this->client->request('GET', '/admin/config');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminPageShowsThreeSectionsMaskedTransportAndFourForms(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertResponseIsSuccessful();

        // Les 3 sections (cartes).
        $this->assertSame(1, $crawler->filter('.admin-config-mail-section')->count());
        $this->assertSame(1, $crawler->filter('.admin-config-security-section')->count());
        $this->assertSame(1, $crawler->filter('.admin-config-general-section')->count());

        // Les 4 formulaires (le 5e formulaire de la page est la déconnexion
        // du layout).
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-test-form')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-security-form')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-general-form')->count());

        // Transport null://null (défaut de la base de test) : « envoi
        // désactivé », aucun identifiant ne fuite.
        $transport = trim($crawler->filter('.admin-config-transport')->text());
        $this->assertSame('envoi désactivé', $transport);
        $this->assertStringNotContainsString('@', $transport);

        // Valeurs affichées = valeurs effectives (aucune ligne en base :
        // défauts d'env/config).
        $this->assertSame('sae501-gestion@soares.etu.mmi-unistra.fr', $crawler->filter('#admin-config-mail-from')->attr('value'));
        $this->assertSame('8', $crawler->filter('#admin-config-password-min')->attr('value'));
        $this->assertSame('ROLE_MEMBRE', $crawler->filter('#admin-config-default-role option[selected]')->attr('value'));
        $this->assertSame('SAE501', $crawler->filter('#admin-config-platform-name')->attr('value'));
    }

    public function testEffectiveValuesFallBackOnDefaultsWhenAbsent(): void
    {
        // Aucune de ces clés n'est en base (tearDown garantit l'état
        // « absent ») : les défauts d'env/config sont retournés.
        foreach (self::CLES as $cle) {
            $this->assertNull($this->valeurParametre($cle));
        }

        $config = $this->configService();
        $this->assertSame('sae501-gestion@soares.etu.mmi-unistra.fr', $config->effectiveMailFrom());
        $this->assertSame(8, $config->effectivePasswordMinLength());
        $this->assertSame(Utilisateur::ROLE_MEMBRE, $config->effectiveDefaultRegisterRole());
        $this->assertSame('SAE501', $config->effectivePlatformName());

        // v2 : connexion (repli sur l'env MAILER_DSN — null://null en test,
        // donc « envoi désactivé » à l'affichage) et apparence par défaut ;
        // le mot de passe SMTP reste « •••• » quoi qu'il arrive.
        $this->assertFalse($config->connexionSmtpEnregistree());
        $this->assertSame('null://null', $config->effectiveMailerDsn());
        $this->assertSame('#0d6efd', $config->effectiveCouleur());
        $this->assertSame('images/logo.png', $config->effectiveLogo());
        $this->assertSame('Bonjour,', $config->effectiveAccueil());
        $this->assertSame('L\'équipe SAE501', $config->effectiveSignature());
        $this->assertSame('••••', $config->maskedMailPassword());
    }

    public function testDefaultRegisterRoleIsNeverAdminEvenWithAForgedBaseRow(): void
    {
        // Ligne forgée directement en base : le rôle effectif retombe sur
        // ROLE_MEMBRE (le rôle par défaut ne peut jamais être ROLE_ADMIN).
        $em = $this->entityManager();
        $em->persist((new Parametre())->setCle(AdminConfigService::CLE_ROLE_DEFAUT)->setValeur(Utilisateur::ROLE_ADMIN));
        $em->flush();

        $this->assertSame(Utilisateur::ROLE_MEMBRE, $this->configService()->effectiveDefaultRegisterRole());
    }

    public function testSaveMailFromPersistsAndInvalidValueIsRefused(): void
    {
        // Enregistrement valide : PRG + flash + ligne upsertée.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => ['mail_from' => 'nouvel-expediteur@example.com'],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('nouvel-expediteur@example.com', $this->valeurParametre('mail_from'));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertSelectorTextContains('.flash-message', "L'adresse d'expédition des e-mails a été enregistrée.");
        $this->assertSame('nouvel-expediteur@example.com', $crawler->filter('#admin-config-mail-from')->attr('value'));

        // E-mail invalide : erreur de formulaire, rien persisté.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => ['mail_from' => 'pas-une-adresse'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', "n'est pas une adresse e-mail valide");
        $this->assertSame('nouvel-expediteur@example.com', $this->valeurParametre('mail_from'));
    }

    public function testSavingTheSameKeyTwiceUpsertsWithoutDuplicates(): void
    {
        foreach (['premier-expediteur@example.com', 'second-expediteur@example.com'] as $adresse) {
            $crawler = $this->client->request('GET', '/admin/config');
            $this->submitConfigForm($crawler, 'admin-config-mail-form', [
                'config_mail' => ['mail_from' => $adresse],
            ]);
            $this->assertResponseRedirects('/admin/config');
            $this->assertSame($adresse, $this->valeurParametre('mail_from'));
        }

        // Upsert : une seule ligne pour la clé (idempotence, aucun doublon).
        $nombre = (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM parametre WHERE cle = :cle', ['cle' => AdminConfigService::CLE_MAIL_FROM]);
        $this->assertSame(1, $nombre);
    }

    public function testSaveSecurityAppliesToFreshRegistrations(): void
    {
        // Enregistrement de la paire sécurité : les 2 valeurs sont
        // persistées.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-security-form', [
            'config_security' => ['password_min_length' => '10', 'default_register_role' => 'ROLE_CHEF_PROJET'],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('10', $this->valeurParametre('password_min_length'));
        $this->assertSame('ROLE_CHEF_PROJET', $this->valeurParametre('default_register_role'));

        // Inscription fraîche : 9 caractères refusés (« 10 caractères »),
        // aucun compte créé.
        $this->logout();
        $email = sprintf('inscription.%s.%s@example.com', $this->runId, bin2hex(random_bytes(4)));

        $crawler = $this->client->request('GET', '/inscription');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => $email,
            'prenom' => 'Inscription',
            'nom' => 'Config'.$this->runId,
            'plainPassword' => ['first' => 'court-123', 'second' => 'court-123'],
        ]);
        // Refus : 422 (Turbo ne rend pas un 200 de soumission — cf. contrôleur).
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', '10 caractères');
        $this->assertNull($this->entityManager()->getRepository(Utilisateur::class)->findOneByEmail($email));

        // 12 caractères acceptés : le compte reçoit le rôle par défaut
        // (chef de projet), jamais plus. Le compte est créé NON validé :
        // redirection vers la page d'attente (confinement), pas l'app.
        $crawler = $this->client->request('GET', '/inscription');
        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => $email,
            'prenom' => 'Inscription',
            'nom' => 'Config'.$this->runId,
            'plainPassword' => ['first' => 'assez-long-1', 'second' => 'assez-long-1'],
        ]);
        $this->assertResponseRedirects('/attente-validation');

        $user = $this->entityManager()->getRepository(Utilisateur::class)->findOneByEmail($email);
        $this->assertNotNull($user);
        $this->userIds[] = $user->getId();
        $this->assertContains(Utilisateur::ROLE_CHEF_PROJET, $user->getRoles());
        $this->assertNotContains(Utilisateur::ROLE_MEMBRE, $user->getRoles());
        $this->assertNotContains(Utilisateur::ROLE_ADMIN, $user->getRoles());
    }

    public function testPasswordMinLengthAlsoAppliesToTheReset(): void
    {
        // Réglage sécurité : 10 caractères minimum.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-security-form', [
            'config_security' => ['password_min_length' => '10', 'default_register_role' => 'ROLE_MEMBRE'],
        ]);
        $this->assertResponseRedirects('/admin/config');

        $user = $this->createUser('Reset', 'Config'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        // E-mail de réinitialisation → token → nouveau mot de passe trop
        // court : refusé (« 10 caractères »), le token reste consommable.
        $this->logout();
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->client->submit($crawler->selectButton("Recevoir l'e-mail de réinitialisation")->form(), [
            'email' => $user->getEmail(),
        ]);
        $this->assertResponseRedirects('/mot-de-passe-oublie');

        $user = $this->refind($user);
        $token = $user->getTokenReinitialisation();
        $this->assertNotNull($token);

        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form')->form(), [
            'plainPassword' => ['first' => 'court-123', 'second' => 'court-123'],
        ]);
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', '10 caractères');

        // Aucun mot de passe posé : le token n'est pas consommé.
        $this->assertNotNull($this->refind($user)->getTokenReinitialisation());
    }

    public function testSecuritySettingsRejectOutOfRangeMinLengthAndForgedRole(): void
    {
        // Longueur hors bornes : refusée, rien persisté.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-security-form', [
            'config_security' => ['password_min_length' => '3', 'default_register_role' => 'ROLE_MEMBRE'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'comprise entre 4 et 16 caractères');
        $this->assertNull($this->valeurParametre('password_min_length'));

        // Longueur non numérique : refusée.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-security-form', [
            'config_security' => ['password_min_length' => 'dix', 'default_register_role' => 'ROLE_MEMBRE'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'nombre de caractères');

        // Rôle forgé (ROLE_ADMIN) : refusé — et la valeur pourtant valide de
        // la paire (10) n'est pas persistée davantage (validation des deux
        // valeurs avant la moindre écriture). Le POST est forgé à la main
        // (le <select> rendu ne propose que les deux rôles autorisés) : la
        // garde est celle du service côté serveur.
        $crawler = $this->client->request('GET', '/admin/config');
        $valeurs = $crawler->filter('#admin-config-security-form')->form()->getPhpValues();
        $valeurs['config_security']['password_min_length'] = '10';
        $valeurs['config_security']['default_register_role'] = 'ROLE_ADMIN';

        $this->client->request('POST', '/admin/config', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'membre ou chef de projet');
        $this->assertNull($this->valeurParametre('password_min_length'));
        $this->assertNull($this->valeurParametre('default_register_role'));
    }

    public function testSavePlatformNameIsUsedInTitleAndEmailSignature(): void
    {
        $nom = 'Plateforme X '.$this->runId;

        // Nom vide : erreur de formulaire, rien persisté.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-general-form', [
            'config_general' => ['platform_name' => ''],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'Saisissez le nom de la plateforme');
        $this->assertNull($this->valeurParametre('platform_name'));

        // Nom valide : persisté + PRG.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-general-form', [
            'config_general' => ['platform_name' => $nom],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame($nom, $this->valeurParametre('platform_name'));

        // Le <title> des pages porte le nom de la plateforme.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertSelectorTextContains('title', $nom);

        // La signature de l'e-mail de réinitialisation est signée du nom.
        $user = $this->createUser('Signature', 'Config'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->client->submit($crawler->selectButton("Recevoir l'e-mail de réinitialisation")->form(), [
            'email' => $user->getEmail(),
        ]);
        $this->assertResponseRedirects('/mot-de-passe-oublie');

        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        $this->assertStringContainsString('L\'équipe '.$nom, (string) $mail->getTextBody());
    }

    public function testTestEmailIsDeliveredToTheAdminWithTheEffectiveSender(): void
    {
        // Un expéditeur effectif enregistré d'abord : le « From » doit être
        // l'expéditeur effectif (parametre.mail_from), pas l'env.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => ['mail_from' => 'expediteur-test@example.com'],
        ]);
        $this->assertResponseRedirects('/admin/config');

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-test-form');
        $this->assertResponseRedirects('/admin/config');

        // 1 e-mail, au compte de l'admin connecté (aucune destination
        // libre), From = expéditeur effectif.
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailAddressContains($mail, 'to', $this->admin->getEmail());
        self::assertEmailHeaderSame($mail, 'From', 'expediteur-test@example.com');
        self::assertEmailSubjectContains($mail, "Test d'envoi d'e-mail");
    }

    /**
     * Échec du mailer : converti en AdminConfigException (le controller
     * l'affiche en erreur de formulaire, pas de 500).
     */
    public function testMailerFailureIsReportedAsAdminConfigException(): void
    {
        $config = new AdminConfigService(
            $this->entityManager(),
            $this->entityManager()->getRepository(Parametre::class),
            new class implements MailerInterface {
                public function send(RawMessage $message, ?Envelope $envelope = null): void
                {
                    throw new TransportException('SMTP injoignable');
                }
            },
            'expediteur@example.com',
            'null://null',
        );

        $this->expectException(AdminConfigException::class);
        $config->sendTestEmail('admin@example.com');
    }

    /**
     * Un champ supplémentaire forgé est ignoré : le formulaire soumis reste
     * valide et l'action exécutée est celle du formulaire (identité), jamais
     * la valeur du champ falsifié.
     */
    public function testForgedExtraFieldIsIgnoredAndTheFormStillSucceeds(): void
    {
        $nom = 'Valeur forgée '.$this->runId;

        $crawler = $this->client->request('GET', '/admin/config');
        $valeurs = $crawler->filter('#admin-config-general-form')->form()->getPhpValues();
        $valeurs['config_general']['platform_name'] = $nom;
        $valeurs['config_general']['action'] = 'supprimer';
        $valeurs['config_general']['confirmation'] = '1';

        $this->client->request('POST', '/admin/config', $valeurs);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame($nom, $this->valeurParametre('platform_name'));
    }

    /**
     * Transport lu depuis MAILER_DSN : affiché en lecture seule, mot de
     * passe masqué — aucun champ de formulaire ne porte le transport.
     */
    public function testTransportIsShownReadOnlyWithThePasswordMasked(): void
    {
        $dsnFictif = 'smtps://utilisateur:mot-de-passe@smtp.example.com:465';
        $avant = [
            'server' => $_SERVER['MAILER_DSN'] ?? null,
            'env' => $_ENV['MAILER_DSN'] ?? null,
            'getenv' => getenv('MAILER_DSN'),
        ];

        $_SERVER['MAILER_DSN'] = $_ENV['MAILER_DSN'] = $dsnFictif;
        putenv('MAILER_DSN='.$dsnFictif);

        try {
            // Nouveau kernel/conteneur : le service de configuration lit
            // MAILER_DSN à sa construction, après le changement d'env.
            self::ensureKernelShutdown();
            $this->client = self::createClient();
            $this->client->disableReboot();
            $this->login($this->admin->getEmail(), self::PASSWORD);

            $crawler = $this->client->request('GET', '/admin/config');
            $this->assertResponseIsSuccessful();

            $transport = trim($crawler->filter('.admin-config-transport')->text());
            $this->assertSame('smtps://utilisateur:***@smtp.example.com:465', $transport);
            $this->assertStringNotContainsString('mot-de-passe', $transport);

            // Lecture seule : aucun champ de formulaire ne porte le transport.
            $this->assertSame(0, $crawler->filter('input[name*="transport"], select[name*="transport"], textarea[name*="transport"]')->count());
        } finally {
            if (null === $avant['server']) {
                unset($_SERVER['MAILER_DSN']);
            } else {
                $_SERVER['MAILER_DSN'] = $avant['server'];
            }
            if (null === $avant['env']) {
                unset($_ENV['MAILER_DSN']);
            } else {
                $_ENV['MAILER_DSN'] = $avant['env'];
            }
            if (false === $avant['getenv']) {
                putenv('MAILER_DSN');
            } else {
                putenv('MAILER_DSN='.$avant['getenv']);
            }

            self::ensureKernelShutdown();
            $this->client = self::createClient();
            $this->client->disableReboot();
        }
    }

    public function testMaskedMailerDsnHidesThePasswordAndNullTransportIsDisabled(): void
    {
        $service = fn (string $dsn): AdminConfigService => new AdminConfigService(
            $this->entityManager(),
            $this->entityManager()->getRepository(Parametre::class),
            $this->mailerStub(),
            'expediteur@example.com',
            $dsn,
        );

        // Mot de passe masqué (userinfo de la DSN), identifiants conservés.
        $this->assertSame(
            'smtps://utilisateur:***@smtp.example.com:465',
            $service('smtps://utilisateur:mot-de-passe@smtp.example.com:465')->maskedMailerDsn(),
        );

        // Même chose pour un mot de passe encodé (« $ » en %24) et sans port.
        $this->assertSame(
            'smtp://utilisateur:***@smtp.example.com',
            $service('smtp://utilisateur:mot%24de%24passe@smtp.example.com')->maskedMailerDsn(),
        );

        // Transport null : « envoi désactivé », aucun identifiant.
        $this->assertSame('envoi désactivé', $service('null://null')->maskedMailerDsn());
    }

    // --- v2 : connexion SMTP + apparence --------------------------------

    /**
     * Connexion SMTP (SAVE_SMTP) : les 4 réglages sont persistés, le mot de
     * passe reste un secret write-only (« •••• » est sa seule vue, jamais
     * pré-rempli ni ré-écrit dans le HTML) et la connexion est réellement
     * celle utilisée à l'envoi (le transport effectif est le SMTP
     * configuré).
     */
    public function testSmtpConnectionIsSavedMaskedAndUsedByTheEffectiveTransport(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-connection-form', [
            'config_mail_connection' => [
                'mail_host' => '127.0.0.1',
                'mail_port' => '2525',
                'mail_user' => 'utilisateur-smtp',
                'mail_password' => 'secret-smtp-789',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('127.0.0.1', $this->valeurParametre('mail_host'));
        $this->assertSame('2525', $this->valeurParametre('mail_port'));
        $this->assertSame('utilisateur-smtp', $this->valeurParametre('mail_user'));
        $this->assertSame('secret-smtp-789', $this->valeurParametre('mail_password'));

        // Secret write-only : le champ est vide (jamais pré-rempli), le mot
        // de passe en clair ne figure nulle part dans le HTML, seul
        // « •••• » reste visible.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('secret-smtp-789', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('••••', (string) $this->client->getResponse()->getContent());
        $this->assertSame('', (string) $crawler->filter('#admin-config-mail-password')->attr('value'));

        // Transport affiché masqué (identifiants conservés sauf le secret).
        $this->assertSame('smtp://utilisateur-smtp:***@127.0.0.1:2525', trim($crawler->filter('.admin-config-transport')->text()));

        // Utilisée à l'envoi : le transport construit pour les envois est le
        // SMTP configuré (serveur, port, utilisateur) et la connexion
        // interne porte bien le mot de passe.
        $transport = self::getContainer()->get(ConfigurableMailerTransport::class)->transportEffectif();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertSame('utilisateur-smtp', $transport->getUsername());
        $this->assertStringContainsString('127.0.0.1:2525', (string) $transport);
        $this->assertSame('smtp://utilisateur-smtp:secret-smtp-789@127.0.0.1:2525', $this->configService()->effectiveMailerDsn());
    }

    /**
     * L'e-mail de test avec une connexion SMTP enregistrée part bien par ce
     * serveur : la tentative échoue sur la boucle locale sans écoute (le
     * transport null://null, lui, réussit toujours — l'échec prouve que le
     * transport configuré a été utilisé) et reste dans la chaîne du mailer
     * Symfony — MailerAssertions capture l'e-mail via le MessageEvent du
     * transport, l'échec devient une erreur de formulaire, pas un 500.
     */
    public function testTestEmailGoesThroughTheSavedSmtpConnectionAndStaysObservable(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-connection-form', [
            'config_mail_connection' => [
                'mail_host' => '127.0.0.1',
                'mail_port' => '2525',
                'mail_user' => 'utilisateur-smtp',
                'mail_password' => 'secret-smtp-789',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-test-form');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', "L'envoi de l'e-mail a échoué");

        // MailerAssertions intact : exactement un événement d'envoi (non
        // « queued ») capturé, et le transport de l'événement est celui de
        // la connexion enregistrée.
        self::assertEmailCount(1);
        $emis = array_filter(self::getMailerEvents(), static fn ($event): bool => !$event->isQueued());
        $this->assertCount(1, $emis);
        $this->assertStringContainsString('127.0.0.1:2525', (string) reset($emis)->getTransport());
    }

    /**
     * Champs de connexion invalides : refusés, rien persisté (pas même le
     * serveur pourtant valide de la même soumission — l'ensemble est validé
     * avant la moindre écriture).
     */
    public function testSmtpConnectionRejectsInvalidFieldsAndPersistsNothing(): void
    {
        // Port hors bornes.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-connection-form', [
            'config_mail_connection' => [
                'mail_host' => 'smtp.example.com',
                'mail_port' => '70000',
                'mail_user' => 'utilisateur',
                'mail_password' => 'motdepasse',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'compris entre 1 et 65535');

        // Port non numérique.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-connection-form', [
            'config_mail_connection' => [
                'mail_host' => 'smtp.example.com',
                'mail_port' => 'mille',
                'mail_user' => 'utilisateur',
                'mail_password' => 'motdepasse',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'doit être un nombre');

        // Serveur vide.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-connection-form', [
            'config_mail_connection' => [
                'mail_host' => '',
                'mail_port' => '587',
                'mail_user' => 'utilisateur',
                'mail_password' => 'motdepasse',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'Saisissez l\'adresse du serveur SMTP');

        foreach (['mail_host', 'mail_port', 'mail_user', 'mail_password'] as $cle) {
            $this->assertNull($this->valeurParametre($cle));
        }
    }

    /**
     * Mot de passe SMTP write-only : le champ n'étant jamais pré-rempli,
     * ressaisi vide il conserve le secret enregistré (modifier le port ne
     * détruit pas le mot de passe).
     */
    public function testSmtpPasswordIsKeptWhenTheBlankFieldIsResubmitted(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-connection-form', [
            'config_mail_connection' => [
                'mail_host' => '127.0.0.1',
                'mail_port' => '2525',
                'mail_user' => 'utilisateur-smtp',
                'mail_password' => 'secret-smtp-789',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');

        // Ressaisie avec un nouveau port et le champ mot de passe vide.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-connection-form', [
            'config_mail_connection' => [
                'mail_host' => '127.0.0.1',
                'mail_port' => '2526',
                'mail_user' => 'utilisateur-smtp',
                'mail_password' => '',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('2526', $this->valeurParametre('mail_port'));
        $this->assertSame('secret-smtp-789', $this->valeurParametre('mail_password'));
    }

    /**
     * Apparence (SAVE_APPEARANCE) : persistée puis appliquée — la couleur
     * est dans le CSS des pages (variable « --couleur-principale »), le
     * logo dans la topbar, et le corps (accueil/signature) + l'en-tête
     * (logo, couleur) dans l'e-mail. Les valeurs invalides (couleur non
     * hexa, texte vide) sont refusées sans rien persister.
     */
    public function testAppearanceIsSavedAndAppliedToThemeAndEmail(): void
    {
        // Couleur non hexa : refusée, rien persisté.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-appearance-form', [
            'config_appearance' => [
                'mail_couleur' => 'pas-une-couleur',
                'mail_logo' => 'images/logo-perso.png',
                'mail_accueil' => 'Bienvenue à bord,',
                'mail_signature' => 'L\'équipe Essai',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'couleur hexadécimale');
        $this->assertNull($this->valeurParametre('mail_couleur'));

        // Texte d'accueil vide : refusé, rien persisté davantage.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-appearance-form', [
            'config_appearance' => [
                'mail_couleur' => '#a1b2c3',
                'mail_logo' => 'images/logo-perso.png',
                'mail_accueil' => '',
                'mail_signature' => 'L\'équipe Essai',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'Saisissez le texte d\'accueil');
        $this->assertNull($this->valeurParametre('mail_accueil'));

        // Enregistrement valide : les 4 lignes + PRG.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-appearance-form', [
            'config_appearance' => [
                'mail_couleur' => '#a1b2c3',
                'mail_logo' => 'images/logo-perso.png',
                'mail_accueil' => 'Bienvenue à bord,',
                'mail_signature' => 'L\'équipe Essai',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('#a1b2c3', $this->valeurParametre('mail_couleur'));
        $this->assertSame('images/logo-perso.png', $this->valeurParametre('mail_logo'));
        $this->assertSame('Bienvenue à bord,', $this->valeurParametre('mail_accueil'));
        $this->assertSame('L\'équipe Essai', $this->valeurParametre('mail_signature'));

        // Appliquée au thème : la couleur est dans le CSS de la page et le
        // logo configuré est celui de la topbar.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('--couleur-principale: #a1b2c3', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('logo-perso.png', (string) $crawler->filter('.topbar-logo')->attr('src'));

        // Appliquée à l'e-mail : accueil + signature dans le corps, logo +
        // couleur dans l'en-tête.
        $user = $this->createUser('Apparence', 'Config'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->client->submit($crawler->selectButton("Recevoir l'e-mail de réinitialisation")->form(), [
            'email' => $user->getEmail(),
        ]);
        $this->assertResponseRedirects('/mot-de-passe-oublie');

        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailTextBodyContains($mail, 'Bienvenue à bord,');
        self::assertEmailTextBodyContains($mail, 'L\'équipe Essai');
        self::assertEmailHtmlBodyContains($mail, '#a1b2c3');
        self::assertEmailHtmlBodyContains($mail, 'logo-perso.png');

        // L'e-mail de validation de compte suit la même config : accueil +
        // signature dans le corps, logo + couleur dans l'en-tête. (Le
        // transport de test est reconstruit à chaque demande HTTP — cf.
        // docblock de la classe : c'est l'e-mail du POST d'inscription
        // seul qu'on lit ici.)
        $email = sprintf('apparence.%s.%s@example.com', $this->runId, bin2hex(random_bytes(4)));
        $crawler = $this->client->request('GET', '/inscription');
        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => $email,
            'prenom' => 'Apparence',
            'nom' => 'Config'.$this->runId,
            'plainPassword' => ['first' => 'mot-de-passe-registre', 'second' => 'mot-de-passe-registre'],
        ]);
        $this->assertResponseRedirects('/attente-validation');

        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailTextBodyContains($mail, 'Bienvenue à bord,');
        self::assertEmailTextBodyContains($mail, 'L\'équipe Essai');
        self::assertEmailHtmlBodyContains($mail, '#a1b2c3');
        self::assertEmailHtmlBodyContains($mail, 'logo-perso.png');
    }

    // --- Helpers ----------------------------------------------------------

    /**
     * Soumet l'un des 6 formulaires de la page de configuration.
     */
    private function submitConfigForm(\Symfony\Component\DomCrawler\Crawler $crawler, string $formId, array $values = []): void
    {
        $this->client->submit($crawler->filter('#'.$formId)->form(), $values);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    private function configService(): AdminConfigService
    {
        return self::getContainer()->get(AdminConfigService::class);
    }

    /**
     * La valeur enregistrée du réglage (null si absente de « parametre »).
     */
    private function valeurParametre(string $cle): ?string
    {
        $em = $this->entityManager();
        $em->clear();

        return $em->getRepository(Parametre::class)->findByCle($cle)?->getValeur();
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
        $this->assertStringContainsString('home', (string) $this->client->getResponse()->headers->get('Location'));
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

    /**
     * Mailer factice sans effet (aucun envoi).
     */
    private function mailerStub(): MailerInterface
    {
        return new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
            }
        };
    }

    // --- Fixtures ---------------------------------------------------------

    /**
     * Utilisateur de test (email unique par run), enregistré dans les ids à
     * nettoyer.
     */
    private function createUser(string $prenom, string $nom, array $roles): Utilisateur
    {
        $em = $this->entityManager();
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $user = new Utilisateur();
        $user->setEmail(sprintf('admin-config.%s.%s@example.com', $this->runId, bin2hex(random_bytes(4))));
        $user->setMotDePasse($hasher->hashPassword($user, self::PASSWORD));
        $user->setPrenom($prenom);
        $user->setNom($nom);
        $user->setRoles($roles);
        $user->setDateInscription(new \DateTimeImmutable());
        $em->persist($user);
        $em->flush();
        $this->userIds[] = $user->getId();

        return $user;
    }
}
