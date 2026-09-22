<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RoadmapController extends AbstractController
{
    /**
     * Roadmap — feuille de route du projet (template vide, à remplir).
     */
    #[Route('/roadmap', name: 'app_roadmap_index')]
    public function index(): Response
    {
        return $this->render('home/roadmap.html.twig');
    }
}
