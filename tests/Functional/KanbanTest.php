<?php

namespace App\Tests\Functional;

use App\Entity\Colonne;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Kanban (/home/kanban et /home/kanban/projet-{id}) : création de tâches
 * par colonne (modale, colonne présélectionnée), création, modification et
 * suppression de colonnes, édition et suppression gardées par tâche,
 * projet par défaut, 403/404 des gardes, CSRF forgé.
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
     * TACHE_CREATE : un membre crée une tâche depuis la modale de la
     * première colonne (colonne présélectionnée), priorité normale, ordre
     * en fin de colonne, optionnels NULL si non renseignés.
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
        // Le sélecteur de colonne est présélectionné sur la colonne de la modale.
        $this->assertSame((string) $premiere->getId(), $crawler->filter('#tache-creer-colonne-'.$premiere->getId().'-colonne')->attr('value'));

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

        // Optionnels non renseignés : NULL en base, priorité normale, ordre 1.
        $tache = $this->tacheParTitre('Tache Create '.$this->runId);
        $this->assertNull($tache->getDescription());
        $this->assertNull($tache->getResponsable());
        $this->assertNull($tache->getDateEcheance());
        $this->assertNull($tache->getSprint());
        $this->assertSame('normale', $tache->getPriorite());
        $this->assertSame(1, $tache->getOrdre());
        $this->assertSame($premiere->getId(), $tache->getColonne()->getId());
    }

    /**
     * TACHE_CREATE + AFFECTATION : une tâche créée avec sprint et responsable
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

        // AFFECTATION : la tâche compte dans le sprint (compteur + carte).
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $colonneSprint = $crawler->filter('.sprint-col')->reduce(
            fn ($c): bool => str_contains((string) $c->filter('header h2')->text(), 'Sprint Affect '.$this->runId)
        );
        $this->assertSame('1', $colonneSprint->filter('.col-count')->text());
        $this->assertStringContainsString('Tache Affect '.$this->runId, $colonneSprint->filter('.col-card h3')->text());
    }

    /**
     * TACHE_CREATE_INVALID : titre vide, re-rendu 422 avec l'erreur du champ,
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
        // REOPEN_422 : la modale de la colonne se rouvre dans le re-rendu.
        $this->assertStringContainsString("document.getElementById('modal-colonne-".$colonne->getId()."-tache')", (string) $this->client->getResponse()->getContent());
        $this->assertNull($this->tacheParTitre(''));
        $this->assertSame(0, $this->tacheCount($id));
    }

    /**
     * TACHE_EDIT_RESPONSABLE : le responsable de la tâche peut l'éditer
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
     * TACHE_EDIT_ETRANGER : un membre du projet, ni chef ni responsable, POST
     * l'édition d'une tâche, refusé 403, rien ne change.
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
        // Aucun bouton d'action sur cette tâche.
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-modifier-btn')->count());
        $this->assertSame(0, $crawler->filter('#tache-ligne-'.$tacheId.' button.tache-delete-btn')->count());

        $this->client->request('POST', '/home/kanban/projet-'.$id, [
            'tache_'.$tacheId.'_modifier' => ['titre' => 'Tache Pirate '.$this->runId, 'description' => '', 'priorite' => 'basse', 'dateEcheance' => '', 'responsable' => '', 'sprint' => '', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('Tache Etranger '.$this->runId, $this->refind($tache)->getTitre());
    }

    /**
     * TACHE_DELETE_PROPRE : le créateur supprime sa tâche depuis la modale de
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
     * TACHE_DELETE_AUTRUI : un membre ni créateur, ni chef, ni responsable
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
     * TACHE_ADMIN : l'admin global (non membre du projet) crée et supprime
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
     * COLONNE_CREATE : le bouton en bout de board ouvre la modale de création
     * de colonne, la colonne est placée en fin de projet (max + 1) avec sa
     * couleur, tête kb-tag--slug pour un nom inconnu.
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
        // ICONE_COLONNE : icône et couleur de la colonne dans la tête kanban.
        $this->assertStringContainsString('bi-bucket', $nouvelle->filter('header i')->attr('class'));
        $this->assertStringContainsString('#3498db', (string) $nouvelle->filter('header')->attr('style'));
        // Luminance sous le seuil : texte d'en-tête blanc.
        $this->assertStringContainsString('color: #fff', (string) $nouvelle->filter('header')->attr('style'));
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
     * COLONNE_EDIT : un membre modifie le nom, la couleur et l'icône d'une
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
     * COLONNE_EDIT_422 : nom vide soumis, 422, la modale se rouvre avec le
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
     * COLONNE_DELETE_VIDE : suppression d'une colonne vide, 302 + flash, la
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
     * COLONNE_DELETE_PLEINE : suppression d'une colonne avec des tâches,
     * 422 avec le message du nombre de tâches, la colonne et les tâches
     * restent intactes.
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
     * TOAST_ERROR_403 : un membre POST l'édition d'une tâche qu'il ne peut
     * pas modifier, refusé 403, le toast d'erreur est dans le re-rendu de la
     * page kanban.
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
            'tache_'.$tacheId.'_modifier' => ['titre' => 'HACK '.$this->runId, 'description' => '', 'priorite' => 'normale', 'dateEcheance' => '', 'responsable' => '', 'sprint' => '', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('Action non autorisée.', (string) $this->client->getResponse()->getContent());
        $this->assertSame('Tache Chef '.$this->runId, $this->tacheParTitre('Tache Chef '.$this->runId)->getTitre());
    }

    /**
     * COLONNE_CREATE_INVALID : nom vide, re-rendu 422 avec l'erreur du champ,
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
     * COLONNE_CREATE_INTERDIT : un non-membre non-admin POST la création de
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
     * ACCES_PROJET : un membre du projet ouvre le kanban du projet (200)
     * avec les colonnes et tâches réelles.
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
        $this->assertSame('1', $col->filter('.col-count')->text());
        // Carte réelle : titre, responsable, tag priorité, échéance.
        $carte = $col->filter('.col-card');
        $this->assertSame('Tache Acces '.$this->runId, $carte->filter('h3')->text());
        $this->assertStringContainsString('Membre Kanban', $carte->filter('.assignee')->text());
        $this->assertStringContainsString('Normale', $carte->filter('.tag')->text());
        $this->assertStringContainsString('31/12/2026', $carte->filter('.tache-echeance')->text());
        // Le bouton + de la colonne pointe vers la modale de création.
        $this->assertSame(1, $col->filter('button.col-add[data-bs-target="#modal-colonne-'.$colonne->getId().'-tache"]')->count());
    }

    /**
     * ACCES_DEFAUT : sans projet-id, le kanban redirige vers le premier projet
     * actif; compte sans projet, état vide sans projet-id dans l'URL.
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
     * ACCES_INTERDIT : un non-membre non-admin est refusé (403) sur le kanban
     * du projet.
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
        // donc on verifie le rendu : aucun board, aucun titre du projet.
        $this->assertSame(0, $crawler->filter('.kanban-board')->count());
        foreach ($crawler->filter('h1, h2') as $n) {
            $this->assertStringNotContainsString('Projet Kanban Interdit', (string) $n->nodeValue);
        }
    }

    /**
     * ACCES_ARCHIVE : projet archivé, kanban en 404.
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
     * CSRF_FORGED : POST cross-site avec jeton factice sur la création,
     * refusé 422 avec une erreur de formulaire, aucune tâche créée.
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
     * POST périmé : colonne supprimée entre le rendu et la soumission du
     * formulaire de création de tâche d'une modale de cette colonne,
     * avertissement puis retour, pas d'échec silencieux.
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

    // Helpers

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

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }
}
