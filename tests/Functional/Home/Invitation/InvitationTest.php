<?php

namespace App\Tests\Functional\Home\Invitation;

use App\Entity\InvitationProjet;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\InvitationProjetRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\UtilisateurRepository;
use App\Service\Admin\AdminConfigService;
use App\Service\Invitation\InvitationActionException;
use App\Service\Invitation\InvitationService;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Invitations par e-mail: jeton, expiration à 7 jours, rôle invité, acceptation
 * /invitation/{token}, actions membres de la page home.
 */
final class InvitationTest extends WebTestCase
{
    use MailerAssertionsTrait;
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-invitations';
    private const MAIL_FROM = 'sae501-gestion@soares.etu.mmi-unistra.fr';

    /** Lignes brutes invitation_projet (expiree/utilisee, non creables au service), nettoyees en premier. */
    private array $rawInvitationIds = [];

    protected function setUp(): void
    {
        $this->rawInvitationIds = [];
        $this->setUpProjetFixtures('Invit');
    }

    protected function tearDown(): void
    {
        // Lignes brutes d'abord : elles referencent projets et comptes.
        $connection = $this->entityManager()->getConnection();
        foreach ($this->rawInvitationIds as $id) {
            $connection->executeStatement('DELETE FROM invitation_projet WHERE id = ?', [$id]);
        }

        $this->tearDownProjetFixtures();
    }

    public function testInviterByEmailCreatesInvitationSendsMailAndShowsPendingList(): void
    {
        $projet = $this->createProjetChef('Invitation Happy '.$this->runId);
        $id = $projet->getId();
        $email = sprintf('invitee.happy.%s@example.com', $this->runId);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('#projet-'.$id.'-inviter')->form(), [
            'projet_'.$id.'_inviter[email]' => $email,
            'projet_'.$id.'_inviter[role]' => 'chef_projet',
        ]);
        $this->assertResponseRedirects('/home/gestion-projets');

        // Assert avant toute nouvelle demande HTTP : le kernel reset vide le journal du mailer.
        self::assertEmailCount(1);
        $mail = self::getMailerMessage(0);
        self::assertEmailHeaderSame($mail, 'From', self::MAIL_FROM);
        self::assertEmailAddressContains($mail, 'to', $email);
        self::assertEmailSubjectContains($mail, 'Invitation au projet Invitation Happy '.$this->runId.' (SAE501)');
        $corps = (string) $mail->getTextBody();

        $invitation = $this->invitationEnAttente($id, $email);
        $this->assertNotNull($invitation);
        $this->assertSame(InvitationProjet::STATUT_EN_ATTENTE, $invitation->getStatut());
        $this->assertSame('chef_projet', $invitation->getRole());
        $this->assertSame($this->chef->getId(), $invitation->getInvitePar()->getId());
        // Lien absolu + échéance dans le corps.
        $this->assertStringContainsString('/invitation/'.$invitation->getToken(), $corps);
        $this->assertStringContainsString("valable jusqu'au ".$invitation->getDateExpiration()->format('d/m/Y'), $corps);
        // Expiration = création + 7 jours (comparaison date, robuste au changement d'heure).
        $attendu = (clone $invitation->getDateCreation())->modify(sprintf('+%d days', InvitationService::DUREE_VALIDITE_JOURS))->format('Y-m-d H:i:s');
        $this->assertSame($attendu, $invitation->getDateExpiration()->format('Y-m-d H:i:s'));

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', "L'invitation a été envoyée à ".$email.' (rôle: chef de projet).');

        // Liste en attente (lecture seule) : e-mail, rôle, valide jusqu'au.
        $ligne = $crawler->filter('#modal-membres-'.$id.' .projets-invitation-ligne');
        $this->assertSame(1, $ligne->count());
        $this->assertStringContainsString($email, $ligne->filter('.projets-invitation-email')->text());
        $this->assertStringContainsString("Valide jusqu'au ".$invitation->getDateExpiration()->format('d/m/Y'), $ligne->filter('.projets-invitation-duree')->text());
    }

    /**
     * Liste en attente : une ligne expiree affiche le libelle "Expirée"
     * (aucune purge de la ligne).
     */
    public function testPendingListShowsExpiredLabel(): void
    {
        $projet = $this->createProjetChef('Invitation ExpListe '.$this->runId);
        $id = $projet->getId();
        $this->insertRawInvitation($id, sprintf('invitee.expliste.%s@example.com', $this->runId), InvitationProjet::STATUT_EN_ATTENTE, new \DateTimeImmutable('-1 day'));

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $ligne = $crawler->filter('#modal-membres-'.$id.' .projets-invitation-ligne');
        $this->assertSame(1, $ligne->count());
        $this->assertSame('Expirée', trim($ligne->filter('.projets-invitation-duree')->text()));
    }

    /**
     * E-mail vide : erreur de champ (error_bubbling off), 422, aucune ligne.
     */
    public function testInviterWithEmptyEmailIs422WithFieldErrorAndNoRow(): void
    {
        $projet = $this->createProjetChef('Invitation Vide '.$this->runId);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#projet-'.$id.'-inviter')->form(), [
            'projet_'.$id.'_inviter[email]' => '',
            'projet_'.$id.'_inviter[role]' => 'membre',
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('#projet-'.$id.'-inviter .invalid-feedback', 'Saisissez l\'adresse e-mail de l\'invité.');
        $this->assertSame(0, $this->countInvitations($id));
    }

    public function testInviterAsPlainMemberIsRefused403AndCreatesNoInvitation(): void
    {
        $projet = $this->createProjetChef('Invitation 403 '.$this->runId);
        $id = $projet->getId();
        $membre = $this->createUser('Ordre', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet);

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        // Ligne visible (membre du projet) mais sans formulaire de gestion.
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$id)->count());
        $this->assertSame(0, $crawler->filter('button.projets-membres-btn')->count());
        $this->assertSame(0, $crawler->filter('#projet-'.$id.'-inviter')->count());

        // POST forge (tableau imbriqué, comme un navigateur) : refusé par la
        // garde avant toute validation (403).
        $this->client->request('POST', '/home/gestion-projets', [
            'projet_'.$id.'_inviter' => ['email' => 'forgee.'.$this->runId.'@example.com', 'role' => 'membre'],
            '_csrf_token' => 'falsifie',
        ]);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->assertSame(0, $this->countInvitations($id));
    }

    public function testInviterWithInvalidEmailIs422WithInlineErrorAndNoRow(): void
    {
        $projet = $this->createProjetChef('Invitation Erreur '.$this->runId);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('#projet-'.$id.'-inviter')->form(), [
            'projet_'.$id.'_inviter[email]' => 'pas-un-email',
            'projet_'.$id.'_inviter[role]' => 'membre',
        ]);
        $this->assertResponseStatusCodeSame(422);
        // Erreur de champ rendue dans la modale membres (form inviter), pas sur la ligne.
        $this->assertSelectorTextContains('#projet-'.$id.'-inviter', "L'adresse e-mail n'est pas valide.");
        $this->assertSame(0, $this->countInvitations($id));
    }

    public function testInviterSameEmailTwiceIs422DuplicateAndKeepsOneRow(): void
    {
        $projet = $this->createProjetChef('Invitation Dupli '.$this->runId);
        $id = $projet->getId();
        $email = sprintf('invitee.dupli.%s@example.com', $this->runId);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#projet-'.$id.'-inviter')->form(), [
            'projet_'.$id.'_inviter[email]' => $email,
            'projet_'.$id.'_inviter[role]' => 'membre',
        ]);
        $this->assertResponseRedirects('/home/gestion-projets');
        $this->assertSame(1, $this->countInvitations($id));

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#projet-'.$id.'-inviter')->form(), [
            'projet_'.$id.'_inviter[email]' => $email,
            'projet_'.$id.'_inviter[role]' => 'membre',
        ]);
        $this->assertResponseStatusCodeSame(422);
        // Garde du service: erreur de formulaire rendue dans la modale membres, pas sur la ligne.
        $this->assertSelectorTextContains('#modal-membres-'.$id.' .projets-membres-erreur', $email.' est déjà invitée au projet.');
        $this->assertSame(1, $this->countInvitations($id));
    }

    public function testInviterEmailOfExistingMemberIs422AndNoRow(): void
    {
        $projet = $this->createProjetChef('Invitation Membre '.$this->runId);
        $id = $projet->getId();
        $membre = $this->createUser('Deja', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#projet-'.$id.'-inviter')->form(), [
            'projet_'.$id.'_inviter[email]' => $membre->getEmail(),
            'projet_'.$id.'_inviter[role]' => 'membre',
        ]);
        $this->assertResponseStatusCodeSame(422);
        // Garde du service: erreur de formulaire rendue dans la modale membres, pas sur la ligne.
        $this->assertSelectorTextContains('#modal-membres-'.$id.' .projets-membres-erreur', $membre->getEmail().' est déjà membre du projet.');
        $this->assertSame(0, $this->countInvitations($id));
    }

    /**
     * Le mailer lève : exception avec échec d'envoi (renvoi possible),
     * aucune ligne persistée (le jeton est côté appelant, jamais en base).
     */
    public function testInviterMailerFailureLeavesNoRowAndSignalsRetry(): void
    {
        $projet = $this->createProjetChef('Invitation Mail '.$this->runId);
        $email = sprintf('invitee.mail.%s@example.com', $this->runId);

        $service = new InvitationService(
            $this->entityManager(),
            self::getContainer()->get(InvitationProjetRepository::class),
            self::getContainer()->get(MembreProjetRepository::class),
            self::getContainer()->get(UtilisateurRepository::class),
            self::getContainer()->get(AdminConfigService::class),
            new class implements MailerInterface {
                public function send(RawMessage $message, ?Envelope $envelope = null): void
                {
                    throw new TransportException('SMTP injoignable');
                }
            },
            self::getContainer()->get('router'),
        );

        try {
            $service->inviter($projet, $this->chef, $email, 'membre');
            $this->fail("L'echec du mailer doit lever InvitationActionException.");
        } catch (InvitationActionException $exception) {
            $this->assertTrue($exception->estEchecEnvoi());
        }

        $this->assertSame(0, $this->countInvitations($projet->getId()));
    }

    public function testHomeAddMembreChangeRoleAndRemoveMembre(): void
    {
        $projet = $this->createProjetChef('Invitation Membres '.$this->runId);
        $id = $projet->getId();
        $membre = $this->createUser('Marie', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $idMembre = $membre->getId();

        // Ajout d'un compte existant avec rôle (modale home, même agencement).
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#projet-'.$id.'-membre-ajouter')->form(), [
            'projet_'.$id.'_membre_ajouter[utilisateur]' => (string) $idMembre,
            'projet_'.$id.'_membre_ajouter[role]' => 'chef_projet',
        ]);
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Marie Invit'.$this->runId.' a été ajouté au projet Invitation Membres '.$this->runId.' en tant que chef de projet.');
        $modale = $crawler->filter('#modal-membres-'.$id);
        $this->assertSame(2, $modale->filter('tr.projets-membre-row')->count());
        // text() sur la modale complete : un filtre de classe ne rend que le premier nceud.
        $this->assertStringContainsString('Marie Invit'.$this->runId, $modale->filter('.projets-membre-nom')->reduce(static fn (Crawler $c): bool => str_contains($c->text(), 'Marie'))->text());
        $this->assertStringContainsString('Chef de projet', $modale->text());

        // Changement de role via le formulaire de la ligne membre.
        $this->client->submit($modale->filter('#projet-'.$id.'-membre-'.$idMembre.'-role')->form(), [
            'projet_'.$id.'_membre_'.$idMembre.'_role[role]' => 'membre',
        ]);
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Marie Invit'.$this->runId.' est maintenant membre de Invitation Membres '.$this->runId.'.');
        $role = (string) $this->entityManager()
            ->createQuery('SELECT m.role FROM App\Entity\MembreProjet m WHERE m.projet = :projetId AND m.utilisateur = :userId')
            ->setParameter('projetId', $id)
            ->setParameter('userId', $idMembre)
            ->getSingleScalarResult();
        $this->assertSame('membre', $role);

        // Retrait via la modale de confirmation : la ligne part.
        $this->client->submit($crawler->filter('#projet-'.$id.'-membre-'.$idMembre.'-retirer')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Marie Invit'.$this->runId.' a été retiré du projet Invitation Membres '.$this->runId.'.');
        $this->assertSame(1, $this->countMembresProjet($id));
    }

    /**
     * Ajout de membre refusé : compte déjà membre (id absent du sélecteur,
     * POST falsifié 422) et compte anonymisé (jamais proposé, 422).
     */
    public function testHomeAddMemberAlreadyMemberOrAnonymizedIs422AndNoRow(): void
    {
        $projet = $this->createProjetChef('Invitation Deja '.$this->runId);
        $id = $projet->getId();
        $membre = $this->createUser('Chloe', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $idMembre = $membre->getId();
        $this->createMembreProjet($membre, $projet);
        $anonyme = $this->createUser('Ghost', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $idAnonyme = $anonyme->getId();

        // Suppression = anonymisation : l'e-mail porte le marqueur sae501.local.
        $anonyme->setEmail(sprintf('supprime-%d-%s@sae501.local', $idAnonyme, bin2hex(random_bytes(4))));
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        // (a) Compte déjà membre : pas proposé, POST falsifié refusé.
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('value="'.$idMembre.'"', $crawler->filter('#projet-'.$id.'-membre-ajouter-utilisateur')->html());
        $valeurs = $crawler->filter('#projet-'.$id.'-membre-ajouter')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_membre_ajouter']['utilisateur'] = (string) $idMembre;

        $this->client->request('POST', '/home/gestion-projets', $valeurs);
        $this->assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->assertSelectorTextContains('#projet-'.$id.'-membre-ajouter', 'Chloe Invit'.$this->runId.' est déjà membre du projet.');
        $this->assertSame(2, $this->countMembresProjet($id));

        // (b) Compte anonymisé (RGPD) : pas proposé, POST refusé.
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('value="'.$idAnonyme.'"', $crawler->filter('#projet-'.$id.'-membre-ajouter-utilisateur')->html());
        $valeurs = $crawler->filter('#projet-'.$id.'-membre-ajouter')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_membre_ajouter']['utilisateur'] = (string) $idAnonyme;

        $this->client->request('POST', '/home/gestion-projets', $valeurs);
        $this->assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->assertSelectorTextContains('#projet-'.$id.'-membre-ajouter', 'Compte introuvable.');
        $this->assertSame(2, $this->countMembresProjet($id));
    }

    public function testHomeRetirerOnRemovedMemberIsSilentlyIgnored(): void
    {
        $projet = $this->createProjetChef('Invitation Perime '.$this->runId);
        $id = $projet->getId();
        $membre = $this->createUser('Luc', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $idMembre = $membre->getId();
        $this->createMembreProjet($membre, $projet);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#projet-'.$id.'-membre-'.$idMembre.'-retirer')->form()->getPhpValues();

        // Ligne membre supprimée entre le rendu et la soumission (POST périmé).
        $this->entityManager()
            ->createQuery('DELETE FROM App\Entity\MembreProjet m WHERE m.utilisateur = :userId')
            ->setParameter('userId', $idMembre)
            ->execute();
        $this->entityManager()->clear();

        // Ignore silencieusement : re-rendu 200, ni action, ni erreur.
        $this->client->request('POST', '/home/gestion-projets', $valeurs);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSame(1, $this->countMembresProjet($id));
    }

    public function testHomeMemberActionByNonGestionnaireIs403(): void
    {
        $projet = $this->createProjetChef('Invitation 403 Membre '.$this->runId);
        $id = $projet->getId();
        $membre = $this->createUser('Ordre', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet);

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $idMembre = $membre->getId();

        $this->client->request('POST', '/home/gestion-projets', [
            'projet_'.$id.'_membre_ajouter' => ['utilisateur' => (string) $id, 'role' => 'membre'],
            '_csrf_token' => 'falsifie',
        ]);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->assertSame(2, $this->countMembresProjet($id));

        // Les autres formes de garde (rôle du membre, retrait) sont refusées
        // de la même façon, sans aucune modification.
        $this->client->request('POST', '/home/gestion-projets', [
            'projet_'.$id.'_membre_'.$idMembre.'_role' => ['role' => 'chef_projet'],
            '_csrf_token' => 'falsifie',
        ]);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->client->request('POST', '/home/gestion-projets', [
            'projet_'.$id.'_membre_'.$idMembre.'_retirer' => ['_csrf_token' => 'falsifie'],
        ]);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());

        // Aucune modification : le role membre est intact, toujours 2 membres.
        $role = (string) $this->entityManager()
            ->createQuery('SELECT m.role FROM App\Entity\MembreProjet m WHERE m.projet = :projetId AND m.utilisateur = :userId')
            ->setParameter('projetId', $id)
            ->setParameter('userId', $idMembre)
            ->getSingleScalarResult();
        $this->assertSame('membre', $role);
        $this->assertSame(2, $this->countMembresProjet($id));
    }

    public function testAcceptPageWithUnknownTokenShowsGenericRefusal(): void
    {
        $this->client->request('GET', '/invitation/'.bin2hex(random_bytes(32)));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'Cette invitation est invalide, expirée ou déjà utilisée.');
        $this->assertSame(0, $this->client->getCrawler()->filter('.login-card form')->count());
    }

    public function testAcceptPageWithExpiredTokenShowsRefusal(): void
    {
        $projet = $this->createProjetChef('Invitation Expiree '.$this->runId);
        $token = $this->insertRawInvitation($projet->getId(), sprintf('invitee.expiree.%s@example.com', $this->runId), InvitationProjet::STATUT_EN_ATTENTE, new \DateTimeImmutable('-1 day'));

        // Jeton expiré : refusé à l'accès, sans purge de la ligne.
        $this->client->request('GET', '/invitation/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', "L'invitation est expirée.");
    }

    public function testAcceptPageWithUsedTokenShowsRefusal(): void
    {
        $projet = $this->createProjetChef('Invitation Utilisee '.$this->runId);
        $token = $this->insertRawInvitation($projet->getId(), sprintf('invitee.utilisee.%s@example.com', $this->runId), InvitationProjet::STATUT_ACCEPTEE, new \DateTimeImmutable('+7 days'));

        $this->client->request('GET', '/invitation/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'Cette invitation a déjà été utilisée.');
    }

    /**
     * Parcours complet: non connecté (invité à créer le compte), connecté sous le bon e-mail (page
     * d'acceptation), POST OK (membre avec le rôle de l'invitation, jeton à usage unique, dashboard du projet).
     */
    public function testInvitedAccountAcceptsAndBecomesMembreWithInvitedRole(): void
    {
        $projet = $this->createProjetChef('Invitation Accept '.$this->runId);
        $id = $projet->getId();
        $invitee = $this->createUser('Nina', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $email = $invitee->getEmail();
        $invitation = $this->inviterParService($projet, $email, 'membre');

        // Non connecte : invite a se connecter ou creer le compte invite.
        $this->logout();
        $crawler = $this->client->request('GET', '/invitation/'.$invitation->getToken());
        $this->assertResponseIsSuccessful();
        $carte = (string) $crawler->filter('.login-card')->text();
        $this->assertStringContainsString('Invitation Accept '.$this->runId.' · membre', $carte);
        $this->assertStringContainsString($email, $carte);
        $this->assertSame(1, $crawler->filter('.login-card a[href="/connexion"]')->count());
        $this->assertSame(1, $crawler->filter('.login-card a[href="/inscription"]')->count());
        $this->assertSame(0, $crawler->filter('.login-card form')->count());

        // Connecte sous le bon e-mail : page d'acceptation.
        $this->login($email, self::PASSWORD);
        $crawler = $this->client->request('GET', '/invitation/'.$invitation->getToken());
        $this->assertResponseIsSuccessful();
        $carte = (string) $crawler->filter('.login-card')->text();
        $this->assertStringContainsString('Invitation de Invitation Accept '.$this->runId.' · membre ('.$email.')', $carte);
        $this->assertSame(1, $crawler->filter('.login-card form')->count());
        $jeton = (string) $crawler->filter('.login-card input[name="_csrf_token"]')->attr('value');

        $this->client->submit($crawler->filter('.login-card form')->form());
        $this->assertResponseRedirects('/home/dashboard/projet-'.$id);

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Vous avez rejoint le projet Invitation Accept '.$this->runId.' en tant que membre.');

        // Base : membre au role de l'invitation, invitation a usage unique.
        $this->entityManager()->clear();
        $membre = $this->entityManager()->getRepository(MembreProjet::class)->findMembre($id, $invitee->getId());
        $this->assertNotNull($membre);
        $this->assertSame('membre', $membre->getRole());
        $invitation = $this->entityManager()->getRepository(InvitationProjet::class)->findOneBy(['token' => $invitation->getToken()]);
        $this->assertNotNull($invitation);
        $this->assertSame(InvitationProjet::STATUT_ACCEPTEE, $invitation->getStatut());

        // Le token n'est plus utilisable : refus a l'acces puis au POST (422).
        $crawler = $this->client->request('GET', '/invitation/'.$invitation->getToken());
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.login-error', 'Cette invitation a déjà été utilisée.');
        $this->assertSame(0, $crawler->filter('.login-card form')->count());

        $this->client->request('POST', '/invitation/'.$invitation->getToken(), ['_csrf_token' => $jeton]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.login-error', 'Cette invitation a déjà été utilisée.');
        $this->assertSame(2, $this->countMembresProjet($id));
    }

    /**
     * Acceptation au rôle chef_projet : le MembreProjet créé hérite de ce
     * rôle (miroir de l'acceptation membre).
     */
    public function testInvitedAccountAcceptsAndBecomesChefDeProjet(): void
    {
        $projet = $this->createProjetChef('Invitation Chef '.$this->runId);
        $id = $projet->getId();
        $invitee = $this->createUser('Rex', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $email = $invitee->getEmail();
        $invitation = $this->inviterParService($projet, $email, 'chef_projet');

        $this->logout();
        $this->login($email, self::PASSWORD);
        $crawler = $this->client->request('GET', '/invitation/'.$invitation->getToken());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Invitation de Invitation Chef '.$this->runId.' · chef de projet ('.$email.')', (string) $crawler->filter('.login-card')->text());
        $this->assertSame(1, $crawler->filter('.login-card form')->count());

        $this->client->submit($crawler->filter('.login-card form')->form());
        $this->assertResponseRedirects('/home/dashboard/projet-'.$id);

        // Base : le membre est créé au rôle de l'invitation.
        $this->entityManager()->clear();
        $membre = $this->entityManager()->getRepository(MembreProjet::class)->findMembre($id, $invitee->getId());
        $this->assertNotNull($membre);
        $this->assertSame('chef_projet', $membre->getRole());
        $this->assertSame(2, $this->countMembresProjet($id));
    }

    /**
     * L'acceptation est liée à l'adresse invitée, comparée sans sensibilité
     * à la casse (le compte porte une variante de casse de cette adresse).
     */
    public function testAcceptMatchesTheInvitedEmailCaseInsensitively(): void
    {
        $projet = $this->createProjetChef('Invitation Casse '.$this->runId);
        $id = $projet->getId();
        $invitee = $this->createUser('Lila', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $emailCompte = $invitee->getEmail();
        [$local, $domaine] = explode('@', $emailCompte);
        $invitee->setEmail(strtoupper($local).'@'.$domaine);
        $this->entityManager()->flush();
        $emailCompteMaj = $invitee->getEmail();

        // L'invitation part sur la variante minuscule de l'adresse du compte.
        $invitation = $this->inviterParService($projet, $emailCompte, 'membre');

        $this->logout();
        $this->login($emailCompteMaj, self::PASSWORD);

        // GET : page d'acceptation (comparaison sans distinction de casse).
        $crawler = $this->client->request('GET', '/invitation/'.$invitation->getToken());
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('.login-card form')->count());

        $this->client->submit($crawler->filter('.login-card form')->form());
        $this->assertResponseRedirects('/home/dashboard/projet-'.$id);
        $this->assertSame(2, $this->countMembresProjet($id));
    }

    public function testAcceptPageWithWrongEmailIs403(): void
    {
        $projet = $this->createProjetChef('Invitation Mauvais '.$this->runId);
        $autre = $this->createUser('Autre', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $invitation = $this->inviterParService($projet, sprintf('invitee.mauvais.%s@example.com', $this->runId), 'membre');

        $this->logout();
        $this->login($autre->getEmail(), self::PASSWORD);

        $this->client->request('GET', '/invitation/'.$invitation->getToken());
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testPostAcceptExpiredOrUnknownTokenIs422(): void
    {
        $projet = $this->createProjetChef('Invitation Post '.$this->runId);
        $invitee = $this->createUser('Paul', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $invitation = $this->inviterParService($projet, $invitee->getEmail(), 'membre');
        $tokenExpiree = $this->insertRawInvitation($projet->getId(), sprintf('invitee.post.%s@example.com', $this->runId), InvitationProjet::STATUT_EN_ATTENTE, new \DateTimeImmutable('-1 day'));

        $this->logout();
        $this->login($invitee->getEmail(), self::PASSWORD);

        // Le jeton CSRF vient de la page d'acceptation (token id "submit" de la session).
        $crawler = $this->client->request('GET', '/invitation/'.$invitation->getToken());
        $this->assertResponseIsSuccessful();
        $jeton = (string) $crawler->filter('.login-card input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/invitation/'.$tokenExpiree, ['_csrf_token' => $jeton]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.login-error', "L'invitation est expirée.");
        // Aucun nouveau membre : seul le chef (fixture) reste.
        $this->assertSame(1, $this->countMembresProjet($projet->getId()));

        $this->client->request('POST', '/invitation/'.bin2hex(random_bytes(32)), ['_csrf_token' => $jeton]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.login-error', 'Cette invitation est invalide, expirée ou déjà utilisée.');
        $this->assertSame(1, $this->countMembresProjet($projet->getId()));
    }

    public function testPostAcceptWhenAccountBecameMemberIs422(): void
    {
        $projet = $this->createProjetChef('Invitation DejaMembre '.$this->runId);
        $invitee = $this->createUser('Sacha', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $invitation = $this->inviterParService($projet, $invitee->getEmail(), 'membre');

        $this->logout();
        $this->login($invitee->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/invitation/'.$invitation->getToken());
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('.login-card form')->count());

        // Entre le GET et le POST, le compte est devenu membre.
        $this->createMembreProjet($this->refind($invitee), $this->refind($projet));

        $this->client->submit($crawler->filter('.login-card form')->form());
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.login-error', 'Ce compte est déjà membre du projet.');
        // Chef (fixture) + invité, aucun doublon créé par le POST refusé.
        $this->assertSame(2, $this->countMembresProjet($projet->getId()));
    }

    public function testPostAcceptWithInvalidCsrfIs422AndChangesNothing(): void
    {
        $projet = $this->createProjetChef('Invitation Csrf '.$this->runId);
        $invitee = $this->createUser('Tess', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $invitation = $this->inviterParService($projet, $invitee->getEmail(), 'membre');

        $this->logout();
        $this->login($invitee->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/invitation/'.$invitation->getToken(), ['_csrf_token' => 'falsifie']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.login-error', 'Le jeton CSRF est invalide. Veuillez renvoyer le formulaire.');
        // Aucun nouveau membre : seul le chef (fixture) reste.
        $this->assertSame(1, $this->countMembresProjet($projet->getId()));

        // L'invitation reste utilisable (refus sans effet de bord).
        $invitation = $this->entityManager()->getRepository(InvitationProjet::class)->findOneBy(['token' => $invitation->getToken()]);
        $this->assertNotNull($invitation);
        $this->assertSame(InvitationProjet::STATUT_EN_ATTENTE, $invitation->getStatut());
    }

    /**
     * Acceptation dans une session qui a deja utilise le double-submit
     * (connexion avec le JS du navigateur, token aleatoire + cookie paire) :
     * la soumission du formulaire sans double-submit (origine seule) ne doit
     * pas etre refusee par le verrou de strategie de session.
     */
    public function testPostAcceptAfterDoubleSubmitLoginIsAccepted(): void
    {
        $projet = $this->createProjetChef('Invitation Lockout '.$this->runId);
        $invitee = $this->createUser('Vera', 'Invit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $invitation = $this->inviterParService($projet, $invitee->getEmail(), 'membre');

        $this->logout();

        // Connexion avec double-submit (comme le JS du navigateur).
        $tok = bin2hex(random_bytes(12));
        $this->client->getCookieJar()->set(new Cookie('csrf-token_'.$tok, 'csrf-token'));
        $this->client->request('POST', '/connexion', [
            'email' => $invitee->getEmail(),
            'password' => self::PASSWORD,
            '_csrf_token' => $tok,
        ]);
        $this->assertResponseRedirects();

        // Formulaire d'acceptation soumis sans double-submit : le verrou de
        // session ne doit pas bloquer (origine validee par le referer auto).
        $this->client->request('POST', '/invitation/'.$invitation->getToken(), [
            '_csrf_token' => 'csrf-token',
        ]);
        $this->assertResponseRedirects('/home/dashboard/projet-'.$projet->getId());
        $this->entityManager()->clear();
        $this->assertSame(2, $this->countMembresProjet($projet->getId()));
    }

    /**
     * POST cross-origin vers l'acceptation: refuse (422), aucun effet de
     * bord (invitation en attente, pas de membre). Le probe ne doit pas
     * non plus deverrouiller la session double-submit (anti-retrogradation):
     * le trait n'est tente que sur une origine valide.
     */
    public function testPostAcceptCrossOriginIsRefusedAndSideEffectFree(): void
    {
        $projet = $this->createProjetChef('Invitation CrossOrigin '.$this->runId);
        $invitee = $this->createUser('Xavi', 'InvitCross'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $invitation = $this->inviterParService($projet, $invitee->getEmail(), 'membre');

        $this->logout();

        // Session verrouillee en double-submit (comme le JS du navigateur).
        $tok = bin2hex(random_bytes(12));
        $this->client->getCookieJar()->set(new Cookie('csrf-token_'.$tok, 'csrf-token'));
        $this->client->request('POST', '/connexion', [
            'email' => $invitee->getEmail(),
            'password' => self::PASSWORD,
            '_csrf_token' => $tok,
        ]);
        $this->assertResponseRedirects();

        // Probe cross-origin (Sec-Fetch-Site cross-site): refuse en 422.
        $this->client->request('POST', '/invitation/'.$invitation->getToken(), ['_csrf_token' => 'csrf-token'], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.login-error', 'Le jeton CSRF est invalide. Veuillez renvoyer le formulaire.');

        // Aucun effet de bord: pas de membre, invitation toujours en attente.
        $this->entityManager()->clear();
        $this->assertSame(1, $this->countMembresProjet($projet->getId()));
        $invitation = $this->entityManager()->getRepository(InvitationProjet::class)->findOneBy(['token' => $invitation->getToken()]);
        $this->assertNotNull($invitation);
        $this->assertSame(InvitationProjet::STATUT_EN_ATTENTE, $invitation->getStatut());
    }

    // Helpers

    /**
     * Fixture projet avec une ligne chef_projet du chef (peutGerer).
     */
    private function createProjetChef(string $nom): Projet
    {
        $projet = $this->createProjet($nom, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');

        return $projet;
    }

    private function countInvitations(int $projetId): int
    {
        return (int) $this->entityManager()
            ->createQuery('SELECT COUNT(i.id) FROM App\Entity\InvitationProjet i WHERE i.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult();
    }

    private function countMembresProjet(int $projetId): int
    {
        return (int) $this->entityManager()
            ->createQuery('SELECT COUNT(m.utilisateur) FROM App\Entity\MembreProjet m WHERE m.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult();
    }

    private function invitationEnAttente(int $projetId, string $email): ?InvitationProjet
    {
        $invitation = $this->entityManager()
            ->getRepository(InvitationProjet::class)
            ->findEnAttenteEmail($projetId, $email);

        $this->assertNotNull($invitation, 'L\'invitation en attente attendue est absente de la base de test.');

        return $invitation;
    }

    /**
     * Invitation via le service de la session (e-mail envoyé, ligne persistée).
     */
    private function inviterParService(Projet $projet, string $email, string $role): InvitationProjet
    {
        self::getContainer()->get(InvitationService::class)->inviter($projet, $this->chef, $email, $role);

        return $this->invitationEnAttente($projet->getId(), $email);
    }

    /**
     * Ligne brute (expirée ou déjà utilisée) : le service ne crée que des
     * invitations vivantes, le rejeu passe par un insert SQL suivi.
     */
    private function insertRawInvitation(int $projetId, string $email, string $statut, \DateTimeInterface $expiration): string
    {
        $connection = $this->entityManager()->getConnection();
        $token = bin2hex(random_bytes(32));
        $connection->insert('invitation_projet', [
            'id_projet' => $projetId,
            'id_invite_par' => $this->chef->getId(),
            'email_invite' => $email,
            'token' => $token,
            'statut' => $statut,
            'date_creation' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'date_expiration' => $expiration->format('Y-m-d H:i:s'),
        ]);
        $this->rawInvitationIds[] = (int) $connection->lastInsertId();

        return $token;
    }
}
