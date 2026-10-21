<?php

namespace App\Controller\Site;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SiteController extends AbstractController
{
    /**
     * Plan du site : liste des pages de l'application (lien footer).
     */
    #[Route('/sitemap', name: 'app_site_sitemap')]
    public function sitemap(): Response
    {
        return $this->render('site/sitemap.html.twig');
    }

    /**
     * Mentions légales (lien footer).
     */
    #[Route('/mentions-legales', name: 'app_site_mentions')]
    public function mentionsLegales(): Response
    {
        return $this->render('site/mentions-legales.html.twig');
    }
}
