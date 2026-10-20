<?php

namespace App\Controller;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Service\ProjetService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tableau de bord dynamique : /home/dashboard redirige vers le premier
 * projet actif (état vide s'il n'y en a aucun),
 * /home/dashboard/projet-{id} les données réelles du projet choisi
 * (burndown et exports en dur, S3).
 */
final class HomeController extends AbstractController
{
    /**
     * Dashboard : redirection vers le premier projet actif du compte (admin :
     * id minimal), état vide sans projet-id dans l'URL si aucun projet.
     */
    #[Route('/home/dashboard', name: 'app_dashboard')]
    public function dashboard(
        ProjetRepository $projetRepository,
    ): Response {
        $user = $this->requireUtilisateur();

        $projet = $this->premierProjetActif($projetRepository, $user);

        if (null === $projet) {
            return $this->render('home/index.html.twig', [
                'projet' => null,
            ]);
        }

        // L'URL doit refléter le projet affiché.
        return $this->redirectToRoute('app_dashboard_projet', ['id' => $projet->getId()]);
    }

    /**
     * Tableau de bord du projet choisi : membres (tout rôle) et admin
     * seulement, projet archivé ou inconnu en 404, projet d'autrui en 403.
     */
    #[Route('/home/dashboard/projet-{id}', name: 'app_dashboard_projet', requirements: ['id' => '\d+'])]
    public function dashboardProjet(
        Projet $projet,
        ProjetService $projetService,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        return $this->rendu($projet, $colonneRepository, $tacheRepository, $membreProjetRepository, $sprintRepository);
    }

    private function rendu(
        Projet $projet,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
        SprintRepository $sprintRepository,
    ): Response {
        $typeTerminees = Colonne::TYPE_FIN;
        $taches = $tacheRepository->findProjet($projet->getId());

        // Regroupement des tâches par colonne (une requête, pas une par colonne).
        $tachesParColonne = [];
        foreach ($taches as $tache) {
            $tachesParColonne[$tache->getColonne()->getId()][] = $tache;
        }

        // Tâches par membre, pour la répartition de la charge.
        $tachesParMembre = [];
        foreach ($taches as $tache) {
            if (null !== ($responsable = $tache->getResponsable()) && null !== $responsable->getId()) {
                $tachesParMembre[$responsable->getId()][] = $tache;
            }
        }

        // Retards en heures, aucun plancher journalier (5h d'écart affiche 5h,
        // pas 0 j) : le tableau plafonne à 10, le total porte sur l'intégralité.
        $retardsTous = $tacheRepository->findEnRetardProjet($projet->getId(), $typeTerminees);
        $retards = [];
        $totalRetardHeures = 0;
        $maintenant = new \DateTimeImmutable();
        foreach ($retardsTous as $ligne) {
            // dateEcheance arrive en string (requête scalaire), pas en DateTime.
            $echeance = new \DateTimeImmutable((string) $ligne['dateEcheance']);
            $heures = max(0, (int) round(($maintenant->getTimestamp() - $echeance->getTimestamp()) / 3600));
            $totalRetardHeures += $heures;

            if (count($retards) < 10) {
                $retards[] = [
                    'titre' => $ligne['titre'],
                    'responsable' => null !== $ligne['responsablePrenom']
                        ? $ligne['responsablePrenom'].' '.$ligne['responsableNom']
                        : null,
                    'heures' => $heures,
                ];
            }
        }

        // Statuts par colonne (mêmes libellés que le kanban); une tâche hors
        // des trois colonnes connues ne compte que dans le total.
        $total = count($taches);
        $compteursTaches = [
            'total' => $total,
            'aFaire' => $tacheRepository->countParColonneProjet($projet->getId(), Colonne::TYPE_A_FAIRE),
            'enCours' => $tacheRepository->countParColonneProjet($projet->getId(), Colonne::TYPE_EN_COURS),
            'terminees' => $tacheRepository->countParColonneProjet($projet->getId(), $typeTerminees),
            'enRetard' => $tacheRepository->countEnRetardProjet($projet->getId(), $typeTerminees),
        ];

        // Board des sprints, lecture seule : entités (dates, objectif, nom) et
        // tâches regroupées par sprint, le compteur est fait dans le template.
        $tachesParSprint = [];
        foreach ($taches as $tache) {
            if (null !== ($sprintTache = $tache->getSprint()) && null !== $sprintTache->getId()) {
                $tachesParSprint[$sprintTache->getId()][] = $tache;
            }
        }
        // Meme tri que la page sprints: le drag-and-drop insere toujours en
        // fin de sprint, l ordre du sprint est tache.ordre puis tache.id.
        $comparateurOrdre = static fn (Tache $a, Tache $b): int => [$a->getOrdre(), $a->getId()] <=> [$b->getOrdre(), $b->getId()];
        foreach ($tachesParSprint as &$tachesSprint) {
            usort($tachesSprint, $comparateurOrdre);
        }
        unset($tachesSprint);

        $lignesSprints = $sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS);

        $sprints = [];
        foreach ($lignesSprints as $ligne) {
            $sprints[] = $ligne['sprint'];
        }

        // Deuxième rangée de Statistiques : sprints du projet, mêmes
        // définitions que la page sprints (fin passée + tâche hors colonne
        // "Terminés" = en retard, exclusif de Terminé).
        $aujourdhui = $maintenant->format('Y-m-d');
        $compteursSprints = ['total' => count($lignesSprints), 'aFaire' => 0, 'enCours' => 0, 'termines' => 0, 'enRetard' => 0];
        foreach ($lignesSprints as $ligne) {
            $sprint = $ligne['sprint'];

            if ($aujourdhui > $sprint->getDateFin()->format('Y-m-d')) {
                if (0 < $ligne['enCours'] + $ligne['aFaire']) {
                    $compteursSprints['enRetard']++;
                } else {
                    $compteursSprints['termines']++;
                }
            } elseif ($aujourdhui < $sprint->getDateDebut()->format('Y-m-d')) {
                $compteursSprints['aFaire']++;
            } else {
                $compteursSprints['enCours']++;
            }
        }

        return $this->render('home/index.html.twig', [
            'projet' => $projet,
            'colonnes' => $colonneRepository->findProjet($projet->getId()),
            'tachesParColonne' => $tachesParColonne,
            'membres' => $membreProjetRepository->findProjet($projet->getId()),
            'tachesParMembre' => $tachesParMembre,
            'retards' => $retards,
            'totalRetards' => count($retardsTous),
            'totalRetardHeures' => $totalRetardHeures,
            'compteurs' => $compteursTaches,
            'sprints' => $sprints,
            'tachesParSprint' => $tachesParSprint,
            'compteursSprints' => $compteursSprints,
            'burndown' => $this->burndown(),
        ]);
    }

    /**
     * Premier projet actif du compte (admin : id minimal) : cible commune du
     * dashboard, de la page sprints et du kanban sans projet-id.
     */
    private function premierProjetActif(ProjetRepository $projetRepository, Utilisateur $user): ?Projet
    {
        if (in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true)) {
            return $projetRepository->createQueryBuilder('p')
                ->andWhere('p.archive = :archive')
                ->setParameter('archive', false)
                ->orderBy('p.id', \SortDirection::Ascending)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
        }

        return $projetRepository->findPremierActifUtilisateur($user->getId());
    }

    private function requireUtilisateur(): Utilisateur
    {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * Burndown en données en dur (vitrine, passage en réel à venir) : tâches
     * restantes par jour converties en coordonnées du viewBox SVG.
     */
    private function burndown(): array
    {
        $width = 560;
        $height = 320;
        // Marges laterales symetriques : le graphique est centre dans le viewBox.
        $left = 40;
        $right = 40;
        $top = 12;
        $bottom = 30;
        $plotW = $width - $left - $right;
        $plotH = $height - $top - $bottom;
        $yMax = 8;

        $toPoints = static function (array $values) use ($left, $top, $plotW, $plotH, $yMax): array {
            $last = count($values) - 1;
            $points = [];
            foreach ($values as $i => $value) {
                $points[] = [
                    round($left + ($last > 0 ? $i * $plotW / $last : 0), 1),
                    round($top + ($yMax - $value) * $plotH / $yMax, 1),
                ];
            }

            return $points;
        };

        $series = [];
        foreach ([
            ['key' => 'ideal', 'label' => 'Charge idéale', 'color' => '#F2C94C', 'values' => [7, 6, 5, 4, 3, 2, 0]],
            ['key' => 'actual', 'label' => 'Charge réelle', 'color' => '#E63946', 'values' => [7, 7, 7, 5, 2, 1, 0]],
        ] as $line) {
            $points = $toPoints($line['values']);
            $series[] = [
                'key' => $line['key'],
                'label' => $line['label'],
                'color' => $line['color'],
                'points' => $points,
                'line' => implode(' ', array_map(static fn (array $p): string => $p[0] . ',' . $p[1], $points)),
            ];
        }

        $grid = [];
        for ($value = 0; $value <= $yMax; $value += 2) {
            $grid[] = [
                'label' => $value,
                'y' => round($top + ($yMax - $value) * $plotH / $yMax, 1),
            ];
        }

        $days = [];
        $last = 6;
        for ($i = 0; $i <= $last; $i++) {
            $days[] = [
                'label' => 'Day ' . ($i + 1),
                'x' => round($left + $i * $plotW / $last, 1),
            ];
        }

        return [
            'grid' => $grid,
            'days' => $days,
            'series' => $series,
            'dayLabelY' => $height - 10,
        ];
    }
}
