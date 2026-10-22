<?php

namespace App\Command;

use App\Entity\Colonne;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Projet de démonstration varié (dashboard, kanban, sprints, exports), sur les
 * comptes de démo existants; --reset supprime et recrée le projet.
 */
#[AsCommand(
    name: 'app:seed-demo',
    description: 'Crée le projet de démonstration (colonnes, sprints, tâches) avec les comptes de démo',
)]
final class SeedDemoCommand extends Command
{
    private const EMAIL_DANIELS = 'daniels.soares@sae501.fr';

    private const EMAIL_FLORIAN = 'florian.seitz@sae501.fr';

    private const EMAIL_ADMIN = 'admin@sae501.fr';

    private const NOM_PROJET = 'Refonte du site e-commerce LUMEN';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UtilisateurRepository $utilisateurRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('reset', null, InputOption::VALUE_NONE, "Supprime d'abord le projet de démonstration existant");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $daniels = $this->utilisateurRepository->findOneByEmail(self::EMAIL_DANIELS);
        $florian = $this->utilisateurRepository->findOneByEmail(self::EMAIL_FLORIAN);
        $admin = $this->utilisateurRepository->findOneByEmail(self::EMAIL_ADMIN);

        if (null === $daniels || null === $florian || null === $admin) {
            $io->error('Compte de démonstration manquant, lancez d\'abord app:seed-users.');

            return Command::FAILURE;
        }

        $em = $this->entityManager;

        if (true === $input->getOption('reset')) {
            $this->supprimer($em, self::NOM_PROJET);
            $io->comment('Ancien projet de démonstration supprimé.');
        }

        $nombre = (int) $em->createQuery('SELECT COUNT(p.id) FROM App\Entity\Projet p WHERE p.nom = :nom')
            ->setParameter('nom', self::NOM_PROJET)
            ->getSingleScalarResult();

        if (0 < $nombre) {
            $io->warning('Le projet de démonstration est déjà présent: rien n\'a été créé (--reset pour repartir).');

            return Command::SUCCESS;
        }

        $auj = new \DateTimeImmutable();

        $projet = new Projet();
        $projet->setNom(self::NOM_PROJET);
        $projet->setDescription("Refonte du site e-commerce LUMEN : catalogue, caisse et espace client, puis application mobile.");
        $projet->setCouleur('#5C7CFA');
        $projet->setDateCreation($auj->modify('-21 days')->setTime(9, 30));
        $projet->setDateDebut($auj->modify('-21 days'));
        $projet->setDateFinPrevue($auj->modify('14 days'));
        $projet->setCreateur($daniels);
        $em->persist($projet);
        $em->flush();

        // L'admin voit le projet via ROLE_ADMIN, pas besoin d'être membre.
        foreach ([[$daniels, 'chef_projet'], [$florian, 'membre']] as [$utilisateur, $role]) {
            $membre = new MembreProjet();
            $membre->setUtilisateur($utilisateur);
            $membre->setProjet($projet);
            $membre->setRole($role);
            $membre->setDateAjout($auj->modify('-21 days')->setTime(9, 45));
            $em->persist($membre);
        }
        $em->flush();

        $colonnes = [];
        foreach ([
            ["À faire", Colonne::TYPE_A_FAIRE, '#4DABF7', 'bi-arrow-right'],
            ['En cours', Colonne::TYPE_EN_COURS, '#FFA94A', 'bi-clock'],
            ['En test', Colonne::TYPE_LIBRE, '#9775FA', 'bi-cpu'],
            ["Terminés", Colonne::TYPE_FIN, '#51CF66', 'bi-check-lg'],
        ] as [$nom, $type, $couleur, $icone]) {
            $colonne = new Colonne();
            $colonne->setNom($nom);
            $colonne->setType($type);
            $colonne->setCouleur($couleur);
            $colonne->setIcone($icone);
            $colonne->setOrdre(count($colonnes) + 1);
            $colonne->setProjet($projet);
            $em->persist($colonne);
            $colonnes[] = $colonne;
        }
        $em->flush();
        [$aFaire, $enCours, $enTest, $terminees] = $colonnes;

        $sprint1 = new Sprint();
        $sprint1->setNom('Sprint 1 : Caisse et paiement');
        $sprint1->setObjectif('Livrer la commande en ligne et le paiement en sandbox.');
        $sprint1->setDateDebut($auj->modify('-14 days'));
        $sprint1->setDateFin($auj->modify('-7 days'));
        $sprint1->setProjet($projet);
        $sprint1->setOrdre(1);
        $em->persist($sprint1);

        $sprint2 = new Sprint();
        $sprint2->setNom('Sprint 2 : Espace client');
        $sprint2->setObjectif('Suivi de commande et fiabilisation de la caisse.');
        $sprint2->setDateDebut($auj->modify('-8 days'));
        $sprint2->setDateFin($auj->modify('4 days'));
        $sprint2->setProjet($projet);
        $sprint2->setOrdre(2);
        $em->persist($sprint2);

        $sprint3 = new Sprint();
        $sprint3->setNom('Sprint 3 : Application mobile');
        $sprint3->setObjectif("Écrans panier et confirmation pour l'application mobile.");
        $sprint3->setDateDebut($auj->modify('7 days'));
        $sprint3->setDateFin($auj->modify('14 days'));
        $sprint3->setProjet($projet);
        $sprint3->setOrdre(3);
        $em->persist($sprint3);
        $em->flush();

        /**
         * [colonne, titre, description, priorite, création (jours avant auj),
         * échéance (jours, null: sans), terminaison (jours, null: non finie),
         * responsable, créateur, sprint].
         *
         * @var list<array{Colonne, string, string, string, int, int|null, int|null, Utilisateur, Utilisateur, Sprint|null}>
         */
        $taches = [
            [$terminees, 'Cadrage : maquettes de la boutique', 'Pages vitrine, catalogue et panier, validées avec le client LUMEN.', 'basse', -21, null, -18, $florian, $daniels, null],
            [$terminees, "Intégration de la page d'accueil", 'Maquette en HTML/CSS, bannière et vitrine produits.', 'moyenne', -21, -17, -15, $daniels, $daniels, null],
            [$terminees, 'Catalogue : listage et fiches produits', 'Liste paginée, filtres par catégorie et fiche produit complète.', 'moyenne', -21, -10, -12, $florian, $daniels, null],
            [$terminees, 'Caisse : panier et commande', 'Panier persistant, récapitulatif et création de commande.', 'urgente', -20, -8, -9, $daniels, $daniels, $sprint1],
            [$terminees, 'Paiement Stripe en sandbox', 'Paiement par carte et webhooks de confirmation.', 'urgente', -20, -6, -7, $florian, $daniels, $sprint1],
            [$terminees, "Synchronisation stock avec l'ERP", "Export quotidien des niveaux de stock vers l'ERP du client.", 'moyenne', -19, -4, -6, $florian, $daniels, $sprint1],
            [$terminees, 'Espace client : suivi de commande', "Statut de commande et suivi colis dans l'espace client.", 'moyenne', -19, -2, -3, $daniels, $daniels, $sprint2],
            [$terminees, 'Tests de recette sur iOS', 'Recette de la commande de bout en bout sur iPhone 12 et 15.', 'basse', -18, null, -1, $florian, $florian, $sprint2],
            [$enCours, 'Espace client : historique des commandes', 'Liste des commandes passées avec détail et facture.', 'moyenne', -18, 2, null, $daniels, $daniels, $sprint2],
            [$enCours, 'Optimisation des images produits', 'Redimensionnement et chargement différé des images du catalogue.', 'basse', -17, -1, null, $florian, $daniels, null],
            [$enCours, 'Correction : panier vide en caisse', 'Le panier vide provoque une erreur sur la page de paiement.', 'urgente', -16, -2, null, $daniels, $daniels, $sprint2],
            [$enTest, "Scénarios d'acceptance de la commande", "Scénarios de test de la commande au paiement, avec comptes sandbox.", 'moyenne', -14, 3, null, $florian, $florian, $sprint2],
            [$enTest, 'Revue de code du module panier', 'Revue croisée du module panier avant mise en production.', 'basse', -12, null, null, $daniels, $daniels, null],
            [$aFaire, 'Application mobile : écrans panier', "Écrans panier et confirmation adaptés à l'application mobile.", 'moyenne', -10, 12, null, $florian, $daniels, $sprint3],
            [$aFaire, "E-mail de confirmation de commande", "Modèle et envoi de l'e-mail de confirmation après paiement.", 'moyenne', -9, 7, null, $daniels, $daniels, $sprint3],
            [$aFaire, 'Accessibilité AA des fiches produits', "Audit et corrections d'accessibilité (contrastes, attributs ARIA) des fiches.", 'urgente', -8, -3, null, $florian, $daniels, null],
            // Responsable = membre du projet (l'admin n'est pas membre, le
            // selecteur de tache ne le propose pas).
            [$aFaire, "Documentation : guide d'installation", "Guide d'installation et de configuration pour l'équipe d'exploitation.", 'basse', -7, null, null, $daniels, $daniels, null],
        ];

        foreach ($taches as $i => [$colonne, $titre, $description, $priorite, $creationJ, $echeanceJ, $terminaisonJ, $responsable, $createur, $sprint]) {
            $tache = new Tache();
            $tache->setTitre($titre);
            $tache->setDescription($description);
            $tache->setPriorite($priorite);
            $tache->setOrdre($i + 1);
            $tache->setColonne($colonne);
            $tache->setResponsable($responsable);
            $tache->setCreateur($createur);
            $tache->setSprint($sprint);
            $tache->setDateCreation($auj->modify($creationJ.' days')->setTime(9, 0));
            if (null !== $echeanceJ) {
                $tache->setDateEcheance($auj->modify($echeanceJ.' days')->setTime(18, 0));
            }
            if (null !== $terminaisonJ) {
                $tache->setDateTerminaison($auj->modify($terminaisonJ.' days')->setTime(16, 30));
            }
            $em->persist($tache);
        }
        $em->flush();

        $io->success('Projet de démonstration créé.');
        $io->table(
            ['Champ', 'Valeur'],
            [
                ['Projet', self::NOM_PROJET],
                ["Membres", "Daniels SOARES (chef), Florian SEITZ (membre); l'admin le voit en ROLE_ADMIN"],
                ['Colonnes', 'À faire, En cours, En test, Terminés'],
                ['Tâches', '17 : 8 terminées, 9 ouvertes dont 3 en retard'],
                ['Sprints', 'Caisse et paiement (terminé), Espace client (en cours), Application mobile (planifié)'],
            ],
        );
        $io->comment("Connectez-vous avec le mot de passe de démo (README) et ouvrez /home/dashboard.");

        return Command::SUCCESS;
    }

    /**
     * Suppression en ordre FK (tâches, sprints, colonnes, membres, projet),
     * comme le nettoyage des fixtures de test.
     */
    private function supprimer(EntityManagerInterface $em, string $nom): void
    {
        $ids = $em->createQuery('SELECT p.id FROM App\Entity\Projet p WHERE p.nom = :nom')
            ->setParameter('nom', $nom)
            ->getSingleColumnResult();

        foreach ($ids as $id) {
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
            $em->createQuery('DELETE FROM App\Entity\MembreProjet m WHERE m.projet = :id')
                ->setParameter('id', $id)
                ->execute();
            $em->createQuery('DELETE FROM App\Entity\Projet p WHERE p.id = :id')
                ->setParameter('id', $id)
                ->execute();
        }
    }
}
