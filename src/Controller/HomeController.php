<?php

namespace App\Controller;

use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\TacheRepository;
use App\Service\AdminDashboardService;
use App\Service\ProjetService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tableau de bord dynamique : /home redirige vers le premier projet actif
 * du compte, /home/{id} affiche les données réelles du projet choisi
 * (colonnes, tâches, membres, retards, compteurs) dans l'ancien design,
 * burndown et exports en données en dur jusqu'au passage en réel.
 */
final class HomeController extends AbstractController
{
    /**
     * Redirection de la racine vers /home : l'URL livrée ne doit pas tomber
     * sur un 404.
     */
    #[Route('/', name: 'app_root')]
    public function root(): Response
    {
        return $this->redirectToRoute('app_home');
    }

    /**
     * Premier projet actif du compte (id croissant) : redirection; à défaut,
     * état vide avec un appel à créer un projet.
     */
    #[Route('/home', name: 'app_home')]
    public function index(ProjetRepository $projetRepository): Response
    {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        if (in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true)) {
            $actif = $projetRepository->createQueryBuilder('p')
                ->andWhere('p.archive = :archive')
                ->setParameter('archive', false)
                ->orderBy('p.id', 'ASC')
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
        } else {
            $actif = $projetRepository->findPremierActifUtilisateur($user->getId());
        }

        if (null !== $actif) {
            return $this->redirectToRoute('app_home_project', ['id' => $actif->getId()]);
        }

        return $this->render('home/index.html.twig', [
            'projet' => null,
        ]);
    }

    /**
     * Tableau de bord du projet : membres (tout rôle) et admin seulement,
     * projet archivé ou inconnu en 404, projet d'autrui en 403.
     */
    #[Route('/home/{id}', name: 'app_home_project', requirements: ['id' => '\d+'])]
    public function project(
        Projet $projet,
        ProjetService $projetService,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
    ): Response {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        $colonneTerminees = AdminDashboardService::COLONNE_TERMINEES;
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

        // Retards en heures : différence de temps directe, aucun plancher
        // journalier (une échéance dépassée de 5h affiche 5h, pas 0 j).
        // Le tableau affiche les 10 plus en retard, le total porte sur
        // l'intégralité des tâches en retard.
        $retardsTous = $tacheRepository->findEnRetardProjet($projet->getId(), $colonneTerminees);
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

        $total = count($taches);
        $terminees = $tacheRepository->countTermineesProjet($projet->getId(), $colonneTerminees);
        $enRetard = $tacheRepository->countEnRetardProjet($projet->getId(), $colonneTerminees);

        return $this->render('home/index.html.twig', [
            'projet' => $projet,
            'colonnes' => $colonneRepository->findProjet($projet->getId()),
            'tachesParColonne' => $tachesParColonne,
            'membres' => $membreProjetRepository->findProjet($projet->getId()),
            'tachesParMembre' => $tachesParMembre,
            'retards' => $retards,
            'totalRetards' => count($retardsTous),
            'totalRetardHeures' => $totalRetardHeures,
            'compteurs' => [
                'total' => $total,
                'terminees' => $terminees,
                'enCours' => $total - $terminees,
                'enRetard' => $enRetard,
            ],
            'burndown' => $this->burndown(),
        ]);
    }

    /**
     * Diagramme de burndown en données en dur (vitrine de l'ancien design,
     * passage en réel à venir) : tâches restantes par jour converties en
     * coordonnées du viewBox SVG.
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
