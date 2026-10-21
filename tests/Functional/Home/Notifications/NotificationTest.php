<?php

namespace App\Tests\Functional\Home\Notifications;

use App\Entity\Notification;
use App\Entity\Utilisateur;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Page notifications : bouton "Vider l'historique" (suppression des lignes
 * du compte seul, lues et non lues, badge a zero).
 */
final class NotificationTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-notifications';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Notif');
    }

    protected function tearDown(): void
    {
        // FK restrictive (RGPD) : les notifications partent avant les comptes.
        $this->entityManager()->createQuery('DELETE FROM App\Entity\Notification n')->execute();
        $this->entityManager()->clear();
        $this->tearDownProjetFixtures();
    }

    public function testPurgerHistoriqueSupprimeLesNotificationsDuCompteSeul(): void
    {
        $chef = $this->refind($this->chef);
        $autre = $this->createUser('Lise', 'Notif'.$this->runId, [Utilisateur::ROLE_MEMBRE]);

        // Une non lue + une lue pour le chef, une non lue pour l'autre compte.
        $this->creerNotification($chef, false);
        $this->creerNotification($chef, true);
        $this->creerNotification($autre, false);

        $crawler = $this->client->request('GET', '/home/notifications');
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $crawler->filter('tbody tr')->count());
        $this->assertSame('1', $crawler->filter('.notif-badge')->text());

        // Bouton de purge present, ouvrant une modale de confirmation
        // (action destructive, pattern Bootstrap natif de l'app).
        $this->assertSame(1, $crawler->filter('button[data-bs-target="#modal-notif-purge"]')->count());
        $this->assertSame(1, $crawler->filter('#modal-notif-purge form#notif-purge-form')->count());
        $this->assertSelectorTextContains('#modal-notif-purge .modal-body', 'Vider tout votre historique de notifications ?');

        $this->client->submit($crawler->filter('#notif-purge-form')->form());
        $this->assertResponseRedirects('/home/notifications');

        $crawler = $this->client->request('GET', '/home/notifications');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', '2 notification(s) supprimée(s).');
        $this->assertSelectorTextContains('.notif-empty', 'Aucune notification.');
        $this->assertSame(0, $crawler->filter('tbody tr')->count());
        $this->assertSame(0, $crawler->filter('.notif-badge')->count());
        $this->assertSame(0, $crawler->filter('#modal-notif-purge')->count());

        // L'autre compte n'est pas touche.
        $this->entityManager()->clear();
        $restant = (int) $this->entityManager()
            ->createQuery('SELECT COUNT(n.id) FROM App\Entity\Notification n WHERE n.utilisateur = :id')
            ->setParameter('id', $autre->getId())
            ->getSingleScalarResult();
        $this->assertSame(1, $restant);
    }

    /**
     * Ligne de notification directe (la deduplication de service exige une
     * tache, hors sujet ici).
     */
    private function creerNotification(Utilisateur $user, bool $lue): void
    {
        $n = new Notification();
        $n
            ->setUtilisateur($user)
            ->setType(Notification::TYPE_ATTRIBUTION)
            ->setContenu('Tache "Purge" attribuee par Chef (projet Test).')
            ->setLien('/home/kanban/projet-1#tache-ligne-1')
            ->setLue($lue)
            ->setDateCreation(new \DateTimeImmutable());

        $this->entityManager()->persist($n);
        $this->entityManager()->flush();
    }
}
