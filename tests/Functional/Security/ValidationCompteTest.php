<?php

namespace App\Tests\Functional\Security;

use App\Entity\Parametre;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Validation du compte par e-mail : compte non validé, confinement, renvoi (cooldown), purge, réglages.
 * Fixtures rechargées par refind() avant chaque demande HTTP (le kernel réinitialise le Registry Doctrine).
 */
final class ValidationCompteTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'mot-de-passe-test-1';

    /**
     * Clés de réglage manipulées par ce test, nettoyées en tearDown.
     */
    private const CLES = ['validation_delai_jours', 'validation_renvoi_cooldown'];

    private KernelBrowser $client;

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

    // REGISTER

    public function testRegistrationCreatesAnUnvalidatedAccountAndSendsTheValidationEmail(): void
    {
        ['email' => $email, 'token' => $token, 'user' => $user] = $this->register('Nouveau', 'Inscrit');

        $this->assertResponseRedirects('/attente-validation');

        // Compte non validé, token posé, expiration ≈ +14 j (défaut "validation_delai_jours").
        $user = $this->refind($user);
        $this->assertFalse($user->isValide());
        $this->assertNull($user->getDateValidation());
        $this->assertSame($token, $user->getTokenValidation());
        $this->assertNull($user->getDateDernierRenvoi());

        // Heures "murales" (naives) stockées en base : delta calculé en UTC, stable même en traversant un changement d'heure.
        $duree = $this->dureeMurale($user->getDateInscription(), $user->getDateValidationExpiration());
        $this->assertGreaterThan(14 * 86400 - 120, $duree, 'Le délai de validation par défaut est trop court.');
        $this->assertLessThan(14 * 86400 + 120, $duree, 'Le délai de validation par défaut est trop long.');

        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-subtitle', $email);
        $this->assertSelectorExists('.validation-expiration');
        $this->assertSame(1, $crawler->selectButton("Renvoyer l'e-mail de validation")->count());
        // Le formulaire "Renvoyer" porte un token CSRF stateless propre, pas celui de la déconnexion.
        $this->assertArrayHasKey('_csrf_token', $crawler->selectButton("Renvoyer l'e-mail de validation")->form()->getPhpValues());
    }

    public function testValidationWindowHonorsTheParameter(): void
    {
        $this->setParametre('validation_delai_jours', '2');

        ['user' => $user] = $this->register('Deux', 'Jours');

        $user = $this->refind($user);
        $duree = $this->dureeMurale($user->getDateInscription(), $user->getDateValidationExpiration());
        $this->assertGreaterThan(2 * 86400 - 120, $duree, 'Le délai paramétré est trop court.');
        $this->assertLessThan(2 * 86400 + 120, $duree, 'Le délai paramétré est trop long.');
    }

    // RESEND

    public function testResendRotatesTheTokenWithoutExtendingTheDeadline(): void
    {
        ['token' => $ancienToken, 'user' => $user] = $this->register('Renvoi', 'Token');

        $user = $this->refind($user);
        $ancienneExpiration = $user->getDateValidationExpiration()->getTimestamp();

        $nouveauToken = $this->resendEtToken();
        $this->assertNotSame($ancienToken, $nouveauToken, "Le renvoi doit invalider l'ancien token.");

        // L'ancien token est invalidé, l'échéance n'est jamais prolongée par un renvoi.
        $user = $this->refind($user);
        $this->assertSame($nouveauToken, $user->getTokenValidation());
        $this->assertSame($ancienneExpiration, $user->getDateValidationExpiration()->getTimestamp(), 'Le renvoi ne doit pas prolonger le délai de validation.');

        $ecoule = (new \DateTimeImmutable())->getTimestamp() - $user->getDateDernierRenvoi()->getTimestamp();
        $this->assertGreaterThan(-120, $ecoule);
        $this->assertLessThan(120, $ecoule);
    }

    public function testResendCooldownDefaultsToSixtySeconds(): void
    {
        ['user' => $user] = $this->register('Cooldown', 'Defaut');

        $token = $this->resendEtToken();

        $this->resendRefusee();
        $this->assertSame($token, $this->refind($user)->getTokenValidation());

        // 45 s : toujours refusé, le défaut est bien 60 s.
        $this->deplacerDernierRenvoi($user, '-45 seconds');
        $this->resendRefusee();

        $this->deplacerDernierRenvoi($user, '-90 seconds');
        $nouveauToken = $this->resendEtToken();
        $this->assertNotSame($token, $nouveauToken);
    }

    public function testResendCooldownHonorsTheParameter(): void
    {
        $this->setParametre('validation_renvoi_cooldown', '300');

        ['user' => $user] = $this->register('Cooldown', 'Parametre');
        $token = $this->resendEtToken();

        // 90 s : refusé (90 < 300), le défaut 60 s aurait accepté.
        $this->deplacerDernierRenvoi($user, '-90 seconds');
        $this->resendRefusee();
        $this->assertSame($token, $this->refind($user)->getTokenValidation());

        $this->deplacerDernierRenvoi($user, '-310 seconds');
        $this->assertNotSame($token, $this->resendEtToken());
    }

    /**
     * Renvoi dans une session qui a deja utilise le double-submit (connexion
     * avec le JS du navigateur): la soumission du formulaire sans
     * double-submit (origine seule) ne doit pas etre refusee par le verrou de
     * strategie de session, l'e-mail est renvoye.
     */
    public function testPostResendAfterDoubleSubmitLoginIsAccepted(): void
    {
        ['email' => $email] = $this->register('Lock', 'Resend');

        // Le compte reste non validé, on se deconnecte pour une reconnexion
        // propre en double-submit.
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->client->submit($crawler->selectButton('Se déconnecter')->form());
        $this->assertResponseRedirects();

        // Connexion en double-submit (comme le JS du navigateur): le verrou de
        // session est pose.
        $tok = bin2hex(random_bytes(12));
        $this->client->getCookieJar()->set(new Cookie('csrf-token_'.$tok, 'csrf-token'));
        $this->client->request('POST', '/connexion', [
            'email' => $email,
            'password' => self::PASSWORD,
            '_csrf_token' => $tok,
        ]);
        $this->assertResponseRedirects();

        // Formulaire de renvoi soumis sans double-submit (origine seule): le
        // verrou de session ne doit pas bloquer, l'e-mail est renvoyé.
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton("Renvoyer l'e-mail de validation")->form());
        $this->assertResponseRedirects('/attente-validation');

        self::assertEmailCount(1);
    }

    // WAITING (confinement)

    public function testUnvalidatedAccountIsConfinedToTheWaitingPageEvenAfterRelogin(): void
    {
        ['email' => $email, 'user' => $user] = $this->register('Confiné', 'Page');

        // Non validé : toute page ramène à l'attente, y compris /admin et les pages publiques.
        foreach (['/home/dashboard', '/home/kanban', '/home/sprints', '/home/roadmap', '/home/gestion-projets', '/sitemap', '/mentions-legales', '/connexion', '/mot-de-passe-oublie', '/admin/dashboard'] as $chemin) {
            $this->client->request('GET', $chemin);
            $this->assertResponseRedirects('/attente-validation', message: sprintf('"%s" doit ramener à la page d\'attente.', $chemin));
        }

        $crawler = $this->client->request('GET', '/attente-validation');
        $this->client->submit($crawler->selectButton('Se déconnecter')->form());
        $this->assertResponseRedirects();

        $crawler = $this->client->request('GET', '/connexion');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => $email,
            'password' => self::PASSWORD,
        ]);
        // Le compte non validé est connectable, mais toute requête ramène à l'attente.
        $this->assertResponseRedirects();
        $this->client->request('GET', '/home/dashboard');
        $this->assertResponseRedirects('/attente-validation');
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-subtitle', $email);
        $this->assertSame(1, $crawler->selectButton("Renvoyer l'e-mail de validation")->count());
    }

    // VALIDATE

    public function testValidationLinkValidatesTheAccountOnceAndGrantsAccess(): void
    {
        ['user' => $user, 'token' => $token] = $this->register('Valide', 'Compte');

        $this->client->request('GET', '/valider/'.$token);
        $this->assertResponseRedirects('/home/dashboard');

        $crawler = $this->client->request('GET', '/home/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.user-name', 'Valide Compte');

        $user = $this->refind($user);
        $this->assertTrue($user->isValide());
        $this->assertNotNull($user->getDateValidation());
        $this->assertNull($user->getTokenValidation());

        $this->client->request('GET', '/valider/'.$token);
        $this->assertResponseRedirects('/home/dashboard');
        $crawler = $this->client->request('GET', '/home/dashboard');
        $this->assertSelectorTextContains('.flash-message', 'invalide');
    }

    public function testStaleValidationLinkFallsBackOnTheWaitingPageWithResendPossible(): void
    {
        ['token' => $ancienToken] = $this->register('Lien', 'Perime');

        // Le renvoi invalide l'ancien token : l'ancien lien est périmé.
        $this->resendEtToken();
        // Consomme le flash de succès du renvoi.
        $this->client->request('GET', '/attente-validation');

        $this->client->request('GET', '/valider/'.$ancienToken);
        $this->assertResponseRedirects('/attente-validation');

        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'invalide');

        $this->assertSame(1, $crawler->selectButton("Renvoyer l'e-mail de validation")->count());
    }

    public function testUnknownValidationLinkFallsBackOnTheWaitingPage(): void
    {
        $this->client->request('GET', '/valider/'.bin2hex(random_bytes(32)));
        $this->assertResponseRedirects('/attente-validation');

        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'invalide');
        $this->assertSelectorExists('a[href="/connexion"]');
    }

    // EXPIRY (purge)

    public function testExpiredAccountIsPurgedOnAccessAndTheAddressCanBeRegisteredAgain(): void
    {
        ['email' => $email, 'user' => $user] = $this->register('Expiré', 'Delai');
        // Consomme le flash d'inscription.
        $this->client->request('GET', '/attente-validation');

        $user = $this->refind($user);
        $id = $user->getId();
        $user->setDateValidationExpiration(new \DateTimeImmutable('-1 day'));
        $this->entityManager()->flush();

        // Purge de secours à l'accès.
        $this->client->request('GET', '/home/dashboard');
        $this->assertResponseRedirects('/inscription');
        $crawler = $this->client->request('GET', '/inscription');
        $this->assertSelectorTextContains('.flash-message', 'supprimé');
        $this->assertNull($this->findUser($id), "Le compte expiré aurait dû être supprimé à l'accès.");

        ['user' => $nouveau] = $this->register('Réinscrit', 'Delai', $email);
        $this->assertNotSame($id, $nouveau->getId());
    }

    public function testExpiredAccountCannotLogInAndIsPurged(): void
    {
        $user = $this->createUser(false);
        $user->setDateValidationExpiration(new \DateTimeImmutable('-1 day'));
        $this->entityManager()->flush();

        // Connexion refusée, purge de secours du compte expiré.
        $crawler = $this->client->request('GET', '/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => $user->getEmail(),
            'password' => self::PASSWORD,
        ]);
        $this->assertResponseRedirects();

        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSelectorTextContains('.login-error', 'supprimé');
        $this->assertNull($this->findUser($user->getId()));
    }

    public function testPurgeCommandDeletesOnlyExpiredUnvalidatedAccounts(): void
    {
        // Seul le compte expiré non validé doit être supprimé.
        $expiré = $this->createUser(false);
        $expiré->setDateValidationExpiration(new \DateTimeImmutable('-1 day'));

        $frais = $this->createUser(false);
        $frais->setDateValidationExpiration(new \DateTimeImmutable('+1 day'));

        $validé = $this->createUser(true);
        $validé->setDateValidationExpiration(new \DateTimeImmutable('-1 day'));

        $this->entityManager()->flush();

        $tester = $this->commandTester();
        $tester->execute(['--dry-run' => true]);
        $this->assertStringContainsString($expiré->getEmail(), $tester->getDisplay());
        $this->assertNotNull($this->findUser($expiré->getId()), 'Le dry-run ne doit rien supprimer.');

        $tester->execute([]);
        $this->assertNull($this->findUser($expiré->getId()));
        $this->assertNotNull($this->findUser($frais->getId()), 'Le compte encore dans les délais doit être conservé.');
        $this->assertNotNull($this->findUser($validé->getId()), 'Un compte validé ne doit jamais être purgé.');
    }

    // LOGIN_RESET_LINK

    public function testLoginPageShowsThePasswordResetLink(): void
    {
        $crawler = $this->client->request('GET', '/connexion');

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('a[href="/mot-de-passe-oublie"]')->count());
        $this->assertSelectorTextContains('a[href="/mot-de-passe-oublie"]', 'Mot de passe oublié');
    }

    // Helpers

    /**
     * @return array{email: string, token: string, user: Utilisateur}
     */
    private function register(string $prenom, string $nom, ?string $email = null): array
    {
        $email ??= sprintf('validation.%s.%s@example.com', $this->runId, bin2hex(random_bytes(4)));

        $crawler = $this->client->request('GET', '/inscription');
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => $email,
            'prenom' => $prenom,
            'nom' => $nom,
            'plainPassword' => ['first' => self::PASSWORD, 'second' => self::PASSWORD],
        ]);
        $this->assertResponseRedirects('/attente-validation');

        // Assert avant toute nouvelle demande HTTP : le kernel.reset entre les requêtes vide le journal du mailer.
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailAddressContains($mail, 'to', $email);
        self::assertEmailSubjectContains($mail, 'Validation de votre compte');
        $this->assertTrue(
            preg_match('~(?P<lien>https?://\S+/valider/(?P<token>[a-f0-9]{64}))~', (string) $mail->getTextBody(), $matches) > 0,
            "L'e-mail de validation ne contient pas un lien absolu.",
        );

        $this->entityManager()->clear();
        $user = $this->entityManager()->getRepository(Utilisateur::class)->findOneByEmail($email);
        $this->assertNotNull($user, "Le compte d'inscription n'a pas été créé.");
        $this->userIds[] = $user->getId();

        return ['email' => $email, 'token' => $matches['token'], 'user' => $user];
    }

    private function resendEtToken(): string
    {
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->client->submit($crawler->selectButton("Renvoyer l'e-mail de validation")->form());
        $this->assertResponseRedirects('/attente-validation');

        // Avant toute nouvelle demande (kernel.reset vide le journal du mailer).
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        $this->assertTrue(
            preg_match('~https?://\S+/valider/(?P<token>[a-f0-9]{64})~', (string) $mail->getTextBody(), $matches) > 0,
            "L'e-mail de renvoi ne contient pas un lien absolu.",
        );

        return $matches['token'];
    }

    private function resendRefusee(): void
    {
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->client->submit($crawler->selectButton("Renvoyer l'e-mail de validation")->form());
        $this->assertResponseRedirects('/attente-validation');

        self::assertEmailCount(0);

        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertSelectorTextContains('.flash-message', 'Patientez');
    }

    private function deplacerDernierRenvoi(Utilisateur $user, string $relative): void
    {
        $user = $this->refind($user);
        $user->setDateDernierRenvoi(new \DateTimeImmutable($relative));
        $this->entityManager()->flush();
    }

    /**
     * Delta en secondes entre deux heures "murales" stockées (naives),
     * réinterprétées en UTC, insensible aux changements d'heure.
     */
    private function dureeMurale(\DateTimeInterface $debut, \DateTimeInterface $fin): int
    {
        $utc = fn (\DateTimeInterface $d): int => (new \DateTimeImmutable($d->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')))->getTimestamp();

        return $utc($fin) - $utc($debut);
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

    private function findUser(int $id): ?Utilisateur
    {
        $em = $this->entityManager();
        $em->clear();

        return $em->find(Utilisateur::class, $id);
    }

    private function setParametre(string $cle, string $valeur): void
    {
        $em = $this->entityManager();
        $em->persist((new Parametre())->setCle($cle)->setValeur($valeur));
        $em->flush();
    }

    private function commandTester(): CommandTester
    {
        $application = new Application($this->client->getKernel());
        $application->setAutoExit(false);

        return new CommandTester($application->find('app:purge-comptes-non-valides'));
    }

    // Fixtures

    /**
     * Utilisateur de test (email unique par run); non validé : token posé, délai courant ajustable.
     */
    private function createUser(bool $valide): Utilisateur
    {
        $em = $this->entityManager();
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $user = new Utilisateur();
        $user->setEmail(sprintf('compte.%s.%s@example.com', $this->runId, bin2hex(random_bytes(4))));
        $user->setMotDePasse($hasher->hashPassword($user, self::PASSWORD));
        $user->setPrenom('Compte');
        $user->setNom('Test'.$this->runId);
        $user->setRoles([Utilisateur::ROLE_MEMBRE]);
        $user->setDateInscription(new \DateTimeImmutable());
        $user->setValide($valide);

        if (!$valide) {
            $user
                ->setTokenValidation(bin2hex(random_bytes(32)))
                ->setDateValidationExpiration(new \DateTimeImmutable('+14 days'));
        }

        $em->persist($user);
        $em->flush();
        $this->userIds[] = $user->getId();

        return $user;
    }
}
