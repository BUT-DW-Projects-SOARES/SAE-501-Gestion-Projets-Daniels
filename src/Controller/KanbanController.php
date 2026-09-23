<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class KanbanController extends AbstractController
{
    /**
     * Page Kanban du projet.
     *
     * Données de démonstration : elles seront remplacées par des requêtes
     * Doctrine (entités Project / Task du modèle de données dbdiagram) dès
     * que les entités et migrations seront en place.
     */
    #[Route('/kanban', name: 'app_kanban')]
    public function index(): Response
    {
        $columns = [
            [
                'key' => 'todo',
                'name' => 'A faire',
                'icon' => 'bi-arrow-right',
                'tasks' => [
                    ['title' => 'Mettre à jour la documentation API', 'assignee' => 'Daniels SOARES', 'priority' => 'basse'],
                    ['title' => 'Préparer la démo client', 'assignee' => 'Florian SEITZ', 'priority' => 'basse'],
                    ['title' => 'Intégrer le paiement en ligne', 'assignee' => 'Thomas DUBOIS', 'priority' => 'moyenne'],


                    ['title' => 'Mettre à jour la documentation API', 'assignee' => 'Daniels SOARES', 'priority' => 'basse'],
                    ['title' => 'Préparer la démo client', 'assignee' => 'Florian SEITZ', 'priority' => 'basse'],
                    ['title' => 'Intégrer le paiement en ligne', 'assignee' => 'Thomas DUBOIS', 'priority' => 'moyenne'],
                    ['title' => 'Mettre à jour la documentation API', 'assignee' => 'Daniels SOARES', 'priority' => 'basse'],
                    ['title' => 'Préparer la démo client', 'assignee' => 'Florian SEITZ', 'priority' => 'basse'],
                    ['title' => 'Intégrer le paiement en ligne', 'assignee' => 'Thomas DUBOIS', 'priority' => 'moyenne'],
                    ['title' => 'Mettre à jour la documentation API', 'assignee' => 'Daniels SOARES', 'priority' => 'basse'],
                    ['title' => 'Préparer la démo client', 'assignee' => 'Florian SEITZ', 'priority' => 'basse'],
                    ['title' => 'Intégrer le paiement en ligne', 'assignee' => 'Thomas DUBOIS', 'priority' => 'moyenne'],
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

        return $this->render('home/kanban.html.twig', [
            'columns' => $columns,
        ]);
    }
}
