<?php

namespace App\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Champs de création / modification d'une tâche, validés par le Validator.
 * La priorité est optionnelle : le défaut "normale" est appliqué à la
 * création, absent au corps = conserver la valeur courante.
 */
class TacheInput
{
    #[Assert\NotBlank(message: 'Saisissez le titre de la tâche.')]
    #[Assert\Length(max: 200, maxMessage: 'Le titre ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $titre = null;

    public ?string $description = null;

    // Valeurs de TacheService::PRIORITES (arguments d'attribut constants).
    #[Assert\Choice(choices: ['basse', 'moyenne', 'normale', 'urgente'], message: 'Priorité inconnue.')]
    public ?string $priorite = null;

    #[Assert\Regex(
        pattern: '/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/',
        match: true,
        message: 'Le format de la date doit être AAAA-MM-JJ (optionnellement suivi de HH:MM:SS).',
    )]
    public ?string $dateEcheance = null;
}
