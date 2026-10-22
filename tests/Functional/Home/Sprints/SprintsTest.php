<?php

namespace App\Tests\Functional\Home\Sprints;

use App\Entity\Colonne;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Sprints: création/édition/suppression (tâches orphelines), tâches (gardes par tâche), progression,
 * 403/404 des gardes, CSRF forgé, POST périmé.
 */
final class SprintsTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-sprints';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Sprint');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * Le chef crée un sprint, affiché avec ses dates et une progression 0 / 0 / 0.
     */
    public function testChefCreatesASprintWhichAppearsWithZeroProgression(): void
    {
        $projet = $this->createProjet('Projet Sprint Create '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Le bouton du board ouvre la modale de création.
        $this->assertSame(1, $crawler->filter('button.sprint-creer-btn')->count());
        $this->assertSame(1, $crawler->filter('#modal-sprint-creer form#sprint-creer')->count());
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'Sprint Create '.$this->runId;
        $valeurs['sprint_creer']['objectif'] = 'Objectif create '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-11-02';
        $valeurs['sprint_creer']['dateFin'] = '2026-11-13';

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'Le sprint Sprint Create '.$this->runId.' a été créé.');
        $colonne = $crawler->filter('.sprint-col')->reduce(
            fn ($c): bool => str_contains((string) $c->filter('header h2')->text(), 'Sprint Create '.$this->runId)
        );
        $this->assertSame(1, $colonne->count());
        // Tête de colonne : dates et objectif dans le header.
        $this->assertStringContainsString('Du 02/11/2026 au 13/11/2026', $colonne->filter('.sprint-col-meta')->text());
        $this->assertStringContainsString('Objectif create '.$this->runId, $colonne->filter('.sprint-col-objectif')->text());
        $this->assertSame('0 tâches', $colonne->filter('.col-count')->text());
    }

    /**
     * Sans projet-id, la page sprints redirige vers le premier projet actif du compte (l'URL reflète le projet affiché).
     */
    public function testDefaultSprintsPageRedirectsToTheFirstActiveProject(): void
    {
        $premier = $this->createProjet('Projet Sprint Def A '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $premier, 'chef_projet');
        $second = $this->createProjet('Projet Sprint Def B '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $second, 'chef_projet');
        $deux = new \DateTimeImmutable();
        $this->createSprint($second, 'Sprint Def B '.$this->runId, $deux->modify('-3 days'), $deux->modify('+3 days'));

        $this->client->request('GET', '/home/sprints');
        $this->assertResponseRedirects('/home/sprints/projet-'.$premier->getId());

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSame('/home/sprints/projet-'.$premier->getId(), $this->client->getRequest()->getRequestUri());
        // Le projet affiché est le premier actif, pas le second.
        $this->assertStringContainsString('Projet Sprint Def A '.$this->runId, $crawler->filter('.page-subtitle')->text());
        // La colonne "Sans sprint" est toujours rendue, elle n'est pas un sprint.
        $this->assertSame(0, $crawler->filter('.sprint-col:not(.sprint-col--sans)')->count());
    }

    /**
     * Compte sans projet actif, état vide sans projet-id dans l'URL, pas de formulaire de création.
     */
    public function testEmptyStateWithoutAnyActiveProject(): void
    {
        $bob = $this->createUser('Bob', 'Sprint'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $archive = $this->createProjet('Projet Sprint Archive '.$this->runId, $bob, true);
        $this->createMembreProjet($bob, $archive, 'chef_projet');

        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/sprints');
        $this->assertResponseIsSuccessful();
        $this->assertSame('/home/sprints', $this->client->getRequest()->getRequestUri());
        $this->assertSelectorTextContains('.dashboard-empty', 'Aucun projet actif');
        $this->assertSame(1, $crawler->filter('.dashboard-empty a[href="/home/gestion-projets"]')->count());
        $this->assertSame(0, $crawler->filter('#sprint-creer')->count());
        $this->assertSame(0, $crawler->filter('.sprint-col')->count());
    }

    /**
     * Nom vide ou début postérieur à la fin, re-rendu 422 avec l'erreur, aucun sprint créé.
     */
    public function testInvalidCreateIsRerenderedWith422AndCreatesNothing(): void
    {
        $projet = $this->createProjet('Projet Sprint Invalid '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();

        // Nom vide.
        $valeurs['sprint_creer']['nom'] = '';
        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        // La modale de création se rouvre dans le re-rendu.
        $this->assertStringContainsString("document.getElementById('modal-sprint-creer')", (string) $this->client->getResponse()->getContent());
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('#sprint-creer .invalid-feedback')->count());
        $this->assertSame(0, $this->sprintCount($id, 'Sprint Create'));

        // Nom > 150 caractères.
        $long = str_repeat('S', 151);
        $valeurs['sprint_creer']['nom'] = $long;
        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('#sprint-creer .invalid-feedback')->count());
        $this->assertSame(0, $this->sprintCount($id, 'S'));

        // Début postérieur à la fin.
        $valeurs['sprint_creer']['nom'] = 'Sprint Dates '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-12-31';
        $valeurs['sprint_creer']['dateFin'] = '2026-01-01';
        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.sprints-action-error', 'La date de fin doit être postérieure ou égale à la date de début.');
        $this->assertSame(0, $this->sprintCount($id, 'Sprint Dates'));
    }

    /**
     * Un membre (non chef) POST créer, modifier et supprimer, refusé 403 avant validation, rien ne change.
     */
    public function testSimpleMemberPostIsRefusedWith403(): void
    {
        $projet = $this->createProjet('Projet Sprint Membre '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint Membre '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $id = $projet->getId();
        $sprintId = $sprint->getId();

        $membre = $this->createUser('Membre', 'Sprint'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        // La page est ouverte en lecture (200) mais sans aucune action visible.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('#sprint-creer')->count());
        $this->assertSame(0, $crawler->filter('button.sprint-modifier-btn')->count());
        $this->assertSame(0, $crawler->filter('button.sprint-delete-btn')->count());

        // POST création : 403, aucun sprint n'est créé.
        $this->client->request('POST', '/home/sprints/projet-'.$id, [
            'sprint_creer' => ['nom' => 'Sprint Pirate '.$this->runId, 'objectif' => '', 'dateDebut' => '2026-11-02', 'dateFin' => '2026-11-13', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->sprintCount($id, 'Sprint Pirate'));

        // POST modification : 403, le sprint n'est pas modifié.
        $this->client->request('POST', '/home/sprints/projet-'.$id, [
            'sprint_'.$sprintId.'_modifier' => ['nom' => 'Sprint Modifié '.$this->runId, 'objectif' => '', 'dateDebut' => '2026-11-02', 'dateFin' => '2026-11-13', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('Sprint Membre '.$this->runId, $this->refind($sprint)->getNom());

        // POST suppression : 403, le sprint reste.
        $this->client->request('POST', '/home/sprints/projet-'.$id, [
            'sprint_'.$sprintId.'_supprimer' => ['_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->entityManager()->find(Sprint::class, $sprintId));
    }

    /**
     * Le chef modifie nom, objectif et dates, flash de succès.
     */
    public function testChefEditsASprint(): void
    {
        $projet = $this->createProjet('Projet Sprint Edit '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint Edit '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $id = $projet->getId();
        $sprintId = $sprint->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-'.$sprintId.'-modifier')->form()->getPhpValues();
        $valeurs['sprint_'.$sprintId.'_modifier']['nom'] = 'Sprint Édité '.$this->runId;
        $valeurs['sprint_'.$sprintId.'_modifier']['objectif'] = 'Objectif édité '.$this->runId;
        $valeurs['sprint_'.$sprintId.'_modifier']['dateDebut'] = '2026-12-01';
        $valeurs['sprint_'.$sprintId.'_modifier']['dateFin'] = '2026-12-19';

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $sprint = $this->refind($sprint);
        $this->assertSame('Sprint Édité '.$this->runId, $sprint->getNom());
        $this->assertSame('Objectif édité '.$this->runId, $sprint->getObjectif());
        $this->assertSame('2026-12-01', $sprint->getDateDebut()->format('Y-m-d'));
        $this->assertSame('2026-12-19', $sprint->getDateFin()->format('Y-m-d'));

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'Le sprint Sprint Edit '.$this->runId.' a été modifié.');
        $this->assertStringContainsString('Sprint Édité '.$this->runId, $crawler->filter('.sprint-col')->text());
    }

    /**
     * Le sprint disparaît, ses 3 tâches restent orphelines (sprint NULL) dans leur colonne, flash avec le nombre d'orphelines.
     */
    public function testChefDeletesASprintAndKeepsOrphanTasks(): void
    {
        $projet = $this->createProjet('Projet Sprint Delete '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $terminees = $this->createColonne($projet, 'Terminés', 2);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint Delete '.$this->runId, $deux->modify('-5 days'), $deux->modify('+5 days'));
        $id = $projet->getId();
        $sprintId = $sprint->getId();

        $taches = [];
        for ($i = 1; $i <= 2; $i++) {
            $taches[] = $this->createTache($aFaire, 'Tache Orpheline '.$i.' '.$this->runId, $this->chef);
        }
        $taches[] = $this->createTache($terminees, 'Tache Orpheline 3 '.$this->runId, $this->chef);
        foreach ($taches as $tache) {
            $tache->setSprint($sprint);
        }
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // La confirmation de suppression indique le nombre d'orphelines.
        $this->assertSelectorTextContains('#modal-sprint-'.$sprintId.'-supprimer .modal-body', '3 tâches restent dans le projet, sans sprint (orphelines).');
        $valeurs = $crawler->filter('#sprint-'.$sprintId.'-delete')->form()->getPhpValues();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $this->assertNull($this->entityManager()->find(Sprint::class, $sprintId));
        foreach ($taches as $tache) {
            $retrouvee = $this->refind($tache);
            $this->assertNotNull($retrouvee);
            $this->assertNull($retrouvee->getSprint(), 'La tâche doit rester orpheline (sprint NULL).');
            $this->assertSame($projet->getId(), $retrouvee->getColonne()->getProjet()->getId(), 'La tâche reste dans sa colonne du projet.');
        }

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'Le sprint Sprint Delete '.$this->runId.' a été supprimé, 3 tâches restent orphelines.');
        $this->assertStringNotContainsString('Sprint Delete '.$this->runId, $crawler->filter('.sprint-board')->text());
    }

    /**
     * Les tâches d'un sprint comptent dans sa progression
     * (fait / en cours / à faire selon la colonne de la tâche).
     */
    public function testTasksCountIntoTheSprintProgression(): void
    {
        $projet = $this->createProjet('Projet Sprint Progres '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $enCours = $this->createColonne($projet, 'En cours', 2, null, null, Colonne::TYPE_EN_COURS);
        $terminees = $this->createColonne($projet, 'Terminés', 3, null, null, Colonne::TYPE_FIN);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint Progres '.$this->runId, $deux->modify('-5 days'), $deux->modify('+5 days'));
        $id = $projet->getId();

        foreach ([1, 2] as $i) {
            $tache = $this->createTache($terminees, 'Tache Fait '.$i.' '.$this->runId, $this->chef);
            $tache->setSprint($sprint);
        }
        $tache = $this->createTache($enCours, 'Tache En cours '.$this->runId, $this->chef);
        $tache->setSprint($sprint);
        // La tâche hors sprint du projet ne compte pas dans la progression.
        $this->createTache($aFaire, 'Tache Hors Sprint '.$this->runId, $this->chef);
        $this->entityManager()->flush();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $colonne = $crawler->filter('.sprint-col')->reduce(
            fn ($c): bool => str_contains((string) $c->filter('header h2')->text(), 'Sprint Progres '.$this->runId)
        );
        $this->assertSame(1, $colonne->count());
        $this->assertStringContainsString('Du '.$deux->modify('-5 days')->format('d/m/Y').' au '.$deux->modify('+5 days')->format('d/m/Y'), $colonne->filter('.sprint-col-meta')->text());
        $this->assertSame('3 tâches', $colonne->filter('.col-count')->text());
        // Les cartes du sprint listent les tâches (titre, responsable, tag).
        $cartes = $colonne->filter('.col-card h3');
        $this->assertSame(3, $cartes->count());
        $titres = implode(' ', array_map(fn ($n): string => trim((string) $n->nodeValue), iterator_to_array($cartes, false)));
        $this->assertStringContainsString('Tache Fait 1 '.$this->runId, $titres);
        $this->assertStringContainsString('Tache En cours '.$this->runId, $titres);
    }

    /**
     * Un non-membre non-admin est refusé (403) sur la page sprints du projet.
     */
    public function testNonMemberGets403OnForeignProjectSprintsPage(): void
    {
        $projet = $this->createProjet('Projet Sprint Interdit '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');

        $bob = $this->createUser('Bob', 'Sprint'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$projet->getId());
        $this->assertResponseStatusCodeSame(403);
        // La page d'erreur du mode dev expose le code source de l'appelant,
        // donc on vérifie le rendu : aucun board, aucun titre du projet.
        $this->assertSame(0, $crawler->filter('.sprint-board')->count());
        foreach ($crawler->filter('h1, h2') as $n) {
            $this->assertStringNotContainsString('Projet Sprint Interdit', (string) $n->nodeValue);
        }
    }

    /**
     * Projet archivé, page sprints en 404.
     */
    public function testArchivedProjectSprintsPageIs404(): void
    {
        $projet = $this->createProjet('Projet Sprint Archive '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->client->submit($crawler->filter('#projet-'.$id.'-archive')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * Admin : le chef_projet n'est pas requis, l'admin global gère les
     * sprints de n'importe quel projet (création ici).
     */
    public function testAdminCanCreateASprintWithoutMembership(): void
    {
        $projet = $this->createProjet('Projet Sprint Admin '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $admin = $this->createUser('Admin', 'Sprint'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'Sprint Admin '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-11-02';
        $valeurs['sprint_creer']['dateFin'] = '2026-11-13';

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertStringContainsString('Sprint Admin '.$this->runId, $crawler->filter('.sprint-col')->text());
    }

    /**
     * Un membre crée une tâche depuis la modale de la colonne du sprint (sprint par défaut "Sans sprint",
     * même garde que la création de tâche du kanban).
     */
    public function testMemberCreatesATaskThroughASprintColumn(): void
    {
        $projet = $this->createProjet('Projet Sprint Tache '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Sprint'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'En cours', 1);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint Tache '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $id = $projet->getId();
        $sprintId = $sprint->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Le bouton + de la colonne ouvre la modale de création de la tâche.
        $this->assertSame(1, $crawler->filter('.sprint-col .col-add[data-bs-target="#modal-sprint-'.$sprintId.'-tache"]')->count());
        // Le sprint par défaut est "Sans sprint", la première colonne est
        // présélectionnée (select : l'option selected porte la valeur).
        $sprintChoisi = $crawler->filter('#tache-creer-sprint-'.$sprintId.'-sprint option[selected]');
        $this->assertSame(1, $sprintChoisi->count());
        $this->assertSame('', $sprintChoisi->attr('value'));
        $colonneChoisie = $crawler->filter('#tache-creer-sprint-'.$sprintId.'-colonne option[selected]');
        $this->assertSame(1, $colonneChoisie->count());
        $this->assertSame((string) $colonne->getId(), $colonneChoisie->attr('value'));

        $valeurs = $crawler->filter('#tache-creer-sprint-'.$sprintId)->form()->getPhpValues();
        $valeurs['tache_creer_sprint_'.$sprintId]['titre'] = 'Tache Sprint '.$this->runId;
        $valeurs['tache_creer_sprint_'.$sprintId]['sprint'] = (string) $sprintId;

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $tache = $this->tacheParTitre('Tache Sprint '.$this->runId);
        $this->assertNotNull($tache);
        $this->assertSame($sprintId, $tache->getSprint()->getId());
        $this->assertSame($colonne->getId(), $tache->getColonne()->getId());
        $this->assertSame($membre->getId(), $tache->getCreateur()->getId());

        // La carte de la tâche apparaît dans la colonne du sprint.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $colonneSprint = $crawler->filter('.sprint-col')->reduce(
            fn ($c): bool => str_contains((string) $c->filter('header h2')->text(), 'Sprint Tache '.$this->runId)
        );
        $this->assertStringContainsString('Tache Sprint '.$this->runId, $colonneSprint->filter('.col-card h3')->text());
    }

    /**
     * Le responsable édite sa tâche depuis la page sprints (titre, priorité, colonne), PRG, carte à jour;
     * titre vide: 422, modale rouverte, aucune modification.
     */
    public function testResponsableEditsATaskFromTheSprintsPage(): void
    {
        $projet = $this->createProjet('Projet Sprint EditTache '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Sprint'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $enCours = $this->createColonne($projet, 'En cours', 2);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint EditTache '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $tache = $this->createTache($aFaire, 'Tache Resp '.$this->runId, $this->chef, $membre);
        $tache->setSprint($sprint);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Le responsable voit le crayon sur sa carte.
        $this->assertSame(1, $crawler->filter('button.tache-modifier-btn[data-bs-target="#modal-tache-'.$tacheId.'-modifier"]')->count());

        $valeurs = $crawler->filter('#tache-'.$tacheId.'-modifier')->form()->getPhpValues();
        $valeurs['tache_'.$tacheId.'_modifier']['titre'] = 'Tache Editée '.$this->runId;
        $valeurs['tache_'.$tacheId.'_modifier']['priorite'] = 'urgente';
        // Le sélecteur de colonne est affiché : la tâche change de colonne.
        $valeurs['tache_'.$tacheId.'_modifier']['colonne'] = (string) $enCours->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $tache = $this->entityManager()->find(Tache::class, $tacheId);
        $this->assertSame('Tache Editée '.$this->runId, $tache->getTitre());
        $this->assertSame('urgente', $tache->getPriorite());
        $this->assertSame($enCours->getId(), $tache->getColonne()->getId());

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'La tâche Tache Resp '.$this->runId.' a été modifiée.');
        $this->assertStringContainsString('Tache Editée '.$this->runId, $crawler->filter('#tache-sprint-'.$tacheId.' h3')->text());

        // Titre vide : 422, la modale se rouvre avec l'erreur, rien ne change.
        $valeurs = $crawler->filter('#tache-'.$tacheId.'-modifier')->form()->getPhpValues();
        $valeurs['tache_'.$tacheId.'_modifier']['titre'] = '';
        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('getElementById(\'modal-tache-'.$tacheId.'-modifier\')', $contenu);
        $this->assertStringContainsString('Saisissez le titre de la tâche.', $contenu);
        $this->assertSame('Tache Editée '.$this->runId, $this->entityManager()->find(Tache::class, $tacheId)->getTitre());
    }

    /**
     * Un membre simple POST l'édition d'une tâche avec un jeton forgé: refusé 422 (formulaire réduit de
     * déplacement), le titre forgé est ignoré, rien ne change.
     */
    public function testSimpleMemberCannotEditATaskFromSprints(): void
    {
        $projet = $this->createProjet('Projet Sprint 403Tache '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Sprint'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint 403Tache '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $tache = $this->createTache($colonne, 'Tache Intacte '.$this->runId, $this->chef);
        $tache->setSprint($sprint);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        // La carte est visible, le membre a le bouton Déplacer (modale
        // réduite) mais pas les boutons d'édition ni de suppression.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('#tache-sprint-'.$tacheId)->count());
        $this->assertSame(1, $crawler->filter('#tache-sprint-'.$tacheId.' button.tache-deplacer-btn')->count());
        $this->assertSame(0, $crawler->filter('#tache-sprint-'.$tacheId.' button.tache-modifier-btn')->count());
        $this->assertSame(0, $crawler->filter('#tache-sprint-'.$tacheId.' button.tache-delete-btn')->count());

        $this->client->request('POST', '/home/sprints/projet-'.$id, [
            'tache_'.$tacheId.'_modifier' => ['titre' => 'HACK '.$this->runId, 'description' => '', 'priorite' => 'moyenne', 'dateEcheance' => '', 'responsable' => '', 'sprint' => '', 'colonne' => (string) $colonne->getId(), '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.flash-message', 'Requête invalide.');
        $this->assertSame('Tache Intacte '.$this->runId, $this->refind($tache)->getTitre());
    }

    /**
     * Le chef (créateur) supprime une tâche depuis la
     * page sprints, 302 + flash, la carte disparaît.
     */
    public function testChefDeletesATaskFromTheSprintsPage(): void
    {
        $projet = $this->createProjet('Projet Sprint DelTache '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint DelTache '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $tache = $this->createTache($colonne, 'Tache A Supprimer '.$this->runId, $this->chef);
        $tache->setSprint($sprint);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-'.$tacheId.'-delete')->form()->getPhpValues();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);
        $this->assertNull($this->entityManager()->find(Tache::class, $tacheId));

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'La tâche Tache A Supprimer '.$this->runId.' a été supprimée.');
        $this->assertSame(0, $crawler->filter('#tache-sprint-'.$tacheId)->count());
    }

    /**
     * Un membre simple POST la suppression d'une tâche d'autrui: refusé 403 avec le toast, la tâche reste.
     */
    public function testSimpleMemberCannotDeleteAForeignTaskFromSprints(): void
    {
        $projet = $this->createProjet('Projet Sprint 403Del '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Sprint'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint 403Del '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $tache = $this->createTache($colonne, 'Tache Chef '.$this->runId, $this->chef);
        $tache->setSprint($sprint);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        // La carte est visible mais sans la corbeille.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('#tache-sprint-'.$tacheId.' .tache-delete-btn')->count());

        $this->client->request('POST', '/home/sprints/projet-'.$id, [
            'tache_'.$tacheId.'_supprimer' => ['_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('Action non autorisée.', (string) $this->client->getResponse()->getContent());
        $this->assertNotNull($this->entityManager()->find(Tache::class, $tacheId));
    }

    /**
     * POST cross-site avec jeton factice, refusé 422 avec une erreur de formulaire, aucun sprint créé.
     */
    public function testForgedCrossSitePostChangesNothing(): void
    {
        $projet = $this->createProjet('Projet Sprint Forge '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'Sprint Forge '.$this->runId;

        // Le client renvoie toujours un Referer valide, d'où une requête
        // cross-site sur le jeton.
        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs, [], ['HTTP_REFERER' => 'https://site-malveillante.example/attaque']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('.sprints-action-error')->count());

        $this->assertSame(0, $this->sprintCount($id, 'Sprint Forge'));
    }

    /**
     * POST périmé: sprint supprimé entre le rendu et la soumission, pas de formulaire correspondant:
     * avertissement puis retour, pas d'action, pas d'échec silencieux.
     */
    public function testStalePostOnDeletedSprintWarnsAndReturns(): void
    {
        $projet = $this->createProjet('Projet Sprint Stale '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint Stale '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $id = $projet->getId();
        $sprintId = $sprint->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-'.$sprintId.'-delete')->form()->getPhpValues();

        // Suppression DQL (le sprint est sans tâche, pas de conflit de FK).
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Sprint s WHERE s.id = :id')->setParameter('id', $sprintId)->execute();
        $em->clear();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Ce sprint n\'existe plus.');
        $this->assertNull($this->entityManager()->find(Sprint::class, $sprintId));
    }

    /**
     * POST périmé: sprint supprimé entre le rendu et la soumission du formulaire de création de
     * tâche de sa modale, avertissement puis retour, pas d'échec silencieux.
     */
    public function testStalePostOnDeletedSprintTaskCreationFormWarnsAndReturns(): void
    {
        $projet = $this->createProjet('Projet Sprint StaleTacheCreer '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'En cours', 1);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint StaleTC '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $id = $projet->getId();
        $sprintId = $sprint->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-sprint-'.$sprintId)->form()->getPhpValues();

        // Suppression DQL (le sprint est sans tâche, pas de conflit de FK).
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Sprint s WHERE s.id = :id')->setParameter('id', $sprintId)->execute();
        $em->clear();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Ce sprint n\'existe plus.');
        $this->assertNull($this->entityManager()->find(Sprint::class, $sprintId));
    }

    /**
     * POST périmé: tâche supprimée entre le rendu et la soumission de ses formulaires de
     * modification et de suppression, avertissement puis retour, pas d'échec silencieux.
     */
    public function testStalePostOnDeletedTaskFormsWarnAndReturn(): void
    {
        $projet = $this->createProjet('Projet Sprint StaleTacheForm '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache StaleForm '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeursModifier = $crawler->filter('#tache-'.$tacheId.'-modifier')->form()->getPhpValues();
        $valeursSupprimer = $crawler->filter('#tache-'.$tacheId.'-delete')->form()->getPhpValues();

        // Suppression DQL (la tâche est sans sprint, pas de conflit de FK).
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Tache t WHERE t.id = :id')->setParameter('id', $tacheId)->execute();
        $em->clear();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeursModifier);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', "Cette tâche n'existe plus.");

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeursSupprimer);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', "Cette tâche n'existe plus.");
        $this->assertNull($this->entityManager()->find(Tache::class, $tacheId));
    }

    /**
     * Position forgée dans le formulaire de création de tâche (tâche d'une autre colonne, ou tâche
     * inexistante): 422, rien n'est créé.
     */
    public function testTaskCreationWithAForgedPositionIsRefusedWith422(): void
    {
        $projet = $this->createProjet('Projet Sprint PosInv '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A faire', 1);
        $b = $this->createColonne($projet, 'En cours', 2);
        $tB = $this->createTache($b, 'TB '.$this->runId, $this->chef);
        $deux = new \DateTimeImmutable();
        $sprint = $this->createSprint($projet, 'Sprint PosInv '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $id = $projet->getId();
        $sprintId = $sprint->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#tache-creer-sprint-'.$sprintId)->form()->getPhpValues();
        $valeurs['tache_creer_sprint_'.$sprintId]['titre'] = 'T Forgee '.$this->runId;
        // Tâche de la colonne B: hors de la colonne cible (la première
        // colonne est présélectionnée).
        $valeurs['tache_creer_sprint_'.$sprintId]['position'] = 'avant:'.$tB->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Position invalide.', (string) $this->client->getResponse()->getContent());
        $this->assertNull($this->tacheParTitre('T Forgee '.$this->runId));

        // Tâche inexistante: aussi refusé en 422.
        $valeurs2 = $crawler->filter('#tache-creer-sprint-'.$sprintId)->form()->getPhpValues();
        $valeurs2['tache_creer_sprint_'.$sprintId]['titre'] = 'T Forgee '.$this->runId;
        $valeurs2['tache_creer_sprint_'.$sprintId]['position'] = 'avant:999999';

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs2);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Position invalide.', (string) $this->client->getResponse()->getContent());
        // Seule TB subsiste: la tâche forgée n'a pas été créée.
        $this->assertNull($this->tacheParTitre('T Forgee '.$this->runId));
    }

    /**
     * Création d'un sprint sur un board vide (aucun sprint): "debut" résout
     * à la première position, la création n'est pas refusée.
     */
    public function testSprintCreationAtTheBeginningOfAnEmptyBoard(): void
    {
        $projet = $this->createProjet('Projet Sprint DebVide '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'Sprint Vide '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-11-01';
        $valeurs['sprint_creer']['dateFin'] = '2026-11-30';
        $valeurs['sprint_creer']['position'] = 'debut';

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);
        $this->assertSame(1, $this->sprintCount($id, 'Sprint Vide'));
    }

    /**
     * Les 5 compteurs sprints sont exclusifs (le total est leur somme) et affichent les mêmes valeurs
     * sur les 3 surfaces: page sprints, dashboard, admin.
     */
    public function testSprintCountersAreExclusiveAndConsistentAcrossSurfaces(): void
    {
        $projet = $this->createProjet('Projet Sprint Compteurs '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonneAFaire = $this->createColonne($projet, 'À faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $colonneTerminees = $this->createColonne($projet, 'Terminés', 2, null, null, Colonne::TYPE_FIN);
        $admin = $this->createUser('Admin', 'Sprint'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $id = $projet->getId();

        // Admin : valeurs de départ des 5 compteurs (globales, avant/après).
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $avant = [
            'total' => (int) $crawler->filter('#admin-count-sprints-total')->text(),
            'afaire' => (int) $crawler->filter('#admin-count-sprints-afaire')->text(),
            'cours' => (int) $crawler->filter('#admin-count-sprints-cours')->text(),
            'finis' => (int) $crawler->filter('#admin-count-sprints-finis')->text(),
            'retard' => (int) $crawler->filter('#admin-count-sprints-retard')->text(),
        ];

        // 5 sprints, un par statut: à faire, en cours, terminé sans tâche, terminé avec ses tâches terminées,
        // en retard (tâche hors Terminés). Les requêtes kernel ont vidangé le gestionnaire: on recharge les fixtures (sinon Doctrine les voit comme de nouvelles entités).
        $this->logout();
        $this->login($this->chef->getEmail(), self::PASSWORD);
        $this->chef = $this->refind($this->chef);
        $projet = $this->refind($projet);
        $colonneAFaire = $this->refind($colonneAFaire);
        $colonneTerminees = $this->refind($colonneTerminees);
        $deux = new \DateTimeImmutable();
        $this->createSprint($projet, 'Sprint Afaire '.$this->runId, $deux->modify('+3 days'), $deux->modify('+10 days'));
        $this->createSprint($projet, 'Sprint Cours '.$this->runId, $deux->modify('-2 days'), $deux->modify('+2 days'));
        $this->createSprint($projet, 'Sprint Fini '.$this->runId, $deux->modify('-20 days'), $deux->modify('-10 days'));
        $termine = $this->createSprint($projet, 'Sprint Fini Taches '.$this->runId, $deux->modify('-20 days'), $deux->modify('-10 days'));
        $enRetard = $this->createSprint($projet, 'Sprint Retard '.$this->runId, $deux->modify('-20 days'), $deux->modify('-10 days'));
        $tacheTerminee = $this->createTache($colonneTerminees, 'Tache Finie '.$this->runId, $this->chef);
        $tacheTerminee->setSprint($termine);
        $tacheEnRetard = $this->createTache($colonneAFaire, 'Tache En Retard '.$this->runId, $this->chef);
        $tacheEnRetard->setSprint($enRetard);
        $this->entityManager()->flush();

        // Page sprints : 5 cartes, le total est la somme des 4 statuts.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = [
            'total' => (int) $crawler->filter('.sprint-counter--total .dashboard-counter-value')->text(),
            'afaire' => (int) $crawler->filter('.sprint-counter--afaire .dashboard-counter-value')->text(),
            'cours' => (int) $crawler->filter('.sprint-counter--encours .dashboard-counter-value')->text(),
            'finis' => (int) $crawler->filter('.sprint-counter--fait .dashboard-counter-value')->text(),
            'retard' => (int) $crawler->filter('.sprint-counter--retard .dashboard-counter-value')->text(),
        ];
        $this->assertSame([5, 1, 1, 2, 1], [$valeurs['total'], $valeurs['afaire'], $valeurs['cours'], $valeurs['finis'], $valeurs['retard']]);
        $this->assertSame($valeurs['total'], $valeurs['afaire'] + $valeurs['cours'] + $valeurs['finis'] + $valeurs['retard']);

        // Dashboard : la rangée sprints porte les mêmes valeurs.
        $crawler = $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $section = $crawler->filter('section.dashboard-section')->reduce(
            fn ($s): bool => str_contains(trim($s->text()), 'Statistiques')
        );
        $rangéeSprints = $section->filter('.dashboard-counters')->eq(1);
        $this->assertSame([5, 1, 1, 2, 1], [
            (int) $rangéeSprints->filter('.dashboard-counter .dashboard-counter-value')->eq(0)->text(),
            (int) $rangéeSprints->filter('.dashboard-counter--afaire .dashboard-counter-value')->text(),
            (int) $rangéeSprints->filter('.dashboard-counter--encours .dashboard-counter-value')->text(),
            (int) $rangéeSprints->filter('.dashboard-counter--terminees .dashboard-counter-value')->text(),
            (int) $rangéeSprints->filter('.dashboard-counter--retard .dashboard-counter-value')->text(),
        ]);

        // Board sprints: copie en lecture seule de la page sprints; la colonne du sprint créé existe,
        // son compteur vaut le nombre de tâches, la carte est sous sa colonne, sans boutons d'action.
        $board = $crawler->filter('.dashboard-sprints');
        $this->assertSame(1, $board->count());
        $this->assertSame(5, $board->filter('section.sprint-col')->count());
        $colonneFini = $board->filter('section.sprint-col')->reduce(
            fn ($c): bool => str_starts_with(trim($c->text()), 'Sprint Fini Taches '.$this->runId)
        );
        $this->assertSame(1, $colonneFini->count());
        $this->assertSame('1 tâches', $colonneFini->filter('.col-count')->text());
        $this->assertSame(1, $colonneFini->filter('.col-card')->count());
        $this->assertSame('Tache Finie '.$this->runId, trim($colonneFini->filter('.col-card h3')->text()));
        $this->assertSame(0, $board->filter('.tache-actions, .colonne-actions, .sprint-col-actions')->count());

        // Admin : mêmes deltas sur les 5 compteurs.
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);
        $crawler = $this->client->request('GET', '/admin/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame($avant['total'] + 5, (int) $crawler->filter('#admin-count-sprints-total')->text());
        $this->assertSame($avant['afaire'] + 1, (int) $crawler->filter('#admin-count-sprints-afaire')->text());
        $this->assertSame($avant['cours'] + 1, (int) $crawler->filter('#admin-count-sprints-cours')->text());
        $this->assertSame($avant['finis'] + 2, (int) $crawler->filter('#admin-count-sprints-finis')->text());
        $this->assertSame($avant['retard'] + 1, (int) $crawler->filter('#admin-count-sprints-retard')->text());
    }

    /**
     * Un membre POST la création d'un sprint, refusé 403,
     * le toast d'erreur est dans le re-rendu de la page sprints.
     */
    public function testMemberSprintCreateIsRefusedWith403AndToast(): void
    {
        $projet = $this->createProjet('Projet Sprint 403 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Sprint'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        // Un membre n'a pas la modale de création sur la page.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('#sprint-creer')->count());

        $this->client->request('POST', '/home/sprints/projet-'.$id, [
            'sprint_creer' => ['nom' => 'Sprint Membre '.$this->runId, 'objectif' => '', 'dateDebut' => '2026-11-01', 'dateFin' => '2026-11-30', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('Action non autorisée.', (string) $this->client->getResponse()->getContent());
        $this->assertSame(0, $this->sprintCount($id, 'Sprint Membre '.$this->runId));
    }

    /**
     * Glisser le 4e sprint avant le 2e, 204, ordre du projet
     * réindexé 1..n, persisté après F5 (ordre des têtes au re-rendu).
     */
    public function testMovingASprintToAPositionReindexesTheProjectSprints(): void
    {
        $projet = $this->createProjet('Projet Sprint Dnd '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $c = $this->createSprint($projet, 'C '.$this->runId, (new \DateTimeImmutable())->modify('+7 days'), (new \DateTimeImmutable())->modify('+9 days'));
        $d = $this->createSprint($projet, 'D '.$this->runId, (new \DateTimeImmutable())->modify('+10 days'), (new \DateTimeImmutable())->modify('+12 days'));
        $id = $projet->getId();

        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$d->getId().'/deplacer', [
            'sprint_'.$d->getId().'_deplacer' => ['position' => (string) $b->getId(), '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame([
            'A '.$this->runId => 1,
            'D '.$this->runId => 2,
            'B '.$this->runId => 3,
            'C '.$this->runId => 4,
        ], $this->ordresSprints($id));

        // F5 : l'ordre des têtes du board suit la base.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['A '.$this->runId, 'D '.$this->runId, 'B '.$this->runId, 'C '.$this->runId], $this->ordreSprintsBoard($crawler));
    }

    /**
     * Glisser le premier sprint en fin de board, 204, ordre
     * réindexé, persisté après F5.
     */
    public function testMovingASprintToEndReindexesTheProjectSprints(): void
    {
        $projet = $this->createProjet('Projet Sprint DndFin '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $c = $this->createSprint($projet, 'C '.$this->runId, (new \DateTimeImmutable())->modify('+7 days'), (new \DateTimeImmutable())->modify('+9 days'));
        $id = $projet->getId();

        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$a->getId().'/deplacer', [
            'sprint_'.$a->getId().'_deplacer' => ['position' => 'fin', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame([
            'B '.$this->runId => 1,
            'C '.$this->runId => 2,
            'A '.$this->runId => 3,
        ], $this->ordresSprints($id));

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['B '.$this->runId, 'C '.$this->runId, 'A '.$this->runId], $this->ordreSprintsBoard($crawler));
    }

    /**
     * Insertion avant soi-même, 204, aucun changement.
     */
    public function testMovingASprintBeforeItselfIsANoOp(): void
    {
        $projet = $this->createProjet('Projet Sprint DndNoop '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $id = $projet->getId();

        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$a->getId().'/deplacer', [
            'sprint_'.$a->getId().'_deplacer' => ['position' => (string) $a->getId(), '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
        ], $this->ordresSprints($id));
    }

    /**
     * Un membre simple ne réordonne pas les sprints (garde
     * chef_projet ou admin), 403, aucun changement.
     */
    public function testSimpleMemberCannotMoveASprint(): void
    {
        $projet = $this->createProjet('Projet Sprint Dnd403 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'SprintDnd'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$a->getId().'/deplacer', [
            'sprint_'.$a->getId().'_deplacer' => ['position' => (string) $b->getId(), '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('Action non autorisée.', (string) $this->client->getResponse()->getContent());

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
        ], $this->ordresSprints($id));
    }

    /**
     * Sprint d'un autre projet dans l'URL (404) ou comme
     * cible de position (422), aucun changement.
     */
    public function testMovingASprintFromOrToAForeignProjectIsRefused(): void
    {
        $projet = $this->createProjet('Projet Sprint DndA '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $autre = $this->createProjet('Projet Sprint DndB '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $autre, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $etranger = $this->createSprint($autre, 'X '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $id = $projet->getId();

        // Sprint d'un autre projet : la page de ce projet le dit disparu.
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$etranger->getId().'/deplacer', [
            'sprint_'.$etranger->getId().'_deplacer' => ['position' => 'fin', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('Sprint introuvable.', (string) $this->client->getResponse()->getContent());

        // Cible de position d'un autre projet : position invalide.
        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$a->getId().'/deplacer', [
            'sprint_'.$a->getId().'_deplacer' => ['position' => (string) $etranger->getId(), '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Position invalide.', (string) $this->client->getResponse()->getContent());

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
        ], $this->ordresSprints($id));
    }

    /**
     * Sprint inconnu dans l'URL, 404, aucun changement.
     */
    public function testMovingAMissingSprintIs404(): void
    {
        $projet = $this->createProjet('Projet Sprint DndAbs '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $id = $projet->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/999999/deplacer', [
            'sprint_999999_deplacer' => ['position' => 'fin', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame([
            'A '.$this->runId => 1,
        ], $this->ordresSprints($id));
    }

    /**
     * Projet archivé, 404, aucun changement.
     */
    public function testMovingASprintInAnArchivedProjectIs404(): void
    {
        $projet = $this->createProjet('Projet Sprint DndArch '.$this->runId, $this->chef, true);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $id = $projet->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$a->getId().'/deplacer', [
            'sprint_'.$a->getId().'_deplacer' => ['position' => (string) $b->getId(), '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('Projet archivé.', (string) $this->client->getResponse()->getContent());

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
        ], $this->ordresSprints($id));
    }

    /**
     * Jeton falsifié, 422 "Requête invalide.", aucun
     * changement.
     */
    public function testMovingASprintWithInvalidCsrfTokenIs422AndChangesNothing(): void
    {
        $projet = $this->createProjet('Projet Sprint DndCsr '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $id = $projet->getId();

        // Jeton court non valide : 422 "Requête invalide."
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$a->getId().'/deplacer', [
            'sprint_'.$a->getId().'_deplacer' => ['position' => (string) $b->getId(), '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Requête invalide.', (string) $this->client->getResponse()->getContent());

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
        ], $this->ordresSprints($id));
    }

    /**
     * Deux déplacements consécutifs depuis le même rendu, chacun avec son jeton double-soumis (champ +
     * en-tête), tous en 204, ordre final persisté: le cas qui échouait en live après un formulaire Turbo.
     */
    public function testConsecutiveSprintMovesFromOneRenderAllPassWithDoubleSubmitTokens(): void
    {
        $projet = $this->createProjet('Projet Sprint DndRep '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $c = $this->createSprint($projet, 'C '.$this->runId, (new \DateTimeImmutable())->modify('+7 days'), (new \DateTimeImmutable())->modify('+9 days'));
        $id = $projet->getId();

        $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();

        // Soumission style Turbo (jeton aléatoire + en-tête): pose le bit
        // "double-submit utilise" de la session.
        $jetonTurbo = base64_encode(random_bytes(18));
        $this->client->request('POST', '/home/sprints/projet-'.$id, [
            'sprint_creer' => ['nom' => 'D '.$this->runId, 'objectif' => '', 'dateDebut' => '2026-11-01', 'dateFin' => '2026-11-07', '_csrf_token' => $jetonTurbo],
        ], [], ['HTTP_CSRF_TOKEN' => $jetonTurbo]);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        // Depuis le même rendu : A en fin, puis B avant A.
        $jeton = base64_encode(random_bytes(18));
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$a->getId().'/deplacer', [
            'sprint_'.$a->getId().'_deplacer' => ['position' => 'fin', '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        $jeton = base64_encode(random_bytes(18));
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$b->getId().'/deplacer', [
            'sprint_'.$b->getId().'_deplacer' => ['position' => (string) $a->getId(), '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        // Ordre final : C, D, B, A.
        $this->assertSame([
            'C '.$this->runId => 1,
            'D '.$this->runId => 2,
            'B '.$this->runId => 3,
            'A '.$this->runId => 4,
        ], $this->ordresSprints($id));

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['C '.$this->runId, 'D '.$this->runId, 'B '.$this->runId, 'A '.$this->runId], $this->ordreSprintsBoard($crawler));
    }

    /**
     * Un membre glisse une tâche vers un autre sprint: 204, la tâche est en fin de sprint cible, sa
     * colonne kanban n'est pas modifiée, persiste après F5.
     */
    public function testMemberMovesATaskToTheEndOfAnotherSprint(): void
    {
        $projet = $this->createProjet('Projet Sprint Tache '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Kanban '.$this->runId, 1);
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $t1 = $this->createTache($colonne, 'T1 '.$this->runId, $this->chef, null, 1);
        $t2 = $this->createTache($colonne, 'T2 '.$this->runId, $this->chef, null, 2);
        $t3 = $this->createTache($colonne, 'T3 '.$this->runId, $this->chef, null, 3);
        $t1->setSprint($a);
        $t2->setSprint($a);
        $t3->setSprint($b);
        $this->entityManager()->flush();
        $id = $projet->getId();

        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t2->getId().'/deplacer-sprint', [
            'tache_'.$t2->getId().'_deplacer_sprint' => ['sprint' => (string) $b->getId(), '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        // En base : tâche dans B, en fin de sprint (ordre = max cible + 1).
        $ligne = $this->entityManager()->createQuery('SELECT s.id, t.ordre FROM App\Entity\Tache t LEFT JOIN t.sprint s WHERE t.id = :id')
            ->setParameter('id', $t2->getId())
            ->getResult()[0];
        $this->assertSame($b->getId(), $ligne['id']);
        $this->assertSame(4, $ligne['ordre']);

        // La colonne kanban de la tâche n'est pas modifiée.
        $ligne = $this->entityManager()->createQuery('SELECT c.id FROM App\Entity\Tache t JOIN t.colonne c WHERE t.id = :id')
            ->setParameter('id', $t2->getId())
            ->getResult()[0];
        $this->assertSame($colonne->getId(), $ligne['id']);

        // F5 : T2 derrière T3 dans la colonne B.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['T3 '.$this->runId, 'T2 '.$this->runId], $this->tachesDeSprintBoard($crawler, (string) $b->getId()));
    }

    /**
     * Une tâche glisse vers la colonne "Sans sprint"
     * (sprint NULL), puis retourne dans un sprint, persiste après F5.
     */
    public function testMemberMovesATaskToSansSprintAndBack(): void
    {
        $projet = $this->createProjet('Projet Sprint TacheS '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Kanban '.$this->runId, 1);
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $t1 = $this->createTache($colonne, 'T1 '.$this->runId, $this->chef);
        $t2 = $this->createTache($colonne, 'T2 '.$this->runId, $this->chef);
        $t1->setSprint($a);
        $t2->setSprint($a);
        $this->entityManager()->flush();
        $id = $projet->getId();

        // T1 vers "sans-sprint".
        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => 'sans-sprint', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $ligne = $this->entityManager()->createQuery('SELECT s.id FROM App\Entity\Tache t LEFT JOIN t.sprint s WHERE t.id = :id')
            ->setParameter('id', $t1->getId())
            ->getResult()[0];
        $this->assertNull($ligne['id']);

        // F5 : T1 dans la colonne sans sprint, T2 seule dans A.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['T1 '.$this->runId], $this->tachesDeSprintBoard($crawler, 'sans-sprint'));
        $this->assertSame(['T2 '.$this->runId], $this->tachesDeSprintBoard($crawler, (string) $a->getId()));

        // T1 retourne dans B.
        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => (string) $b->getId(), '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['T1 '.$this->runId], $this->tachesDeSprintBoard($crawler, (string) $b->getId()));
        $this->assertSame([], $this->tachesDeSprintBoard($crawler, 'sans-sprint'));
    }

    /**
     * Drop dans le même sprint, 204, aucun changement.
     */
    public function testMovingATaskToItsOwnSprintIsANoOp(): void
    {
        $projet = $this->createProjet('Projet Sprint TacheN '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Kanban '.$this->runId, 1);
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $t1 = $this->createTache($colonne, 'T1 '.$this->runId, $this->chef, null, 1);
        $t1->setSprint($a);
        $this->entityManager()->flush();
        $id = $projet->getId();

        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => (string) $a->getId(), '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(204);

        $ligne = $this->entityManager()->createQuery('SELECT s.id, t.ordre FROM App\Entity\Tache t LEFT JOIN t.sprint s WHERE t.id = :id')
            ->setParameter('id', $t1->getId())
            ->getResult()[0];
        $this->assertSame($a->getId(), $ligne['id']);
        $this->assertSame(1, $ligne['ordre']);
    }

    /**
     * Un utilisateur hors projet ne déplace pas les
     * tâches (garde membre ou admin), 403, aucun changement.
     */
    public function testNonMemberCannotMoveATaskBetweenSprints(): void
    {
        $projet = $this->createProjet('Projet Sprint Tache4 '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $intrus = $this->createUser('Intrus', 'SprintT4'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $colonne = $this->createColonne($projet, 'Kanban '.$this->runId, 1);
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $t1 = $this->createTache($colonne, 'T1 '.$this->runId, $this->chef);
        $t1->setSprint($a);
        $this->entityManager()->flush();
        $id = $projet->getId();

        $this->logout();
        $this->login($intrus->getEmail(), self::PASSWORD);

        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => (string) $b->getId(), '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('Action non autorisée.', (string) $this->client->getResponse()->getContent());

        $ligne = $this->entityManager()->createQuery('SELECT s.id FROM App\Entity\Tache t LEFT JOIN t.sprint s WHERE t.id = :id')
            ->setParameter('id', $t1->getId())
            ->getResult()[0];
        $this->assertSame($a->getId(), $ligne['id']);
    }

    /**
     * Sprint cible d'un autre projet (422),
     * sprint cible inconnu (404), tâche hors projet (404), aucun changement.
     */
    public function testMovingATaskToAForeignOrMissingSprintIsRefused(): void
    {
        $projet = $this->createProjet('Projet Sprint TacheA '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $autre = $this->createProjet('Projet Sprint TacheB '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $autre, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Kanban '.$this->runId, 1);
        $colonneAutre = $this->createColonne($autre, 'Kanban B '.$this->runId, 1);
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $etranger = $this->createSprint($autre, 'X '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $t1 = $this->createTache($colonne, 'T1 '.$this->runId, $this->chef);
        $t1->setSprint($a);
        $tAutre = $this->createTache($colonneAutre, 'TB '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $id = $projet->getId();

        // Cible d'un autre projet : sprint invalide.
        $jeton = $this->jetonSprintBoard($id);
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => (string) $etranger->getId(), '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Sprint invalide.', (string) $this->client->getResponse()->getContent());

        // Cible inconnue : le sprint n'existe plus.
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => '999999', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString("Ce sprint n'existe plus.", (string) $this->client->getResponse()->getContent());

        // Tâche d'un autre projet dans l'URL du projet 1.
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$tAutre->getId().'/deplacer-sprint', [
            'tache_'.$tAutre->getId().'_deplacer_sprint' => ['sprint' => 'sans-sprint', '_csrf_token' => $jeton],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('Tâche introuvable.', (string) $this->client->getResponse()->getContent());

        $ligne = $this->entityManager()->createQuery('SELECT s.id FROM App\Entity\Tache t LEFT JOIN t.sprint s WHERE t.id = :id')
            ->setParameter('id', $t1->getId())
            ->getResult()[0];
        $this->assertSame($a->getId(), $ligne['id']);
    }

    /**
     * Projet archivé, 404, aucun changement.
     */
    public function testMovingATaskInAnArchivedProjectIs404(): void
    {
        $projet = $this->createProjet('Projet Sprint TacheArch '.$this->runId, $this->chef, true);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Kanban '.$this->runId, 1);
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $t1 = $this->createTache($colonne, 'T1 '.$this->runId, $this->chef, null, 1);
        $t1->setSprint($a);
        $this->entityManager()->flush();
        $id = $projet->getId();

        // La garde d'archive est vérifiée avant le jeton : valeur arbitraire.
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => 'sans-sprint', '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('Projet archivé.', (string) $this->client->getResponse()->getContent());

        $ligne = $this->entityManager()->createQuery('SELECT s.id FROM App\Entity\Tache t LEFT JOIN t.sprint s WHERE t.id = :id')
            ->setParameter('id', $t1->getId())
            ->getResult()[0];
        $this->assertSame($a->getId(), $ligne['id']);
    }

    /**
     * Jeton court non valide, 422 "Requête invalide.",
     * aucun changement.
     */
    public function testMovingATaskWithInvalidCsrfTokenIs422AndChangesNothing(): void
    {
        $projet = $this->createProjet('Projet Sprint TacheC '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Kanban '.$this->runId, 1);
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $t1 = $this->createTache($colonne, 'T1 '.$this->runId, $this->chef);
        $t1->setSprint($a);
        $this->entityManager()->flush();
        $id = $projet->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => (string) $b->getId(), '_csrf_token' => 'jeton-arbitraire'],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Requête invalide.', (string) $this->client->getResponse()->getContent());

        $ligne = $this->entityManager()->createQuery('SELECT s.id FROM App\Entity\Tache t LEFT JOIN t.sprint s WHERE t.id = :id')
            ->setParameter('id', $t1->getId())
            ->getResult()[0];
        $this->assertSame($a->getId(), $ligne['id']);
    }

    /**
     * Deux déplacements de tâche consécutifs depuis le même rendu, chacun avec son jeton double-soumis
     * (champ + en-tête), tous en 204, état final persisté: le contrat qui échouait en live.
     */
    public function testConsecutiveTaskMovesFromOneRenderAllPassWithDoubleSubmitTokens(): void
    {
        $projet = $this->createProjet('Projet Sprint TacheR '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'Kanban '.$this->runId, 1);
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $t1 = $this->createTache($colonne, 'T1 '.$this->runId, $this->chef);
        $t2 = $this->createTache($colonne, 'T2 '.$this->runId, $this->chef);
        $t1->setSprint($a);
        $t2->setSprint($a);
        $this->entityManager()->flush();
        $id = $projet->getId();

        $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();

        // Soumission style Turbo (jeton aléatoire + en-tête): pose le bit
        // "double-submit utilise" de la session.
        $jetonTurbo = base64_encode(random_bytes(18));
        $this->client->request('POST', '/home/sprints/projet-'.$id, [
            'sprint_creer' => ['nom' => 'C '.$this->runId, 'objectif' => '', 'dateDebut' => '2026-11-01', 'dateFin' => '2026-11-07', '_csrf_token' => $jetonTurbo],
        ], [], ['HTTP_CSRF_TOKEN' => $jetonTurbo]);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        // Depuis le même rendu : T1 vers B, puis T2 vers sans-sprint.
        $jeton = base64_encode(random_bytes(18));
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t1->getId().'/deplacer-sprint', [
            'tache_'.$t1->getId().'_deplacer_sprint' => ['sprint' => (string) $b->getId(), '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        $jeton = base64_encode(random_bytes(18));
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/tache/'.$t2->getId().'/deplacer-sprint', [
            'tache_'.$t2->getId().'_deplacer_sprint' => ['sprint' => 'sans-sprint', '_csrf_token' => $jeton],
        ], [], ['HTTP_CSRF_TOKEN' => $jeton]);
        $this->assertResponseStatusCodeSame(204);

        // F5 : état final persiste.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->tachesDeSprintBoard($crawler, (string) $a->getId()));
        $this->assertSame(['T1 '.$this->runId], $this->tachesDeSprintBoard($crawler, (string) $b->getId()));
        $this->assertSame(['T2 '.$this->runId], $this->tachesDeSprintBoard($crawler, 'sans-sprint'));
    }

    /**
     * Création d'un sprint en tête du board
     * via la modale (sélecteur Position), réindexation, persisté après F5.
     */
    public function testChefCreatesASprintAtTheBeginning(): void
    {
        $projet = $this->createProjet('Projet Sprint PosCreate '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'C '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-11-01';
        $valeurs['sprint_creer']['dateFin'] = '2026-11-30';
        $valeurs['sprint_creer']['position'] = 'debut';

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $this->assertSame([
            'C '.$this->runId => 1,
            'A '.$this->runId => 2,
            'B '.$this->runId => 3,
        ], $this->ordresSprints($id));

        // F5 : deux flashes dans la page, têtes du board réordonnées.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Sprint déplacé.', $contenu);
        $this->assertStringContainsString('Le sprint C '.$this->runId.' a été créé.', $contenu);
        $this->assertSame(['C '.$this->runId, 'A '.$this->runId, 'B '.$this->runId], $this->ordreSprintsBoard($crawler));
    }

    /**
     * Les choix "Après : X" et "Avant : X" insèrent le sprint entre les existants (milieu, fin); un id
     * falsifié est refusé (Position invalide.), le sprint n'est pas créé.
     */
    public function testChefCreatesASprintBetweenSprints(): void
    {
        $projet = $this->createProjet('Projet Sprint PosInt '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $c = $this->createSprint($projet, 'C '.$this->runId, (new \DateTimeImmutable())->modify('+7 days'), (new \DateTimeImmutable())->modify('+9 days'));
        $id = $projet->getId();

        // "Après : B" = insérer avant C (milieu), réindexation.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'D '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-11-01';
        $valeurs['sprint_creer']['dateFin'] = '2026-11-07';
        $valeurs['sprint_creer']['position'] = 'apres:'.$b->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
            'D '.$this->runId => 3,
            'C '.$this->runId => 4,
        ], $this->ordresSprints($id));

        // F5 : deux flashes dans la page, têtes du board réordonnées.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Sprint déplacé.', $contenu);
        $this->assertStringContainsString('Le sprint D '.$this->runId.' a été créé.', $contenu);
        $this->assertSame(['A '.$this->runId, 'B '.$this->runId, 'D '.$this->runId, 'C '.$this->runId], $this->ordreSprintsBoard($crawler));

        // "Avant : C" = même emplacement, insérer avant C.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'E '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-11-08';
        $valeurs['sprint_creer']['dateFin'] = '2026-11-14';
        $valeurs['sprint_creer']['position'] = 'avant:'.$c->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
            'D '.$this->runId => 3,
            'E '.$this->runId => 4,
            'C '.$this->runId => 5,
        ], $this->ordresSprints($id));

        // "Après : C" (dernier sprint) = ajout en fin de plan.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'F '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-11-15';
        $valeurs['sprint_creer']['dateFin'] = '2026-11-21';
        $valeurs['sprint_creer']['position'] = 'apres:'.$c->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $this->assertSame([
            'A '.$this->runId => 1,
            'B '.$this->runId => 2,
            'D '.$this->runId => 3,
            'E '.$this->runId => 4,
            'C '.$this->runId => 5,
            'F '.$this->runId => 6,
        ], $this->ordresSprints($id));

        // Id falsifié : la page est re-rendue avec l'erreur sur le champ
        // Position, le sprint n'est pas créé.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-creer')->form()->getPhpValues();
        $valeurs['sprint_creer']['nom'] = 'G '.$this->runId;
        $valeurs['sprint_creer']['dateDebut'] = '2026-11-22';
        $valeurs['sprint_creer']['dateFin'] = '2026-11-28';
        $valeurs['sprint_creer']['position'] = 'apres:999999';

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseStatusCodeSame(422);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Position invalide.', $contenu);
        $this->assertStringNotContainsString('Le sprint G '.$this->runId.' a été créé.', $contenu);
        $this->assertSame(6, count($this->ordresSprints($id)));
    }

    /**
     * Déplacement d'un sprint depuis la
     * modale d'édition (sélecteur Position), PRG + flash, persisté après F5.
     */
    public function testChefMovesASprintThroughTheEditModal(): void
    {
        $projet = $this->createProjet('Projet Sprint PosMod '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $this->createSprint($projet, 'C '.$this->runId, (new \DateTimeImmutable())->modify('+7 days'), (new \DateTimeImmutable())->modify('+9 days'));
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#sprint-'.$b->getId().'-modifier')->form()->getPhpValues();
        $valeurs['sprint_'.$b->getId().'_modifier']['nom'] = 'B2 '.$this->runId;
        $valeurs['sprint_'.$b->getId().'_modifier']['position'] = 'debut';

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        $this->assertSame([
            'B2 '.$this->runId => 1,
            'A '.$this->runId => 2,
            'C '.$this->runId => 3,
        ], $this->ordresSprints($id));

        // F5 : renommage + déplacement persistés, deux flashes dans la page.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Sprint déplacé.', $contenu);
        $this->assertStringContainsString('Le sprint B '.$this->runId.' a été modifié.', $contenu);
        $this->assertSame(['B2 '.$this->runId, 'A '.$this->runId, 'C '.$this->runId], $this->ordreSprintsBoard($crawler));
    }

    /**
     * Un membre sans droit d'édition déplace une tâche depuis la modale Déplacer de la page sprints
     * (sprint + colonne + position), PRG + flash, persisté après F5.
     */
    public function testMemberMovesATaskThroughTheReducedModalOnSprints(): void
    {
        $projet = $this->createProjet('Projet Sprint Reduite '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $responsable = $this->createUser('Resp', 'SprintRed'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($responsable, $projet, 'membre');
        $membre = $this->createUser('Membre', 'SprintRed'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $a = $this->createColonne($projet, 'Kanban A '.$this->runId, 1);
        $b = $this->createColonne($projet, 'Kanban B '.$this->runId, 2);
        $tache = $this->createTache($a, 'Tache Reduite S '.$this->runId, $responsable, $responsable);
        $this->createTache($b, 'B1 '.$this->runId, $this->chef);
        $b2 = $this->createTache($b, 'B2 '.$this->runId, $this->chef);
        $sprint = $this->createSprint($projet, 'Sprint Cible '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $id = $projet->getId();
        $tacheId = $tache->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertResponseIsSuccessful();
        // Carte orpheline : bouton Déplacer seul, pas d'édition ni de
        // suppression.
        $this->assertSame(0, $crawler->filter('#tache-sprint-'.$tacheId.' button.tache-modifier-btn')->count());
        $this->assertSame(1, $crawler->filter('#tache-sprint-'.$tacheId.' button.tache-deplacer-btn')->count());
        $this->assertSame(0, $crawler->filter('#tache-sprint-'.$tacheId.' button.tache-delete-btn')->count());

        // La modale réduite porte sprint + colonne + position.
        $valeurs = $crawler->filter('#tache-'.$tacheId.'-modifier')->form()->getPhpValues();
        $this->assertArrayNotHasKey('titre', $valeurs['tache_'.$tacheId.'_modifier']);
        $this->assertArrayHasKey('sprint', $valeurs['tache_'.$tacheId.'_modifier']);
        $valeurs['tache_'.$tacheId.'_modifier']['sprint'] = (string) $sprint->getId();
        $valeurs['tache_'.$tacheId.'_modifier']['colonne'] = (string) $b->getId();
        $valeurs['tache_'.$tacheId.'_modifier']['position'] = 'avant:'.$b2->getId();

        $this->client->request('POST', '/home/sprints/projet-'.$id, $valeurs);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        // Tâche dans le sprint cible, colonne kanban B (avant B2), titre
        // inchangé.
        $this->assertSame($sprint->getId(), $this->refind($tache)->getSprint()->getId());
        $this->assertSame($b->getId(), $this->refind($tache)->getColonne()->getId());
        $this->assertSame('Tache Reduite S '.$this->runId, $this->refind($tache)->getTitre());
        $this->assertSame(
            ['B1 '.$this->runId, 'Tache Reduite S '.$this->runId, 'B2 '.$this->runId],
            $this->entityManager()->createQuery('SELECT t.titre FROM App\Entity\Tache t WHERE t.colonne = :colonne ORDER BY t.ordre ASC, t.id ASC')->setParameter('colonne', $b)->getSingleColumnResult()
        );

        // F5 : flash de succès, carte dans la colonne du sprint.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'Tâche déplacée.');
        $this->assertSame(['Tache Reduite S '.$this->runId], $this->tachesDeSprintBoard($crawler, (string) $sprint->getId()));
        $this->assertSame(['B1 '.$this->runId, 'B2 '.$this->runId], $this->tachesDeSprintBoard($crawler, 'sans-sprint'));
    }

    /**
     * L'endpoint de déplacement d'un sprint appelé par un formulaire classique (Sec-Fetch-Mode: navigate)
     * répond en PRG + flash au lieu de 204.
     */
    public function testSprintDndMoveInFormModeUsesPrg(): void
    {
        $projet = $this->createProjet('Projet Sprint DndPrg '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $id = $projet->getId();
        $jeton = $this->jetonSprintBoard($id);

        // B devant A, depuis le formulaire classique (navigate).
        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$b->getId().'/deplacer', [
            'sprint_'.$b->getId().'_deplacer' => ['position' => (string) $a->getId(), '_csrf_token' => $jeton],
        ], [], ['HTTP_SEC_FETCH_MODE' => 'navigate']);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        // F5 : flash de succès, board réordonné.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'Sprint déplacé.');
        $this->assertSame(['B '.$this->runId, 'A '.$this->runId], $this->ordreSprintsBoard($crawler));
    }

    /**
     * Jeton forgé sur l'endpoint de déplacement en mode formulaire: redirection + toast rouge, rien ne change.
     */
    public function testSprintDndForgedTokenInFormModeIsRefusedWithDangerFlash(): void
    {
        $projet = $this->createProjet('Projet Sprint DndJeton '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $a = $this->createSprint($projet, 'A '.$this->runId, (new \DateTimeImmutable())->modify('+1 day'), (new \DateTimeImmutable())->modify('+3 days'));
        $b = $this->createSprint($projet, 'B '.$this->runId, (new \DateTimeImmutable())->modify('+4 days'), (new \DateTimeImmutable())->modify('+6 days'));
        $id = $projet->getId();
        $this->jetonSprintBoard($id);

        $this->client->request('POST', '/home/sprints/projet-'.$id.'/sprint/'.$b->getId().'/deplacer', [
            'sprint_'.$b->getId().'_deplacer' => ['position' => (string) $a->getId(), '_csrf_token' => 'jeton-arbitraire'],
        ], [], ['HTTP_SEC_FETCH_MODE' => 'navigate']);
        $this->assertResponseRedirects('/home/sprints/projet-'.$id);

        // F5 : toast rouge, ordre inchangé.
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$id);
        $this->assertSelectorTextContains('.flash-message', 'Requête invalide.');
        $this->assertSame(['A '.$this->runId, 'B '.$this->runId], $this->ordreSprintsBoard($crawler));
    }

    // Helpers

    /**
     * Jeton CSRF du board sprints (attribut data-csrf-token, jeton stateless
     * "submit"), rendu par la page sprints du projet.
     */
    private function jetonSprintBoard(int $projetId): string
    {
        $crawler = $this->client->request('GET', '/home/sprints/projet-'.$projetId);
        $this->assertResponseIsSuccessful();

        return (string) $crawler->filter('.sprint-board')->attr('data-csrf-token');
    }

    /**
     * Ordre des sprints du projet en base, map nom => valeur ordre.
     */
    private function ordresSprints(int $projetId): array
    {
        $sprints = $this->entityManager()->createQuery('SELECT s FROM App\Entity\Sprint s WHERE s.projet = :projet ORDER BY s.ordre ASC, s.id ASC')
            ->setParameter('projet', $projetId)
            ->getResult();

        $ordres = [];
        foreach ($sprints as $sprint) {
            $ordres[$sprint->getNom()] = $sprint->getOrdre();
        }

        return $ordres;
    }

    /**
     * Séquence des têtes de colonnes sprints (la colonne "Sans sprint"
     * n'est pas un sprint, elle est exclue).
     */
    private function ordreSprintsBoard(object $crawler): array
    {
        $noms = [];
        $crawler->filter('.sprint-col:not(.sprint-col--sans) header h2')->each(function ($n) use (&$noms): void {
            $noms[] = trim($n->text());
        });

        return $noms;
    }

    /**
     * Titres des cartes d'une colonne du board (id de sprint, ou
     * "sans-sprint" pour la colonne des orphelines).
     */
    private function tachesDeSprintBoard(object $crawler, string $idSprint): array
    {
        $noms = [];
        $crawler->filter('.sprint-col[data-sprint-id="'.$idSprint.'"] .col-card h3')->each(function ($n) use (&$noms): void {
            $noms[] = trim($n->text());
        });

        return $noms;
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
     * Nombre de sprints du projet dont le nom contient l'indice.
     */
    private function sprintCount(int $projetId, string $indice): int
    {
        $em = $this->entityManager();

        return (int) $em->createQuery('SELECT COUNT(s.id) FROM App\Entity\Sprint s WHERE s.projet = :projetId AND s.nom LIKE :nom')
            ->setParameter('projetId', $projetId)
            ->setParameter('nom', '%'.$indice.'%')
            ->getSingleScalarResult();
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }
}
