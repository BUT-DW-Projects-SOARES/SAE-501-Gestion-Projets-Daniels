<?php

namespace App\Tests\Functional\Home\Projets;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Service\Projet\ProjetService;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * CRUD projets (/home/gestion-projets): création (chef automatique), modification, archivage,
 * suppression, 403 du non-chef, CSRF, action falsifiée, POST périmé, visibilité.
 */
final class ProjetsCrudTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-projets-crud';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Crud');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    public function testUnauthenticatedVisitIsRedirectedToLogin(): void
    {
        $this->logout();

        $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testCreateMakesTheCreatorChefOfTheProject(): void
    {
        $nom = 'Projet Crud A '.$this->runId;

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $crawler->filter('.projets-empty')->count());
        $this->assertSame('Aucun projet', $this->selectorText($crawler));

        $form = $crawler->filter('#projet-creer')->form();
        $this->client->submit($form, [
            'projet_creer[nom]' => $nom,
            'projet_creer[description]' => 'Description de test '.$this->runId,
            'projet_creer[couleur]' => '#123456',
            'projet_creer[dateDebut]' => '2026-09-01',
            'projet_creer[dateFinPrevue]' => '2026-12-01',
        ]);
        $this->assertResponseRedirects('/home/gestion-projets');

        $projet = $this->entityManager()->getRepository(Projet::class)->findOneBy(['nom' => $nom]);
        $this->assertNotNull($projet);
        // Créé par l'application (pas par un fixture) : le suivre pour le
        // nettoyage en fin de test, sinon il bloque la suppression du compte.
        $this->fixtureIds['projets'][] = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', sprintf('Le projet %s a été créé: vous en êtes le chef de projet.', $nom));
        $this->assertSame(1, $this->sectionCount($crawler, 'Actifs'));

        $ligne = $crawler->filter('#projet-ligne-'.$projet->getId());
        $this->assertSame(1, $ligne->count());
        $this->assertStringContainsString($nom, $ligne->filter('.projets-nom')->text());
        $this->assertStringContainsString('Chef Crud', $ligne->filter('.projets-createur')->text());
        $this->assertStringContainsString('01/09/2026', $ligne->filter('.projets-debut')->text());
        $this->assertStringContainsString('01/12/2026', $ligne->filter('.projets-fin')->text());
        $this->assertStringContainsString('background: #123456', $ligne->filter('.projets-couleur')->attr('style'));
        $this->assertSame(1, $ligne->filter('button.projets-modifier-btn')->count());
        $this->assertSame(1, $ligne->filter('button.projets-archive-btn')->count());
        $this->assertSame(0, $ligne->filter('.projets-archived')->count());
        // Badge du role par projet : le createur est chef (ligne membre_projet).
        $this->assertSame(1, $ligne->filter('.projets-role-chef')->count());
        $this->assertStringContainsString('Chef de projet', $ligne->filter('.projets-role-chef')->text());
        $this->assertSame(0, $ligne->filter('.projets-role-membre')->count());

        // Le sélecteur sidebar pointe vers le dashboard du projet.
        $lien = $crawler->filter('.project-dropdown a[href="/home/dashboard/projet-'.$projet->getId().'"]');
        $this->assertSame(1, $lien->count());
        $this->assertStringContainsString($nom, $lien->text());

        // DB : créateur chef via la ligne membre_projet, valeurs persistées.
        $projet = $this->refind($projet);
        $this->assertSame('Description de test '.$this->runId, $projet->getDescription());
        $this->assertSame('#123456', $projet->getCouleur());
        $this->assertSame('2026-09-01', $projet->getDateDebut()->format('Y-m-d'));
        $this->assertSame('2026-12-01', $projet->getDateFinPrevue()->format('Y-m-d'));

        $membres = $this->entityManager()
            ->createQuery('SELECT mp FROM App\Entity\MembreProjet mp WHERE mp.projet = :projetId')
            ->setParameter('projetId', $projet->getId())
            ->getResult();
        $this->assertCount(1, $membres);
        $this->assertSame(ProjetService::ROLE_CHEF_PROJET, $membres[0]->getRole());
        $this->assertNotNull($membres[0]->getDateAjout());
        $this->chef = $this->refind($this->chef);
        $this->assertSame($this->chef->getId(), $membres[0]->getUtilisateur()->getId());
    }

    /**
     * Colonnes par défaut du kanban: la création alimente "À faire", "En cours" et "Terminés" (ordre 1, 2, 3),
     * seed sans migration, les projets existants ne sont pas touchés.
     */
    public function testCreateSeedsTheDefaultKanbanColumns(): void
    {
        $nom = 'Projet Crud Colonnes '.$this->runId;

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('#projet-creer')->form();
        $this->client->submit($form, ['projet_creer[nom]' => $nom]);
        $this->assertResponseRedirects('/home/gestion-projets');

        $projet = $this->entityManager()->getRepository(Projet::class)->findOneBy(['nom' => $nom]);
        $this->assertNotNull($projet);
        // Créé par l'application (pas par un fixture) : le suivre pour le
        // nettoyage en fin de test, sinon il bloque la suppression du compte.
        $this->fixtureIds['projets'][] = $projet->getId();

        $colonnes = $this->entityManager()
            ->createQuery('SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projetId ORDER BY c.ordre ASC')
            ->setParameter('projetId', $projet->getId())
            ->getResult();

        $this->assertCount(3, $colonnes);
        $this->assertSame(['À faire', 'En cours', 'Terminés'], array_map(fn (Colonne $c): string => $c->getNom(), $colonnes));
        $this->assertSame([Colonne::TYPE_A_FAIRE, Colonne::TYPE_EN_COURS, Colonne::TYPE_FIN], array_map(fn (Colonne $c): string => $c->getType(), $colonnes));
        $this->assertSame([1, 2, 3], array_map(fn (Colonne $c): int => $c->getOrdre(), $colonnes));

        // Le kanban du projet affiche les trois colonnes d'origine, vides.
        $crawler = $this->client->request('GET', '/home/kanban/projet-'.$projet->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSame(3, $crawler->filter('.kb-column')->count());
        $this->assertSame(['À faire', 'En cours', 'Terminés'], array_map(fn ($n) => trim((string) $n->nodeValue), iterator_to_array($crawler->filter('.kb-column header h2'), false)));
        $this->assertSame(['0 tâches', '0 tâches', '0 tâches'], array_map(fn ($n) => trim((string) $n->nodeValue), iterator_to_array($crawler->filter('.kb-column .col-count'), false)));
    }

    /**
     * Ligne home : les cellules "Membres" et "Progression" reflètent les
     * lignes membre_projet et les tâches (même source que la page admin).
     */
    public function testHomeRowShowsMemberCountAndTaskProgression(): void
    {
        $projet = $this->createProjet('Projet Progression '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Mia', 'Crud'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $terminees = $this->createColonne($projet, 'Terminés', 2, null, null, Colonne::TYPE_FIN);
        $this->createTache($aFaire, 'Tache Progression 1 '.$this->runId, $this->chef);
        $this->createTache($aFaire, 'Tache Progression 2 '.$this->runId, $this->chef);
        $this->createTache($terminees, 'Tache Progression 3 '.$this->runId, $this->chef);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $ligne = $crawler->filter('#projet-ligne-'.$id);
        $this->assertSame(1, $ligne->count());

        // Cellule "Membres" : le nombre de lignes membre_projet (chef + membre).
        $this->assertSame('2', trim($ligne->filter('.projets-membres')->text()));
        // Cellule "Progression" : libellé terminées/total, barre à 1/3.
        $this->assertSame('1/3', trim($ligne->filter('.projets-progress-label')->text()));
        $this->assertStringContainsString('width: 33%', $ligne->filter('.progress-bar')->attr('style'));
    }

    /**
     * Régression: les stats (createur, membres, progression) doivent etre
     * justes sur chaque ligne, pas seulement sur la premiere de la section.
     */
    public function testStatsAreShownOnEveryRowNotOnlyTheFirst(): void
    {
        $ancien = $this->createProjet('Projet Stats Ancien '.$this->runId, $this->chef);
        $recent = $this->createProjet('Projet Stats Recent '.$this->runId, $this->chef);
        $membre = $this->createUser('Mia', 'Stats'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $recent, 'membre');
        $aFaire = $this->createColonne($recent, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $terminees = $this->createColonne($recent, 'Terminees', 2, null, null, Colonne::TYPE_FIN);
        $this->createTache($aFaire, 'Tache Stats 1 '.$this->runId, $this->chef);
        $this->createTache($terminees, 'Tache Stats 2 '.$this->runId, $this->chef);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $this->sectionCount($crawler, 'Actifs'));

        // Ligne du projet le plus recent: createur, 1 membre, 1/2.
        $ligneRecent = $crawler->filter('#projet-ligne-'.$recent->getId());
        $this->assertStringContainsString('Chef Crud', $ligneRecent->filter('.projets-createur')->text());
        $this->assertSame('1', trim($ligneRecent->filter('.projets-membres')->text()));
        $this->assertSame('1/2', trim($ligneRecent->filter('.projets-progress-label')->text()));

        // Deuxieme ligne, celle qui etait aux valeurs par defaut avant le fix.
        $ligneAncien = $crawler->filter('#projet-ligne-'.$ancien->getId());
        $this->assertStringContainsString('Chef Crud', $ligneAncien->filter('.projets-createur')->text());
        $this->assertSame('0', trim($ligneAncien->filter('.projets-membres')->text()));
        $this->assertSame('0 %', trim($ligneAncien->filter('.projets-progress')->text()));
    }

    public function testCreateWithEmptyNomIsRejectedWith422(): void
    {
        $nbAvant = $this->nbProjets();
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('#projet-creer')->form();
        $this->client->submit($form, ['projet_creer[nom]' => '']);
        $this->assertResponseStatusCodeSame(422);
        $crawler = $this->client->getCrawler();
        $this->assertStringContainsString('is-invalid', $crawler->filter('#projet-creer-nom')->attr('class'));
        $this->assertSelectorTextContains('.invalid-feedback', 'Saisissez le nom du projet.');
        $this->assertSame(0, $crawler->filter('.flash-message')->count());
        $this->assertSame($nbAvant, $this->nbProjets());
    }

    public function testCreateWithNomTooLongIsRejectedWith422(): void
    {
        $nbAvant = $this->nbProjets();
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('#projet-creer')->form();
        $this->client->submit($form, ['projet_creer[nom]' => str_repeat('a', 151)]);
        $this->assertResponseStatusCodeSame(422);
        $crawler = $this->client->getCrawler();
        $this->assertStringContainsString('is-invalid', $crawler->filter('#projet-creer-nom')->attr('class'));
        $this->assertSelectorTextContains('.invalid-feedback', 'Le nom ne peut pas dépasser 150 caractères.');
        $this->assertSame($nbAvant, $this->nbProjets());
    }

    public function testCreateWithInvalidCouleurIsRejectedWith422(): void
    {
        $nbAvant = $this->nbProjets();
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('#projet-creer')->form();
        $this->client->submit($form, [
            'projet_creer[nom]' => 'Projet Crud Couleur '.$this->runId,
            'projet_creer[couleur]' => '#GGGGGG',
        ]);
        $this->assertResponseStatusCodeSame(422);
        $crawler = $this->client->getCrawler();
        $this->assertStringContainsString('is-invalid', $crawler->filter('#projet-creer-couleur')->attr('class'));
        $this->assertSelectorTextContains('.invalid-feedback', 'La couleur doit être au format #rrggbb.');
        $this->assertSame($nbAvant, $this->nbProjets());
    }

    /**
     * Dates saisies inversées : début postérieur à la fin prévue, contrôle
     * inter-champs en 422, aucun projet persisté.
     */
    public function testCreateWithInvertedDatesIsRejectedWith422(): void
    {
        $nbAvant = $this->nbProjets();
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('#projet-creer')->form();
        $this->client->submit($form, [
            'projet_creer[nom]' => 'Projet Crud Dates '.$this->runId,
            'projet_creer[dateDebut]' => '2026-12-01',
            'projet_creer[dateFinPrevue]' => '2026-09-01',
        ]);
        $this->assertResponseStatusCodeSame(422);
        $crawler = $this->client->getCrawler();
        $this->assertSelectorTextContains('.projets-action-error', 'La date de fin prévue doit être postérieure à la date de début.');
        $this->assertSame($nbAvant, $this->nbProjets());
    }

    /**
     * Membre (rôle "membre" de la ligne membre_projet, pas chef) : le projet
     * est visible mais sans bouton, chaque POST d'action est refusé en 403.
     */
    public function testMemberNonChefGets403OnEveryAction(): void
    {
        $projet = $this->createProjet('Projet NonChef '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Crud'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $id = $projet->getId();

        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $ligne = $crawler->filter('#projet-ligne-'.$id);
        $this->assertSame(1, $ligne->count());
        $this->assertSame(0, $ligne->filter('form')->count());
        $this->assertSame(0, $ligne->filter('button.projets-modifier-btn, button.projets-archive-btn, button.projets-delete-btn')->count());
        // Badge du role par projet : le compte est membre simple du projet.
        $this->assertSame(1, $ligne->filter('.projets-role-membre')->count());
        $this->assertSame(0, $ligne->filter('.projets-role-chef')->count());

        $this->client->request('POST', '/home/gestion-projets', [
            'projet_'.$id.'_modifier' => [
                'nom' => 'Nom falsifié',
                'description' => '',
                'couleur' => '',
                'dateDebut' => '',
                'dateFinPrevue' => '',
                '_csrf_token' => 'csrf-token',
            ],
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/home/gestion-projets', ['projet_'.$id.'_archive' => ['_csrf_token' => 'csrf-token']]);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/home/gestion-projets', ['projet_'.$id.'_supprimer' => ['_csrf_token' => 'csrf-token']]);
        $this->assertResponseStatusCodeSame(403);

        $projet = $this->refind($projet);
        $this->assertSame('Projet NonChef '.$this->runId, $projet->getNom());
        $this->assertSame(false, $projet->isArchive());
    }

    public function testChefModifiesTheProjectFields(): void
    {
        $projet = $this->createProjet('Projet Modif '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('#projet-'.$id.'-modifier')->form();
        $valeurs = $form->getPhpValues();
        $valeurs['projet_'.$id.'_modifier']['nom'] = 'Projet Modifié '.$this->runId;
        $valeurs['projet_'.$id.'_modifier']['description'] = 'Nouvelle description '.$this->runId;
        $valeurs['projet_'.$id.'_modifier']['couleur'] = '#654321';
        $valeurs['projet_'.$id.'_modifier']['dateDebut'] = '2026-08-01';
        $valeurs['projet_'.$id.'_modifier']['dateFinPrevue'] = '2026-11-30';

        $this->client->submit($form, $valeurs);
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Projet Modif '.$this->runId.' a été modifié.');

        $projet = $this->refind($projet);
        $this->assertSame('Projet Modifié '.$this->runId, $projet->getNom());
        $this->assertSame('Nouvelle description '.$this->runId, $projet->getDescription());
        $this->assertSame('#654321', $projet->getCouleur());
        $this->assertSame('2026-08-01', $projet->getDateDebut()->format('Y-m-d'));
        $this->assertSame('2026-11-30', $projet->getDateFinPrevue()->format('Y-m-d'));

        // Vider les dates : les colonnes repartent à NULL, pas à la date du jour.
        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $valeurs = $crawler->filter('#projet-'.$id.'-modifier')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_modifier']['dateDebut'] = '';
        $valeurs['projet_'.$id.'_modifier']['dateFinPrevue'] = '';
        $this->client->submit($crawler->filter('#projet-'.$id.'-modifier')->form(), $valeurs);
        $this->assertResponseRedirects('/home/gestion-projets');

        $projet = $this->refind($projet);
        $this->assertSame(null, $projet->getDateDebut());
        $this->assertSame(null, $projet->getDateFinPrevue());
    }

    /**
     * Archiver : le projet sort des vues actives (liste, sélecteur, dashboard),
     * reste restaurable depuis la section Archivés.
     */
    public function testArchiveAndRestoreMoveTheProjectBetweenSections(): void
    {
        $projet = $this->createProjet('Projet Archive '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $id = $projet->getId();
        $nom = 'Projet Archive '.$this->runId;

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $this->sectionCount($crawler, 'Actifs'));
        $this->assertSame($nom, $this->selectorText($crawler));

        $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('#projet-'.$id.'-archive')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet '.$nom.' a été archivé.');
        $this->assertSame(0, $this->sectionCount($crawler, 'Actifs'));
        $this->assertSame(1, $this->sectionCount($crawler, 'Archivés'));
        $ligne = $crawler->filter('#projet-ligne-'.$id);
        $this->assertSame(1, $ligne->count());
        $this->assertSelectorTextContains('.projets-archived', 'Archivé');
        $this->assertSame(1, $ligne->filter('button.projets-unarchive-btn')->count());
        $this->assertSame('Aucun projet', $this->selectorText($crawler));

        $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseStatusCodeSame(404);
        $this->assertStringNotContainsString($nom, (string) $this->client->getResponse()->getContent());

        // /home/dashboard passe en état vide avec l'appel à créer un projet.
        $crawler = $this->client->request('GET', '/home/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.dashboard-empty', 'Aucun projet actif');
        $this->assertSame(1, $crawler->filter('.dashboard-empty a[href="/home/gestion-projets"]')->count());

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#projet-'.$id.'-archive')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet '.$nom.' a été déarchivé.');
        $this->assertSame(1, $this->sectionCount($crawler, 'Actifs'));
        $this->assertSame(0, $this->sectionCount($crawler, 'Archivés'));
        $this->assertSame(0, $crawler->filter('#projet-ligne-'.$id.' .projets-archived')->count());
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$id.' button.projets-archive-btn')->count());
        $this->assertSame($nom, $this->selectorText($crawler));

        $this->client->request('GET', '/home/dashboard/projet-'.$id);
        $this->assertResponseIsSuccessful();
    }

    public function testDeleteRemovesProjectTasksColumnsSprintsAndMemberships(): void
    {
        $projet = $this->createProjet('Projet Suppr '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $autre = $this->createUser('Autre', 'Crud'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($autre, $projet, 'membre');
        $aFaire = $this->createColonne($projet, 'A faire', 1);
        $terminees = $this->createColonne($projet, 'Terminés', 2);
        $this->createTache($aFaire, 'Tache Suppr 1 '.$this->runId, $this->chef);
        $this->createTache($aFaire, 'Tache Suppr 2 '.$this->runId, $this->chef);
        $this->createTache($terminees, 'Tache Suppr 3 '.$this->runId, $this->chef);
        $aujourdhui = new \DateTimeImmutable();
        $this->createSprint($projet, 'Sprint Suppr '.$this->runId, $aujourdhui->modify('-2 days'), $aujourdhui->modify('+3 days'));
        $id = $projet->getId();
        $nom = 'Projet Suppr '.$this->runId;

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $modale = $crawler->filter('#modal-supprimer-'.$id);
        $this->assertSame(1, $modale->count());
        // Le titre de la modale identifie la cible (accessibilite, RGAA 9.4).
        $this->assertStringContainsString('Supprimer le projet ' . $nom, $modale->filter('.modal-title')->text());
        $this->assertStringContainsString($nom, $modale->filter('.modal-body')->text());

        $this->client->submit($crawler->filter('#projet-'.$id.'-delete')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet '.$nom.' a été supprimé, ainsi que ses 3 tâches.');
        $this->assertSame(0, $crawler->filter('#projet-ligne-'.$id)->count());
        $this->assertStringNotContainsString($nom, $crawler->filter('.projets-page')->text());

        $em = $this->entityManager();
        $this->assertSame(null, $em->find(Projet::class, $id));
        $this->assertSame(0, $this->countByProjetId(Colonne::class, $id));
        $this->assertSame(0, $this->countByProjetId(Sprint::class, $id));
        $this->assertSame(0, $em->createQuery('SELECT COUNT(t.id) FROM App\Entity\Tache t JOIN t.colonne c WHERE c.projet = :projetId')
            ->setParameter('projetId', $id)
            ->getSingleScalarResult());
        $this->assertSame(0, $em->createQuery('SELECT COUNT(m.utilisateur) FROM App\Entity\MembreProjet m WHERE m.projet = :projetId')
            ->setParameter('projetId', $id)
            ->getSingleScalarResult());
    }

    /**
     * Admin global : voit tous les projets et agit sur des projets où il
     * n'est pas membre (ni chef ni membre).
     */
    public function testAdminSeesAllProjectsAndActsOnProjectsWithoutMembership(): void
    {
        $projetA = $this->createProjet('Projet Admin A '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projetA, 'chef_projet');

        $bob = $this->createUser('Bob', 'Crud'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projetB = $this->createProjet('Projet Admin B '.$this->runId, $bob);
        $this->createMembreProjet($bob, $projetB, 'chef_projet');
        $colonne = $this->createColonne($projetB, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Admin B '.$this->runId, $bob);

        $admin = $this->createUser('Admin', 'Crud'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$projetA->getId())->count());
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$projetB->getId())->count());
        // L'admin n'est membre d'aucun des deux : les formulaires sont rendus quand même.
        $this->assertSame(1, $crawler->filter('#projet-'.$projetB->getId().'-delete')->count());
        // L'admin n'a pas de badge de role projet (toutes les actions sont visibles).
        foreach ([$projetA, $projetB] as $projetBadge) {
            $ligneBadge = $crawler->filter('#projet-ligne-'.$projetBadge->getId());
            $this->assertSame(0, $ligneBadge->filter('.projets-role-chef, .projets-role-membre')->count());
        }

        // Sélecteur admin : un item par projet actif (tous, pas seulement
        // les siens), liens et noms corrects.
        $items = $crawler->filter('.project-dropdown .dropdown-item');
        $this->assertSame(2, $items->count());
        $paires = [];
        foreach ($items as $node) {
            $paires[$node->getAttribute('href')] = trim((string) $node->nodeValue);
        }
        $this->assertSame('Projet Admin A '.$this->runId, $paires['/home/dashboard/projet-'.$projetA->getId()]);
        $this->assertSame('Projet Admin B '.$this->runId, $paires['/home/dashboard/projet-'.$projetB->getId()]);

        $this->client->submit($crawler->filter('#projet-'.$projetA->getId().'-archive')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Projet Admin A '.$this->runId.' a été archivé.');
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$projetA->getId().' .projets-archived')->count());

        $this->client->submit($crawler->filter('#projet-'.$projetB->getId().'-delete')->form());
        $this->assertResponseRedirects('/home/gestion-projets');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-message', 'Le projet Projet Admin B '.$this->runId.' a été supprimé, ainsi que sa tâche.');
        $this->assertSame(null, $this->entityManager()->find(Projet::class, $projetB->getId()));
        $this->assertSame(null, $this->entityManager()->find(Tache::class, $tache->getId()));
    }

    /**
     * CSRF "same-origin" : valeur du token factice, la protection est l'origine.
     * Le client renvoie toujours un Referer valide, d'où une requête cross-site.
     */
    public function testForgedCrossSitePostChangesNothingAndShowsAFormError(): void
    {
        $projet = $this->createProjet('Projet Forge A '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Forge A '.$this->runId, $this->chef);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $valeurs = $crawler->filter('#projet-'.$id.'-delete')->form()->getPhpValues();

        $this->client->request('POST', '/home/gestion-projets', $valeurs, [], ['HTTP_REFERER' => 'https://site-malveillante.example/attaque']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertGreaterThanOrEqual(1, $this->client->getCrawler()->filter('#projet-ligne-'.$id.' .projets-action-error')->count());

        $projet = $this->refind($projet);
        $this->assertSame(false, $projet->isArchive());
        $this->assertNotNull($this->entityManager()->find(Tache::class, $tache->getId()));
    }

    /**
     * L'action est déduite de l'identité du formulaire soumis, jamais du
     * champ "action" : un POST falsifié ne déclenche que l'archivage.
     */
    public function testForgedActionFieldOnlyTriggersTheSubmittedForm(): void
    {
        $projet = $this->createProjet('Projet Forge B '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $tache = $this->createTache($colonne, 'Tache Forge B '.$this->runId, $this->chef);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $valeurs = $crawler->filter('#projet-'.$id.'-archive')->form()->getPhpValues();
        $valeurs['projet_'.$id.'_archive']['action'] = 'supprimer';

        $this->client->request('POST', '/home/gestion-projets', $valeurs);
        $this->assertResponseRedirects('/home/gestion-projets');

        $projet = $this->refind($projet);
        $this->assertSame(true, $projet->isArchive());
        $this->assertNotNull($this->entityManager()->find(Tache::class, $tache->getId()));
    }

    /**
     * POST périmé : projet supprimé entre le rendu et la soumission, aucun
     * formulaire ne correspond au POST, il est ignoré (pas d'action, pas de flash).
     */
    public function testStalePostOnDeletedProjectIsIgnored(): void
    {
        $projet = $this->createProjet('Projet Stale '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $colonne = $this->createColonne($projet, 'A faire', 1);
        $this->createTache($colonne, 'Tache Stale '.$this->runId, $this->chef);
        $id = $projet->getId();

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $valeurs = $crawler->filter('#projet-'.$id.'-archive')->form()->getPhpValues();

        // Suppression DQL dans l'ordre FK du schéma : tâches, colonnes, projet.
        $em = $this->entityManager();
        $em->createQuery('DELETE FROM App\Entity\Tache t WHERE t.colonne IN (SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projetId)')
            ->setParameter('projetId', $id)
            ->execute();
        $em->createQuery('DELETE FROM App\Entity\Colonne c WHERE c.projet = :projetId')
            ->setParameter('projetId', $id)
            ->execute();
        $em->createQuery('DELETE FROM App\Entity\Projet p WHERE p.id = :projetId')
            ->setParameter('projetId', $id)
            ->execute();
        $em->clear();

        $this->client->request('POST', '/home/gestion-projets', $valeurs);
        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $crawler = $this->client->getCrawler();
        $this->assertSame(0, $crawler->filter('.flash-message')->count());
        $this->assertSame(0, $crawler->filter('#projet-ligne-'.$id)->count());
        $this->assertSame(null, $this->entityManager()->find(Projet::class, $id));
    }

    /**
     * Visibilité : un compte ne voit que ses projets (créateur ou membre),
     * archivés inclus; les projets d'autrui sont invisibles.
     */
    public function testEachAccountSeesOnlyItsOwnProjects(): void
    {
        $this->chef = $this->refind($this->chef);
        $p1 = $this->createProjet('Projet Visib 1 '.$this->runId, $this->chef);
        $p2 = $this->createProjet('Projet Visib 2 '.$this->runId, $this->chef);
        $p3 = $this->createProjet('Projet Visib 3 '.$this->runId, $this->chef, true);
        $this->createMembreProjet($this->chef, $p1, 'chef_projet');
        $this->createMembreProjet($this->chef, $p2, 'chef_projet');
        $this->createMembreProjet($this->chef, $p3, 'chef_projet');

        $bob = $this->createUser('Bob', 'Crud'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $p4 = $this->createProjet('Projet Visib 4 '.$this->runId, $bob);
        $this->createMembreProjet($bob, $p4, 'chef_projet');

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $this->sectionCount($crawler, 'Actifs'));
        $this->assertSame(1, $this->sectionCount($crawler, 'Archivés'));
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$p1->getId())->count());
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$p2->getId())->count());
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$p3->getId().' .projets-archived')->count());
        $this->assertSame(0, $crawler->filter('#projet-ligne-'.$p4->getId())->count());
        $this->assertStringNotContainsString('Projet Visib 4', $crawler->filter('.projets-page')->text());

        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);

        $crawler = $this->client->request('GET', '/home/gestion-projets');
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $this->sectionCount($crawler, 'Actifs'));
        $this->assertSame(0, $this->sectionCount($crawler, 'Archivés'));
        $this->assertSame(1, $crawler->filter('#projet-ligne-'.$p4->getId())->count());
        $this->assertStringNotContainsString('Projet Visib 1', $crawler->filter('.projets-page')->text());
    }

    // Helpers

    /**
     * Nom affiché dans le sélecteur de projet de la sidebar.
     */
    private function selectorText(Crawler $crawler): string
    {
        return trim($crawler->filter('.project-switcher span')->text());
    }

    /**
     * Nombre de projets de la section "Actifs" ou "Archivés" de
     * /home/gestion-projets.
     */
    private function sectionCount(Crawler $crawler, string $nom): int
    {
        foreach ($crawler->filter('h2') as $n) {
            $texte = trim((string) $n->nodeValue);
            if (str_starts_with($texte, $nom.' (') && str_ends_with($texte, ')')) {
                // mb_substr: les noms de section sont accentués ("Archivés"),
                // substr() coupe en octets et tronquerait le compteur.
                return (int) mb_substr($texte, mb_strlen($nom.' ('), -1);
            }
        }

        $this->fail(sprintf('La section %s est absente de la page.', $nom));
    }

    /**
     * @param class-string $entite
     */
    private function countByProjetId(string $entite, int $projetId): int
    {
        return (int) $this->entityManager()
            ->createQuery(sprintf('SELECT COUNT(e.id) FROM %1$s e WHERE e.projet = :projetId', $entite))
            ->setParameter('projetId', $projetId)
            ->getSingleScalarResult();
    }

    /**
     * Nombre de lignes projet, pour comparer avant/après un refus : la
     * base app_test persiste entre les exécutions.
     */
    private function nbProjets(): int
    {
        return (int) $this->entityManager()->createQuery('SELECT COUNT(p.id) FROM App\Entity\Projet p')->getSingleScalarResult();
    }
}
