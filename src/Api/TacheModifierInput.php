<?php

namespace App\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Champs de mise à jour d'une tâche (PUT partiel) : sans NotBlank, l'absence
 * d'un champ du corps conserve la valeur courante, un titre vide fourni est
 * refusé par le controller.
 */
class TacheModifierInput
{
    #[Assert\Length(max: 200, maxMessage: 'Le titre ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $titre = null;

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
