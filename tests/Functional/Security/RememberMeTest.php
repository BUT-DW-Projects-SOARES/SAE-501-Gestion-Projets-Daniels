<?php

namespace App\Tests\Functional\Security;

use App\Entity\Utilisateur;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * Case "Se souvenir de moi" : la session survit à la fermeture du navigateur.
 */
final class RememberMeTest extends WebTestCase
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
     * Membre de test, la base app_test persiste entre exécututions.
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
        $user->setRoles([Utilisateur::ROLE_MEMBRE]);
        $user->setDateInscription(new \DateTimeImmutable());

        $em->persist($user);
        $em->flush();
    }

    /**
     * Connexion par le formulaire, la case peut être cochée ou non.
     */
    private function login(bool $rememberMe): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->assertSame(1, $crawler->filter('form')->count());

        $fields = [
            'email' => self::MEMBER_EMAIL,
            'password' => self::MEMBER_PASSWORD,
        ];
        if ($rememberMe) {
            $fields['_remember_me'] = 'on';
        }

        $this->client->submit($crawler->selectButton('Se connecter')->form(), $fields);

        $this->assertResponseRedirects();
        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * Simuler un navigateur neuf: seul le cookie GESTION_REMEMBERME survit.
     */
    private function keepOnlyRememberMeCookie(): void
    {
        $cookie = $this->client->getCookieJar()->get('GESTION_REMEMBERME');
        $this->assertNotNull($cookie);

        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
    }

    /**
     * Le cookie GESTION_REMEMBERME posé (ou effacé) par la dernière réponse.
     */
    private function rememberMeCookieOfLastResponse(): ?HttpCookie
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if ('GESTION_REMEMBERME' === $cookie->getName()) {
                return $cookie;
            }
        }

        return null;
    }

    public function testLoginPageRendersAnUncheckedRememberMeCheckbox(): void
    {
        $crawler = $this->client->request('GET', '/connexion');

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('form input[type="checkbox"][name="_remember_me"]')->count());

        $input = $crawler->filter('form input[type="checkbox"][name="_remember_me"]')->first();
        $this->assertNull($input->attr('checked'));
        $this->assertSame('on', $input->attr('value'));
        $this->assertSelectorTextContains('form label[for="inputRememberMe"]', 'Se souvenir de moi');

        // La case est entre le mot de passe et le bouton de connexion.
        $names = $crawler->filter('form input')->each(static fn (Crawler $node) => $node->attr('name'));
        $position = array_search('_remember_me', $names, true);
        $this->assertNotFalse($position);
        $this->assertSame('password', $names[$position - 1]);
        $this->assertSame('_csrf_token', $names[$position + 1]);
    }

    public function testLoginWithoutTheCheckboxErasesAnyStaleRememberMeCookie(): void
    {
        // Un ancien cookie d'une session précédente doit disparaître.
        $this->client->getCookieJar()->set(new BrowserCookie('GESTION_REMEMBERME', 'ancienne-valeur', null, '/', 'localhost'));

        $this->login(false);

        // Le cookie obsolète est effacé: la réponse en pose un expiré.
        $cookie = $this->rememberMeCookieOfLastResponse();
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isCleared());
        $this->assertNull($this->client->getCookieJar()->get('GESTION_REMEMBERME'));
    }

    public function testAFailedLoginClearsTheRememberMeCookie(): void
    {
        // L'échec de la connexion efface aussi un ancien cookie.
        $this->client->getCookieJar()->set(new BrowserCookie('GESTION_REMEMBERME', 'ancienne-valeur', null, '/', 'localhost'));

        $crawler = $this->client->request('GET', '/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => self::MEMBER_EMAIL,
            'password' => 'mauvais-mot-de-passe',
        ]);

        $this->assertResponseRedirects();
        $this->assertStringContainsString('connexion', $this->client->getResponse()->headers->get('Location'));

        $cookie = $this->rememberMeCookieOfLastResponse();
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isCleared());
        $this->assertNull($this->client->getCookieJar()->get('GESTION_REMEMBERME'));
    }

    public function testLoginWithTheCheckboxSetsTheRememberMeCookie(): void
    {
        $this->login(true);

        $cookie = $this->rememberMeCookieOfLastResponse();

        $this->assertNotNull($cookie);
        $this->assertNotSame('', (string) $cookie->getValue());
        $this->assertSame('/', $cookie->getPath());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertFalse($cookie->isCleared());

        // Durée d'un an (lifetime du bloc remember_me).
        $this->assertGreaterThan(time() + 364 * 86400, $cookie->getExpiresTime());

        $this->assertNotNull($this->client->getCookieJar()->get('GESTION_REMEMBERME'));
    }

    public function testTheApiLoginDoesNotSetTheRememberMeCookie(): void
    {
        // Sans _remember_me dans le corps JSON, aucun cookie GESTION_REMEMBERME.
        $this->client->request(
            'POST',
            '/api/login',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['email' => self::MEMBER_EMAIL, 'password' => self::MEMBER_PASSWORD]),
        );

        $this->assertResponseIsSuccessful();

        // L'endpoint efface toujours un cookie ancien: jamais de cookie vivant.
        $cookie = $this->rememberMeCookieOfLastResponse();
        $this->assertTrue(null === $cookie || $cookie->isCleared());
        $this->assertNull($this->client->getCookieJar()->get('GESTION_REMEMBERME'));
    }

    public function testTheRememberMeCookieAloneKeepsTheUserConnected(): void
    {
        $this->login(true);

        $this->keepOnlyRememberMeCookie();

        $this->client->request('GET', '/home/dashboard');

        // L'utilisateur est connecté: la page est rendue directement, sans redirection.
        $this->assertFalse($this->client->getResponse()->isRedirect());
        while ($this->client->getResponse()->isRedirect()) {
            $this->client->followRedirect();
        }

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.user-name', 'Membre Test');
    }

    public function testTheRememberMeCookieAloneIsRejectedOnTheApi(): void
    {
        $this->login(true);

        $this->keepOnlyRememberMeCookie();

        // L'API exige une vraie session, le remember-me n'y est pas accepté.
        $this->client->request('GET', '/api/projets');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testTheRememberMeCookieAloneIsForbiddenOnTheAdminSection(): void
    {
        $this->login(true);

        $this->keepOnlyRememberMeCookie();

        // Le token remember-me n'est pas "full fledged": le refus est redirigé vers /connexion.
        $this->client->request('GET', '/admin/dashboard');

        $this->assertResponseRedirects();
        $this->assertStringContainsString('connexion', $this->client->getResponse()->headers->get('Location'));
    }

    public function testAForgedRememberMeCookieDoesNotAuthenticate(): void
    {
        $this->client->getCookieJar()->set(new BrowserCookie('GESTION_REMEMBERME', 'fausse-valeur', null, '/', 'localhost'));

        $this->client->request('GET', '/home/dashboard');

        $this->assertResponseRedirects();
        $this->assertStringContainsString('connexion', $this->client->getResponse()->headers->get('Location'));
    }

    public function testABlockedAccountIsNotReauthenticatedFromTheRememberMeCookie(): void
    {
        // Compte dédié (email unique), la base app_test persiste entre exécututions.
        $email = 'bloque.'.bin2hex(random_bytes(4)).'.test@example.com';
        $container = self::getContainer();
        $em = $container->get('doctrine')->getManager();

        $user = new Utilisateur();
        $user->setEmail($email);
        $user->setMotDePasse($container->get('security.user_password_hasher')->hashPassword($user, self::MEMBER_PASSWORD));
        $user->setNom('Test');
        $user->setPrenom('Bloque');
        $user->setRoles([Utilisateur::ROLE_MEMBRE]);
        $user->setDateInscription(new \DateTimeImmutable());
        $em->persist($user);
        $em->flush();

        $crawler = $this->client->request('GET', '/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(), [
            'email' => $email,
            'password' => self::MEMBER_PASSWORD,
            '_remember_me' => 'on',
        ]);
        $this->assertResponseRedirects();
        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));

        // Le compte est bloqué après la connexion (blocage admin).
        $em = self::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(Utilisateur::class)->findOneByEmail($email);
        $user->setBloque(true);
        $em->flush();

        $this->keepOnlyRememberMeCookie();

        $this->client->request('GET', '/home/dashboard');

        // Le cookie ne doit plus authentifier un compte bloqué.
        $this->assertResponseRedirects();
        $this->assertStringContainsString('connexion', $this->client->getResponse()->headers->get('Location'));
    }

    public function testLogoutClearsTheRememberMeCookie(): void
    {
        $options = self::getContainer()->getParameter('session.storage.options');
        $this->assertSame('GESTIONSESSID', $options['name']);
        $jar = $this->client->getCookieJar();
        $otherCookies = ['PHPSESSID', 'REMEMBERME', 'UNISHARESESSID', 'UNISHARE_REMEMBERME'];
        foreach ($otherCookies as $name) {
            $jar->set(new BrowserCookie($name, 'other-app', domain: 'localhost'));
        }
        $this->login(true);

        // Le layout porte deux formulaires de déconnexion (desktop et mobile).
        $crawler = $this->client->request('GET', '/home/dashboard');
        while ($this->client->getResponse()->isRedirect()) {
            $crawler = $this->client->followRedirect();
        }

        $this->client->submit($crawler->selectButton('Se déconnecter')->first()->form());
        $this->assertResponseRedirects();

        // L'effacement du cookie est automatique à la déconnexion.
        $cookie = $this->rememberMeCookieOfLastResponse();
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isCleared());
        $this->assertNull($this->client->getCookieJar()->get('GESTION_REMEMBERME'));

        foreach ($otherCookies as $name) {
            $this->assertSame('other-app', $jar->get($name)?->getValue());
        }

        // La session est détruite: /home renvoie vers /connexion.
        $this->client->request('GET', '/home/dashboard');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('connexion', $this->client->getResponse()->headers->get('Location'));
    }
}
