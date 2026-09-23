<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SprintsController extends AbstractController
{
    /**
     * Sprints — planning des sprints (template vide, à remplir).
     */

    #[Route('/sprints', name: 'app_sprints_index')]
    public function index(): Response
    {
        $columns = [
            [
                'name' => 'Sprint 1',
                'tasks' => [
                    [
                        'title' => 'Rédiger la spec fonctionnelle',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'urgente'
                    ],
                    [
                        'title' => "Configurer l'environnement de staging",
                        'assignee' => 'Léa MARTIN',
                        'priority' => 'moyenne'
                    ],
                    [
                        'title' => 'Mettre à jour la documentation API',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Préparer la démo client',
                        'assignee' => 'Florian SEITZ',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Intégrer le paiement en ligne',
                        'assignee' => 'Thomas DUBOIS',
                        'priority' => 'moyenne'
                    ],
                ],
            ],
            [
                'name' => 'Sprint 2',
                'tasks' => [
                    [
                        'title' => 'Rédiger la spec fonctionnelle',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'urgente'
                    ],
                    [
                        'title' => "Configurer l'environnement de staging",
                        'assignee' => 'Léa MARTIN',
                        'priority' => 'moyenne'
                    ],
                    [
                        'title' => 'Mettre à jour la documentation API',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Préparer la démo client',
                        'assignee' => 'Florian SEITZ',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Intégrer le paiement en ligne',
                        'assignee' => 'Thomas DUBOIS',
                        'priority' => 'moyenne'
                    ],
                ],
            ],
            [
                'name' => 'Sprint 3',
                'tasks' => [
                    [
                        'title' => 'Rédiger la spec fonctionnelle',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'urgente'
                    ],
                    [
                        'title' => "Configurer l'environnement de staging",
                        'assignee' => 'Léa MARTIN',
                        'priority' => 'moyenne'
                    ],
                    [
                        'title' => 'Mettre à jour la documentation API',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Préparer la démo client',
                        'assignee' => 'Florian SEITZ',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Intégrer le paiement en ligne',
                        'assignee' => 'Thomas DUBOIS',
                        'priority' => 'moyenne'
                    ],
                ],
            ],
            [
                'name' => 'Sprint 4',
                'tasks' => [
                    [
                        'title' => 'Rédiger la spec fonctionnelle',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'urgente'
                    ],
                    [
                        'title' => "Configurer l'environnement de staging",
                        'assignee' => 'Léa MARTIN',
                        'priority' => 'moyenne'
                    ],
                    [
                        'title' => 'Mettre à jour la documentation API',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Préparer la démo client',
                        'assignee' => 'Florian SEITZ',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Intégrer le paiement en ligne',
                        'assignee' => 'Thomas DUBOIS',
                        'priority' => 'moyenne'
                    ],
                ],
            ],
            [
                'name' => 'Sprint 5',
                'tasks' => [
                    [
                        'title' => 'Rédiger la spec fonctionnelle',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'urgente'
                    ],
                    [
                        'title' => "Configurer l'environnement de staging",
                        'assignee' => 'Léa MARTIN',
                        'priority' => 'moyenne'
                    ],
                    [
                        'title' => 'Mettre à jour la documentation API',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Préparer la démo client',
                        'assignee' => 'Florian SEITZ',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Intégrer le paiement en ligne',
                        'assignee' => 'Thomas DUBOIS',
                        'priority' => 'moyenne'
                    ],
                ],
            ],
            [
                'name' => 'Sprint 6',
                'tasks' => [
                    [
                        'title' => 'Rédiger la spec fonctionnelle',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'urgente'
                    ],
                    [
                        'title' => "Configurer l'environnement de staging",
                        'assignee' => 'Léa MARTIN',
                        'priority' => 'moyenne'
                    ],
                    [
                        'title' => 'Mettre à jour la documentation API',
                        'assignee' => 'Daniels SOARES',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Préparer la démo client',
                        'assignee' => 'Florian SEITZ',
                        'priority' => 'basse'
                    ],
                    [
                        'title' => 'Intégrer le paiement en ligne',
                        'assignee' => 'Thomas DUBOIS',
                        'priority' => 'moyenne'
                    ],
                ],
            ],
        ];

        return $this->render('home/sprints.html.twig', [
            'columns' => $columns,
        ]);
    }
}
