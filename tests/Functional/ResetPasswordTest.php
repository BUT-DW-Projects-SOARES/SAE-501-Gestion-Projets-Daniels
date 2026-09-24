<?php

namespace App\Tests\Functional;

use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Auto-service « mot de passe oublié » (/mot-de-passe-oublie +
 * /reset-mot-de-passe/{token}) : e-mail de réinitialisation (token 1 h,
 * usage unique, lien absolu), nouveau mot de passe ≥ 8 posé par
 * l'utilisateur, réponse toujours générique (aucune révélation d'existence
 * de compte — compte inconnu ou bloqué : même message, aucun e-mail).
 *
 * La base app_test persiste entre exécututions : les fixtures portent des
 * identifiants uniques par run et le tearDown nettoie ses propres comptes.
 */
final class ResetPasswordTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'ancien-mot-de-passe-1';
    private const NEW_PASSWORD = 'nouveau-mot-de-passe-1';

    private KernelBrowser $client;

    private Utilisateur $user;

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

        $this->user = $this->createUser();
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();

        foreach ($this->userIds as $id) {
            $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }

        $em->clear();
    }

    public function testForgotPasswordSendsTheResetEmailForAnActiveAccount(): void
    {
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('form input[type="email"][name="email"]')->count());
        $this->assertSame(1, $crawler->filter('form input[type="hidden"][name="_csrf_token"]')->count());

        $this->client->submit($crawler->selectButton("Recevoir l'e-mail de réinitialisation")->form(), [
            'email' => $this->user->getEmail(),
        ]);
        $this->assertResponseRedirects('/mot-de-passe-oublie');

        // L'e-mail est parti avec le lien : l'assert se fait avant la
        // moindre nouvelle demande HTTP — avant chaque requête, le kernel
        // relance ses services tagués kernel.reset, et le listener
        // MailerAssertions y perd ses e-mails enregistrés.
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailAddressContains($mail, 'to', $this->user->getEmail());
        self::assertEmailSubjectContains($mail, 'Réinitialisation de votre mot de passe — SAE501');
        // Le lien est absolu (http(s)://…) : le regex exige donc le schéma —
        // le groupe « lien » capture l'URL complète, le groupe « token » le
        // token (32 octets = 64 hex).
        $this->assertTrue(
            preg_match('~(?P<lien>https?://\S+reset-mot-de-passe/(?P<token>[a-f0-9]{64}))~', (string) $mail->getTextBody(), $matches) > 0,
            'L\'e-mail de réinitialisation ne contient pas un lien absolu.',
        );

        // Message générique affiché.
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertSelectorTextContains('.flash-message', 'Si un compte existe pour cette adresse');

        // Le token du lien est celui posé en base, expiration ≈ +1 h.
        $this->user = $this->refind($this->user);
        $this->assertSame($matches['token'], $this->user->getTokenReinitialisation());
        $expiration = $this->user->getDateReinitialisationExpiration();
        $this->assertNotNull($expiration);
        // DateInterval::format('%s') ne rend que la composante secondes
        // (0-59), pas la durée totale : la différence en secondes se
        // calcule sur les timestamps.
        $ecart = $expiration->getTimestamp() - (new \DateTimeImmutable())->getTimestamp();
        $this->assertGreaterThan(3540, $ecart, 'Le token expire trop tôt.');
        $this->assertLessThan(3660, $ecart, 'Le token expire trop tard.');
    }

    public function testForgotPasswordIsGenericForUnknownAndBlockedAccounts(): void
    {
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');

        // E-mail inconnu : message générique, aucun e-mail, aucun compte
        // créé.
        $this->client->submit($crawler->selectButton("Recevoir l'e-mail de réinitialisation")->form(), [
            'email' => 'inconnu.'.$this->runId.'@example.com',
        ]);
        $this->assertResponseRedirects('/mot-de-passe-oublie');
        // Avant toute nouvelle demande (le kernel reset entre les
        // requêtes) : si un e-mail avait été envoyé, il serait ici.
        self::assertEmailCount(0);
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertSelectorTextContains('.flash-message', 'Si un compte existe pour cette adresse');
        $this->assertNull($this->entityManager()->getRepository(Utilisateur::class)->findOneByEmail('inconnu.'.$this->runId.'@example.com'));

        // Compte bloqué : même message générique, aucun e-mail, aucun
        // token posé.
        $bloque = $this->createUser();
        $bloque->setBloque(true);
        $this->entityManager()->flush();

        $this->client->submit($crawler->filter('form')->form(), [
            'email' => $bloque->getEmail(),
        ]);
        $this->assertResponseRedirects('/mot-de-passe-oublie');
        self::assertEmailCount(0);
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertSelectorTextContains('.flash-message', 'Si un compte existe pour cette adresse');
        $this->assertNull($this->refind($bloque)->getTokenReinitialisation());
    }

    public function testForgotPasswordWithAnInvalidEmailFormatIsRejected(): void
    {
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');

        $this->client->submit($crawler->selectButton("Recevoir l'e-mail de réinitialisation")->form(), [
            'email' => 'pas-un-email',
        ]);

        // Le format est refusé avant toute consultation de la base : erreur
        // de champ affichée (422 — Turbo jette les réponses 200 des
        // soumissions non GET sans redirection), aucun e-mail envoyé.
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', "L'adresse e-mail n'est pas valide.");
        self::assertEmailCount(0);
    }

    public function testValidTokenAllowsSettingANewPassword(): void
    {
        $token = $this->requestResetEmail();

        // Le lien valide affiche le formulaire « nouveau mot de passe ».
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $crawler->filter('form input[type="password"]')->count());

        // Le nouveau mot de passe (≥ 8) est posé, le token est vidé,
        // redirection /connexion + flash.
        $this->client->submit($crawler->filter('form')->form(), [
            'plainPassword' => ['first' => self::NEW_PASSWORD, 'second' => self::NEW_PASSWORD],
        ]);
        $this->assertResponseRedirects('/connexion');
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSelectorTextContains('.flash-message', 'Votre mot de passe a été réinitialisé');

        $this->user = $this->refind($this->user);
        $this->assertNull($this->user->getTokenReinitialisation());
        $this->assertNull($this->user->getDateReinitialisationExpiration());

        // L'ancien mot de passe est refusé, le nouveau est accepté.
        $this->login($this->user->getEmail(), self::PASSWORD, refuse: true);
        $this->login($this->user->getEmail(), self::NEW_PASSWORD);

        // Usage unique : le lien d'origine est désormais mort.
        $this->logout();
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());
    }

    public function testPostOnAConsumedTokenIsRefusedWithoutChangingThePassword(): void
    {
        $token = $this->requestResetEmail();

        // Le token est consommé : le nouveau mot de passe est posé via le
        // formulaire du lien.
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->client->submit($crawler->filter('form')->form(), [
            'plainPassword' => ['first' => self::NEW_PASSWORD, 'second' => self::NEW_PASSWORD],
        ]);
        $this->assertResponseRedirects('/connexion');

        // Re-validation du token au POST : POST direct sur le lien déjà
        // consommé, avec un payload de formulaire valide et le token CSRF
        // « submit » lu sur la page « mot de passe oublié » (token id
        // partagé par tous les formulaires). La re-vérification du token
        // doit rejeter le POST avant toute écriture, même si le
        // formulaire est valide.
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $valeurs = $crawler->filter('form')->form()->getPhpValues();
        $valeurs['plainPassword'] = ['first' => 'attaquant-nouveau-1', 'second' => 'attaquant-nouveau-1'];

        $crawler = $this->client->request('POST', '/reset-mot-de-passe/'.$token, $valeurs);
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());

        // Aucun mot de passe n'a changé : le payload d'attaquant n'a pas
        // été posé, le mot de passe défini via le token consommé est
        // toujours en vigueur.
        $this->user = $this->refind($this->user);
        $this->assertSame(self::NEW_PASSWORD, $this->comparePassword($this->user));
    }

    public function testShortPasswordIsRejectedByTheForm(): void
    {
        $token = $this->requestResetEmail();

        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->client->submit($crawler->filter('form')->form(), [
            'plainPassword' => ['first' => 'court-7', 'second' => 'court-7'],
        ]);

        // Repli doux sur la page du lien avec l'erreur de champ ; le
        // compte n'a pas changé. Code 422 : Turbo jette les réponses 200
        // des soumissions non GET sans redirection, l'erreur serait
        // invisible (cf. contrôleur).
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', '8 caractères');
        $this->assertSame(self::PASSWORD, $this->comparePassword($this->refind($this->user)));
    }

    public function testExpiredTokenIsRefused(): void
    {
        $token = $this->requestResetEmail();

        // Le token est expiré (expiration passée en base).
        $this->user = $this->refind($this->user);
        $this->user->setDateReinitialisationExpiration(new \DateTimeImmutable('-1 minute'));
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());
    }

    public function testUsedAndUnknownTokensAreRefused(): void
    {
        $token = $this->requestResetEmail();

        // Token inconnu : lien refusé, sans formulaire.
        $inconnu = bin2hex(random_bytes(32));
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$inconnu);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());

        // Le token valide n'a pas été consommé par la requête précédente :
        // après usage, il est refusé comme le cas « expiré ».
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form')->form(), [
            'plainPassword' => ['first' => self::NEW_PASSWORD, 'second' => self::NEW_PASSWORD],
        ]);
        $this->assertResponseRedirects('/connexion');

        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
    }

    public function testResetLinkIsRefusedForABlockedAccount(): void
    {
        $token = $this->requestResetEmail();

        // Le compte est bloqué après l'envoi : le lien est refusé.
        $this->user = $this->refind($this->user);
        $this->user->setBloque(true);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());
    }

    // --- Helpers ----------------------------------------------------------

    /**
     * Déclenche l'envoi de l'e-mail de réinitialisation du compte de test
     * et renvoie le token posé en base.
     */
    private function requestResetEmail(): string
    {
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->client->submit($crawler->selectButton("Recevoir l'e-mail de réinitialisation")->form(), [
            'email' => $this->user->getEmail(),
        ]);
        $this->assertResponseRedirects('/mot-de-passe-oublie');

        $this->user = $this->refind($this->user);
        $token = $this->user->getTokenReinitialisation();
        $this->assertNotNull($token, 'Le token n\'a pas été posé en base.');

        return $token;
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

    /**
     * Le mot de passe en clair compatible avec le hash stocké (ou null si
     * aucun des deux ne correspond) — sert à vérifier qu'aucun mdp n'a
     * été changé.
     */
    private function comparePassword(Utilisateur $user): ?string
    {
        $hasher = self::getContainer()->get('security.user_password_hasher');

        if ($hasher->isPasswordValid($user, self::PASSWORD)) {
            return self::PASSWORD;
        }
        if ($hasher->isPasswordValid($user, self::NEW_PASSWORD)) {
            return self::NEW_PASSWORD;
        }

        return null;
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

    private function createUser(): Utilisateur
    {
        $em = $this->entityManager();
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $user = new Utilisateur();
        $user->setEmail(sprintf('reset.%s.%s@example.com', $this->runId, bin2hex(random_bytes(4))));
        $user->setMotDePasse($hasher->hashPassword($user, self::PASSWORD));
        $user->setPrenom('Reset');
        $user->setNom('Users'.$this->runId);
        $user->setRoles([Utilisateur::ROLE_MEMBRE]);
        $user->setDateInscription(new \DateTimeImmutable());
        $em->persist($user);
        $em->flush();
        $this->userIds[] = $user->getId();

        return $user;
    }
}
