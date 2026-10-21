<?php

namespace App\Service\Board;

/**
 * Helpers texte partagés par les services de board.
 */
final class Texte
{
    /**
     * Vide (ou espaces) vers null: les colonnes texte de la BDD sont NULL,
     * jamais de chaîne vide.
     */
    public static function ouNull(mixed $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return '' === $valeur ? null : $valeur;
    }
}
