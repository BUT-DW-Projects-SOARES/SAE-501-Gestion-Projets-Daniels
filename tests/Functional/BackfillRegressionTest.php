<?php

namespace App\Tests\Functional;

use App\Entity\Utilisateur;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Regression des deux backfills G3 (roles utilisateur, ordre de sprint), rejoues sur les lignes de test.
 */
final class BackfillRegressionTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-backfill';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Backfill');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * RB_ROLES_MIXTE : ligne legacy portant ROLE_CHEF_PROJET en plus d'un
     * autre role global, le role global est retire, les autres conserves.
     */
    public function testRolesBackfillRemovesChefProjetAndKeepsOtherRoles(): void
    {
        $mixte = $this->createUser('Mixte', 'Backfill'.$this->runId, ['ROLE_CHEF_PROJET', Utilisateur::ROLE_ADMIN]);
        $id = $mixte->getId();

        $this->rejouerBackfillRoles();

        $this->assertSame([Utilisateur::ROLE_ADMIN], $this->rolesEnBase($id), 'Le role global ROLE_CHEF_PROJET est retire, les autres roles sont conserves.');
    }

    /**
     * RB_ROLES_SEULS : ligne legacy ne portant que ROLE_CHEF_PROJET, le
     * compte est repasse en ROLE_MEMBRE.
     */
    public function testRolesBackfillRestoresMembreWhenOnlyChefProjet(): void
    {
        $seul = $this->createUser('Seul', 'Backfill'.$this->runId, ['ROLE_CHEF_PROJET']);
        $id = $seul->getId();

        $this->rejouerBackfillRoles();

        $this->assertSame([Utilisateur::ROLE_MEMBRE], $this->rolesEnBase($id), 'Un compte sans aucun role global redevient ROLE_MEMBRE.');
    }

    /**
     * RB_ROLES_DOUBLONS : ligne legacy avec des roles dupliques, le role
     * global est retire et les doublons sont dedoublonnes.
     */
    public function testRolesBackfillDeduplicatesRoles(): void
    {
        $doublons = $this->createUser('Doublons', 'Backfill'.$this->runId, ['ROLE_CHEF_PROJET', Utilisateur::ROLE_ADMIN, Utilisateur::ROLE_ADMIN]);
        $id = $doublons->getId();

        $this->rejouerBackfillRoles();

        $this->assertSame([Utilisateur::ROLE_ADMIN], $this->rolesEnBase($id), 'Le role global est retire et les doublons sont dedoublonnes.');
    }

    /**
     * RB_ORDRE : sprints non tries sur 2 projets, le backfill calcule les
     * rangs 1..n par projet (indépendants), tries par date_debut puis id.
     */
    public function testSprintOrderBackfillRanksEachProjectIndependentlyByDateThenId(): void
    {
        $projetA = $this->createProjet('Projet Backfill Ordre A '.$this->runId, $this->chef);
        $projetB = $this->createProjet('Projet Backfill Ordre B '.$this->runId, $this->chef);
        $base = new \DateTimeImmutable('2026-06-01');

        // Le couple "A égal 2" / "A égal 1" partage la meme date_debut : leur
        // ordre ne tient que par l'id (celui cree en premier garde le plus petit rang).
        $this->createSprint($projetA, 'A plus tard '.$this->runId, $base->modify('+10 days'), $base->modify('+12 days'));
        $this->createSprint($projetA, 'A moyen '.$this->runId, $base->modify('+4 days'), $base->modify('+6 days'));
        $this->createSprint($projetA, 'A t0 '.$this->runId, $base->modify('+1 days'), $base->modify('+2 days'));
        $this->createSprint($projetA, 'A égal 2 '.$this->runId, $base->modify('+6 days'), $base->modify('+7 days'));
        $this->createSprint($projetA, 'A égal 1 '.$this->runId, $base->modify('+6 days'), $base->modify('+8 days'));
        $this->createSprint($projetB, 'B plus tard '.$this->runId, $base->modify('+8 days'), $base->modify('+10 days'));
        $this->createSprint($projetB, 'B t0 '.$this->runId, $base->modify('+2 days'), $base->modify('+3 days'));
        $idA = $projetA->getId();
        $idB = $projetB->getId();

        // Avant le backfill : ordre de creation, pas tri par date_debut.
        $this->assertSame([
            'A plus tard '.$this->runId => 1,
            'A moyen '.$this->runId => 2,
            'A t0 '.$this->runId => 3,
            'A égal 2 '.$this->runId => 4,
            'A égal 1 '.$this->runId => 5,
        ], $this->ordresSprintsParProjet($idA));

        $this->rejouerBackfillOrdreSprints();

        // Rang 1..n par projet : le projet B repart a 1, le couple a date
        // identique est classe par id ("A égal 2" avant "A égal 1").
        $this->assertSame([
            'A t0 '.$this->runId => 1,
            'A moyen '.$this->runId => 2,
            'A égal 2 '.$this->runId => 3,
            'A égal 1 '.$this->runId => 4,
            'A plus tard '.$this->runId => 5,
        ], $this->ordresSprintsParProjet($idA));
        $this->assertSame([
            'B t0 '.$this->runId => 1,
            'B plus tard '.$this->runId => 2,
        ], $this->ordresSprintsParProjet($idB));
    }

    // Helpers

    /**
     * Rejoue le backfill roles de Version20261020120000 (ecrit directement sur
     * la connexion, sans addSql).
     */
    private function rejouerBackfillRoles(): void
    {
        if (false === class_exists(\DoctrineMigrations\Version20261020120000::class)) {
            require self::getContainer()->get('kernel')->getProjectDir().'/migrations/Version20261020120000.php';
        }
        $connexion = self::getContainer()->get('doctrine')->getConnection();
        $migration = new \DoctrineMigrations\Version20261020120000($connexion, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
    }

    /**
     * Rejoue le backfill d'ordre de Version20261020110000, UPDATE seule (l'ALTER
     * est deja applique en base de test).
     */
    private function rejouerBackfillOrdreSprints(): void
    {
        if (false === class_exists(\DoctrineMigrations\Version20261020110000::class)) {
            require self::getContainer()->get('kernel')->getProjectDir().'/migrations/Version20261020110000.php';
        }
        $connexion = self::getContainer()->get('doctrine')->getConnection();
        $migration = new \DoctrineMigrations\Version20261020110000($connexion, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());

        $sqls = [];
        foreach ($migration->getSql() as $query) {
            $instruction = $query->getStatement();
            if (str_starts_with(ltrim($instruction), 'UPDATE')) {
                $sqls[] = $instruction;
            }
        }
        $this->assertCount(1, $sqls, 'Le backfill sprint.ordre doit porter une seule instruction UPDATE.');

        $connexion->executeStatement($sqls[0]);
    }

    /**
     * Roles stockes (JSON brut) d'un compte, lis en base sans passer par
     * l'EntityManager (cache de premiere main).
     */
    private function rolesEnBase(int $id): array
    {
        $json = self::getContainer()->get('doctrine')->getConnection()
            ->fetchOne('SELECT roles FROM utilisateur WHERE id = :id', ['id' => $id]);
        $this->assertNotFalse($json, 'Le compte est absent de la base de test.');
        $this->assertIsString($json, 'La colonne roles doit contenir une chaine JSON.');

        $roles = json_decode($json, true);
        $this->assertIsArray($roles, 'La colonne roles doit contenir un tableau JSON.');

        return $roles;
    }

    /**
     * Ordre des sprints d'un projet en base, map nom => valeur ordre.
     */
    private function ordresSprintsParProjet(int $projetId): array
    {
        $lignes = self::getContainer()->get('doctrine')->getConnection()
            ->fetchAllAssociative('SELECT nom, ordre FROM sprint WHERE id_projet = :id', ['id' => $projetId]);

        $ordres = [];
        foreach ($lignes as $ligne) {
            $ordres[$ligne['nom']] = (int) $ligne['ordre'];
        }
        $this->assertCount(count($ordres), array_unique(array_values($ordres)), 'Les ordres des sprints du projet doivent être distincts.');
        uasort($ordres, static fn (int $a, int $b): int => $a <=> $b);

        return $ordres;
    }
}
