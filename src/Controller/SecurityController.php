<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Connexion / déconnexion (parcours utilisateur n°1 du CDC).
 *
 * L'authentification est portée par le firewall « main » de
 * config/packages/security.yaml (form_login + provider entité) :
 * le POST de /connexion est traité par Symfony, cette action ne fait
 * qu'afficher le formulaire (GET) et centraliser l'erreur éventuelle.
 */
final class SecurityController extends AbstractController
{
    #[Route('/connexion', name: 'app_security_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        // Déjà connecté : pas de raison de redonner le formulaire.
        if ($this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('security/login.html.twig', [
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'last_username' => $authenticationUtils->getLastUsername(),
        ]);
    }

    #[Route('/deconnexion', name: 'app_security_logout')]
    public function logout(): void
    {
        // Intercepté par le firewall (sortie: path app_security_logout) :
        // ce code n'est jamais exécuté.
        throw new \LogicException('La déconnexion est gérée par le firewall Symfony.');
    }
}
