<?php

namespace App\Twig;

use App\Service\Admin\AdminConfigService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Fonctions Twig (nom, logo, couleur, thème, e-mail) sur les valeurs effectives
 * d'AdminConfigService (valeurs en base si présentes, sinon défaut).
 */
final class PlatformNameExtension extends AbstractExtension
{
    public function __construct(private readonly AdminConfigService $config)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('platform_name', [$this, 'nomPlateforme']),
            new TwigFunction('platform_logo', [$this, 'logoPlateforme']),
            new TwigFunction('platform_color', [$this, 'couleurPrincipale']),
            new TwigFunction('platform_theme', [$this, 'themePlateforme']),
            new TwigFunction('email_accueil', [$this, 'accueilEmail']),
            new TwigFunction('email_signature', [$this, 'signatureEmail']),
        ];
    }

    public function nomPlateforme(): string
    {
        return $this->config->effectivePlatformName();
    }

    public function logoPlateforme(): string
    {
        return $this->config->effectiveLogo();
    }

    public function couleurPrincipale(): string
    {
        return $this->config->effectiveCouleur();
    }

    public function themePlateforme(): string
    {
        return $this->config->effectiveTheme();
    }

    public function accueilEmail(): string
    {
        return $this->config->effectiveAccueil();
    }

    public function signatureEmail(): string
    {
        return $this->config->effectiveSignature();
    }
}
