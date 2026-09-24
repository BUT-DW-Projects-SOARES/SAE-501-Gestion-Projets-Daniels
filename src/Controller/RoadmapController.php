<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RoadmapController extends AbstractController
{
    /**
     * Roadmap — feuille de route du projet, vue en Gantt par thèmes.
     *
     * Données de démonstration : elles seront remplacées par des requêtes
     * Doctrine (entités Project / Task du modèle de données dbdiagram) dès
     * que les entités et migrations seront en place.
     *
     * Chaque tâche est positionnée sur l'échelle temporelle :
     *  - start : ligne de colonne de départ sur l'échelle des semaines
     *            (1 = début de la première semaine, 2.5 = milieu de la deuxième),
     *  - span  : longueur de la barre, en semaines,
     *  - row   : rangée d'affichage dans le bloc du thème (1 = rangée du haut).
     */
    #[Route('/roadmap', name: 'app_roadmap_index')]
    public function index(): Response
    {
        $weeks = ['Sept 14-20', 'Sept 21-27', 'Sept 28-4', 'Oct 5-11', 'Oct 12-18', 'Oct 19-25'];

        $themes = [
            [
                'name' => 'Thème 1',
                'tasks' => [
                    ['title' => 'Tâche 1', 'start' => 1, 'span' => 1.5, 'row' => 1],
                    ['title' => 'Tâche 2', 'start' => 2, 'span' => 1, 'row' => 2],
                    ['title' => 'Tâche 3', 'start' => 3, 'span' => 1, 'row' => 1],
                    ['title' => 'Tâche 4', 'start' => 3, 'span' => 2.5, 'row' => 2],
                    ['title' => 'Tâche 5', 'start' => 5, 'span' => 1.5, 'row' => 1],
                ],
            ],
            [
                'name' => 'Thème 2',
                'tasks' => [
                    ['title' => 'Tâche 1', 'start' => 1, 'span' => 1.5, 'row' => 1],
                    ['title' => 'Tâche 2', 'start' => 1, 'span' => 1, 'row' => 2],
                    ['title' => 'Tâche 3', 'start' => 3, 'span' => 1.8, 'row' => 1],
                    ['title' => 'Tâche 4', 'start' => 2, 'span' => 2.7, 'row' => 2],
                    ['title' => 'Tâche 5', 'start' => 5.5, 'span' => 1, 'row' => 2],
                ],
            ],
            [
                'name' => 'Thème 3',
                'tasks' => [
                    ['title' => 'Tâche 1', 'start' => 1.5, 'span' => 1.5, 'row' => 1],
                    ['title' => 'Tâche 2', 'start' => 2, 'span' => 1.5, 'row' => 2],
                    ['title' => 'Tâche 3', 'start' => 3.5, 'span' => 1.5, 'row' => 1],
                    ['title' => 'Tâche 4', 'start' => 3.5, 'span' => 1.5, 'row' => 2],
                    ['title' => 'Tâche 5', 'start' => 5, 'span' => 1, 'row' => 1],
                ],
            ],
        ];

        return $this->render('home/roadmap.html.twig', [
            'weeks' => $weeks,
            'themes' => $themes,
        ]);
    }
}
