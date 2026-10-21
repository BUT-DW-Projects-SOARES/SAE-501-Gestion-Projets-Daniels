<?php

namespace App\Controller\Home\Roadmap;

use App\Controller\Home\BoardController;
use App\Entity\Colonne;
use App\Entity\Projet;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Service\Projet\ProjetService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Roadmap Gantt des sprints : fenêtre de 10 jours navigable par semaines.
 */
final class RoadmapController extends BoardController
{
    private const LARGEUR_FENETRE_JOURS = 10;

    private const PAS_NAVIGATION_JOURS = 7;

    #[Route('/home/roadmap', name: 'app_roadmap_index')]
    #[Route('/home/roadmap/projet-{id}', name: 'app_roadmap_projet', requirements: ['id' => '\d+'])]
    public function index(
        Request $request,
        ?Projet $projet,
        ?string $id,
        ProjetRepository $projetRepository,
        ProjetService $projetService,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();

        if (null !== $id && null === $projet) {
            throw $this->createAccessDeniedException();
        }

        if (null === $projet && null === $id) {
            $projet = $this->premierProjetActif($projetRepository, $user);
            if (null !== $projet) {
                return $this->redirectToRoute('app_roadmap_projet', ['id' => $projet->getId()]);
            }
        }

        if (null !== $projet) {
            if (!$projetService->peutVoir($projet, $user)) {
                throw $this->createAccessDeniedException();
            }

            if ($projet->isArchive()) {
                throw $this->createNotFoundException();
            }
        }

        return $this->rendu($request, $projet, $sprintRepository);
    }

    private function rendu(Request $request, ?Projet $projet, SprintRepository $sprintRepository): Response
    {
        $jours = [];
        $du = null;
        $finFenetre = null;
        $aujCourante = null;
        $aujourdhui = null;
        $lignes = [];
        $duPrecedent = null;
        $duSuivant = null;
        $retourAujourdhui = null;
        $duMin = null;
        $duMax = null;
        $joursPasses = [];
        $joursPassesPercent = 0;

        if (null !== $projet) {
            $sprints = $sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS);
            $debutSprints = null;
            $finSprints = null;

            foreach ($sprints as $ligne) {
                $debutSprint = $ligne['sprint']->getDateDebut()->setTime(0, 0);
                $finSprint = $ligne['sprint']->getDateFin()->setTime(0, 0);
                $debutSprints = null === $debutSprints || $debutSprint < $debutSprints ? $debutSprint : $debutSprints;
                $finSprints = null === $finSprints || $finSprint > $finSprints ? $finSprint : $finSprints;
            }

            if (null !== $debutSprints && null !== $finSprints) {
                $debutGlobal = $debutSprints->modify('monday this week');
                $finGlobal = $finSprints->modify('sunday this week');
                $dernierDebut = $finGlobal->modify('-'.(self::LARGEUR_FENETRE_JOURS - 1).' days');
                if ($dernierDebut < $debutGlobal) {
                    $dernierDebut = $debutGlobal;
                }
                $duMin = $debutGlobal->format('Y-m-d');
                $duMax = $dernierDebut->format('Y-m-d');

                $auj = new \DateTimeImmutable('today');
                $duDefaut = $auj->modify('monday this week');
                $du = $this->debutFenetre($request->query->all()['du'] ?? null, $debutGlobal, $dernierDebut, $duDefaut);
                $finFenetre = $du->modify('+'.(self::LARGEUR_FENETRE_JOURS - 1).' days');
                if ($finFenetre > $finGlobal) {
                    $finFenetre = $finGlobal;
                }

                $precedent = $du->modify('-'.self::PAS_NAVIGATION_JOURS.' days');
                $duPrecedent = $precedent >= $debutGlobal ? $precedent->format('Y-m-d') : null;
                $suivant = $du->modify('+'.self::PAS_NAVIGATION_JOURS.' days');
                $duSuivant = $suivant <= $dernierDebut ? $suivant->format('Y-m-d') : null;
                $retourAujourdhui = $debutGlobal <= $auj && $auj <= $finGlobal && $du != $duDefaut
                    ? $duDefaut->format('Y-m-d')
                    : null;

                for ($jour = $du; $jour <= $finFenetre; $jour = $jour->modify('+1 day')) {
                    $jours[] = $jour;
                    if ($jour < $auj) {
                        $joursPasses[] = $jour->format('Y-m-d');
                    }
                }
                $nbJours = count($jours);
                $joursPassesPercent = 0 < $nbJours ? count($joursPasses) / $nbJours * 100 : 0;

                if ($du <= $auj && $auj <= $finFenetre) {
                    $aujCourante = $auj;
                    $aujourdhui = round((int) $du->diff($auj)->days / $nbJours * 100, 2);
                }

                foreach ($sprints as $ligne) {
                    $sprint = $ligne['sprint'];
                    $dateDebut = $sprint->getDateDebut()->setTime(0, 0);
                    $dateFin = $sprint->getDateFin()->setTime(0, 0);
                    if ($dateDebut > $dateFin || $dateFin < $du || $dateDebut > $finFenetre) {
                        continue;
                    }

                    $total = $ligne['terminees'] + $ligne['enCours'] + $ligne['aFaire'];
                    if ($dateFin < $auj) {
                        $statut = 0 < $ligne['enCours'] + $ligne['aFaire'] ? 'retard' : 'termine';
                    } elseif ($dateDebut > $auj) {
                        $statut = 'planifie';
                    } else {
                        $statut = 'encours';
                    }

                    $debutBarre = $dateDebut < $du ? $du : $dateDebut;
                    $finBarre = $dateFin > $finFenetre ? $finFenetre : $dateFin;
                    $finBarrePasse = $finBarre < $auj ? $finBarre : $auj->modify('-1 day');
                    $joursBarre = (int) $debutBarre->diff($finBarre)->days + 1;
                    $joursBarrePasses = $debutBarre <= $finBarrePasse
                        ? (int) $debutBarre->diff($finBarrePasse)->days + 1
                        : 0;
                    $lignes[] = [
                        'sprint' => $sprint,
                        'statut' => $statut,
                        'total' => $total,
                        'terminees' => $ligne['terminees'],
                        'left' => round((int) $du->diff($debutBarre)->days / $nbJours * 100, 2),
                        'width' => round(((int) $debutBarre->diff($finBarre)->days + 1) / $nbJours * 100, 2),
                        'progress' => $total > 0 ? (int) round($ligne['terminees'] / $total * 100) : 0,
                        'pastWidth' => round($joursBarrePasses / $joursBarre * 100, 2),
                    ];
                }
            }
        }

        return $this->render('home/roadmap.html.twig', [
            'projet' => $projet,
            'jours' => $jours,
            'du' => $du,
            'finFenetre' => $finFenetre,
            'aujCourante' => $aujCourante,
            'aujourdhui' => $aujourdhui,
            'duPrecedent' => $duPrecedent,
            'duSuivant' => $duSuivant,
            'retourAujourdhui' => $retourAujourdhui,
            'duMin' => $duMin,
            'duMax' => $duMax,
            'joursPasses' => $joursPasses,
            'joursPassesPercent' => $joursPassesPercent,
            'lignes' => $lignes,
        ]);
    }

    private function debutFenetre(
        mixed $du,
        \DateTimeImmutable $debutGlobal,
        \DateTimeImmutable $dernierDebut,
        \DateTimeImmutable $duDefaut,
    ): \DateTimeImmutable {
        if (!is_string($du)) {
            return $duDefaut;
        }

        $candidat = \DateTimeImmutable::createFromFormat('!Y-m-d', $du);
        $erreurs = \DateTimeImmutable::getLastErrors();
        if (false === $candidat || (false !== $erreurs && (0 !== $erreurs['warning_count'] || 0 !== $erreurs['error_count'])) || $candidat->format('Y-m-d') !== $du) {
            return $duDefaut;
        }

        if ($candidat < $debutGlobal) {
            return $debutGlobal;
        }
        if ($candidat > $dernierDebut) {
            return $dernierDebut;
        }

        return $candidat;
    }
}
