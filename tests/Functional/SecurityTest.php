<?php

namespace App\Tests\Functional;

use App\Entity\Utilisateur;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Parcours de connexion (CDC parcours n°1) : page publique, authentification
 * par le firewall form_login, protection des pages app, 403 admin, déconnexion.
 */
final class SecurityTest extends WebTestCase
{
    private const MEMBER_EMAIL = 'membre.test@example.com';
    private const MEMBER_PASSWORD = 'test-mot-de-passe-123';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        $this->ensureTestUser();
    }

    /**
     * Utilisateur de test, créé une seule fois (la base app_test est dédiée
     * aux tests) : un simple membre, pas de rôle admin.
     */
    private function ensureTestUser(): void
    {
        $container = self::getContainer();
        $em = $container->get('doctrine')->getManager();
        $repo = $em->getRepository(Utilisateur::class);

        if (null !== $repo->findOneByEmail(self::MEMBER_EMAIL)) {
            return;
        }

        $user = new Utilisateur();
        $user->setEmail(self::MEMBER_EMAIL);
        $user->setMotDePasse($container->get('security.user_password_hasher')->hashPassword($user, self::MEMBER_PASSWORD));
        $user->setNom('Test');
        $user->setPrenom('Membre');
        $user->setRoles(['ROLE_MEMBRE']);
        $user->setDateInscription(new \DateTimeImmutable());

        $em->persist($user);
        $em->flush();
    }

    /**
     * Connecte l'utilisateur membre avec le formulaire de /connexion.
     */
    private function loginMember(): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSame(1, $crawler->filter('form')->count());

        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => self::MEMBER_EMAIL,
            'password' => self::MEMBER_PASSWORD,
        ]);

        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));
    }

    public function testLoginPageIsPublicAndRendersTheForm(): void
    {
        $crawler = $this->client->request('GET', '/connexion');

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('form input[type="email"][name="email"]')->count());
        $this->assertSame(1, $crawler->filter('form input[type="password"][name="password"]')->count());
        $this->assertSame(1, $crawler->filter('form input[type="hidden"][name="_csrf_token"]')->count());
    }

    public function testProtectedPageRedirectsTheAnonymousUserToLogin(): void
    {
        $this->client->request('GET', '/home');

        $this->assertResponseRedirects();
        $this->assertStringContainsString('connexion', $this->client->getResponse()->headers->get('Location'));
    }

    public function testPublicSitePagesStayAccessibleWithoutAccount(): void
    {
        $this->client->request('GET', '/sitemap');
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/mentions-legales');
        $this->assertResponseIsSuccessful();
    }

    public function testLoginWithInvalidCredentialsShowsAnError(): void
    {
        $crawler = $this->client->request('GET', '/connexion');

        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => self::MEMBER_EMAIL,
            'password' => 'mauvais-mot-de-passe',
        ]);

        // Repli doux sur la page de connexion avec le message d'erreur.
        $this->assertResponseRedirects();
        $this->assertStringContainsString('connexion', $this->client->getResponse()->headers->get('Location'));

        $crawler = $this->client->request('GET', '/connexion');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.login-error');
    }

    public function testLoginWithValidCredentialsThenProtectedPageIsAccessible(): void
    {
        $this->loginMember();

        $crawler = $this->client->request('GET', '/home');
        $this->assertResponseIsSuccessful();

        // Le nom de l'utilisateur est affiché dans le header.
        $this->assertSelectorTextContains('.user-name', 'Membre Test');
    }

    public function testAdminSectionIsForbiddenForNonAdminUsers(): void
    {
        $this->loginMember();

        $this->client->request('GET', '/admin');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testLogoutDestroysTheSession(): void
    {
        $this->loginMember();

        // Le formulaire de déconnexion (header) porte le token CSRF « logout ».
        $crawler = $this->client->request('GET', '/home');
        $this->assertSame(1, $crawler->filter('form input[type="hidden"][name="_csrf_token"]')->count());

        $this->client->submit($crawler->selectButton('Se déconnecter')->form());
        $this->assertResponseRedirects();

        // La session est invalide : la page app n'est plus accessible.
        $this->client->request('GET', '/home');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('connexion', $this->client->getResponse()->headers->get('Location'));
    }

    public function testLoginPageRedirectionsWhenAlreadyConnected(): void
    {
        $this->loginMember();

        $this->client->request('GET', '/connexion');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));
    }
}
