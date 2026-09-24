<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    /**
     * La racine du site redirige vers la page d'accueil : l'URL livrée
     * (https://soares.etu.mmi-unistra.fr/SAE-501-Groupe-1/) ne doit pas
     * tomber sur un 404 Symfony.
     */
    #[Route('/', name: 'app_root')]
    public function root(): Response
    {
        return $this->redirectToRoute('app_home');
    }

    /**
     * Tableau de bord — vue d'ensemble du projet : avancement global des
     * tâches (A faire / En cours / Terminés), répartition de la charge par
     * membre, retards accumulés et diagramme de burndown du sprint.
     *
     * Données de démonstration : elles seront remplacées par des requêtes
     * Doctrine (entités Project / Task du modèle de données dbdiagram) dès
     * que les entités et migrations seront en place.
     */
    #[Route('/home', name: 'app_home')]
    public function index(): Response
    {
        $progress = [
            [
                'key' => 'todo',
                'name' => 'A faire',
                'icon' => 'bi-arrow-right',
                'tasks' => [
                    ['title' => 'Mettre à jour la documentation API', 'assignee' => 'Daniels SOARES', 'priority' => 'basse'],
                    ['title' => 'Préparer la démo client', 'assignee' => 'Florian SEITZ', 'priority' => 'basse'],
                    ['title' => 'Intégrer le paiement en ligne', 'assignee' => 'Thomas DUBOIS', 'priority' => 'moyenne'],
                ],
            ],
            [
                'key' => 'doing',
                'name' => 'En cours',
                'icon' => 'bi-clock',
                'tasks' => [],
            ],
            [
                'key' => 'done',
                'name' => 'Terminés',
                'icon' => 'bi-check-lg',
                'tasks' => [
                    ['title' => 'Rédiger la spec fonctionnelle', 'assignee' => 'Daniels SOARES', 'priority' => 'urgente'],
                    ['title' => "Configurer l'environnement de staging", 'assignee' => 'Léa MARTIN', 'priority' => 'moyenne'],
                ],
            ],
        ];

        // Avancement global = tâches terminées / toutes les tâches du bloc
        // « Avancement global », exprimé en pourcentage entier.
        $total = 0;
        $done = 0;
        foreach ($progress as $column) {
            $total += count($column['tasks']);
            if ('done' === $column['key']) {
                $done += count($column['tasks']);
            }
        }
        $progressPercent = $total > 0 ? (int) round($done * 100 / $total) : 0;

        $members = [
            [
                'name' => 'Daniels SOARES',
                'tasks' => [
                    ['title' => 'Rédiger la spec fonctionnelle', 'assignee' => 'Daniels SOARES', 'priority' => 'urgente'],
                    ['title' => "Corriger le bug d'affichage mobile", 'assignee' => 'Daniels SOARES', 'priority' => 'moyenne'],
                    ['title' => 'Mettre à jour la documentation API', 'assignee' => 'Daniels SOARES', 'priority' => 'basse'],
                ],
            ],
            [
                'name' => 'Florian SEITZ',
                'tasks' => [
                    ['title' => 'Préparer la démo client', 'assignee' => 'Florian SEITZ', 'priority' => 'basse'],
                    ['title' => 'Revoir les maquettes UI', 'assignee' => 'Florian SEITZ', 'priority' => 'moyenne'],
                ],
            ],
            [
                'name' => 'Thomas DUBOIS',
                'tasks' => [
                    ['title' => 'Intégrer le paiement en ligne', 'assignee' => 'Thomas DUBOIS', 'priority' => 'moyenne'],
                ],
            ],
            [
                'name' => 'Léa MARTIN',
                'tasks' => [
                    ['title' => "Configurer l'environnement de staging", 'assignee' => 'Léa MARTIN', 'priority' => 'moyenne'],
                    ['title' => 'Écrire les tests du module paramétrique', 'assignee' => 'Léa MARTIN', 'priority' => 'basse'],
                    ['title' => 'Optimiser les requêtes SQL', 'assignee' => 'Léa MARTIN', 'priority' => 'moyenne'],
                ],
            ],
        ];

        $delays = [
            // Somme des retards individuels, affichée en gros à gauche du
            // tableau (remplacée par une requête SUM() quand les entités
            // seront en place).
            'total' => 90,
            'items' => [
                ['title' => 'Rédiger la spec fonctionnelle', 'assignee' => 'Daniels SOARES', 'delay' => 15],
                ['title' => 'Revoir les maquettes UI', 'assignee' => 'Florian SEITZ', 'delay' => 15],
                ['title' => 'Intégrer le paiement en ligne', 'assignee' => 'Thomas DUBOIS', 'delay' => 15],
                ['title' => "Configurer l'environnement de staging", 'assignee' => 'Léa MARTIN', 'delay' => 15],
                ['title' => 'Optimiser les requêtes SQL', 'assignee' => 'Léa MARTIN', 'delay' => 15],
            ],
        ];

        return $this->render('home/index.html.twig', [
            'progress' => $progress,
            'progressPercent' => $progressPercent,
            'members' => $members,
            'delays' => $delays,
            'burndown' => $this->burndown(),
        ]);
    }

    /**
     * Diagramme de burndown (SVG) : les valeurs métier (tâches restantes par
     * jour) sont converties en coordonnées du viewBox 0 0 560 320.
     *
     *  - grid   : lignes horizontales de repère (y = 0, 2, 4, 6, 8),
     *  - days   : abscisses des libellés « Day 1 » … « Day 7 »,
     *  - series : la charge idéale (décroissance linéaire) et la charge
     *             réelle, chacune avec ses points [x, y] et sa chaîne de
     *             points pour le <polyline>.
     */
    private function burndown(): array
    {
        $width = 560;
        $height = 320;
        $left = 40;
        $right = 12;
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
