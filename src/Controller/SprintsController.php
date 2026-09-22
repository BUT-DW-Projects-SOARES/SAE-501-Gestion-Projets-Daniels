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
        return $this->render('home/sprints.html.twig');
    }
}
