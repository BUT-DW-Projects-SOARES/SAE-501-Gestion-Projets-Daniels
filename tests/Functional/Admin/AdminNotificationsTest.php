<?php

namespace App\Tests\Functional\Admin;

use App\Entity\Notification;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Admin, surveillance des notifications (/admin/notifications) : listing en
 * lecture seule de toutes les notifications de la plateforme, filtres GET par
 * type et statut lu, compteurs, 403 sans ROLE_ADMIN.
 */
final class AdminNotificationsTest extends WebTestCase
{
    private const PASSWORD = 'test-admin-notifications';

    private KernelBrowser $client;

    private string $runId;

    /**
     * @var array<string, list<int>>
     */
    private array $fixtureIds = [
        'utilisateurs' => [],
    ];

    private Utilisateur $admin;
    private Utilisateur $membre;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        // Sans ça, le kernel relancé à la 2e demande reconstruirait l'EntityManager : les fixtures seraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->admin = $this->createUser('Admin', 'Notifications'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->membre = $this->createUser('Membre', 'Notifications'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        // La table est vidée : des lignes résiduelles de tests précédents fausseraient les compteurs.
        $this->entityManager()->createQuery('DELETE FROM App\Entity\Notification')->execute();

        $this->login($this->admin->getEmail(), self::PASSWORD);
        $this->admin = $this->refind($this->admin);
        $this->membre = $this->refind($this->membre);
    }

    protected function tearDown(): void
    {
        $em = $this->entityManager();

        // Les notifications d'abord : la FK vers "utilisateur" est restrictive.
        $em->createQuery('DELETE FROM App\Entity\Notification')->execute();

        foreach ($this->fixtureIds['utilisateurs'] as $id) {
            $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }

        $em->clear();
    }

    public function testAdminVoitToutesLesNotificationsEnAntechronologiqueAvecLeursCompteurs(): void
    {
        $nAttribution = $this->createNotification($this->membre, Notification::TYPE_ATTRIBUTION, false, '/home/kanban/projet-1', new \DateTimeImmutable('-3 days'));
        $nProche = $this->createNotification($this->membre, Notification::TYPE_ECHEANCE_PROCHE, true, null, new \DateTimeImmutable('-2 days'));
        $nRetard = $this->createNotification($this->membre, Notification::TYPE_ECHEANCE_RETARD, false, null, new \DateTimeImmutable('-1 day'));
        $nAdmin = $this->createNotification($this->admin, Notification::TYPE_ATTRIBUTION, true, null, new \DateTimeImmutable());

        $crawler = $this->client->request('GET', '/admin/notifications');
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('.admin-empty')->count());

        $lignes = $this->lignes($crawler);
        $this->assertCount(4, $lignes);

        // Antéchronologique : la plus récente (la notification de l'admin) en premier,
        // l'attribution du membre (la plus ancienne) en dernier.
        $this->assertStringContainsString($this->admin->getPrenom().' '.$this->admin->getNom(), $lignes->eq(0)->filter('.admin-notif-user')->text());
        $this->assertSame('Lue', $lignes->eq(0)->filter('.admin-notif-statut')->text());
        $this->assertSame('Non lue', $lignes->eq(1)->filter('.admin-notif-statut')->text());
        $this->assertSame('Lue', $lignes->eq(2)->filter('.admin-notif-statut')->text());
        $this->assertSame('Non lue', $lignes->eq(3)->filter('.admin-notif-statut')->text());

        // Ligne complète : utilisateur, type, contenu, lien, date au format du panneau.
        $ligneMembre = $this->ligneParContenu($crawler, $nAttribution->getContenu());
        $this->assertSame($this->membre->getEmail(), $ligneMembre->filter('small')->text());
        $this->assertSame('Attribution', $ligneMembre->filter('.admin-notif-type')->text());
        $this->assertSame($nAttribution->getContenu(), $ligneMembre->filter('.admin-notif-contenu')->text());
        $this->assertSame('/home/kanban/projet-1', $ligneMembre->filter('a')->attr('href'));
        $this->assertSame((new \DateTimeImmutable('-3 days'))->format('d/m/Y H:i'), $ligneMembre->filter('.admin-notif-date')->text());

        // Compteurs : total + par type (le filtre n'y touche pas).
        $this->assertSame('4', $crawler->filter('#admin-notif-count-total')->text());
        $this->assertSame('2', $crawler->filter('#admin-notif-count-attribution')->text());
        $this->assertSame('1', $crawler->filter('#admin-notif-count-echeance-proche')->text());
        $this->assertSame('1', $crawler->filter('#admin-notif-count-echeance-retard')->text());
    }

    public function testAdminFiltreParTypeEtStatut(): void
    {
        $this->createNotification($this->membre, Notification::TYPE_ATTRIBUTION, false, null, new \DateTimeImmutable('-3 days'));
        $this->createNotification($this->membre, Notification::TYPE_ECHEANCE_PROCHE, true, null, new \DateTimeImmutable('-2 days'));
        $this->createNotification($this->membre, Notification::TYPE_ECHEANCE_RETARD, false, null, new \DateTimeImmutable('-1 day'));
        $this->createNotification($this->admin, Notification::TYPE_ATTRIBUTION, true, null, new \DateTimeImmutable());

        // Type seul : les 2 attributions, badges conformes.
        $crawler = $this->client->request('GET', '/admin/notifications?type=attribution');
        $this->assertResponseIsSuccessful();
        $lignes = $this->lignes($crawler);
        $this->assertCount(2, $lignes);
        $this->assertSame('Attribution', $lignes->eq(0)->filter('.admin-notif-type')->text());
        $this->assertSame('Attribution', $lignes->eq(1)->filter('.admin-notif-type')->text());

        // Type + statut combinés : une seule ligne, celle du membre non lue.
        $crawler = $this->client->request('GET', '/admin/notifications?type=attribution&statut=non_lu');
        $this->assertResponseIsSuccessful();
        $lignes = $this->lignes($crawler);
        $this->assertCount(1, $lignes);
        $this->assertStringContainsString($this->membre->getPrenom(), $lignes->filter('.admin-notif-user')->text());
        $this->assertSame('Non lue', $lignes->filter('.admin-notif-statut')->text());

        // Statut seul : les 2 lues.
        $crawler = $this->client->request('GET', '/admin/notifications?statut=lu');
        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $this->lignes($crawler));

        // Valeur inconnue ignorée : les 4 lignes, comme sans filtre.
        $crawler = $this->client->request('GET', '/admin/notifications?type=zzz&statut=bogus');
        $this->assertResponseIsSuccessful();
        $this->assertCount(4, $this->lignes($crawler));

        // Compteurs inchangés par le filtre.
        $this->assertSame('4', $crawler->filter('#admin-notif-count-total')->text());
    }

    public function testAdminPageVideAfficheAucuneDonnee(): void
    {
        // setUp() a vidé la table : aucun fixture ici.
        $crawler = $this->client->request('GET', '/admin/notifications');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->lignes($crawler));
        $this->assertSame(2, $crawler->filter('.admin-empty')->count());
        $this->assertSame('0', $crawler->filter('#admin-notif-count-total')->text());
    }

    public function testMembreSansRoleAdminRecoit403(): void
    {
        $this->logout();
        $this->login($this->membre->getEmail(), self::PASSWORD);
        $this->membre = $this->refind($this->membre);

        $this->client->request('GET', '/admin/notifications');
        $this->assertResponseStatusCodeSame(403);
    }

    private function lignes(Crawler $crawler): Crawler
    {
        return $crawler->filter('.admin-notifications-table tbody tr');
    }

    /**
     * La ligne portant le contenu donné (les contenus de fixture sont uniques).
     */
    private function ligneParContenu(Crawler $crawler, string $contenu): Crawler
    {
        foreach ($this->lignes($crawler) as $node) {
            $ligne = new Crawler($node);
            if ($contenu === $ligne->filter('.admin-notif-contenu')->text()) {
                return $ligne;
            }
        }

        $this->fail(sprintf('Aucune ligne de notifications ne porte le contenu "%s".', $contenu));
    }

    private function createNotification(Utilisateur $utilisateur, string $type, bool $lue, ?string $lien, \DateTimeImmutable $dateCreation): Notification
    {
        $em = $this->entityManager();

        $notification = new Notification();
        $notification->setUtilisateur($utilisateur);
        $notification->setType($type);
        $notification->setContenu(sprintf('Notification %s (%s)', strtoupper(bin2hex(random_bytes(4))), $type));
        $notification->setLien($lien);
        $notification->setLue($lue);
        $notification->setDateCreation($dateCreation);
        $em->persist($notification);
        $em->flush();

        return $notification;
    }

    private function createUser(string $prenom, string $nom, array $roles): Utilisateur
    {
        $em = $this->entityManager();
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $user = new Utilisateur();
        $user->setEmail(sprintf('%s.%s@example.com', $this->runId, bin2hex(random_bytes(4))));
        $user->setMotDePasse($hasher->hashPassword($user, self::PASSWORD));
        $user->setPrenom($prenom);
        $user->setNom($nom);
        $user->setRoles($roles);
        $user->setDateInscription(new \DateTimeImmutable());
        $em->persist($user);
        $em->flush();
        $this->fixtureIds['utilisateurs'][] = $user->getId();

        return $user;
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
        $this->assertStringContainsString('home', $this->client->getResponse()->headers->get('Location'));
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
}
