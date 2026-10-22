<?php

namespace App\Tests\Functional\Home\Kanban;

use App\Entity\Colonne;
use App\Entity\Notification;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Kanban: tâches par colonne (modale, colonne présélectionnée), colonnes (créer/modifier/supprimer),
 * édition et suppression gardées par tâche, 403/404, CSRF forgé, DnD (fetch 204 et PRG).
 */
final class KanbanTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-kanban';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Kanban');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * Highlight du board : la tache avec notification non lue de l'utilisateur
     * porte la classe "taches-notifiee", les autres non ; le marquage lu
     * retire le highlight et le badge de la cloche.
     */
    public function testTacheAvecNotificationNonLueEstMiseEnEvidence(): void
    {
        $projet = $this->createProjet('Projet Kanban Notif '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'KanbanNotif'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Notifiee '.$this->runId, $this->chef, $membre);
        $autre = $this->createTache($colonne, 'Tache Muette '.$this->runId, $this->chef);
        $id = $projet->getId();

        // Notification in-app non lue du responsable (insertion directe,
        // les hooks d'attribution sont couverts ailleurs).
        $em = $this->entityManager();
        $notification = (new Notification())
            ->setUtilisateur($membre)
            ->setTache($tache)
            ->setType(Notification::TYPE_ATTRIBUTION)
            ->setContenu('Tache attribuee par Chef')
            ->setLien('/home/kanban/projet-'.$id.'#tache-ligne-'.$tache->getId())
            ->setDateCreation(new \DateTimeImmutable());
        $em->persist($notification);
        $em->flush();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // La carte notifiee est surlignee, l'autre non ; badge = 1 non lue.
        $this->assertSame(1, $crawler->filter('#tache-ligne-'.$tache->getId().'.taches-notifiee')->count());
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$autre->getId().'.taches-notifiee')->count());
        $this->assertSelectorTextContains('.notif-badge', '1');

        // Marquer la notification lue retire le highlight et le badge.
        $crawler = $this->client->request('GET', '/home/notifications');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Marquer lu')->form());
        $this->assertResponseRedirects('/home/notifications');

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tache->getId().'.taches-notifiee')->count());
        $this->assertSame(0, $crawler->filter('.notif-badge')->count());
    }

    /**
     * Portee de l'highlight par utilisateur: une notification non lue d'un
     * autre membre ne met pas en evidence la tache sur le board de l'utilisateur
     * qui n'a pas cette notification; elle l'est bien sur le board de son
     * destinataire.
     */
    public function testHighlightIsScopedToTheConnectedUser(): void
    {
        $projet = $this->createProjet('Projet Kanban Scope '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'KanbanScope'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $autre = $this->createUser('Autre', 'KanbanScope'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($autre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Scope '.$this->runId, $this->chef, $autre);
        $id = $projet->getId();

        // Notification non lue de "autre" (pas de "membre").
        $em = $this->entityManager();
        $notification = (new Notification())
            ->setUtilisateur($autre)
            ->setTache($tache)
            ->setType(Notification::TYPE_ATTRIBUTION)
            ->setContenu('Tache attribuee a Autre')
            ->setLien('/home/kanban/projet-'.$id.'#tache-ligne-'.$tache->getId())
            ->setDateCreation(new \DateTimeImmutable());
        $em->persist($notification);
        $em->flush();

        // Connecté comme "membre": aucune notification sur cette tache.
        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tache->getId().'.taches-notifiee')->count());
        $this->assertSame(0, $crawler->filter('.notif-badge')->count());

        // Connecté comme "autre": la carte est mise en evidence.
        $this->logout();
        $this->login($autre->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('#tache-ligne-'.$tache->getId().'.taches-notifiee')->count());
        $this->assertSelectorTextContains('.notif-badge', '1');
    }

    /**
     * Un membre crée une tâche depuis la modale de la première colonne (colonne présélectionnée), priorité
     * moyenne, ordre en fin de colonne, optionnels NULL si non renseignés.
     */
    public function testMemberCreatesATaskInTheFirstColumnByDefault(): void
    {
        $projet = $this->createProjet('Projet Kanban Create '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $premiere = $this->createColonne($projet, 'A faire', 1);
        $seconde = $this->createColonne($projet, 'En cours', 2);
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Le bouton + de la colonne ouvre la modale de création de la tâche.
        $this->assertSame(1, $crawler->filter('.kb-column .col-add[data-bs-target="#modal-colonne-'.$premiere->getId().'-tache"]')->count());
        $this->assertSelectorTextContains('#modal-colonne-'.$premiere->getId().'-tache .modal-title', 'Nouvelle tâche dans A faire');
        // Le sélecteur de colonne est présélectionné sur la colonne de la
        // modale (select : l'option selected porte la valeur).
        $this->assertSame((string) $premiere->getId(), $crawler->filter('#tache-creer-colonne-'.$premiere->getId().'-colonne option[selected]')->attr('value'));

        $valeurs = $crawler->filter('#tache-creer-colonne-'.$premiere->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$premiere->getId()]['titre'] = 'Tache Create '.$this->runId;

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'La tâche Tache Create '.$this->runId.' a été créée.');

        // La carte est dans la première colonne, pas la seconde.
        $premiereColonne = $this->kanbanColumn($crawler, 'A faire');
        $this->assertStringContainsString('Tache Create '.$this->runId, $premiereColonne->filter('.col-card h3')->text());
        $this->assertSame(0, $this->kanbanColumn($crawler, 'En cours')->filter('.col-card h3')->count());

        // Optionnels non renseignés : NULL en base, priorité moyenne, ordre 1.
        $tache = $this->tacheParTitre('Tache Create '.$this->runId);
        $this->assertNull($tache->getDescription());
        $this->assertNull($tache->getResponsable());
        $this->assertNull($tache->getDateEcheance());
        $this->assertNull($tache->getSprint());
        $this->assertSame('moyenne', $tache->getPriorite());
        $this->assertSame(1, $tache->getOrdre());
        $this->assertSame($premiere->getId(), $tache->getColonne()->getId());
    }

    /**
     * Une tâche créée avec sprint et responsable
     * compte dans la progression du sprint et porte les valeurs choisies.
     */
    public function testMemberCreatesATaskWithSprintAndResponsible(): void
    {
        $projet = $this->createProjet('Projet Kanban Affect '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $terminees = $this->createColonne($projet, 'Terminés', 2);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint Affect '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$colonne->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['titre'] = 'Tache Affect '.$this->runId;
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['priorite'] = 'urgente';
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['dateEcheance'] = '2026-12-31T18:00';
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['responsable'] = (string) $membre->getId();
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['sprint'] = (string) $sprint->getId();
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['colonne'] = (string) $terminees->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $tache = $this->tacheParTitre('Tache Affect '.$this->runId);
        $this->assertSame('urgente', $tache->getPriorite());
        $this->assertSame('2026-12-31', $tache->getDateEcheance()->format('Y-m-d'));
        $this->assertSame('18:00', $tache->getDateEcheance()->format('H:i'));
        $this->assertSame($membre->getId(), $tache->getResponsable()->getId());
        $this->assertSame($sprint->getId(), $tache->getSprint()->getId());
        $this->assertSame($terminees->getId(), $tache->getColonne()->getId());

        // La tâche compte dans le sprint (compteur + carte).
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $colonneSprint = $crawler->filter('.sprint-col')->reduce(
            fn ($c): bool => str_contains((string) $c->filter('header h2')->text(), 'Sprint Affect '.$this->runId)
        );
        $this->assertSame('1 tâches', $colonneSprint->filter('.col-count')->text());
        $this->assertStringContainsString('Tache Affect '.$this->runId, $colonneSprint->filter('.col-card h3')->text());
    }

    /**
     * Attribution d'une tâche: la notification du responsable porte le
     * lien généré par le routeur (route kanban + ancre carte).
     */
    public function testAttributionNotificationStoresRouterGeneratedLink(): void
    {
        $projet = $this->createProjet('Projet Lien Notif '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'LienNotif'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$colonne->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['titre'] = 'Tache Lien '.$this->runId;
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['responsable'] = (string) $membre->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $tache = $this->tacheParTitre('Tache Lien '.$this->runId);
        $this->assertNotNull($tache);
        $notification = $this->entityManager()->createQuery('SELECT n FROM App\Entity\Notification n WHERE n.tache = :tache AND n.utilisateur = :utilisateur')
            ->setParameter('tache', $tache)
            ->setParameter('utilisateur', $membre)
            ->getOneOrNullResult();
        $this->assertNotNull($notification, 'Le responsable est notifié de l\'attribution.');
        $this->assertSame('/home/kanban/projet-'.$id.'#tache-ligne-'.$tache->getId(), $notification->getLien());
    }

    /**
     * Titre vide, re-rendu 422 avec l'erreur du champ,
     * aucune tâche créée.
     */
    public function testInvalidCreateIsRerenderedWith422AndCreatesNothing(): void
    {
        $projet = $this->createProjet('Projet Kanban Invalid '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$colonne->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['titre'] = '';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('#tache-creer-colonne-'.$colonne->getId().' .invalid-feedback')->count());
        // La modale de la colonne se rouvre dans le re-rendu.
        $this->assertStringContainsString("document.getElementById('modal-colonne-".$colonne->getId()."-tache')", (string) $this->client->getResponse()->getContent());
        $this->assertNull($this->tacheParTitre(''));
        $this->assertSame(0, $this->tacheCount($id));
    }

    /**
     * Le responsable de la tâche peut l'éditer
     * (titre, priorité, sprint) depuis la modale, flash de succès.
     */
    public function testResponsibleCanEditTheTask(): void
    {
        $projet = $this->createProjet('Projet Kanban Edit '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint Edit '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $tache = $this->createTache($colonne, 'Tache Edit '.$this->runId, $this->chef, $membre);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-modifier-btn')->count());
        // Le responsable édite mais ne supprime pas (créateur, chef, admin).
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-delete-btn')->count());
        $valeurs = $crawler->filter('#tache-'.$tacheId.'-modifier')->form()->getPhpValues();
        $valeurs['tache_'.$tacheId.'_modifier']['titre'] = 'Tache Éditée '.$this->runId;
        $valeurs['tache_'.$tacheId.'_modifier']['priorite'] = 'urgente';
        $valeurs['tache_'.$tacheId.'_modifier']['sprint'] = (string) $sprint->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $tache = $this->refind($tache);
        $this->assertSame('Tache Éditée '.$this->runId, $tache->getTitre());
        $this->assertSame('urgente', $tache->getPriorite());
        $this->assertSame($sprint->getId(), $tache->getSprint()->getId());

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'La tâche Tache Edit '.$this->runId.' a été modifiée.');
        $this->assertStringContainsString('Tache Éditée '.$this->runId, $crawler->filter('.col-card h3')->text());
    }

    /**
     * Un membre ni chef ni responsable ne peut pas éditer une tâche: le formulaire est traité en mode
     * déplacé, les champs d'édition forgés sont ignorés, jeton invalide: 422, rien ne change.
     */
    public function testForeignMemberCannotEditATask(): void
    {
        $projet = $this->createProjet('Projet Kanban Etranger '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $autre = $this->createUser('Autre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($autre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Etranger '.$this->runId, $membre, $membre);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        // Connexion du membre "autre" : ni chef, ni responsable, ni créateur.
        $this->logout();
        $this->login($autre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Pas de bouton d'édition sur cette tâche, le bouton Déplacer est là
        // (modale réduite) et pas de bouton Supprimer.
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-modifier-btn')->count());
        $this->assertSame(1, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-deplacer-btn')->count());
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-delete-btn')->count());

        $this->client->request('POST', '/home/kanban/projet-'.$id, [
            'tache_'.$tacheId.'_modifier' => ['titre' => 'Tache Pirate '.$this->runId, 'description' => '', 'priorite' => 'basse', 'dateEcheance' => '', 'responsable' => '', 'sprint' => '', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.flash-message', 'Requête invalide.');
        $this->assertSame('Tache Etranger '.$this->runId, $this->refind($tache)->getTitre());
    }

    /**
     * Un membre sans droit d'édition déplace une tâche depuis la modale Déplacer (colonne + position); les
     * champs d'édition soumis sont ignorés, PRG + flash, persisté après F5.
     */
    public function testMemberMovesATaskThroughTheReducedModal(): void
    {
        $projet = $this->createProjet('Projet Kanban Reduite '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $responsable = $this->createUser('Resp', 'KanbanRed'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($responsable, $projet, 'membre');
        $membre = $this->createUser('Membre', 'KanbanRed'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $a = $this->createColonne($projet, 'A faire', 1);
        $b = $this->createColonne($projet, 'En cours', 2);
        $tache = $this->createTache($a, 'Tache Reduite '.$this->runId, $responsable, $responsable);
        $this->createTache($b, 'B1 '.$this->runId, $this->chef);
        $b2 = $this->createTache($b, 'B2 '.$this->runId, $this->chef);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Bouton Déplacer seul, pas d'édition ni de suppression.
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-modifier-btn')->count());
        $this->assertSame(1, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-deplacer-btn')->count());
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-delete-btn')->count());

        // La modale réduite ne porte que colonne + position.
        $valeurs = $crawler->filter('#tache-'.$tacheId.'-modifier')->form()->getPhpValues();
        $this->assertArrayNotHasKey('titre', $valeurs['tache_'.$tacheId.'_modifier']);
        $this->assertArrayNotHasKey('priorite', $valeurs['tache_'.$tacheId.'_modifier']);
        $valeurs['tache_'.$tacheId.'_modifier']['colonne'] = (string) $b->getId();
        $valeurs['tache_'.$tacheId.'_modifier']['position'] = 'avant:'.$b2->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        // Déplacement avant B2 (donc derrière B1), réindexation 1..3, champs
        // d'édition ignorés.
        $this->assertSame(
            ['B1 '.$this->runId, 'Tache Reduite '.$this->runId, 'B2 '.$this->runId],
            $this->titresColonne($b)
        );
        $this->assertSame('Tache Reduite '.$this->runId, $this->refind($tache)->getTitre());
        $this->assertSame(0, $this->entityManager()->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t WHERE t.colonne = :colonne')->setParameter('colonne', $a)->getSingleScalarResult());

        // F5 : flash de succès, carte dans la colonne cible (ordre persisté).
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'Tâche déplacée.');
        $noms = [];
        $this->kanbanColumn($crawler, 'En cours')->filter('.col-card h3')->each(function ($n) use (&$noms): void {
            $noms[] = trim($n->text());
        });
        $this->assertSame(['B1 '.$this->runId, 'Tache Reduite '.$this->runId, 'B2 '.$this->runId], $noms);
    }

    /**
     * Création d'une tâche avant une carte existante via la modale (sélecteur Avant la tâche),
     * réindexation, persisté après F5.
     */
    public function testMemberCreatesATaskBeforeAnExistingTask(): void
    {
        $projet = $this->createProjet('Projet Kanban PosCreate '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'KanbanPosC'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $a = $this->createColonne($projet, 'A faire', 1);
        $this->createTache($a, 'T1 '.$this->runId, $this->chef);
        $t2 = $this->createTache($a, 'T2 '.$this->runId, $this->chef);
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$a->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$a->getId()]['titre'] = 'T Nouvelle '.$this->runId;
        $valeurs['tache_creer_colonne_'.$a->getId()]['position'] = 'avant:'.$t2->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        // Nouvelle carte entre T1 et T2, colonne réindexée 1..3.
        $this->assertSame(['T1 '.$this->runId, 'T Nouvelle '.$this->runId, 'T2 '.$this->runId], $this->titresColonne($a));

        // F5 : flash de succès, ordre des cartes suivi par la base.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'La tâche T Nouvelle '.$this->runId.' a été créée.');
        $noms = [];
        $this->kanbanColumn($crawler, 'A faire')->filter('.col-card h3')->each(function ($n) use (&$noms): void {
            $noms[] = trim($n->text());
        });
        $this->assertSame(['T1 '.$this->runId, 'T Nouvelle '.$this->runId, 'T2 '.$this->runId], $noms);
    }

    /**
     * Sélecteur de position avec un titre littéral du type "X (id)": la cle de
     * desambiguisation du dupliqué peut etre occupee par ce titre, les trois
     * taches doivent rester selectionnables (aucune option ecrasee).
     */
    public function testPositionSelectorSurvivesALiteralDisambiguatedTitle(): void
    {
        $projet = $this->createProjet('Projet Kanban PosLit '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'KanbanPosLit'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $a = $this->createColonne($projet, 'A faire', 1);
        $titre = 'PosDup X '.$this->runId;
        $t1 = $this->createTache($a, $titre, $this->chef);
        $t3 = $this->createTache($a, $titre, $this->chef);
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        // Tache au titre littéral égal à la cle de desambiguisation de $t3,
        // placee entre $t1 et $t3.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$a->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$a->getId()]['titre'] = $titre.' ('.$t3->getId().')';
        $valeurs['tache_creer_colonne_'.$a->getId()]['position'] = 'avant:'.$t3->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);
        $t2 = $this->tacheParTitre($titre.' ('.$t3->getId().')');
        $this->assertNotNull($t2);

        // Les trois taches restent dans le sélecteur, chacune sélectionnable
        // une seule fois.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeursPosition = [];
        $crawler->filter('#tache-creer-colonne-'.$a->getId().' select[name="tache_creer_colonne_'.$a->getId().'[position]"] option')->each(function ($option) use (&$valeursPosition): void {
            $valeursPosition[] = (string) $option->attr('value');
        });

        foreach ([$t1, $t2, $t3] as $tache) {
            $compte = count(array_filter($valeursPosition, static fn (string $v): bool => $v === 'avant:'.$tache->getId()));
            $this->assertSame(1, $compte, 'La tache '.$tache->getId().' doit rester selectionnable dans le sélecteur de position.');
        }
    }

    /**
     * Position forgée sur une carte d'une autre colonne (ou une carte inexistante): 422, rien n'est créé.
     */
    public function testTaskCreationWithAForgedPositionIsRefusedWith422(): void
    {
        $projet = $this->createProjet('Projet Kanban PosInv '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createColonne($projet, 'A faire', 1);
        $b = $this->createColonne($projet, 'En cours', 2);
        $tB = $this->createTache($b, 'TB '.$this->runId, $this->chef);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$a->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$a->getId()]['titre'] = 'T Forgee '.$this->runId;
        // Carte de la colonne B : hors de la colonne cible.
        $valeurs['tache_creer_colonne_'.$a->getId()]['position'] = 'avant:'.$tB->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        // L'erreur de position est rendue dans la modale (re-rendu), pas en
        // toast.
        $this->assertStringContainsString('Position invalide.', (string) $this->client->getResponse()->getContent());
        $this->assertNull($this->tacheParTitre('T Forgee '.$this->runId));

        // Carte inexistante : aussi refusé en 422.
        $valeurs2 = $crawler->filter('#tache-creer-colonne-'.$a->getId())->form()->getPhpValues();
        $valeurs2['tache_creer_colonne_'.$a->getId()]['titre'] = 'T Forgee '.$this->runId;
        $valeurs2['tache_creer_colonne_'.$a->getId()]['position'] = 'avant:999999';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs2);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Position invalide.', (string) $this->client->getResponse()->getContent());
        // Seule TB subsiste : la tâche forgée n'a pas été créée.
        $this->assertSame(1, $this->tacheCount($id));
    }

    /**
     * Création d'une colonne en tête du tableau via la modale (sélecteur Position), réindexation,
     * persisté après F5.
     */
    public function testChefCreatesAColumnAtTheBeginningOfTheBoard(): void
    {
        $projet = $this->createProjet('Projet Kanban ColPos '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A '.$this->runId, 1);
        $this->createColonne($projet, 'B '.$this->runId, 2);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = 'C '.$this->runId;
        $valeurs['colonne_creer']['position'] = 'debut';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $this->assertSame([
            'C '.$this->runId => 1,
            'A '.$this->runId => 2,
            'B '.$this->runId => 3,
        ], $this->ordresColonnes($id));

        // F5 : deux flashes rendus dans la page, têtes du board réordonnées.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Colonne déplacée.', $contenu);
        $this->assertStringContainsString('La colonne C '.$this->runId.' a été créée.', $contenu);
        $this->assertSame(['C '.$this->runId, 'A '.$this->runId, 'B '.$this->runId], $this->ordreColonnesBoard($crawler));
    }

    /**
     * Création d'une colonne sur un board vide (aucune colonne): "debut"
     * résout à la première position, la création n'est pas refusée.
     */
    public function testColumnCreationAtTheBeginningOfAnEmptyBoard(): void
    {
        $projet = $this->createProjet('Projet Kanban ColDebVide '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = 'C Vide '.$this->runId;
        $valeurs['colonne_creer']['position'] = 'debut';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);
        $this->assertSame(1, $this->colonneCount($id));
    }

    /**
     * Les choix "Après : X" et "Avant : X" insèrent la colonne entre les existantes (milieu, fin); un id
     * falsifié est refusé (Position invalide.), la colonne n'est pas créée.
     */
    public function testChefCreatesAColumnBetweenColumns(): void
    {
        $projet = $this->createProjet('Projet Kanban ColPosInt '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A '.$this->runId, 1);
        $b = $this->createColonne($projet, 'B '.$this->runId, 2);
        $c = $this->createColonne($projet, 'C '.$this->runId, 3);
        $id = $projet->getId();

        // "Après : B" = insérer avant C (milieu), réindexation.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = 'D '.$this->runId;
        $valeurs['colonne_creer']['position'] = 'apres:'.$b->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
            'D '.$this->runId => 3,
            'C '.$this->runId => 4,
        ], $this->ordresColonnes($id));

        // F5 : deux flashes dans la page, têtes du board réordonnées.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Colonne déplacée.', $contenu);
        $this->assertStringContainsString('La colonne D '.$this->runId.' a été créée.', $contenu);
        $this->assertSame(['A '.$this->runId, 'B '.$this->runId, 'D '.$this->runId, 'C '.$this->runId], $this->ordreColonnesBoard($crawler));

        // "Avant : C" = même emplacement, insérer avant C.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = 'E '.$this->runId;
        $valeurs['colonne_creer']['position'] = 'avant:'.$c->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
            'D '.$this->runId => 3,
            'E '.$this->runId => 4,
            'C '.$this->runId => 5,
        ], $this->ordresColonnes($id));

        // "Après : C" (dernière colonne) = ajout en fin de tableau.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = 'F '.$this->runId;
        $valeurs['colonne_creer']['position'] = 'apres:'.$c->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
            'D '.$this->runId => 3,
            'E '.$this->runId => 4,
            'C '.$this->runId => 5,
            'F '.$this->runId => 6,
        ], $this->ordresColonnes($id));

        // Id falsifié : la page est re-rendue avec l'erreur sur le champ
        // Position, la colonne n'est pas créée.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = 'G '.$this->runId;
        $valeurs['colonne_creer']['position'] = 'apres:999999';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Position invalide.', $contenu);
        $this->assertStringNotContainsString('La colonne G '.$this->runId.' a été créée.', $contenu);
        $this->assertSame(6, count($this->ordresColonnes($id)));
    }

    /**
     * Déplacement d'une colonne depuis la modale d'édition (sélecteur Position), PRG + flash,
     * persisté après F5.
     */
    public function testChefMovesAColumnThroughTheEditModal(): void
    {
        $projet = $this->createProjet('Projet Kanban ColMod '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A '.$this->runId, 1);
        $b = $this->createColonne($projet, 'B '.$this->runId, 2);
        $this->createColonne($projet, 'C '.$this->runId, 3);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-'.$b->getId().'-modifier')->form()->getPhpValues();
        $valeurs['colonne_'.$b->getId().'_modifier']['nom'] = 'B2 '.$this->runId;
        $valeurs['colonne_'.$b->getId().'_modifier']['position'] = 'debut';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $this->assertSame([
            'B2 '.$this->runId => 1,
            'A '.$this->runId => 2,
            'C '.$this->runId => 3,
        ], $this->ordresColonnes($id));

        // F5 : renommage + déplacement persistés, deux flashes dans la page.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Colonne déplacée.', $contenu);
        $this->assertStringContainsString('La colonne B '.$this->runId.' a été modifiée.', $contenu);
        $this->assertSame(['B2 '.$this->runId, 'A '.$this->runId, 'C '.$this->runId], $this->ordreColonnesBoard($crawler));
    }

    /**
     * Le responsable édite sa tâche et la déplace avant une carte d'une autre colonne en une seule
     * soumission (modale pleine), deux flashes, persisté après F5.
     */
    public function testResponsibleMovesATaskThroughTheFullModalWithPosition(): void
    {
        $projet = $this->createProjet('Projet Kanban ModPos '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'KanbanMP'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $a = $this->createColonne($projet, 'A faire', 1);
        $b = $this->createColonne($projet, 'En cours', 2);
        $tache = $this->createTache($a, 'Tache ModPos '.$this->runId, $membre, $membre);
        $this->createTache($b, 'B1 '.$this->runId, $this->chef);
        $b2 = $this->createTache($b, 'B2 '.$this->runId, $this->chef);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-modifier-btn')->count());
        $valeurs = $crawler->filter('#tache-'.$tacheId.'-modifier')->form()->getPhpValues();
        $valeurs['tache_'.$tacheId.'_modifier']['titre'] = 'Tache ModPos Editee '.$this->runId;
        $valeurs['tache_'.$tacheId.'_modifier']['colonne'] = (string) $b->getId();
        $valeurs['tache_'.$tacheId.'_modifier']['position'] = 'avant:'.$b2->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        // Edition + déplacement en un seul passage, colonne B réindexée
        // (avant B2, donc derrière B1).
        $this->assertSame('Tache ModPos Editee '.$this->runId, $this->refind($tache)->getTitre());
        $this->assertSame(['B1 '.$this->runId, 'Tache ModPos Editee '.$this->runId, 'B2 '.$this->runId], $this->titresColonne($b));

        // F5 : les deux flashes dans la page, carte déplacée avec le nouveau
        // titre.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('La tâche Tache ModPos '.$this->runId.' a été modifiée.', $contenu);
        $this->assertStringContainsString('Tâche déplacée.', $contenu);
        $noms = [];
        $this->kanbanColumn($crawler, 'En cours')->filter('.col-card h3')->each(function ($n) use (&$noms): void {
            $noms[] = trim($n->text());
        });
        $this->assertSame(['B1 '.$this->runId, 'Tache ModPos Editee '.$this->runId, 'B2 '.$this->runId], $noms);
    }

    /**
     * Le créateur supprime sa tâche depuis la modale de
     * confirmation, flash de succès.
     */
    public function testCreatorCanDeleteOwnTask(): void
    {
        $projet = $this->createProjet('Projet Kanban Delete '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Delete '.$this->runId, $membre);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Le créateur non chef ne voit que le bouton Supprimer.
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-modifier-btn')->count());
        $this->assertSame(1, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-delete-btn')->count());
        $this->assertSelectorTextContains('#modal-tache-'.$tacheId.'-supprimer .modal-body', 'Supprimer la tâche');
        $valeurs = $crawler->filter('#tache-'.$tacheId.'-delete')->form()->getPhpValues();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $this->assertNull($this->entityManager()->find(Tache::class, $tacheId));

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'La tâche Tache Delete '.$this->runId.' a été supprimée.');
        $this->assertStringNotContainsString('Tache Delete '.$this->runId, $crawler->filter('.kanban-board')->text());
    }

    /**
     * Un membre ni créateur, ni chef, ni responsable
     * POST la suppression d'une tâche d'autrui, refusé 403, la tâche reste.
     */
    public function testMemberCannotDeleteAForeignTask(): void
    {
        $projet = $this->createProjet('Projet Kanban DeleteAutrui '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $autre = $this->createUser('Autre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($autre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache DeleteAutrui '.$this->runId, $membre);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($autre->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/home/kanban/projet-'.$id, [
            'tache_'.$tacheId.'_supprimer' => ['_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->entityManager()->find(Tache::class, $tacheId));
    }

    /**
     * L'admin global (non membre du projet) crée et supprime
     * des tâches du kanban (intervention modératrice).
     */
    public function testAdminCanCreateAndDeleteTasksWithoutMembership(): void
    {
        $projet = $this->createProjet('Projet Kanban Admin '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $id = $projet->getId();

        $admin = $this->createUser('Admin', 'Kanban'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$colonne->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['titre'] = 'Tache Admin '.$this->runId;

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);
        $tache = $this->tacheParTitre('Tache Admin '.$this->runId);
        $this->assertNotNull($tache);
        $this->assertSame($colonne->getId(), $tache->getColonne()->getId());

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $valeurs = $crawler->filter('#tache-'.$tache->getId().'-delete')->form()->getPhpValues();
        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);
        $this->assertNull($this->entityManager()->find(Tache::class, $tache->getId()));
    }

    /**
     * Le bouton en bout de board ouvre la modale de création de colonne: placement en fin de projet
     * (max + 1) avec sa couleur, tête kb-tag--slug pour un nom inconnu.
     */
    public function testMemberCreatesAColumnAtTheEndOfTheBoard(): void
    {
        $projet = $this->createProjet('Projet Kanban Colonne '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $this->createColonne($projet, 'A faire', 1);
        $this->createColonne($projet, 'En cours', 2);
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('button.col-add-col')->count());

        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = 'Bac à sable '.$this->runId;
        $valeurs['colonne_creer']['couleur'] = '#3498db';
        $valeurs['colonne_creer']['icone'] = 'bi-bucket';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $colonne = $this->entityManager()
            ->createQuery('SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projetId AND c.nom = :nom')
            ->setParameter('projetId', $id)
            ->setParameter('nom', 'Bac à sable '.$this->runId)
            ->getOneOrNullResult();
        $this->assertNotNull($colonne);
        $this->assertSame(3, $colonne->getOrdre());
        $this->assertSame('#3498db', $colonne->getCouleur());
        $this->assertSame('bi-bucket', $colonne->getIcone());

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'La colonne Bac à sable '.$this->runId.' a été créée.');
        $nouvelle = $this->kanbanColumn($crawler, 'Bac à sable '.$this->runId);
        // Nom inconnu : classe kb-tag--slug neutre dérivée du nom (accents
        // retirés, sans substitution).
        $this->assertStringContainsString('kb-tag--bac-sable', $nouvelle->filter('header')->attr('class'));
        // Icône et couleur de la colonne dans la tête kanban.
        $this->assertStringContainsString('bi-bucket', $nouvelle->filter('header i')->attr('class'));
        $this->assertStringContainsString('#3498db', (string) $nouvelle->filter('header')->attr('style'));
        // Bleu de luminance moyenne : texte sombre, meilleur contraste que
        // le blanc (5,99:1 contre 3,15:1).
        $this->assertStringContainsString('color: #111', (string) $nouvelle->filter('header')->attr('style'));
        // Colonne claire (luminance au-dessus du seuil) : texte sombre.
        $projet = $this->refind($projet);
        $this->createColonne($projet, 'Colonne Claire '.$this->runId, 4, '#ffffcc');
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $claire = $this->kanbanColumn($crawler, 'Colonne Claire '.$this->runId);
        $this->assertStringContainsString('color: #111', (string) $claire->filter('header')->attr('style'));

        // Même icône et couleur dans l'Avancement global du dashboard.
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $dbColonne = $crawler->filter('.db-column')->reduce(
            fn ($c): bool => str_contains((string) $c->filter('header h2')->text(), 'Bac à sable '.$this->runId)
        );
        $this->assertSame(1, $dbColonne->count());
        $this->assertStringContainsString('bi-bucket', $dbColonne->filter('header i')->attr('class'));
        $this->assertStringContainsString('#3498db', (string) $dbColonne->filter('header')->attr('style'));
    }

    /**
     * Un membre modifie le nom, la couleur et l'icône d'une
     * colonne, PRG, l'en-tête kanban et l'Avancement global sont à jour.
     */
    public function testMemberCanEditAColumn(): void
    {
        $projet = $this->createProjet('Projet Kanban EditCol '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'Colonne Avant '.$this->runId, 1, '#ff0000', 'bi-bucket');
        $id = $projet->getId();
        $colId = $colonne->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('button.colonne-modifier-btn[data-bs-target="#modal-colonne-'.$colId.'-modifier"]')->count());

        $valeurs = $crawler->filter('#colonne-'.$colId.'-modifier')->form()->getPhpValues();
        $valeurs['colonne_'.$colId.'_modifier']['nom'] = 'Colonne Apres '.$this->runId;
        $valeurs['colonne_'.$colId.'_modifier']['couleur'] = '#2ecc71';
        $valeurs['colonne_'.$colId.'_modifier']['icone'] = 'bi-flag';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $colonne = $this->entityManager()->find(Colonne::class, $colId);
        $this->assertSame('Colonne Apres '.$this->runId, $colonne->getNom());
        $this->assertSame('#2ecc71', $colonne->getCouleur());
        $this->assertSame('bi-flag', $colonne->getIcone());

        // PRG : le flash porte le nom avant, l'en-tête le nom après (slug
        // recalculé, icône et couleur mises à jour).
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'La colonne Colonne Avant '.$this->runId.' a été modifiée.');
        $this->assertSame(1, $crawler->filter('.kb-column')->count());
        $apres = $this->kanbanColumn($crawler, 'Colonne Apres '.$this->runId);
        $this->assertStringContainsString('kb-tag--colonne-apres', $apres->filter('header')->attr('class'));
        $this->assertStringContainsString('bi-flag', $apres->filter('header i')->attr('class'));
        $this->assertStringContainsString('#2ecc71', (string) $apres->filter('header')->attr('style'));

        // L'Avancement global du dashboard suit le nouveau libellé.
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $dbColonne = $crawler->filter('.db-column')->reduce(
            fn ($c): bool => str_contains((string) $c->filter('header h2')->text(), 'Colonne Apres '.$this->runId)
        );
        $this->assertSame(1, $dbColonne->count());
        $this->assertStringContainsString('bi-flag', $dbColonne->filter('header i')->attr('class'));
        $this->assertStringContainsString('#2ecc71', (string) $dbColonne->filter('header')->attr('style'));
    }

    /**
     * Nom vide soumis, 422, la modale se rouvre avec le
     * message d'erreur et les valeurs soumises, la colonne est intacte.
     */
    public function testColumnEditWithEmptyNameIsRefusedWith422(): void
    {
        $projet = $this->createProjet('Projet Kanban EditKO '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Colonne Intacte '.$this->runId, 1, '#ff0000', 'bi-bucket');
        $id = $projet->getId();
        $colId = $colonne->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();

        $valeurs = $crawler->filter('#colonne-'.$colId.'-modifier')->form()->getPhpValues();
        $valeurs['colonne_'.$colId.'_modifier']['nom'] = '';
        $valeurs['colonne_'.$colId.'_modifier']['couleur'] = '#2ecc71';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $contenu = (string) $this->client->getResponse()->getContent();
        // La modale du formulaire en échec se rouvre toute seule.
        $this->assertStringContainsString('getElementById(\'modal-colonne-'.$colId.'-modifier\')', $contenu);
        $this->assertStringContainsString('Saisissez le nom de la colonne.', $contenu);
        // La couleur soumise est préservée dans le champ, le nom reste vide.
        $this->assertStringContainsString('value="#2ecc71"', $contenu);
        $this->assertStringContainsString('name="colonne_'.$colId.'_modifier[nom]" value=""', $contenu);

        $this->assertSame('Colonne Intacte '.$this->runId, $this->entityManager()->find(Colonne::class, $colId)->getNom());
        $this->assertSame('#ff0000', $this->entityManager()->find(Colonne::class, $colId)->getCouleur());
    }

    /**
     * Suppression d'une colonne vide, 302 + flash, la
     * colonne disparaît du board.
     */
    public function testEmptyColumnCanBeDeleted(): void
    {
        $projet = $this->createProjet('Projet Kanban DelCol '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Colonne Vide '.$this->runId, 1);
        $this->createColonne($projet, 'A faire', 2);
        $id = $projet->getId();
        $colId = $colonne->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();

        $valeurs = $crawler->filter('#colonne-'.$colId.'-delete')->form()->getPhpValues();
        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);
        $this->assertNull($this->entityManager()->find(Colonne::class, $colId));

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'La colonne Colonne Vide '.$this->runId.' a été supprimée.');
        $this->assertSame(0, $crawler->filter('#colonne-ligne-'.$colId)->count());
        $this->assertSame(1, $crawler->filter('.kb-column')->count());
    }

    /**
     * Suppression d'une colonne avec des tâches: 422 avec le message du nombre de tâches, la colonne
     * et les tâches restent intactes.
     */
    public function testNonEmptyColumnDeletionIsRefusedWith422(): void
    {
        $projet = $this->createProjet('Projet Kanban DelPleine '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Colonne Pleine '.$this->runId, 1);
        $this->createTache($colonne, 'Tache Retenue 1 '.$this->runId, $this->chef);
        $this->createTache($colonne, 'Tache Retenue 2 '.$this->runId, $this->chef);
        $id = $projet->getId();
        $colId = $colonne->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // La modale de confirmation affiche le nombre de tâches de la colonne.
        $this->assertSelectorTextContains('#modal-colonne-'.$colId.'-supprimer .modal-body', '(2 tâches) ? Cette action est irréversible.');

        $valeurs = $crawler->filter('#colonne-'.$colId.'-delete')->form()->getPhpValues();
        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        // L'erreur racine du formulaire est rendue dans la modale (l'apostrophe
        // est HTML-échappée, d'où l'assertion sur le DOM).
        $erreur = $this->client->getCrawler()->filter('.kanban-action-error');
        $this->assertSame(1, $erreur->count());
        $this->assertStringContainsString('La colonne contient encore 2 tâches : videz-la d\'abord.', trim($erreur->text()));
        // La modale de suppression se rouvre avec l'erreur en corps.
        $this->assertStringContainsString('getElementById(\'modal-colonne-'.$colId.'-supprimer\')', (string) $this->client->getResponse()->getContent());

        $this->assertSame(1, $this->colonneCount($id));
        $this->assertSame(2, $this->tacheCount($id));
    }

    /**
     * Un membre POST l'édition d'une tâche qu'il ne peut pas modifier: les champs d'édition sont ignorés
     * (formulaire réduit), jeton invalide, le toast est dans le re-rendu, rien ne change.
     */
    public function testMemberCannotEditAForeignTask(): void
    {
        $projet = $this->createProjet('Projet Kanban 403 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Chef '.$this->runId, $this->chef, null);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/home/kanban/projet-'.$id, [
            'tache_'.$tacheId.'_modifier' => ['titre' => 'HACK '.$this->runId, 'description' => '', 'priorite' => 'moyenne', 'dateEcheance' => '', 'responsable' => '', 'sprint' => '', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.flash-message', 'Requête invalide.');
        $this->assertSame('Tache Chef '.$this->runId, $this->tacheParTitre('Tache Chef '.$this->runId)->getTitre());
    }

    /**
     * Nom vide, re-rendu 422 avec l'erreur du champ,
     * aucune colonne créée.
     */
    public function testInvalidColumnCreateIsRerenderedWith422(): void
    {
        $projet = $this->createProjet('Projet Kanban ColonneInv '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A faire', 1);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = '';

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('#colonne-creer-nom.invalid-feedback, #colonne-creer-nom ~ .invalid-feedback')->count() + $this->client->getCrawler()->filter('#colonne-creer .invalid-feedback')->count());
        $this->assertSame(1, (int) $this->entityManager()->createQuery('SELECT COUNT(c.id) FROM App\Entity\Colonne c WHERE c.projet = :projetId')
            ->setParameter('projetId', $id)
            ->getSingleScalarResult());
    }

    /**
     * Un non-membre non-admin POST la création de
     * colonne, refusé 403 (la page elle-même est en 403).
     */
    public function testNonMemberColumnCreateIsRefusedWith403(): void
    {
        $projet = $this->createProjet('Projet Kanban ColonneInterdit '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A faire', 1);
        $id = $projet->getId();

        $bob = $this->createUser('Bob', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/home/kanban/projet-'.$id, [
            'colonne_creer' => ['nom' => 'Colonne Pirate '.$this->runId, 'couleur' => '#123456', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        // La colonne seed existe, la colonne pirate n'a pas été créée.
        $this->assertSame(1, $this->colonneCount($id));
    }

    /**
     * Un membre du projet ouvre le kanban du projet (200) avec les colonnes et tâches réelles.
     */
    public function testMemberOpensTheProjectKanbanWithRealData(): void
    {
        $projet = $this->createProjet('Projet Kanban Acces '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Acces '.$this->runId, $this->chef, $membre);
        $tache->setDateEcheance(new \DateTimeImmutable('2026-12-31 09:30'));
        $this->entityManager()->flush();
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Projet Kanban Acces '.$this->runId, $crawler->filter('.page-subtitle')->text());
        // Colonne réelle : tête kb-tag d'origine mappée par le nom.
        $col = $this->kanbanColumn($crawler, 'A faire');
        $this->assertStringContainsString('kb-tag--todo', $col->filter('header')->attr('class'));
        $this->assertSame('1 tâches', $col->filter('.col-count')->text());
        // Carte réelle : titre, responsable, tag priorité, échéance.
        $carte = $col->filter('.col-card');
        $this->assertSame('Tache Acces '.$this->runId, $carte->filter('h3')->text());
        $this->assertStringContainsString('Membre Kanban', $carte->filter('.assignee')->text());
        $this->assertStringContainsString('Moyenne', $carte->filter('.tag')->text());
        $this->assertStringContainsString('31/12/2026', $carte->filter('.tache-echeance')->text());
        // Le bouton + de la colonne pointe vers la modale de création.
        $this->assertSame(1, $col->filter('button.col-add[data-bs-target="#modal-colonne-'.$colonne->getId().'-tache"]')->count());
    }

    /**
     * Sans projet-id, le kanban redirige vers le premier projet actif; compte sans projet, état vide sans projet-id dans l'URL.
     */
    public function testDefaultKanbanPageRedirectsToTheFirstActiveProjectAndEmptyState(): void
    {
        $premier = $this->createProjet('Projet Kanban Def A '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $premier, 'chef_projet');
        $second = $this->createProjet('Projet Kanban Def B '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $second, 'chef_projet');
        $colonne = $this->createColonne($second, 'A faire', 1);
        $this->createTache($colonne, 'Tache Def B '.$this->runId, $this->chef);

        $this->client->request('GET', '/home/kanban');
        $this->assertResponseRedirects('/home/kanban/projet-'.$premier->getId());

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSame('/home/kanban/projet-'.$premier->getId(), $this->client->getRequest()->getRequestUri());
        $this->assertStringContainsString('Projet Kanban Def A '.$this->runId, $crawler->filter('.page-subtitle')->text());
        $this->assertStringNotContainsString('Tache Def B', $crawler->filter('.kanban-board')->text());

        // Compte sans projet actif : état vide.
        $bob = $this->createUser('Bob', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.dashboard-empty', 'Aucun projet actif');
        $this->assertSame(1, $crawler->filter('.dashboard-empty a[href="/home/gestion-projets"]')->count());
        $this->assertSame(0, $crawler->filter('.tache-creer-form')->count());
        $this->assertSame(0, $crawler->filter('#colonne-creer')->count());
        $this->assertSame(0, $crawler->filter('.kb-column')->count());
    }

    /**
     * Un non-membre non-admin est refusé (403) sur le kanban du projet.
     */
    public function testNonMemberGets403OnForeignProjectKanbanPage(): void
    {
        $projet = $this->createProjet('Projet Kanban Interdit '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');

        $bob = $this->createUser('Bob', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$projet->getId());
        $this->assertResponseStatusCodeSame(403);
        // La page d'erreur du mode dev expose le code source de l'appelant,
        // donc on vérifie le rendu : aucun board, aucun titre du projet.
        $this->assertSame(0, $crawler->filter('.kanban-board')->count());
        foreach ($crawler->filter('h1, h2') as $n) {
            $this->assertStringNotContainsString('Projet Kanban Interdit', (string) $n->nodeValue);
        }
    }

    /**
     * Projet archivé, kanban en 404.
     */
    public function testArchivedProjectKanbanPageIs404(): void
    {
        $projet = $this->createProjet('Projet Kanban Archive '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->client->submit($crawler->filter('#projet-'.$id.'-archive')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * POST cross-site avec jeton factice sur la création, refusé 422 avec une erreur de formulaire, aucune tâche créée.
     */
    public function testForgedCrossSitePostChangesNothing(): void
    {
        $projet = $this->createProjet('Projet Kanban Forge '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$colonne->getId())->form()->getPhpValues();
        $valeurs['tache_creer_colonne_'.$colonne->getId()]['titre'] = 'Tache Forge '.$this->runId;

        // Le client renvoie toujours un Referer valide, d'où une requête
        // cross-site sur le jeton.
        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs, [], ['HTTP_REFERER' => 'https://site-malveillante.example/attaque']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('.kanban-action-error')->count());

        $this->assertNull($this->tacheParTitre('Tache Forge '.$this->runId));
    }

    /**
     * POST périmé : tâche supprimée entre le rendu et la soumission de sa
     * suppression kanban, avertissement puis retour, pas d'échec silencieux.
     */
    public function testStalePostOnDeletedTaskWarnsAndReturns(): void
    {
        $projet = $this->createProjet('Projet Kanban StaleTache '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Stale '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-'.$tacheId.'-delete')->form()->getPhpValues();

        // Suppression DQL (la tâche est sans sprint, pas de conflit de FK).
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Tache t WHERE t.id = :id')->setParameter('id', $tacheId)->execute();
        $em->clear();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', "Cette tâche n'existe plus.");
        $this->assertNull($this->entityManager()->find(Tache::class, $tacheId));
    }

    /**
     * POST périmé: colonne supprimée entre le rendu et la soumission du formulaire de création de
     * tâche d'une modale de cette colonne, avertissement puis retour, pas d'échec silencieux.
     */
    public function testStalePostOnDeletedColumnWarnsAndReturns(): void
    {
        $projet = $this->createProjet('Projet Kanban StaleCol '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Colonne Stale '.$this->runId, 1);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $colId = $colonne->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-colonne-'.$colId)->form()->getPhpValues();

        // Suppression DQL (la colonne est vide, pas de conflit de FK).
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Colonne c WHERE c.id = :id')->setParameter('id', $colId)->execute();
        $em->clear();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Cette colonne n\'existe plus.');
        $this->assertSame(0, $this->colonneCount($id));
    }

    /**
     * POST périmé: colonne supprimée entre le rendu et la soumission du formulaire de
     * modification de la colonne, avertissement puis retour, pas d'échec silencieux.
     */
    public function testStalePostOnDeletedColumnEditFormWarnsAndReturns(): void
    {
        $projet = $this->createProjet('Projet Kanban StaleColForm '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Colonne StaleForm '.$this->runId, 1);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $colId = $colonne->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#colonne-'.$colId.'-modifier')->form()->getPhpValues();

        // Suppression DQL (la colonne est vide, pas de conflit de FK).
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Colonne c WHERE c.id = :id')->setParameter('id', $colId)->execute();
        $em->clear();

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Cette colonne n\'existe plus.');
        $this->assertSame(0, $this->colonneCount($id));
    }

    /**
     * Glisser une carte en fin d'une autre colonne
     * (POST déplacement), 204, colonne et ordre persistés, compteurs à jour.
     */
    public function testMovingACardToTheEndOfAnotherColumnPersistsTheMove(): void
    {
        $projet = $this->createProjet('Projet Kanban Dnd '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $source = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $cible = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $tache = $this->createTache($source, 'Tache Dnd '.$this->runId, $this->chef, null, 1);
        $autree = $this->createTache($cible, 'Tache Cible '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $jeton = $crawler->filter('.kanban-board')->attr('data-csrf-token');

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => (string) $cible->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        // Persistance : la tâche est dans la cible, en fin de colonne.
        $tache = $this->refind($tache);
        $this->assertSame($cible->getId(), $tache->getColonne()->getId());
        $this->assertSame(2, $tache->getOrdre());
        $this->assertSame(1, $this->refind($autree)->getOrdre());

        // Les col-count des deux colonnes sont à jour au re-rendu.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSame('0 tâches', $this->kanbanColumn($crawler, 'A faire')->filter('.col-count')->text());
        $this->assertSame('2 tâches', $this->kanbanColumn($crawler, 'En cours')->filter('.col-count')->text());
    }

    /**
     * Dépose entre deux cartes de la colonne cible, insertion
     * à la position déposée, ordre réindexé dans les deux colonnes.
     */
    public function testMovingACardToAPositionInsideTheTargetColumnReindexesBothColumns(): void
    {
        $projet = $this->createProjet('Projet Kanban DndPos '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $source = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $cible = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $depsee = $this->createTache($source, 'Tache Depot '.$this->runId, $this->chef, null, 1);
        $avant = $this->createTache($source, 'Tache Source 2 '.$this->runId, $this->chef, null, 2);
        $premiere = $this->createTache($cible, 'Tache Cible 1 '.$this->runId, $this->chef, null, 1);
        $deuxieme = $this->createTache($cible, 'Tache Cible 2 '.$this->runId, $this->chef, null, 2);
        $id = $projet->getId();
        $idDepsee = $depsee->getId();

        // Insertion avant la carte 2 de la cible : 1, (depos), 3 dans la cible,
        // 1 dans la source (la tâche 2 remonte).
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$idDepsee.'/deplacer', [
            'tache_'.$idDepsee.'_deplacer' => ['colonne' => (string) $cible->getId(), 'position' => (string) $deuxieme->getId(), '_csrf_token' => $this->jetonBoard($id)],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $parId = [];
        foreach (['depsee' => $depsee, 'avant' => $avant, 'premiere' => $premiere, 'deuxieme' => $deuxieme] as $cle => $tache) {
            $parId[$cle] = $this->refind($tache);
        }
        $this->assertSame($cible->getId(), $parId['depsee']->getColonne()->getId());
        $this->assertSame(2, $parId['depsee']->getOrdre());
        $this->assertSame(1, $parId['premiere']->getOrdre());
        $this->assertSame(3, $parId['deuxieme']->getOrdre());
        $this->assertSame($source->getId(), $parId['avant']->getColonne()->getId());
        $this->assertSame(1, $parId['avant']->getOrdre());
    }

    /**
     * Réordonnancement dans la même colonne, ordre
     * recalculé 1..n, colonne inchangée.
     */
    public function testReorderingACardWithinItsOwnColumn(): void
    {
        $projet = $this->createProjet('Projet Kanban DndMeme '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $premiere = $this->createTache($colonne, 'Tache Meme 1 '.$this->runId, $this->chef, null, 1);
        $seconde = $this->createTache($colonne, 'Tache Meme 2 '.$this->runId, $this->chef, null, 2);
        $id = $projet->getId();
        $idSeconde = $seconde->getId();

        // La carte 2 est déposée avant la carte 1.
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$idSeconde.'/deplacer', [
            'tache_'.$idSeconde.'_deplacer' => ['colonne' => (string) $colonne->getId(), 'position' => (string) $premiere->getId(), '_csrf_token' => $this->jetonBoard($id)],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $seconde = $this->refind($seconde);
        $premiere = $this->refind($premiere);
        $this->assertSame($colonne->getId(), $seconde->getColonne()->getId());
        $this->assertSame(1, $seconde->getOrdre());
        $this->assertSame(2, $premiere->getOrdre());
    }

    /**
     * Cible supprimée entre le rendu et le drop, 404,
     * rien n'est modifié.
     */
    public function testMoveToAMissingColumnIs404AndChangesNothing(): void
    {
        $projet = $this->createProjet('Projet Kanban Dnd404 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $tache = $this->createTache($colonne, 'Tache Absente '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => '999999', 'position' => 'fin', '_csrf_token' => $this->jetonBoard($id)],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('Cette colonne n\'existe plus.', (string) $this->client->getResponse()->getContent());

        $tache = $this->refind($tache);
        $this->assertSame($colonne->getId(), $tache->getColonne()->getId());
        $this->assertSame(1, $tache->getOrdre());
    }

    /**
     * Colonne cible d'un autre projet, 422, rien n'est
     * modifié.
     */
    public function testMoveToAColumnOfAnotherProjectIs422AndChangesNothing(): void
    {
        $projetA = $this->createProjet('Projet Kanban DndA '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projetA, 'chef_projet');
        $projetB = $this->createProjet('Projet Kanban DndB '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projetB, 'chef_projet');
        $colonneA = $this->createColonne($projetA, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $colonneB = $this->createColonne($projetB, 'En cours', 1, null, null, Colonne::TYPE_EN_COURS);
        $tache = $this->createTache($colonneA, 'Tache Etrangere '.$this->runId, $this->chef, null, 1);
        $idA = $projetA->getId();
        $tacheId = $tache->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$idA.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => (string) $colonneB->getId(), 'position' => 'fin', '_csrf_token' => $this->jetonBoard($idA)],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Colonne invalide.', (string) $this->client->getResponse()->getContent());

        $tache = $this->refind($tache);
        $this->assertSame($colonneA->getId(), $tache->getColonne()->getId());
        $this->assertSame(1, $tache->getOrdre());
    }

    /**
     * Un non-membre non-admin POST un déplacement, 403 avec le
     * message du toast, rien n'est modifié.
     */
    public function testNonMemberMoveIsRefusedWith403(): void
    {
        $projet = $this->createProjet('Projet Kanban Dnd403 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $cible = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $tache = $this->createTache($colonne, 'Tache Chef Dnd '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $bob = $this->createUser('Bob', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => (string) $cible->getId(), 'position' => 'fin', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('Action non autorisée.', (string) $this->client->getResponse()->getContent());

        $tache = $this->refind($tache);
        $this->assertSame($colonne->getId(), $tache->getColonne()->getId());
    }

    /**
     * Projet archivé, déplacement en 404, rien n'est modifié.
     */
    public function testMoveOnAnArchivedProjectIs404(): void
    {
        $projet = $this->createProjet('Projet Kanban DndArch '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $cible = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $tache = $this->createTache($colonne, 'Tache Archive '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $tacheId = $tache->getId();
        $jeton = $this->jetonBoard($id);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->client->submit($crawler->filter('#projet-'.$id.'-archive')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => (string) $cible->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('Projet archivé.', (string) $this->client->getResponse()->getContent());

        $tache = $this->refind($tache);
        $this->assertSame($colonne->getId(), $tache->getColonne()->getId());
    }

    /**
     * Jeton falsifié, 422 "Requête invalide.", rien n'est modifié
     * (le rollback de la carte est côté JS).
     */
    public function testMoveWithInvalidCsrfTokenIs422AndChangesNothing(): void
    {
        $projet = $this->createProjet('Projet Kanban DndCsr '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $cible = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $tache = $this->createTache($colonne, 'Tache Forge Dnd '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => (string) $cible->getId(), 'position' => 'fin', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Requête invalide.', (string) $this->client->getResponse()->getContent());

        $tache = $this->refind($tache);
        $this->assertSame($colonne->getId(), $tache->getColonne()->getId());
        $this->assertSame(1, $tache->getOrdre());
    }

    /**
     * Plusieurs déplacements consécutifs depuis le même rendu de page (tâches puis colonne), chacun avec
     * son jeton double-soumis (champ + en-tête), tous en 204, état final persisté.
     */
    public function testConsecutiveMovesFromOneRenderAllPassWithDoubleSubmitTokens(): void
    {
        $projet = $this->createProjet('Projet Kanban DndRep '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $b = $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $tacheA = $this->createTache($a, 'Tache Rep '.$this->runId, $this->chef, null, 1);
        $tacheB = $this->createTache($b, 'Tache Rep B '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $idTacheA = $tacheA->getId();

        // Un seul rendu de page: les 3 POST suivants partent du même DOM.
        $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();

        // 3 déplacements de tâche a l'envers, un jeton double-soumis par POST
        // (même valeur dans le champ et dans l'en-tête).
        $jeton = $this->jetonDoubleSoumis();
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$idTacheA.'/deplacer', [
            'tache_'.$idTacheA.'_deplacer' => ['colonne' => (string) $b->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        $jeton = $this->jetonDoubleSoumis();
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$idTacheA.'/deplacer', [
            'tache_'.$idTacheA.'_deplacer' => ['colonne' => (string) $a->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        $jeton = $this->jetonDoubleSoumis();
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$idTacheA.'/deplacer', [
            'tache_'.$idTacheA.'_deplacer' => ['colonne' => (string) $b->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        // Une colonne aussi, depuis le même rendu: dernière en première.
        $jeton = $this->jetonDoubleSoumis();
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/colonne/'.$b->getId().'/deplacer', [
            'colonne_'.$b->getId().'_deplacer' => ['position' => (string) $a->getId(), '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        // État final persisté: la tâche est en B (fin), l'ordre des colonnes
        // est B, A.
        $tacheA = $this->refind($tacheA);
        $this->assertSame($b->getId(), $tacheA->getColonne()->getId());
        $this->assertSame(2, $tacheA->getOrdre());
        $this->assertSame(1, $this->refind($tacheB)->getOrdre());
        $this->assertSame([
            'B cours' => 1,
            'A froid' => 2,
        ], $this->ordresColonnes($id));
    }

    /**
     * Après une soumission de formulaire style Turbo (jeton aléatoire + en-tête), le contrat legacy du board
     * (champ = nom du cookie, sans en-tête) est refusé en 422; le contrat double-soumis passe en 204.
     */
    public function testRenderedTokenMoveFailsAfterTurboFormSubmitButDoubleSubmitPasses(): void
    {
        $projet = $this->createProjet('Projet Kanban DndCtr '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $b = $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $tache = $this->createTache($a, 'Tache Ctr '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $idTache = $tache->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $jetonRendu = (string) $crawler->filter('.kanban-board')->attr('data-csrf-token');

        // Soumission style Turbo: valeur aléatoire 24 caractères + en-tête.
        $jetonTurbo = $this->jetonDoubleSoumis();
        $this->client->request('POST', '/home/kanban/projet-'.$id, [
            'colonne_creer' => ['nom' => 'C turbo', 'type' => Colonne::TYPE_LIBRE, '_csrf_token' => $jetonTurbo],
        ], [], ['HTTP_CSRF_TOKEN' => $jetonTurbo]);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        // Contrat legacy (champ = jeton rendu, sans en-tête): 422 "Requête
        // invalide.", rien n'est modifié.
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$idTache.'/deplacer', [
            'tache_'.$idTache.'_deplacer' => ['colonne' => (string) $b->getId(), 'position' => 'fin', '_csrf_token' => $jetonRendu],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Requête invalide.', (string) $this->client->getResponse()->getContent());

        // Contrat double-soumis: 204, déplacement persisté.
        $jeton = $this->jetonDoubleSoumis();
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$idTache.'/deplacer', [
            'tache_'.$idTache.'_deplacer' => ['colonne' => (string) $b->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        $tache = $this->refind($tache);
        $this->assertSame($b->getId(), $tache->getColonne()->getId());
        $this->assertSame(1, $tache->getOrdre());
    }

    /**
     * Glisser la colonne 4 avant la colonne 2: 204, ordre du projet réindexé 1..n,
     * persisté après F5 (ordre des têtes au re-rendu).
     */
    public function testMovingAColumnToAPositionReindexesTheProjectColumns(): void
    {
        $projet = $this->createProjet('Projet Kanban Coldnd '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $b = $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $c = $this->createColonne($projet, 'C libre', 3);
        $d = $this->createColonne($projet, 'D fin', 4, null, null, Colonne::TYPE_FIN);
        $id = $projet->getId();
        $idD = $d->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/colonne/'.$idD.'/deplacer', [
            'colonne_'.$idD.'_deplacer' => ['position' => (string) $b->getId(), '_csrf_token' => $this->jetonBoard($id)],
        ]);
        $this->assertResponseStatusCodeSame(204);

        // Ordre réindexé 1..n dans la bonne séquence.
        $this->assertSame([
            'A froid' => 1,
            'D fin' => 2,
            'B cours' => 3,
            'C libre' => 4,
        ], $this->ordresColonnes($id));

        // Persistance après F5 : le board re-rendu dans la nouvelle séquence.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['A froid', 'D fin', 'B cours', 'C libre'], $this->ordreColonnesBoard($crawler));
    }

    /**
     * Glisser la première colonne en fin de board: 204, ordre réindexé, persisté après F5.
     */
    public function testMovingAColumnToEndOfTheBoardPersistsTheMove(): void
    {
        $projet = $this->createProjet('Projet Kanban ColdndFin '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $this->createColonne($projet, 'C libre', 3);
        $id = $projet->getId();
        $idA = $a->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/colonne/'.$idA.'/deplacer', [
            'colonne_'.$idA.'_deplacer' => ['position' => 'fin', '_csrf_token' => $this->jetonBoard($id)],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame([
            'B cours' => 1,
            'C libre' => 2,
            'A froid' => 3,
        ], $this->ordresColonnes($id));

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSame(['B cours', 'C libre', 'A froid'], $this->ordreColonnesBoard($crawler));
    }

    /**
     * Dépôt avant soi-même (position = id de la colonne): 204 sans modification, pas de réindexation.
     */
    public function testMovingAColumnBeforeItselfIsANoOp(): void
    {
        $projet = $this->createProjet('Projet Kanban ColdndNoop '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $b = $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $this->createColonne($projet, 'C libre', 3);
        $id = $projet->getId();
        $idB = $b->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/colonne/'.$idB.'/deplacer', [
            'colonne_'.$idB.'_deplacer' => ['position' => (string) $idB, '_csrf_token' => $this->jetonBoard($id)],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame([
            'A froid' => 1,
            'B cours' => 2,
            'C libre' => 3,
        ], $this->ordresColonnes($id));
    }

    /**
     * Un non-membre non-admin POST un déplacement de colonne: 403 avec le message du toast, rien n'est modifié.
     */
    public function testNonMemberColumnMoveIsRefusedWith403(): void
    {
        $projet = $this->createProjet('Projet Kanban Coldnd403 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $b = $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $id = $projet->getId();
        $idB = $b->getId();

        $bob = $this->createUser('Bob', 'Kanban'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/colonne/'.$idB.'/deplacer', [
            'colonne_'.$idB.'_deplacer' => ['position' => 'fin', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('Action non autorisée.', (string) $this->client->getResponse()->getContent());

        $this->assertSame([
            'A froid' => 1,
            'B cours' => 2,
        ], $this->ordresColonnes($id));
    }

    /**
     * Position pointant sur une colonne d'un autre projet: 422, rien n'est modifié.
     */
    public function testColumnMoveToAColumnOfAnotherProjectIs422(): void
    {
        $projetA = $this->createProjet('Projet Kanban ColdndA '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projetA, 'chef_projet');
        $projetB = $this->createProjet('Projet Kanban ColdndB '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projetB, 'chef_projet');
        $colonneA = $this->createColonne($projetA, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $colonneB = $this->createColonne($projetB, 'B étrangère', 1, null, null, Colonne::TYPE_EN_COURS);
        $idA = $projetA->getId();
        $idAcol = $colonneA->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$idA.'/colonne/'.$idAcol.'/deplacer', [
            'colonne_'.$idAcol.'_deplacer' => ['position' => (string) $colonneB->getId(), '_csrf_token' => $this->jetonBoard($idA)],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Position invalide.', (string) $this->client->getResponse()->getContent());

        $this->assertSame(['A froid' => 1], $this->ordresColonnes($idA));
    }

    /**
     * Position pointant sur une colonne supprimée: 404, rien n'est modifié; colonne d'un autre
     * projet dans l'URL, 404.
     */
    public function testColumnMoveToAMissingColumnIs404(): void
    {
        $projetA = $this->createProjet('Projet Kanban Coldnd404 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projetA, 'chef_projet');
        $colonneA = $this->createColonne($projetA, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $idA = $projetA->getId();
        $idAcol = $colonneA->getId();
        $jeton = $this->jetonBoard($idA);

        // Cible absente : 404, ordre intact.
        $this->client->request('POST', '/home/kanban/projet-'.$idA.'/colonne/'.$idAcol.'/deplacer', [
            'colonne_'.$idAcol.'_deplacer' => ['position' => '999999', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString("Cette colonne n'existe plus.", (string) $this->client->getResponse()->getContent());
        $this->assertSame(['A froid' => 1], $this->ordresColonnes($idA));

        // Colonne d'un autre projet dans l'URL : 404 "Colonne introuvable."
        // Le chef est détaché après le POST : le refinder avant un nouveau fixture.
        $this->chef = $this->refind($this->chef);
        $projetB = $this->createProjet('Projet Kanban Coldnd404B '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projetB, 'chef_projet');
        $colonneB = $this->createColonne($projetB, 'B étrangère', 1, null, null, Colonne::TYPE_EN_COURS);

        $this->client->request('POST', '/home/kanban/projet-'.$idA.'/colonne/'.$colonneB->getId().'/deplacer', [
            'colonne_'.$colonneB->getId().'_deplacer' => ['position' => 'fin', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('Colonne introuvable.', (string) $this->client->getResponse()->getContent());
        $this->assertSame(['A froid' => 1], $this->ordresColonnes($idA));
    }

    /**
     * Projet archivé, déplacement de colonne en 404, rien n'est modifié.
     */
    public function testColumnMoveOnAnArchivedProjectIs404(): void
    {
        $projet = $this->createProjet('Projet Kanban ColdndArch '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $b = $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $id = $projet->getId();
        $idB = $b->getId();
        $jeton = $this->jetonBoard($id);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->client->submit($crawler->filter('#projet-'.$id.'-archive')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/colonne/'.$idB.'/deplacer', [
            'colonne_'.$idB.'_deplacer' => ['position' => 'fin', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('Projet archivé.', (string) $this->client->getResponse()->getContent());

        $this->assertSame([
            'A froid' => 1,
            'B cours' => 2,
        ], $this->ordresColonnes($id));
    }

    /**
     * Jeton falsifié, 422 "Requête invalide.", rien n'est modifié
     * (le rollback de la colonne est côté JS).
     */
    public function testColumnMoveWithInvalidCsrfTokenIs422(): void
    {
        $projet = $this->createProjet('Projet Kanban ColdndCsr '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $b = $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $id = $projet->getId();
        $idB = $b->getId();

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/colonne/'.$idB.'/deplacer', [
            'colonne_'.$idB.'_deplacer' => ['position' => 'fin', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Requête invalide.', (string) $this->client->getResponse()->getContent());

        $this->assertSame([
            'A froid' => 1,
            'B cours' => 2,
        ], $this->ordresColonnes($id));
    }

    /**
     * Tâche déplacée de la colonne "À faire" vers "Terminés" (type fin): les compteurs dashboard et admin
     * suivent le type, les col-count du kanban sont à jour.
     */
    public function testMovedTaskUpdatesTheTypeBasedCounters(): void
    {
        // Compteurs admin globaux : valeurs de départ avant les fixtures.
        $admin = $this->createUser('Admin', 'Kanban'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $avant = [
            'total' => (int) $crawler->filter('#admin-count-taches-total')->text(),
            'afaire' => (int) $crawler->filter('#admin-count-taches-afaire')->text(),
            'cours' => (int) $crawler->filter('#admin-count-taches-cours')->text(),
            'terminees' => (int) $crawler->filter('#admin-count-taches-terminees')->text(),
            'retard' => (int) $crawler->filter('#admin-count-taches-retard')->text(),
        ];

        $this->logout();
        $this->login($this->chef->getEmail(), self::PASSWORD);
        // Les requêtes admin ont vidé le gestionnaire : chef rechargé avant
        // de servir de createur (sinon entite dechainte, cascade persist).
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Kanban DndComp '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'À faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $encours = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $terminees = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);
        $tache = $this->createTache($aFaire, 'Tache Coherence '.$this->runId, $this->chef, null, 1);
        $this->createTache($encours, 'Tache Cours '.$this->runId, $this->chef, null, 1);
        $this->createTache($terminees, 'Tache Fin '.$this->runId, $this->chef, null, 1);
        $tache->setDateEcheance(new \DateTimeImmutable('-3 days'));
        $this->entityManager()->flush();
        $id = $projet->getId();
        $tacheId = $tache->getId();

        // Avant : dashboard 3 / 1 / 1 / 1 / 1 (la tâche d'À faire est en retard).
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $rangée = $this->dashboardCounters($crawler)->first();
        $this->assertSame(['3', '1', '1', '1', '1'], [
            $rangée->filter('.dashboard-counter .dashboard-counter-value')->eq(0)->text(),
            $rangée->filter('.dashboard-counter--afaire .dashboard-counter-value')->text(),
            $rangée->filter('.dashboard-counter--encours .dashboard-counter-value')->text(),
            $rangée->filter('.dashboard-counter--terminees .dashboard-counter-value')->text(),
            $rangée->filter('.dashboard-counter--retard .dashboard-counter-value')->text(),
        ]);

        // Déplacement vers la colonne de type fin.
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => (string) $terminees->getId(), 'position' => 'fin', '_csrf_token' => $this->jetonBoard($id)],
        ]);
        $this->assertResponseStatusCodeSame(204);

        // Kanban : col-count des deux colonnes à jour.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertSame('0 tâches', $this->kanbanColumn($crawler, 'À faire')->filter('.col-count')->text());
        $this->assertSame('2 tâches', $this->kanbanColumn($crawler, 'Terminés')->filter('.col-count')->text());

        // Dashboard : la tâche terminée n'est plus en retard, les compteurs
        // suivent le type (3 / 0 / 1 / 2 / 0).
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $rangée = $this->dashboardCounters($crawler)->first();
        $this->assertSame(['3', '0', '1', '2', '0'], [
            $rangée->filter('.dashboard-counter .dashboard-counter-value')->eq(0)->text(),
            $rangée->filter('.dashboard-counter--afaire .dashboard-counter-value')->text(),
            $rangée->filter('.dashboard-counter--encours .dashboard-counter-value')->text(),
            $rangée->filter('.dashboard-counter--terminees .dashboard-counter-value')->text(),
            $rangée->filter('.dashboard-counter--retard .dashboard-counter-value')->text(),
        ]);

        // Admin : mêmes deltas globaux (3 tâches, 1 en cours, 2 terminées,
        // plus aucune en retard).
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame($avant['total'] + 3, (int) $crawler->filter('#admin-count-taches-total')->text());
        $this->assertSame($avant['afaire'], (int) $crawler->filter('#admin-count-taches-afaire')->text());
        $this->assertSame($avant['cours'] + 1, (int) $crawler->filter('#admin-count-taches-cours')->text());
        $this->assertSame($avant['terminees'] + 2, (int) $crawler->filter('#admin-count-taches-terminees')->text());
        $this->assertSame($avant['retard'], (int) $crawler->filter('#admin-count-taches-retard')->text());
    }

    /**
     * La modale de création de colonne porte un sélecteur de type, le type choisi est persisté et pilote les compteurs.
     */
    public function testColumnCreatePersistsTheSelectedType(): void
    {
        $projet = $this->createProjet('Projet Kanban Type '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Le sélecteur propose les 4 libellés lisibles, défaut "libre".
        $choix = $crawler->filter('#colonne-creer-type option')->each(fn ($n): string => trim($n->text()));
        $this->assertSame(['À faire', 'En cours', 'Terminée', 'Aucune (libre)'], $choix);
        $this->assertSame('libre', $crawler->filter('#colonne-creer-type option[selected]')->attr('value'));

        $valeurs = $crawler->filter('#colonne-creer')->form()->getPhpValues();
        $valeurs['colonne_creer']['nom'] = 'Colonne Fin '.$this->runId;
        $valeurs['colonne_creer']['type'] = Colonne::TYPE_FIN;

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $colonne = $this->entityManager()
            ->createQuery('SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projetId AND c.nom = :nom')
            ->setParameter('projetId', $id)
            ->setParameter('nom', 'Colonne Fin '.$this->runId)
            ->getOneOrNullResult();
        $this->assertNotNull($colonne);
        $this->assertSame(Colonne::TYPE_FIN, $colonne->getType());

        // Le compteur "Terminées" du dashboard compte les tâches de cette
        // colonne inconnue des libellés d'origine.
        $tache = $this->createTache($this->refind($colonne), 'Tache Type '.$this->runId, $this->refind($this->chef));
        $this->entityManager()->flush();
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $rangée = $this->dashboardCounters($crawler)->first();
        $this->assertSame('1', $rangée->filter('.dashboard-counter--terminees .dashboard-counter-value')->text());
    }

    /**
     * Colonne "Terminés" (type fin) renommée "Done", le type est préservé au renommage, le compteur "Terminées" ne bouge pas.
     */
    public function testRenamingATypedColumnKeepsTheCounters(): void
    {
        $projet = $this->createProjet('Projet Kanban Renom '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Terminés', 1, null, null, Colonne::TYPE_FIN);
        $tache = $this->createTache($colonne, 'Tache Renom '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $colId = $colonne->getId();

        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Le sélecteur d'édition pré-sélectionne le type actuel.
        $this->assertSame(Colonne::TYPE_FIN, $crawler->filter('#colonne-'.$colId.'-modifier-type option[selected]')->attr('value'));

        $valeurs = $crawler->filter('#colonne-'.$colId.'-modifier')->form()->getPhpValues();
        $valeurs['colonne_'.$colId.'_modifier']['nom'] = 'Done '.$this->runId;

        $this->client->request('POST', '/home/kanban/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        $colonne = $this->entityManager()->find(Colonne::class, $colId);
        $this->assertSame('Done '.$this->runId, $colonne->getNom());
        $this->assertSame(Colonne::TYPE_FIN, $colonne->getType());

        // Le compteur "Terminées" suit le type, pas le nom renommé.
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $rangée = $this->dashboardCounters($crawler)->first();
        $this->assertSame('1', $rangée->filter('.dashboard-counter--terminees .dashboard-counter-value')->text());
    }

    /**
     * Les colonnes nommées par défaut reçoivent leur type via le backfill de la migration, les autres
     * restent libre; les UPDATE sont celles de la migration commitée, exécutées sur les lignes de test.
     */
    public function testMigrationBackfillMapsDefaultColumnNamesToTypes(): void
    {
        $projet = $this->createProjet('Projet Kanban Backfill '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $afaire = $this->createColonne($projet, 'À faire', 1);
        $encours = $this->createColonne($projet, 'En cours', 2);
        $fin = $this->createColonne($projet, 'Terminés', 3);
        $autre = $this->createColonne($projet, 'Autre '.$this->runId, 4);
        $em = $this->entityManager();

        foreach ($this->sqlBackfillMigration() as $sql) {
            $em->getConnection()->executeStatement($sql);
        }
        $em->clear();

        $this->assertSame(Colonne::TYPE_A_FAIRE, $em->find(Colonne::class, $afaire->getId())->getType());
        $this->assertSame(Colonne::TYPE_EN_COURS, $em->find(Colonne::class, $encours->getId())->getType());
        $this->assertSame(Colonne::TYPE_FIN, $em->find(Colonne::class, $fin->getId())->getType());
        $this->assertSame(Colonne::TYPE_LIBRE, $em->find(Colonne::class, $autre->getId())->getType());
    }

    /**
     * Un membre POST le déplacement d'une tâche en mode formulaire (navigate), réponse PRG + flash au lieu de 204, persisté.
     */
    public function testTaskDndMoveInFormModeUsesPrg(): void
    {
        $projet = $this->createProjet('Projet Kanban PrgT '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'KanbanPrg'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $source = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $cible = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        // Une carte déjà dans la cible : la position "fin" y est observable.
        $this->createTache($cible, 'Tache Cible '.$this->runId, $this->chef, null, 1);
        $tache = $this->createTache($source, 'Tache Prg '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $jeton = $this->jetonBoard($id);
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => (string) $cible->getId(), 'position' => 'fin', '_csrf_token' => $jeton],
        ], [], ['HTTP_SEC_FETCH_MODE' => 'navigate']);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        // F5 : flash de succès, la tâche arrive en fin de colonne, derrière
        // la carte existante de la cible.
        $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Tâche déplacée.');
        $this->assertSame($cible->getId(), $this->refind($tache)->getColonne()->getId());
        $this->assertSame(['Tache Cible '.$this->runId, 'Tache Prg '.$this->runId], $this->titresColonne($cible));
    }

    /**
     * Le chef de la fixture POST le déplacement d'une colonne en mode formulaire (navigate), réponse PRG + flash, persisté.
     */
    public function testColumnDndMoveInFormModeUsesPrg(): void
    {
        $projet = $this->createProjet('Projet Kanban PrgC '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A froid', 1, null, null, Colonne::TYPE_A_FAIRE);
        $b = $this->createColonne($projet, 'B cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $c = $this->createColonne($projet, 'C libre', 3);
        $id = $projet->getId();

        // C avant B, depuis le formulaire classique (navigate).
        $jeton = $this->jetonBoard($id);
        $this->client->request('POST', '/home/kanban/projet-'.$id.'/colonne/'.$c->getId().'/deplacer', [
            'colonne_'.$c->getId().'_deplacer' => ['position' => (string) $b->getId(), '_csrf_token' => $jeton],
        ], [], ['HTTP_SEC_FETCH_MODE' => 'navigate']);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        // F5 : flash de succès, colonnes réordonnées.
        $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Colonne déplacée.');
        $this->assertSame([
            'A froid' => 1,
            'C libre' => 2,
            'B cours' => 3,
        ], $this->ordresColonnes($id));
    }

    /**
     * Jeton falsifié sur le déplacement en mode formulaire (navigate), réponse PRG + flash danger, rien n'est persisté.
     */
    public function testTaskDndForgedTokenInFormModeIsRefusedWithDangerFlash(): void
    {
        $projet = $this->createProjet('Projet Kanban PrgJ '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $source = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $cible = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $tache = $this->createTache($source, 'Tache PrgJ '.$this->runId, $this->chef, null, 1);
        $id = $projet->getId();
        $tacheId = $tache->getId();
        $this->jetonBoard($id);

        $this->client->request('POST', '/home/kanban/projet-'.$id.'/tache/'.$tacheId.'/deplacer', [
            'tache_'.$tacheId.'_deplacer' => ['colonne' => (string) $cible->getId(), 'position' => 'fin', '_csrf_token' => 'jeton-arbitraire'],
        ], [], ['HTTP_SEC_FETCH_MODE' => 'navigate']);
        $this->assertResponseRedirects('/home/kanban/projet-'.$id);

        // F5 : flash danger, tâche restée dans sa colonne d'origine.
        $this->client->request('GET', '/home/kanban/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Requête invalide.');
        $this->assertSame($source->getId(), $this->refind($tache)->getColonne()->getId());
        $this->assertSame(1, $this->refind($tache)->getOrdre());
    }

    // Helpers

    /**
     * Jeton CSRF du board (attribut data-csrf-token, jeton stateless
     * "submit"), rendu par le kanban du projet.
     */
    private function jetonBoard(int $projetId): string
    {
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$projetId);
        $this->assertResponseIsSuccessful();

        return (string) $crawler->filter('.kanban-board')->attr('data-csrf-token');
    }

    /**
     * Jeton aléatoire de 24 caractères pour le contrat double-soumis: même valeur dans le champ du
     * formulaire et l'en-tête csrf-token, comme le fait le contrôleur Turbo de la page.
     */
    private function jetonDoubleSoumis(): string
    {
        return base64_encode(random_bytes(18));
    }

    /**
     * Rangées de compteurs du dashboard (tâches puis sprints).
     */
    private function dashboardCounters(object $crawler): object
    {
        $section = $crawler->filter('section.dashboard-section')->reduce(
            fn ($s): bool => str_contains(trim($s->text()), 'Statistiques')
        );
        $this->assertSame(1, $section->count());

        return $section->filter('.dashboard-counters');
    }

    /**
     * Instructions UPDATE du backfill de la migration (la commitée, pas de copie de son SQL dans le test);
     * le loader de migrations est paresseux, la classe est donc incluse explicitement.
     */
    private function sqlBackfillMigration(): array
    {
        if (false === class_exists(\DoctrineMigrations\Version20261020100000::class)) {
            require self::getContainer()->get('kernel')->getProjectDir().'/migrations/Version20261020100000.php';
        }
        $connexion = self::getContainer()->get('doctrine')->getConnection();
        $migration = new \DoctrineMigrations\Version20261020100000($connexion, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());

        $sqls = [];
        foreach ($migration->getSql() as $query) {
            $sql = $query->getStatement();
            if (str_starts_with(ltrim($sql), 'UPDATE')) {
                $sqls[] = $sql;
            }
        }
        $this->assertCount(3, $sqls, 'La migration doit porter 3 UPDATE de backfill.');

        return $sqls;
    }

    /**
     * Colonne du kanban par le texte de sa tête.
     */
    private function kanbanColumn(object $crawler, string $nom): object
    {
        $colonne = $crawler->filter('.kb-column')->reduce(
            fn ($c): bool => trim($c->filter('header h2')->text()) === $nom
        );
        $this->assertSame(1, $colonne->count(), sprintf('La colonne %s est absente du kanban.', $nom));

        return $colonne;
    }

    /**
     * Tâche de la suite par son titre (une seule par test).
     */
    private function tacheParTitre(string $titre): ?Tache
    {
        $em = $this->entityManager();

        $resultat = $em->createQuery('SELECT t FROM App\Entity\Tache t WHERE t.titre = :titre')
            ->setParameter('titre', $titre)
            ->getResult();

        return $resultat[0] ?? null;
    }

    /**
     * Nombre de tâches du projet.
     */
    private function tacheCount(int $projetId): int
    {
        return (int) $this->entityManager()->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult();
    }

    /**
     * Nombre de colonnes du projet.
     */
    private function colonneCount(int $projetId): int
    {
        return (int) $this->entityManager()->createQuery('SELECT COUNT(c.id) FROM App\Entity\Colonne c WHERE c.projet = :projetId')
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult();
    }

    /**
     * Ordre des colonnes du projet en base, map nom => valeur ordre.
     */
    private function ordresColonnes(int $projetId): array
    {
        $colonnes = $this->entityManager()->createQuery('SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projet ORDER BY c.ordre ASC, c.id ASC')
            ->setParameter('projet', $projetId)
            ->getResult();

        $ordres = [];
        foreach ($colonnes as $colonne) {
            $ordres[$colonne->getNom()] = $colonne->getOrdre();
        }

        return $ordres;
    }

    /**
     * Titres des tâches d'une colonne, dans l'ordre de la base.
     */
    private function titresColonne(Colonne $colonne): array
    {
        return $this->entityManager()->createQuery('SELECT t.titre FROM App\Entity\Tache t WHERE t.colonne = :colonne ORDER BY t.ordre ASC, t.id ASC')
            ->setParameter('colonne', $colonne)
            ->getSingleColumnResult();
    }

    /**
     * Séquence des têtes de colonnes telles que rendues dans le board.
     */
    private function ordreColonnesBoard(object $crawler): array
    {
        $noms = [];
        $crawler->filter('.kb-column header h2')->each(function ($n) use (&$noms): void {
            $noms[] = trim($n->text());
        });

        return $noms;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }
}
