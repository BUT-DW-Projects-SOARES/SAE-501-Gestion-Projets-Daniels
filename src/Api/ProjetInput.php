<?php

namespace App\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Champs de création / modification d'un projet, validés par le Validator
 * (pas de formulaire web, pas de token CSRF côté API).
 */
class ProjetInput
{
    #[Assert\NotBlank(message: 'Saisissez le nom du projet.')]
    #[Assert\Length(max: 150, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $nom = null;

    public ?string $description = null;

    #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}$/', match: true, message: 'La couleur doit être au format #rrggbb.')]
    public ?string $couleur = null;

    #[Assert\DateTime(format: 'Y-m-d', message: 'Le format de la date doit être AAAA-MM-JJ.')]
    public ?string $dateDebut = null;

    #[Assert\DateTime(format: 'Y-m-d', message: 'Le format de la date doit être AAAA-MM-JJ.')]
    public ?string $dateFinPrevue = null;
}
