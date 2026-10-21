<?php

namespace App\Service\Common;

/**
 * Helpers texte partagés des services (statiques, non instanciables).
 */
final class Texte
{
    private function __construct()
    {
    }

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
