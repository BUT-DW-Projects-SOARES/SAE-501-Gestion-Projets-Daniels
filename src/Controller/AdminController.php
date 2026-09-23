<?php

namespace App\Controller;

use App\Service\AdminDashboardService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AdminController extends AbstractController
{
    public function __construct(
        private readonly AdminDashboardService $adminDashboardService,
    ) {
    }

    #[Route('/admin', name: 'app_admin_index')]
    public function index(): Response
    {
        return $this->render('admin/index.html.twig', [
            'dashboard' => $this->adminDashboardService->getDashboardData(),
        ]);
    }

    #[Route('/admin/users', name: 'app_admin_users')]
    public function users(): Response
    {
        return $this->render('admin/users.html.twig');
    }

    #[Route('/admin/projects', name: 'app_admin_projects')]
    public function projects(): Response
    {
        return $this->render('admin/projects.html.twig');
    }
}
