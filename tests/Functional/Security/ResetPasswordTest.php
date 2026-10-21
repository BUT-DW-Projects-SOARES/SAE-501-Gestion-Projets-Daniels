<?php

namespace App\Tests\Functional\Security;

use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Mot de passe oublié" : e-mail de réinitialisation (token 1 h, usage unique, lien absolu),
 * réponse toujours générique (compte inconnu ou bloqué : aucun e-mail).
 */
final class ResetPasswordTest extends WebTestCase
{
    use MailerAssertionsTrait;

    private const PASSWORD = 'ancien-mot-de-passe-1';
    private const NEW_PASSWORD = 'nouveau-mot-de-passe-1';

    private KernelBrowser $client;

    private Utilisateur $user;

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

        // Assert avant toute nouvelle demande HTTP : le kernel.reset entre les requêtes vide le journal du mailer.
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailAddressContains($mail, 'to', $this->user->getEmail());
        self::assertEmailSubjectContains($mail, 'Réinitialisation de votre mot de passe (SAE501)');
        $this->assertTrue(
            preg_match('~(?P<lien>https?://\S+reset-mot-de-passe/(?P<token>[a-f0-9]{64}))~', (string) $mail->getTextBody(), $matches) > 0,
            'L\'e-mail de réinitialisation ne contient pas un lien absolu.',
        );

        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertSelectorTextContains('.flash-message', 'Si un compte existe pour cette adresse');

        $this->user = $this->refind($this->user);
        $this->assertSame($matches['token'], $this->user->getTokenReinitialisation());
        $expiration = $this->user->getDateReinitialisationExpiration();
        $this->assertNotNull($expiration);
        // DateInterval::format('%s') rend la composante secondes (0-59), pas la durée totale : on compare les timestamps.
        $ecart = $expiration->getTimestamp() - (new \DateTimeImmutable())->getTimestamp();
        $this->assertGreaterThan(3540, $ecart, 'Le token expire trop tôt.');
        $this->assertLessThan(3660, $ecart, 'Le token expire trop tard.');
    }

    public function testForgotPasswordIsGenericForUnknownAndBlockedAccounts(): void
    {
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');

        $this->client->submit($crawler->selectButton("Recevoir l'e-mail de réinitialisation")->form(), [
            'email' => 'inconnu.'.$this->runId.'@example.com',
        ]);
        $this->assertResponseRedirects('/mot-de-passe-oublie');
        // Avant toute nouvelle demande : le kernel.reset viderait le journal du mailer.
        self::assertEmailCount(0);
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertSelectorTextContains('.flash-message', 'Si un compte existe pour cette adresse');
        $this->assertNull($this->entityManager()->getRepository(Utilisateur::class)->findOneByEmail('inconnu.'.$this->runId.'@example.com'));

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

        // Refus avant toute consultation de la base (422 : Turbo jette les 200 de soumission non GET).
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', "L'adresse e-mail n'est pas valide.");
        self::assertEmailCount(0);
    }

    public function testValidTokenAllowsSettingANewPassword(): void
    {
        $token = $this->requestResetEmail();

        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $crawler->filter('form input[type="password"]')->count());

        $this->client->submit($crawler->filter('form')->form(), [
            'plainPassword' => ['first' => self::NEW_PASSWORD, 'second' => self::NEW_PASSWORD],
        ]);
        $this->assertResponseRedirects('/connexion');
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSelectorTextContains('.flash-message', 'Votre mot de passe a été réinitialisé');

        $this->user = $this->refind($this->user);
        $this->assertNull($this->user->getTokenReinitialisation());
        $this->assertNull($this->user->getDateReinitialisationExpiration());

        $this->login($this->user->getEmail(), self::PASSWORD, refuse: true);
        $this->login($this->user->getEmail(), self::NEW_PASSWORD);

        $this->logout();
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());
    }

    public function testPostOnAConsumedTokenIsRefusedWithoutChangingThePassword(): void
    {
        $token = $this->requestResetEmail();

        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->client->submit($crawler->filter('form')->form(), [
            'plainPassword' => ['first' => self::NEW_PASSWORD, 'second' => self::NEW_PASSWORD],
        ]);
        $this->assertResponseRedirects('/connexion');

        // POST direct sur le lien consommé, payload valide + token CSRF "submit" lu sur la page "mot de passe oublié"
        // (id partagé par tous les formulaires) : le token doit être re-vérifié avant toute écriture.
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $valeurs = $crawler->filter('form')->form()->getPhpValues();
        $valeurs['plainPassword'] = ['first' => 'attaquant-nouveau-1', 'second' => 'attaquant-nouveau-1'];

        $crawler = $this->client->request('POST', '/reset-mot-de-passe/'.$token, $valeurs);
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());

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

        // 422 : Turbo jette les réponses 200 des soumissions non GET sans redirection.
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', '8 caractères');
        $this->assertSame(self::PASSWORD, $this->comparePassword($this->refind($this->user)));
    }

    public function testExpiredTokenIsRefused(): void
    {
        $token = $this->requestResetEmail();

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

        $inconnu = bin2hex(random_bytes(32));
        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$inconnu);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());

        // Le token valide est refusé après usage, comme l'expiré.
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

        $this->user = $this->refind($this->user);
        $this->user->setBloque(true);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/reset-mot-de-passe/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'invalide, expiré ou déjà utilisé');
        $this->assertSame(0, $crawler->filter('form input[type="password"]')->count());
    }

    // Helpers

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
