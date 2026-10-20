<?php

namespace App\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Champs de création / modification d'un sprint, validés par le Validator.
 * Les dates sont requises (comme le formulaire web du board sprints).
 */
class SprintInput
{
    #[Assert\NotBlank(message: 'Saisissez le nom du sprint.')]
    #[Assert\Length(max: 150, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $nom = null;

    public ?string $objectif = null;

    #[Assert\NotNull(message: 'Saisissez la date de début.')]
    #[Assert\DateTime(format: 'Y-m-d', message: 'Le format de la date doit être AAAA-MM-JJ.')]
    public ?string $dateDebut = null;

    #[Assert\NotNull(message: 'Saisissez la date de fin.')]
    #[Assert\DateTime(format: 'Y-m-d', message: 'Le format de la date doit être AAAA-MM-JJ.')]
    public ?string $dateFin = null;
}
