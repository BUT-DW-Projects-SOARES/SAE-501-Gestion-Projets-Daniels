<?php

namespace App\Tests\Functional;

use App\Entity\Colonne;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Fixtures partagées des suites /projets et dashboard : compte "chef"
 * connecté, login/logout, builders d'entités et nettoyage en ordre FK.
 */
trait ProjetTestFixturesTrait
{
    private KernelBrowser $client;

    private string $runId;

    private Utilisateur $chef;

    /**
     * @var array<string, list<int>>
     */
    private array $fixtureIds = [
        'taches' => [],
        'colonnes' => [],
        'sprints' => [],
        'projets' => [],
        'utilisateurs' => [],
    ];

    /**
     * Client de test (sans reboot du kernel), runId et compte "chef"
     * connecté. Le préfixe de nom distingue les fixtures de la suite.
     */
    private function setUpProjetFixtures(string $prefixeNom): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        // Sans ça, le kernel relancé à la 2e demande reconstruirait l'EntityManager : les fixtures seraient inatteignables.
        $this->client->disableReboot();
        $this->runId = bin2hex(random_bytes(4));

        $this->chef = $this->createUser('Chef', $prefixeNom.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->login($this->chef->getEmail(), self::PASSWORD);
        $this->chef = $this->refind($this->chef);
    }

    private function tearDownProjetFixtures(): void
    {
        // Ordre FK par projet: tâches d'abord (y compris celles créées par l'app, hors fixtureIds;
        // tâche.id_colonne est RESTRICT), puis sprints, colonnes, membres, projet, utilisateurs.
        $em = $this->entityManager();

        foreach ($this->fixtureIds['projets'] as $id) {
            $idsColonnes = $em->createQuery('SELECT c.id FROM App\Entity\Colonne c WHERE c.projet = :id')
                ->setParameter('id', $id)
                ->getSingleColumnResult();
            if ([] !== $idsColonnes) {
                $em->createQuery('DELETE FROM App\Entity\Tache t WHERE t.colonne IN (:ids)')
                    ->setParameter('ids', $idsColonnes)
                    ->execute();
            }
            $em->createQuery('DELETE FROM App\Entity\Sprint s WHERE s.projet = :id')
                ->setParameter('id', $id)
                ->execute();
            $em->createQuery('DELETE FROM App\Entity\Colonne c WHERE c.projet = :id')
                ->setParameter('id', $id)
                ->execute();
            $em->createQuery('DELETE FROM App\Entity\MembreProjet mp WHERE mp.projet = :id')
                ->setParameter('id', $id)
                ->execute();
            $em->createQuery('DELETE FROM App\Entity\Projet p WHERE p.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }
        foreach ($this->fixtureIds['utilisateurs'] as $id) {
            $em->createQuery('DELETE FROM App\Entity\Utilisateur u WHERE u.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }

        $em->clear();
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
        $this->assertStringContainsString('home', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function logout(): void
    {
        // /home/gestion-projets ne redirige pas, quel que soit l'état des projets.
        $crawler = $this->client->request('GET', '/home/gestion-projets');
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

    private function createProjet(string $nom, Utilisateur $createur, bool $archive = false): Projet
    {
        $em = $this->entityManager();

        $projet = new Projet();
        $projet->setNom($nom);
        $projet->setCreateur($createur);
        $projet->setArchive($archive);
        $projet->setDateCreation(new \DateTimeImmutable());
        $em->persist($projet);
        $em->flush();
        $this->fixtureIds['projets'][] = $projet->getId();

        return $projet;
    }

    private function createMembreProjet(Utilisateur $utilisateur, Projet $projet, string $role = 'membre'): MembreProjet
    {
        $em = $this->entityManager();

        $membre = new MembreProjet();
        $membre->setUtilisateur($utilisateur);
        $membre->setProjet($projet);
        $membre->setRole($role);
        $membre->setDateAjout(new \DateTimeImmutable());
        $em->persist($membre);
        $em->flush();

        return $membre;
    }

    private function createColonne(Projet $projet, string $nom, int $ordre, ?string $couleur = null, ?string $icone = null, ?string $type = null): Colonne
    {
        $em = $this->entityManager();

        $colonne = new Colonne();
        $colonne->setProjet($projet);
        $colonne->setNom($nom);
        $colonne->setOrdre($ordre);
        $colonne->setCouleur($couleur);
        $colonne->setIcone($icone);
        if (null !== $type) {
            $colonne->setType($type);
        }
        $em->persist($colonne);
        $em->flush();
        $this->fixtureIds['colonnes'][] = $colonne->getId();

        return $colonne;
    }

    private function createSprint(Projet $projet, string $nom, \DateTimeInterface $dateDebut, \DateTimeInterface $dateFin): Sprint
    {
        $em = $this->entityManager();

        // Ordre en fin de projet, comme la création par l'app.
        $max = $em->createQuery('SELECT MAX(s.ordre) FROM App\Entity\Sprint s WHERE s.projet = :projet')
            ->setParameter('projet', $projet)
            ->getSingleScalarResult();

        $sprint = new Sprint();
        $sprint->setNom($nom);
        $sprint->setProjet($projet);
        $sprint->setDateDebut($dateDebut);
        $sprint->setDateFin($dateFin);
        $sprint->setOrdre((int) ($max ?? 0) + 1);
        $em->persist($sprint);
        $em->flush();
        $this->fixtureIds['sprints'][] = $sprint->getId();

        return $sprint;
    }

    private function createTache(
        Colonne $colonne,
        string $titre,
        Utilisateur $createur,
        ?Utilisateur $responsable = null,
        ?int $ordre = null,
        ?string $priorite = null,
        ?\DateTimeInterface $dateEcheance = null,
        ?Sprint $sprint = null,
    ): Tache {
        $em = $this->entityManager();

        $tache = new Tache();
        $tache->setColonne($colonne);
        $tache->setTitre($titre);
        $tache->setCreateur($createur);
        $tache->setResponsable($responsable);
        $tache->setDateCreation(new \DateTimeImmutable());
        if (null !== $ordre) {
            $tache->setOrdre($ordre);
        }
        if (null !== $priorite) {
            $tache->setPriorite($priorite);
        }
        if (null !== $dateEcheance) {
            $tache->setDateEcheance($dateEcheance);
        }
        if (null !== $sprint) {
            $tache->setSprint($sprint);
        }
        $em->persist($tache);
        $em->flush();
        $this->fixtureIds['taches'][] = $tache->getId();

        return $tache;
    }
}
