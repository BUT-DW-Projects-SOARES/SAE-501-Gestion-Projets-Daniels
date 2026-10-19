<?php

namespace App\Tests\Functional;

use App\Entity\Parametre;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Inscription — validation du compte par e-mail (spec-validation-compte) :
 * compte créé non validé + e-mail de validation (lien /valider/{token},
 * usage unique) + page d'attente, confinement des non validés (y compris
 * reconnexion et /admin), renvoi (cooldown anti-spam, délai jamais prolongé),
 * purge des comptes expirés (commande planifiée + contrôle à l'accès, puis
 * réinscription), réglages « parametre » (délai / cooldown, défauts 14 j /
 * 60 s), lien « Mot de passe oublié ? » sur /connexion — matrice I/O de la
 * spec.
 *
 * La base app_test persiste entre exécututions : les fixtures portent des
 * identifiants uniques par run, les assertions de dates sont en delta, et le
 * tearDown nettoie ses propres comptes ainsi que les lignes « parametre »
 * touchées (les autres classes de tests comptent sur les défauts). Les
 * assertions d'e-mail se font AVANT toute nouvelle demande HTTP : à chaque
 * demande, le kernel réinitialise ses services kernel.reset (dont le journal
 * du mailer), et les fixtures créées avant une demande sont rechargées par
 * refind() avant réutilisation (le Registry Doctrine est lui aussi réinitialisé).
 */
final class ValidationCompteTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'mot-de-passe-test-1';

    /**
     * Clés de réglage manipulées par ce test (nettoyées en tearDown).
     */
    private const CLES = ['validation_delai_jours', 'validation_renvoi_cooldown'];

    private KernelBrowser $client;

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
        // effectives retombent sur leurs défauts (les autres classes de
        // tests comptent sur ces défauts).
        foreach (self::CLES as $cle) {
            $em->createQuery('DELETE FROM App\Entity\Parametre p WHERE p.cle = :cle')
                ->setParameter('cle', $cle)
                ->execute();
        }

        $em->clear();
    }

    // --- REGISTER ---------------------------------------------------------

    public function testRegistrationCreatesAnUnvalidatedAccountAndSendsTheValidationEmail(): void
    {
        ['email' => $email, 'token' => $token, 'user' => $user] = $this->register('Nouveau', 'Inscrit');

        // PRG vers la page d'attente — jamais l'app.
        $this->assertResponseRedirects('/attente-validation');

        // Compte NON validé, token de l'e-mail posé, expiration ≈ +14 j
        // (défaut de « validation_delai_jours »), aucun renvoi encore.
        $user = $this->refind($user);
        $this->assertFalse($user->isValide());
        $this->assertNull($user->getDateValidation());
        $this->assertSame($token, $user->getTokenValidation());
        $this->assertNull($user->getDateDernierRenvoi());

        // La différence en secondes se calcule sur les heures « murales »
        // stockées en base (naives) : on réinterprète chaque date en UTC
        // avant de les comparer pour que le delta reste stable même si la
        // fenêtre traverse un changement d'heure (ex. le passage à
        // l'heure d'hiver du 2026-10-25 pour Europe/Berlin : un delta en
        // horloges absolues ferait apparaître 14 j + 1 h au lieu de 14 j).
        $duree = $this->dureeMurale($user->getDateInscription(), $user->getDateValidationExpiration());
        $this->assertGreaterThan(14 * 86400 - 120, $duree, 'Le délai de validation par défaut est trop court.');
        $this->assertLessThan(14 * 86400 + 120, $duree, 'Le délai de validation par défaut est trop long.');

        // La page d'attente affiche l'e-mail envoyé, l'échéance et le
        // bouton « Renvoyer ».
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-subtitle', $email);
        $this->assertSelectorExists('.validation-expiration');
        $this->assertSame(1, $crawler->selectButton("Renvoyer l'e-mail de validation")->count());
        // Le formulaire « Renvoyer » porte le CSRF stateless « submit » (le
        // 2e champ _csrf_token du layout est celui de la déconnexion).
        $this->assertArrayHasKey('_csrf_token', $crawler->selectButton("Renvoyer l'e-mail de validation")->form()->getPhpValues());
    }

    public function testValidationWindowHonorsTheParameter(): void
    {
        // Réglage en base : appliqué aux inscriptions suivantes.
        $this->setParametre('validation_delai_jours', '2');

        ['user' => $user] = $this->register('Deux', 'Jours');

        $user = $this->refind($user);
        $duree = $this->dureeMurale($user->getDateInscription(), $user->getDateValidationExpiration());
        $this->assertGreaterThan(2 * 86400 - 120, $duree, 'Le délai paramétré est trop court.');
        $this->assertLessThan(2 * 86400 + 120, $duree, 'Le délai paramétré est trop long.');
    }

    // --- RESEND -----------------------------------------------------------

    public function testResendRotatesTheTokenWithoutExtendingTheDeadline(): void
    {
        ['token' => $ancienToken, 'user' => $user] = $this->register('Renvoi', 'Token');

        $user = $this->refind($user);
        $ancienneExpiration = $user->getDateValidationExpiration()->getTimestamp();

        $nouveauToken = $this->resendEtToken();
        $this->assertNotSame($ancienToken, $nouveauToken, "Le renvoi doit invalider l'ancien token.");

        // AC : l'ancien token est invalidé et date_validation_expiration est
        // INCHANGÉE (le délai n'est jamais prolongé par un renvoi).
        $user = $this->refind($user);
        $this->assertSame($nouveauToken, $user->getTokenValidation());
        $this->assertSame($ancienneExpiration, $user->getDateValidationExpiration()->getTimestamp(), 'Le renvoi ne doit pas prolonger le délai de validation.');

        // Cooldown relancé (date_dernier_renvoi ≈ maintenant).
        $ecoule = (new \DateTimeImmutable())->getTimestamp() - $user->getDateDernierRenvoi()->getTimestamp();
        $this->assertGreaterThan(-120, $ecoule);
        $this->assertLessThan(120, $ecoule);
    }

    public function testResendCooldownDefaultsToSixtySeconds(): void
    {
        ['user' => $user] = $this->register('Cooldown', 'Defaut');

        // Premier renvoi (aucun renvoi précédent) : accepté.
        $token = $this->resendEtToken();

        // Second renvoi immédiat : refusé (« patientez »), aucun e-mail,
        // token inchangé.
        $this->resendRefusee();
        $this->assertSame($token, $this->refind($user)->getTokenValidation());

        // 45 s écoulées : toujours refusé — le défaut est bien 60 s et non
        // moins.
        $this->deplacerDernierRenvoi($user, '-45 seconds');
        $this->resendRefusee();

        // 90 s écoulées : accepté.
        $this->deplacerDernierRenvoi($user, '-90 seconds');
        $nouveauToken = $this->resendEtToken();
        $this->assertNotSame($token, $nouveauToken);
    }

    public function testResendCooldownHonorsTheParameter(): void
    {
        // Réglage en base : cooldown de 300 s.
        $this->setParametre('validation_renvoi_cooldown', '300');

        ['user' => $user] = $this->register('Cooldown', 'Parametre');
        $token = $this->resendEtToken();

        // 90 s écoulées : refusé (90 < 300) — alors que le défaut (60 s)
        // aurait accepté.
        $this->deplacerDernierRenvoi($user, '-90 seconds');
        $this->resendRefusee();
        $this->assertSame($token, $this->refind($user)->getTokenValidation());

        // 310 s écoulées : accepté.
        $this->deplacerDernierRenvoi($user, '-310 seconds');
        $this->assertNotSame($token, $this->resendEtToken());
    }

    // --- WAITING (confinement) --------------------------------------------

    public function testUnvalidatedAccountIsConfinedToTheWaitingPageEvenAfterRelogin(): void
    {
        ['email' => $email, 'user' => $user] = $this->register('Confiné', 'Page');

        // « Accès quelconque en non validé → page d'attente » : jamais
        // l'app (ni les pages publiques, ni /admin).
        foreach (['/home', '/kanban', '/sprints', '/roadmap', '/sitemap', '/mentions-legales', '/connexion', '/mot-de-passe-oublie', '/admin'] as $chemin) {
            $this->client->request('GET', $chemin);
            $this->assertResponseRedirects('/attente-validation', message: sprintf('« %s » doit ramener à la page d\'attente.', $chemin));
        }

        // Déconnexion (libre) puis reconnexion : la page d'attente reste le
        // seul horizon du compte non validé.
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->client->submit($crawler->selectButton('Se déconnecter')->form());
        $this->assertResponseRedirects();

        $crawler = $this->client->request('GET', '/connexion');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => $email,
            'password' => self::PASSWORD,
        ]);
        // Le login aboutit (le compte non validé est connectable)…
        $this->assertResponseRedirects();
        // …mais toute requête ramène à la page d'attente.
        $this->client->request('GET', '/home');
        $this->assertResponseRedirects('/attente-validation');
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-subtitle', $email);
        $this->assertSame(1, $crawler->selectButton("Renvoyer l'e-mail de validation")->count());
    }

    // --- VALIDATE ---------------------------------------------------------

    public function testValidationLinkValidatesTheAccountOnceAndGrantsAccess(): void
    {
        ['user' => $user, 'token' => $token] = $this->register('Valide', 'Compte');

        // Le lien valide le compte et ouvre l'app (connexion immédiate).
        $this->client->request('GET', '/valider/'.$token);
        $this->assertResponseRedirects('/home');

        $crawler = $this->client->request('GET', '/home');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.user-name', 'Valide Compte');

        // Compte validé, token vidé (usage unique).
        $user = $this->refind($user);
        $this->assertTrue($user->isValide());
        $this->assertNotNull($user->getDateValidation());
        $this->assertNull($user->getTokenValidation());

        // Usage unique : le même lien est désormais invalide.
        $this->client->request('GET', '/valider/'.$token);
        $this->assertResponseRedirects('/home');
        $crawler = $this->client->request('GET', '/home');
        $this->assertSelectorTextContains('.flash-message', 'invalide');
    }

    public function testStaleValidationLinkFallsBackOnTheWaitingPageWithResendPossible(): void
    {
        ['token' => $ancienToken] = $this->register('Lien', 'Perime');

        // Un renvoi invalide l'ancien token : l'ancien lien est « périmé ».
        $this->resendEtToken();
        // Consommation du flash de succès du renvoi (affiché page d'attente).
        $this->client->request('GET', '/attente-validation');

        $this->client->request('GET', '/valider/'.$ancienToken);
        $this->assertResponseRedirects('/attente-validation');

        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'invalide');

        // « Erreur + retour page d'attente (renvoi possible) ».
        $this->assertSame(1, $crawler->selectButton("Renvoyer l'e-mail de validation")->count());
    }

    public function testUnknownValidationLinkFallsBackOnTheWaitingPage(): void
    {
        // Token inconnu, hors session : erreur + page d'attente (renvoi
        // possible après connexion).
        $this->client->request('GET', '/valider/'.bin2hex(random_bytes(32)));
        $this->assertResponseRedirects('/attente-validation');

        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'invalide');
        $this->assertSelectorExists('a[href="/connexion"]');
    }

    // --- EXPIRY (purge) ---------------------------------------------------

    public function testExpiredAccountIsPurgedOnAccessAndTheAddressCanBeRegisteredAgain(): void
    {
        ['email' => $email, 'user' => $user] = $this->register('Expiré', 'Delai');
        // Consommation du flash d'inscription (affiché page d'attente).
        $this->client->request('GET', '/attente-validation');

        // Délai de validation expiré (delta : bien dans le passé).
        $user = $this->refind($user);
        $id = $user->getId();
        $user->setDateValidationExpiration(new \DateTimeImmutable('-1 day'));
        $this->entityManager()->flush();

        // Contrôle à l'accès en secours : purge physique + retour à
        // l'inscription (« se réinscrire »).
        $this->client->request('GET', '/home');
        $this->assertResponseRedirects('/inscription');
        $crawler = $this->client->request('GET', '/inscription');
        $this->assertSelectorTextContains('.flash-message', 'supprimé');
        $this->assertNull($this->findUser($id), "Le compte expiré aurait dû être supprimé à l'accès.");

        // « Plus de renvoi possible (se réinscrire) » : la même adresse est
        // de nouveau inscriptible.
        ['user' => $nouveau] = $this->register('Réinscrit', 'Delai', $email);
        $this->assertNotSame($id, $nouveau->getId());
    }

    public function testExpiredAccountCannotLogInAndIsPurged(): void
    {
        $user = $this->createUser(false);
        $user->setDateValidationExpiration(new \DateTimeImmutable('-1 day'));
        $this->entityManager()->flush();

        // Connexion refusée (user_checker) avec le message dédié, et purge
        // de secours du compte.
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
        // Compte expiré non validé : supprimé. Frais non validé et expiré
        // mais validé : conservés.
        $expiré = $this->createUser(false);
        $expiré->setDateValidationExpiration(new \DateTimeImmutable('-1 day'));

        $frais = $this->createUser(false);
        $frais->setDateValidationExpiration(new \DateTimeImmutable('+1 day'));

        $validé = $this->createUser(true);
        $validé->setDateValidationExpiration(new \DateTimeImmutable('-1 day'));

        $this->entityManager()->flush();

        // Dry-run : le compte est listé, rien n'est supprimé.
        $tester = $this->commandTester();
        $tester->execute(['--dry-run' => true]);
        $this->assertStringContainsString($expiré->getEmail(), $tester->getDisplay());
        $this->assertNotNull($this->findUser($expiré->getId()), 'Le dry-run ne doit rien supprimer.');

        // Exécution : seul le compte expiré non validé disparaît.
        $tester->execute([]);
        $this->assertNull($this->findUser($expiré->getId()));
        $this->assertNotNull($this->findUser($frais->getId()), 'Le compte encore dans les délais doit être conservé.');
        $this->assertNotNull($this->findUser($validé->getId()), 'Un compte validé ne doit jamais être purgé.');
    }

    // --- LOGIN_RESET_LINK -------------------------------------------------

    public function testLoginPageShowsThePasswordResetLink(): void
    {
        $crawler = $this->client->request('GET', '/connexion');

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('a[href="/mot-de-passe-oublie"]')->count());
        $this->assertSelectorTextContains('a[href="/mot-de-passe-oublie"]', 'Mot de passe oublié');
    }

    // --- Helpers ----------------------------------------------------------

    /**
     * POST /inscription : retourne l'e-mail, le token de l'e-mail de
     * validation et le compte créé.
     *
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

        // L'e-mail est parti avec le lien : l'assert se fait avant la
        // moindre nouvelle demande HTTP (le kernel.reset entre les requêtes
        // vide le journal du mailer). Le lien est absolu (http(s)://…) : le
        // regex exige le schéma — le groupe « token » capture le token
        // (32 octets = 64 hex).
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

    /**
     * POST « Renvoyer » depuis la page d'attente : renvoie le nouveau token
     * posé en base (lu sur le nouvel e-mail envoyé).
     */
    private function resendEtToken(): string
    {
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->client->submit($crawler->selectButton("Renvoyer l'e-mail de validation")->form());
        $this->assertResponseRedirects('/attente-validation');

        // Avant toute nouvelle demande (le kernel.reset entre les requêtes).
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        $this->assertTrue(
            preg_match('~https?://\S+/valider/(?P<token>[a-f0-9]{64})~', (string) $mail->getTextBody(), $matches) > 0,
            "L'e-mail de renvoi ne contient pas un lien absolu.",
        );

        return $matches['token'];
    }

    /**
     * POST « Renvoyer » refusé par le cooldown : message d'attente, aucun
     * e-mail, token inchangé (vérifié par les tests appelants).
     */
    private function resendRefusee(): void
    {
        $crawler = $this->client->request('GET', '/attente-validation');
        $this->client->submit($crawler->selectButton("Renvoyer l'e-mail de validation")->form());
        $this->assertResponseRedirects('/attente-validation');

        // Avant toute nouvelle demande : aucun e-mail n'est parti.
        self::assertEmailCount(0);

        $crawler = $this->client->request('GET', '/attente-validation');
        $this->assertSelectorTextContains('.flash-message', 'Patientez');
    }

    /**
     * Déplace date_dernier_renvoi dans le passé (simulation du cooldown
     * écoulé, sans attendre réellement les secondes).
     */
    private function deplacerDernierRenvoi(Utilisateur $user, string $relative): void
    {
        $user = $this->refind($user);
        $user->setDateDernierRenvoi(new \DateTimeImmutable($relative));
        $this->entityManager()->flush();
    }

    /**
     * Durée en secondes entre deux dates stockées en heures « murales »
     * naives (DATETIME sans fuseau) : chaque date est réinterprétée en UTC
     * avant comparaison — le delta reste alors insensible aux changements
     * d'heure traversés par la fenêtre (un delta en horloges absolues
     * « dériverait » d'une heure si la fenêtre traversait le passage à
     * l'heure d'hiver/été de la machine de test).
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
     * L'état en base du compte (null s'il a été supprimé — purge).
     */
    private function findUser(int $id): ?Utilisateur
    {
        $em = $this->entityManager();
        $em->clear();

        return $em->find(Utilisateur::class, $id);
    }

    /**
     * Enregistre un réglage dans la table « parametre » (nettoyé en
     * tearDown) — le comportement doit honorer la valeur stockée.
     */
    private function setParametre(string $cle, string $valeur): void
    {
        $em = $this->entityManager();
        $em->persist((new Parametre())->setCle($cle)->setValeur($valeur));
        $em->flush();
    }

    /**
     * Le testeur de la commande de purge planifiée (le nom vient de
     * l'attribut #[AsCommand]).
     */
    private function commandTester(): CommandTester
    {
        $application = new Application($this->client->getKernel());
        $application->setAutoExit(false);

        return new CommandTester($application->find('app:purge-comptes-non-valides'));
    }

    // --- Fixtures ---------------------------------------------------------

    /**
     * Utilisateur de test (email unique par run), enregistré dans les ids à
     * nettoyer. Non validé par défaut : token posé et délai de validation
     * courant (les dates sont ajustées par les tests appelants).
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
