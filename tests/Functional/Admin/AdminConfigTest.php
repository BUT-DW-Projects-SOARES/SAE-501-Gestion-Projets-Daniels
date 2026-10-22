<?php

namespace App\Tests\Functional\Admin;

use App\Entity\Parametre;
use App\Entity\Utilisateur;
use App\Service\Admin\AdminConfigService;
use App\Service\Admin\Exception\AdminConfigException;
use App\Service\Mail\ConfigurableMailerTransport;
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
 * Admin, configuration (/admin/config) : 4 sections, enregistrement par section, valeurs refusées, transport masqué, SMTP, thème.
 * Fixtures rechargées par refind() avant chaque demande HTTP (le kernel réinitialise le Registry Doctrine).
 */
final class AdminConfigTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'test-admin-config';

    /**
     * Clés de réglage manipulées par ce test, nettoyées en tearDown.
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
        AdminConfigService::CLE_THEME,
    ];

    private KernelBrowser $client;

    private Utilisateur $admin;

    private string $runId;

    /**
     * @var list<int>
     */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        // Sans ça, le kernel relancé à la 2e demande reconstruirait l'EntityManager : les fixtures seraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Config'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->login($this->admin->getEmail(), self::PASSWORD);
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

        // Réglages remis à "absent" : les autres classes de tests comptent sur les défauts.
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

    public function testAdminPageShowsFourSectionsMaskedTransportAndUnifiedMailForm(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertResponseIsSuccessful();

        $this->assertSame(1, $crawler->filter('.admin-config-mail-section')->count());
        $this->assertSame(1, $crawler->filter('.admin-config-theme-section')->count());
        $this->assertSame(1, $crawler->filter('.admin-config-security-section')->count());
        $this->assertSame(1, $crawler->filter('.admin-config-general-section')->count());

        // 5 formulaires (le 6e de la page est la déconnexion du layout).
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-test-form')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-security-form')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-general-form')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-theme-form')->count());
        $this->assertSame(0, $crawler->filter('form#admin-config-connection-form')->count());

        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form input[name="config_mail[mail_from]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form input[name="config_mail[mail_host]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form input[name="config_mail[mail_port]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form input[name="config_mail[mail_user]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form input[name="config_mail[mail_password]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form textarea[name="config_mail[mail_accueil]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form textarea[name="config_mail[mail_signature]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-mail-form button[type="submit"]')->count());

        $this->assertSame(1, $crawler->filter('form#admin-config-theme-form select[name="config_appearance[theme]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-theme-form input[name="config_appearance[mail_couleur]"]')->count());
        $this->assertSame(1, $crawler->filter('form#admin-config-theme-form input[name="config_appearance[mail_logo]"]')->count());

        $transport = trim($crawler->filter('.admin-config-transport')->text());
        $this->assertSame('envoi désactivé', $transport);
        $this->assertStringNotContainsString('@', $transport);

        // Valeurs affichées = valeurs effectives (aucune ligne en base, défauts d'env/config).
        $this->assertSame('sae501-gestion@soares.etu.mmi-unistra.fr', $crawler->filter('#admin-config-mail-from')->attr('value'));
        $this->assertSame('8', $crawler->filter('#admin-config-password-min')->attr('value'));
        $this->assertSame('ROLE_MEMBRE', $crawler->filter('#admin-config-default-role option[selected]')->attr('value'));
        $this->assertSame('SAE501', $crawler->filter('#admin-config-platform-name')->attr('value'));
        $this->assertSame('clair', $crawler->filter('#admin-config-theme option[selected]')->attr('value'));

        $this->assertSame('light', $crawler->filter('body')->attr('data-bs-theme'));
    }

    public function testEffectiveValuesFallBackOnDefaultsWhenAbsent(): void
    {
        foreach (self::CLES as $cle) {
            $this->assertNull($this->valeurParametre($cle));
        }

        $config = $this->configService();
        $this->assertSame('sae501-gestion@soares.etu.mmi-unistra.fr', $config->effectiveMailFrom());
        $this->assertSame(8, $config->effectivePasswordMinLength());
        $this->assertSame(Utilisateur::ROLE_MEMBRE, $config->effectiveDefaultRegisterRole());
        $this->assertSame('SAE501', $config->effectivePlatformName());

        // Repli sur l'env MAILER_DSN (null://null en test), apparence par défaut, mot de passe SMTP masqué "••••".
        $this->assertFalse($config->connexionSmtpEnregistree());
        $this->assertSame('null://null', $config->effectiveMailerDsn());
        $this->assertSame('#3246a0', $config->effectiveCouleur());
        $this->assertSame('images/logo.png', $config->effectiveLogo());
        $this->assertSame('Bonjour,', $config->effectiveAccueil());
        $this->assertSame('L\'équipe SAE501', $config->effectiveSignature());
        $this->assertSame('••••', $config->maskedMailPassword());

        $this->assertSame('clair', $config->effectiveTheme());
    }

    public function testDefaultRegisterRoleIsNeverAdminEvenWithAForgedBaseRow(): void
    {
        $em = $this->entityManager();
        $em->persist((new Parametre())->setCle(AdminConfigService::CLE_ROLE_DEFAUT)->setValeur(Utilisateur::ROLE_ADMIN));
        $em->flush();

        $this->assertSame(Utilisateur::ROLE_MEMBRE, $this->configService()->effectiveDefaultRegisterRole());
    }

    public function testThemeIsNeverOutOfListEvenWithAForgedBaseRow(): void
    {
        $em = $this->entityManager();
        $em->persist((new Parametre())->setCle(AdminConfigService::CLE_THEME)->setValeur('neon'));
        $em->flush();

        $this->assertSame('clair', $this->configService()->effectiveTheme());

        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('#admin-config-theme option[selected]')->count());
        $this->assertSame('clair', $crawler->filter('#admin-config-theme option[selected]')->attr('value'));
    }

    public function testSaveMailFromPersistsAndInvalidValueIsRefused(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => ['mail_from' => 'nouvel-expediteur@example.com'],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('nouvel-expediteur@example.com', $this->valeurParametre('mail_from'));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertSelectorTextContains('.flash-message', "L'expédition des e-mails a été enregistrée");
        $this->assertSame('nouvel-expediteur@example.com', $crawler->filter('#admin-config-mail-from')->attr('value'));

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

        $nombre = (int) $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM parametre WHERE cle = :cle', ['cle' => AdminConfigService::CLE_MAIL_FROM]);
        $this->assertSame(1, $nombre);
    }

    public function testSaveSecurityAppliesToFreshRegistrations(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-security-form', [
            'config_security' => ['password_min_length' => '10', 'default_register_role' => 'ROLE_MEMBRE'],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('10', $this->valeurParametre('password_min_length'));
        $this->assertSame('ROLE_MEMBRE', $this->valeurParametre('default_register_role'));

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
        // 422 : Turbo ne rend pas un 200 de soumission non GET.
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', '10 caractères');
        $this->assertNull($this->entityManager()->getRepository(Utilisateur::class)->findOneByEmail($email));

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
        $this->assertContains(Utilisateur::ROLE_MEMBRE, $user->getRoles());
        $this->assertNotContains(Utilisateur::ROLE_ADMIN, $user->getRoles());
    }

    public function testPasswordMinLengthAlsoAppliesToTheReset(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-security-form', [
            'config_security' => ['password_min_length' => '10', 'default_register_role' => 'ROLE_MEMBRE'],
        ]);
        $this->assertResponseRedirects('/admin/config');

        $user = $this->createUser('Reset', 'Config'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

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

        $this->assertNotNull($this->refind($user)->getTokenReinitialisation());
    }

    public function testSecuritySettingsRejectOutOfRangeMinLengthAndForgedRole(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-security-form', [
            'config_security' => ['password_min_length' => '3', 'default_register_role' => 'ROLE_MEMBRE'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'comprise entre 4 et 16 caractères');
        $this->assertNull($this->valeurParametre('password_min_length'));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-security-form', [
            'config_security' => ['password_min_length' => 'dix', 'default_register_role' => 'ROLE_MEMBRE'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'nombre de caractères');

        // Rôle forgé (le <select> ne propose que le membre) : la paire entière est refusée, rien n'est persisté
        // (validation des 2 valeurs avant toute écriture, garde côté service).
        $crawler = $this->client->request('GET', '/admin/config');
        $valeurs = $crawler->filter('#admin-config-security-form')->form()->getPhpValues();
        $valeurs['config_security']['password_min_length'] = '10';
        $valeurs['config_security']['default_register_role'] = 'ROLE_ADMIN';

        $this->client->request('POST', '/admin/config', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'ne peut être que membre');
        $this->assertNull($this->valeurParametre('password_min_length'));
        $this->assertNull($this->valeurParametre('default_register_role'));
    }

    public function testSavePlatformNameIsUsedInTitleAndEmailSignature(): void
    {
        $nom = 'Plateforme X '.$this->runId;

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-general-form', [
            'config_general' => ['platform_name' => ''],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'Saisissez le nom de la plateforme');
        $this->assertNull($this->valeurParametre('platform_name'));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-general-form', [
            'config_general' => ['platform_name' => $nom],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame($nom, $this->valeurParametre('platform_name'));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertSelectorTextContains('title', $nom);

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
        // Expéditeur effectif enregistré d'abord : "From" = parametre.mail_from, pas l'env.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => ['mail_from' => 'expediteur-test@example.com'],
        ]);
        $this->assertResponseRedirects('/admin/config');

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-test-form');
        $this->assertResponseRedirects('/admin/config');

        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailAddressContains($mail, 'to', $this->admin->getEmail());
        self::assertEmailHeaderSame($mail, 'From', 'expediteur-test@example.com');
        self::assertEmailSubjectContains($mail, "Test d'envoi d'e-mail");
    }

    /**
     * L'échec du mailer devient une AdminConfigException (erreur de formulaire, pas de 500).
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
     * Un champ forgé est ignoré : l'action est celle du formulaire (identité), jamais du champ falsifié.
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
     * Transport lu depuis MAILER_DSN, affiché en lecture seule, mot de passe masqué.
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
            // Nouveau kernel : le service lit MAILER_DSN à sa construction, après le changement d'env.
            self::ensureKernelShutdown();
            $this->client = self::createClient();
            $this->client->disableReboot();
            $this->login($this->admin->getEmail(), self::PASSWORD);

            $crawler = $this->client->request('GET', '/admin/config');
            $this->assertResponseIsSuccessful();

            $transport = trim($crawler->filter('.admin-config-transport')->text());
            $this->assertSame('smtps://utilisateur:***@smtp.example.com:465', $transport);
            $this->assertStringNotContainsString('mot-de-passe', $transport);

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

        $this->assertSame(
            'smtps://utilisateur:***@smtp.example.com:465',
            $service('smtps://utilisateur:mot-de-passe@smtp.example.com:465')->maskedMailerDsn(),
        );

        // Même chose pour un mot de passe encodé ("$" en %24) et sans port.
        $this->assertSame(
            'smtp://utilisateur:***@smtp.example.com',
            $service('smtp://utilisateur:mot%24de%24passe@smtp.example.com')->maskedMailerDsn(),
        );

        $this->assertSame('envoi désactivé', $service('null://null')->maskedMailerDsn());
    }

    // v2 : connexion SMTP

    /**
     * Connexion SMTP : les 6 réglages sont persistés d'un bloc, le mot de passe reste un secret write-only
     * ("••••", jamais pré-rempli ni ré-écrit dans le HTML), et le transport effectif est le SMTP configuré.
     */
    public function testSmtpConnectionIsSavedMaskedAndUsedByTheEffectiveTransport(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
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

        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('secret-smtp-789', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('••••', (string) $this->client->getResponse()->getContent());
        $this->assertSame('', (string) $crawler->filter('#admin-config-mail-password')->attr('value'));

        $this->assertSame('smtp://utilisateur-smtp:***@127.0.0.1:2525', trim($crawler->filter('.admin-config-transport')->text()));

        $transport = self::getContainer()->get(ConfigurableMailerTransport::class)->transportEffectif();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertSame('utilisateur-smtp', $transport->getUsername());
        $this->assertStringContainsString('127.0.0.1:2525', (string) $transport);
        $this->assertSame('smtp://utilisateur-smtp:secret-smtp-789@127.0.0.1:2525', $this->configService()->effectiveMailerDsn());
    }

    /**
     * L'e-mail de test part par le serveur enregistré : l'échec sur la boucle locale (sans écoute) prouve que le
     * transport configuré a été utilisé; MailerAssertions capture l'e-mail via le MessageEvent, échec sans 500.
     */
    public function testTestEmailGoesThroughTheSavedSmtpConnectionAndStaysObservable(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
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

        self::assertEmailCount(1);
        $emis = array_filter(self::getMailerEvents(), static fn ($event): bool => !$event->isQueued());
        $this->assertCount(1, $emis);
        $this->assertStringContainsString('127.0.0.1:2525', (string) reset($emis)->getTransport());
    }

    /**
     * Champs invalides : rien n'est persisté, pas même les champs valides de la soumission (validation avant
     * écriture); le serveur reste vide par défaut, seul un serveur saisi mais invalide est refusé.
     */
    public function testSmtpConnectionRejectsInvalidFieldsAndPersistsNothing(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
                'mail_host' => 'smtp.example.com',
                'mail_port' => '70000',
                'mail_user' => 'utilisateur',
                'mail_password' => 'motdepasse',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'compris entre 1 et 65535');

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
                'mail_host' => 'smtp.example.com',
                'mail_port' => 'mille',
                'mail_user' => 'utilisateur',
                'mail_password' => 'motdepasse',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'doit être un nombre');

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
                'mail_host' => 'smtp bad!.example',
                'mail_port' => '587',
                'mail_user' => 'utilisateur',
                'mail_password' => 'motdepasse',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'n\'est pas une adresse de serveur SMTP valide');

        foreach (['mail_from', 'mail_host', 'mail_port', 'mail_user', 'mail_password', 'mail_accueil', 'mail_signature'] as $cle) {
            $this->assertNull($this->valeurParametre($cle));
        }
    }

    /**
     * Champ mot de passe ressaisi vide : le secret enregistré est conservé (write-only), même dans le formulaire unifié.
     */
    public function testSmtpPasswordIsKeptWhenTheBlankFieldIsResubmitted(): void
    {
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
                'mail_host' => '127.0.0.1',
                'mail_port' => '2525',
                'mail_user' => 'utilisateur-smtp',
                'mail_password' => 'secret-smtp-789',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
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

    // v3 : apparence (couleur + logo) + thème clair/sombre

    /**
     * Apparence : la couleur et le logo (formulaire "Thème") sont appliqués au CSS et à la topbar, l'accueil et la
     * signature (formulaire e-mail) au corps de l'e-mail; les valeurs invalides sont refusées sans rien persister.
     */
    public function testAppearanceIsSavedAndAppliedToThemeAndEmail(): void
    {
        // Couleur non hexa : refusée, pas même le logo valide de la soumission.
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-theme-form', [
            'config_appearance' => [
                'theme' => 'clair',
                'mail_couleur' => 'pas-une-couleur',
                'mail_logo' => 'images/logo-perso.png',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'couleur hexadécimale');
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_COULEUR));
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_LOGO));

        // Couleur trop claire : refusée (contraste < 4,5:1 avec le texte des bandeaux et des boutons).
        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-theme-form', [
            'config_appearance' => [
                'theme' => 'clair',
                'mail_couleur' => '#ffffff',
                'mail_logo' => 'images/logo-perso.png',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'trop claire');
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_COULEUR));
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_LOGO));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
                'mail_accueil' => '',
                'mail_signature' => 'L\'équipe Essai',
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', 'Saisissez le texte d\'accueil');
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_ACCUEIL));
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_SIGNATURE));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-theme-form', [
            'config_appearance' => [
                'theme' => 'clair',
                'mail_couleur' => '#3246a0',
                'mail_logo' => 'images/logo-perso.png',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('#3246a0', $this->valeurParametre(AdminConfigService::CLE_COULEUR));
        $this->assertSame('images/logo-perso.png', $this->valeurParametre(AdminConfigService::CLE_LOGO));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-mail-form', [
            'config_mail' => [
                'mail_accueil' => 'Bienvenue à bord,',
                'mail_signature' => 'L\'équipe Essai',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('Bienvenue à bord,', $this->valeurParametre(AdminConfigService::CLE_ACCUEIL));
        $this->assertSame('L\'équipe Essai', $this->valeurParametre(AdminConfigService::CLE_SIGNATURE));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('--couleur-principale: #3246a0', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('logo-perso.png', (string) $crawler->filter('.topbar-logo')->attr('src'));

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
        self::assertEmailHtmlBodyContains($mail, '#3246a0');
        self::assertEmailHtmlBodyContains($mail, 'logo-perso.png');

        // L'e-mail de validation de compte suit la même config (c'est le seul e-mail du POST d'inscription qu'on lit ici).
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
        self::assertEmailHtmlBodyContains($mail, '#3246a0');
        self::assertEmailHtmlBodyContains($mail, 'logo-perso.png');
    }

    /**
     * Thème clair/sombre : persisté, pré-remplit le sélecteur, appliqué globalement à toute l'app ("data-bs-theme"
     * sur <body>, réglage global pas par utilisateur); une valeur hors liste est refusée sans rien persister.
     */
    public function testThemeIsSavedAndAppliedGlobally(): void
    {
        // Valeur hors liste (le <select> ne propose que 2 modes) : refusée, rien persisté, garde côté service.
        $crawler = $this->client->request('GET', '/admin/config');
        $valeurs = $crawler->filter('#admin-config-theme-form')->form()->getPhpValues();
        $valeurs['config_appearance']['theme'] = 'neon';
        $valeurs['config_appearance']['mail_couleur'] = '#3246a0';
        $valeurs['config_appearance']['mail_logo'] = 'images/logo-perso.png';

        $this->client->request('POST', '/admin/config', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.admin-config-form-error', '"clair" ou "sombre"');
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_THEME));
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_COULEUR));
        $this->assertNull($this->valeurParametre(AdminConfigService::CLE_LOGO));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->submitConfigForm($crawler, 'admin-config-theme-form', [
            'config_appearance' => [
                'theme' => 'sombre',
                'mail_couleur' => '#3246a0',
                'mail_logo' => 'images/logo-perso.png',
            ],
        ]);
        $this->assertResponseRedirects('/admin/config');
        $this->assertSame('sombre', $this->valeurParametre(AdminConfigService::CLE_THEME));

        $crawler = $this->client->request('GET', '/admin/config');
        $this->assertResponseIsSuccessful();
        $this->assertSame('sombre', $crawler->filter('#admin-config-theme option[selected]')->attr('value'));
        $this->assertSame('dark', $crawler->filter('body')->attr('data-bs-theme'));

        // Non-admin : même mode sur les pages de l'app, couleur conservée.
        $membre = $this->createUser('Membre', 'Config'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        foreach (['/home/dashboard', '/home/kanban'] as $chemin) {
            $crawler = $this->client->request('GET', $chemin);
            while ($this->client->getResponse()->isRedirect()) {
                $crawler = $this->client->followRedirect();
            }
            $this->assertResponseIsSuccessful();
            $this->assertSame('dark', $crawler->filter('body')->attr('data-bs-theme'), $chemin);
            $this->assertStringContainsString('--couleur-principale: #3246a0', (string) $this->client->getResponse()->getContent());
        }

        // Anonyme (page publique) : le thème est un réglage global.
        $this->logout();
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertResponseIsSuccessful();
        $this->assertSame('dark', $crawler->filter('body')->attr('data-bs-theme'));
        $this->assertStringContainsString('--couleur-principale: #3246a0', (string) $this->client->getResponse()->getContent());
    }

    // Helpers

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

    private function valeurParametre(string $cle): ?string
    {
        $em = $this->entityManager();
        $em->clear();

        return $em->getRepository(Parametre::class)->findByCle($cle)?->getValeur();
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

    private function mailerStub(): MailerInterface
    {
        return new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
            }
        };
    }

    // Fixtures

    /**
     * Utilisateur de test (email unique par run).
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
