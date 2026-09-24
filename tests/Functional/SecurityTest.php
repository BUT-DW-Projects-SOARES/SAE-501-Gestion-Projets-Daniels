<?php

namespace App\Tests\Functional;

use App\Entity\Utilisateur;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Parcours connexion / inscription (CDC parcours n°1) : pages publiques,
 * authentification par le firewall form_login, création de compte avec
 * connexion immédiate, protection des pages app, 403 admin, déconnexion.
 */
final class SecurityTest extends WebTestCase
{
    private const MEMBER_EMAIL = 'membre.test@example.com';
    private const MEMBER_PASSWORD = 'test-mot-de-passe-123';
    private const ADMIN_EMAIL = 'admin.test@example.com';
    private const ADMIN_PASSWORD = 'test-mot-de-passe-admin';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        $this->ensureTestUser();
    }

    /**
     * Utilisateurs de test, créés une seule fois (la base app_test est
     * dédiée aux tests) : un simple membre et un admin.
     */
    private function ensureTestUser(): void
    {
        $this->createUserIfMissing(self::MEMBER_EMAIL, 'Test', 'Membre', ['ROLE_MEMBRE'], self::MEMBER_PASSWORD);
        $this->createUserIfMissing(self::ADMIN_EMAIL, 'Groupe', 'Admin', ['ROLE_ADMIN'], self::ADMIN_PASSWORD);
    }

    private function createUserIfMissing(string $email, string $nom, string $prenom, array $roles, string $password): void
    {
        $container = self::getContainer();
        $em = $container->get('doctrine')->getManager();
        $repo = $em->getRepository(Utilisateur::class);

        if (null !== $repo->findOneByEmail($email)) {
            return;
        }

        $user = new Utilisateur();
        $user->setEmail($email);
        $user->setMotDePasse($container->get('security.user_password_hasher')->hashPassword($user, $password));
        $user->setNom($nom);
        $user->setPrenom($prenom);
        $user->setRoles($roles);
        $user->setDateInscription(new \DateTimeImmutable());

        $em->persist($user);
        $em->flush();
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

        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));
    }

    private function loginMember(): void
    {
        $this->login(self::MEMBER_EMAIL, self::MEMBER_PASSWORD);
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

        // Le lien Admin du menu est masqué aux non-admins.
        $this->assertSelectorNotExists('.menu-item[href="/admin"]');
    }

    public function testAdminSectionIsForbiddenForNonAdminUsers(): void
    {
        $this->loginMember();

        $this->client->request('GET', '/admin');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminUserCanAccessTheAdminSection(): void
    {
        $this->login(self::ADMIN_EMAIL, self::ADMIN_PASSWORD);

        // La section admin est accessible au rôle admin.
        $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        // Le lien Admin est affiché dans le menu (page d'accueil).
        $crawler = $this->client->request('GET', '/home');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.menu-item[href="/admin"]');
    }

    public function testLogoutDestroysTheSession(): void
    {
        $this->loginMember();

        // Le formulaire de déconnexion (header) porte le token CSRF « logout ».
        // Il y a deux formulaires (desktop et mobile) dans le layout.
        $crawler = $this->client->request('GET', '/home');
        $this->assertSame(2, $crawler->filter('form input[type="hidden"][name="_csrf_token"]')->count());

        $this->client->submit($crawler->selectButton('Se déconnecter')->first()->form());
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

    public function testLoginPageHidesTheLoginButtonWhenAlreadyOnTheLoginPage(): void
    {
        $this->client->request('GET', '/connexion');

        $this->assertResponseIsSuccessful();
        // Le bouton du header est masqué sur la page de connexion
        // (le formulaire est juste en dessous)…
        $this->assertSelectorNotExists('header a.log-btn');

        // …mais il reste affiché sur une autre page.
        $this->client->request('GET', '/sitemap');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('header a.log-btn');
    }

    public function testRegistrationPageIsPublicAndRendersTheForm(): void
    {
        $crawler = $this->client->request('GET', '/inscription');

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('form input[type="email"][name="email"]')->count());
        $this->assertSame(1, $crawler->filter('form input[type="text"][name="prenom"]')->count());
        $this->assertSame(1, $crawler->filter('form input[type="text"][name="nom"]')->count());
        $this->assertSame(2, $crawler->filter('form input[type="password"]')->count());
        $this->assertSame(1, $crawler->filter('form input[type="hidden"][name="_csrf_token"]')->count());

        // Le bouton « Se connecter » du header sert de lien de retour…
        $this->assertSelectorExists('header a.log-btn');
        // …et la carte renvoie vers la page de connexion.
        $this->assertSelectorExists('.login-alt a[href="/connexion"]');
    }

    public function testRegistrationCreatesAnAccountAndConnectsTheUser(): void
    {
        // Email unique par exécution : la base app_test persiste entre tests.
        $email = 'nouveau.'.bin2hex(random_bytes(4)).'.test@example.com';
        $crawler = $this->client->request('GET', '/inscription');

        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => $email,
            'prenom' => 'Nouveau',
            'nom' => 'Membre',
            'plainPassword[first]' => 'mot-de-passe-registre',
            'plainPassword[second]' => 'mot-de-passe-registre',
        ]);

        // Le compte est créé NON validé : redirection vers la page d'attente
        // (confinement — l'application reste inaccessible avant validation).
        $this->assertResponseRedirects();
        $this->assertStringContainsString('attente-validation', $this->client->getResponse()->headers->get('Location'));

        // Le compte existe en base : rôle membre, non validé, token présent.
        $em = self::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(Utilisateur::class)->findOneByEmail($email);
        $this->assertNotNull($user);
        $this->assertContains(Utilisateur::ROLE_MEMBRE, $user->getRoles());
        $this->assertFalse($user->isValide());
        $this->assertNotNull($user->getTokenValidation());

        // Le lien de l'e-mail de validation (usage unique) valide le compte
        // et ouvre l'accès à l'app.
        $this->client->request('GET', '/valider/'.$user->getTokenValidation());
        $this->assertResponseRedirects();
        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));

        $crawler = $this->client->request('GET', '/home');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.user-name', 'Nouveau Membre');

        $user = $em->getRepository(Utilisateur::class)->findOneByEmail($email);
        $this->assertTrue($user->isValide());
        $this->assertNull($user->getTokenValidation());
    }

    public function testRegistrationWithAnExistingEmailIsRejected(): void
    {
        $crawler = $this->client->request('GET', '/inscription');

        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => self::MEMBER_EMAIL,
            'prenom' => 'Autre',
            'nom' => 'Utilisateur',
            'plainPassword[first]' => 'mot-de-passe-registre',
            'plainPassword[second]' => 'mot-de-passe-registre',
        ]);

        // Repli doux sur la page d'inscription avec le message d'erreur.
        // Code 422 : Turbo jette les réponses 200 des soumissions non GET
        // sans redirection, l'erreur serait invisible (cf. contrôleur).
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.login-error', 'déjà utilisée');
    }

    public function testRegistrationWithMismatchedPasswordsIsRejected(): void
    {
        $email = 'mots-de-passe.'.bin2hex(random_bytes(4)).'.test@example.com';
        $crawler = $this->client->request('GET', '/inscription');

        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => $email,
            'prenom' => 'Paul',
            'nom' => 'Test',
            'plainPassword[first]' => 'mot-de-passe-registre',
            'plainPassword[second]' => 'autre-mot-de-passe',
        ]);

        // Repli doux avec le message d'erreur sur le champ mot de passe
        // (le transformeur du RepeatedType mappe l'erreur sur le premier
        // champ). Code 422 : voir le test précédent — Turbo ne rend pas
        // un 200 de soumission.
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', 'identiques');

        // Aucun compte n'a été créé.
        $em = self::getContainer()->get('doctrine')->getManager();
        $this->assertNull($em->getRepository(Utilisateur::class)->findOneByEmail($email));
    }

    public function testRegistrationWithEmptyPasswordIsRejected(): void
    {
        $email = 'vide.'.bin2hex(random_bytes(4)).'.test@example.com';
        $crawler = $this->client->request('GET', '/inscription');

        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => $email,
            'prenom' => 'Vide',
            'nom' => 'Test',
            'plainPassword[first]' => '',
            'plainPassword[second]' => '',
        ]);

        // Un mot de passe vide est refusé par la validation (NotBlank explicite
        // — « required » seul n'ajoute pas de contrainte et Length tolère le
        // vide) : repli doux avec l'erreur affichée, jamais une 500 du hacheur.
        // Code 422 : Turbo jette les réponses 200 des soumissions non GET
        // sans redirection, l'erreur serait invisible (cf. contrôleur).
        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', 'Saisissez votre mot de passe.');

        // Aucun compte n'a été créé.
        $em = self::getContainer()->get('doctrine')->getManager();
        $this->assertNull($em->getRepository(Utilisateur::class)->findOneByEmail($email));
    }

    public function testRegistrationWithAnInvalidEmailFormatIsRejected(): void
    {
        // « EmailType » ne rend que l'input — sans la contrainte Email
        // explicite (le formulaire est « novalidate »), une chaîne quelconque
        // passerait la validation.
        $crawler = $this->client->request('GET', '/inscription');

        $this->client->submit($crawler->selectButton('Créer mon compte')->form(), [
            'email' => 'pas-un-email',
            'prenom' => 'Paul',
            'nom' => 'Test',
            'plainPassword[first]' => 'mot-de-passe-registre',
            'plainPassword[second]' => 'mot-de-passe-registre',
        ]);

        $this->assertResponseIsUnprocessable();
        $this->assertSelectorTextContains('.invalid-feedback', "L'adresse e-mail n'est pas valide.");

        // Aucun compte n'a été créé.
        $em = self::getContainer()->get('doctrine')->getManager();
        $this->assertNull($em->getRepository(Utilisateur::class)->findOneByEmail('pas-un-email'));
    }

    public function testRegistrationPageRedirectsWhenAlreadyConnected(): void
    {
        $this->loginMember();

        $this->client->request('GET', '/inscription');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));
    }
}
