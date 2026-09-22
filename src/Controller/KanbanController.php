<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class KanbanController extends AbstractController
{
    #[Route('/', name: 'app_root')]
    public function root(): Response
    {
        return $this->redirectToRoute('app_kanban');
    }

    #[Route('/kanban', name: 'app_kanban')]
    public function index(): Response
    {
        return $this->render('home/kanban.html.twig');
    }
}
