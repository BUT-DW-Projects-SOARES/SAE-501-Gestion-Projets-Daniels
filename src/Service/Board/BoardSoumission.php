<?php

namespace App\Service\Board;

use Symfony\Component\Form\Form;

/**
 * Résultat d'une soumission de board (kanban, sprints): le service porte la
 * logique et renvoie ce résultat, le contrôleur porte la réponse (flashes,
 * redirect PRG, re-rendu, rendu final).
 */
final class BoardSoumission
{
    public const AUCUNE = 'aucune';
    public const ANCIEN = 'ancien';
    public const ERREURS = 'erreurs';
    public const REFUS = 'refus';
    public const SUCCES = 'succes';

    /**
     * @param list<array{0: string, 1: string}> $flashes [type, message],
     *           dans l'ordre d'affichage.
     */
    private function __construct(
        public readonly string $type,
        public readonly array $flashes,
        public readonly ?string $modaleOuverte,
        public readonly ?Form $formErreur,
        public readonly bool $verifieJeton,
    ) {
    }

    /**
     * Aucune soumission: rendu final du board.
     */
    public static function aucune(): self
    {
        return new self(self::AUCUNE, [], null, null, false);
    }

    /**
     * POST périmé (objet supprimé depuis le rendu): avertissement + PRG.
     */
    public static function ancien(string $message): self
    {
        return new self(self::ANCIEN, [['warning', $message]], null, null, false);
    }

    /**
     * Soumission acceptée: flashes de succès + PRG.
     */
    public static function succes(string ...$messages): self
    {
        $flashes = array_map(static fn (string $message): array => ['success', $message], $messages);

        return new self(self::SUCCES, $flashes, null, null, false);
    }

    /**
     * Soumission invalide (champs ou jeton): re-rendu des erreurs, modale
     * ouverte sur le formulaire fautif; verifieJeton marque la branche qui
     * contrôle le jeton (toast "Requête invalide." si falsifié).
     */
    public static function erreurs(Form $form, string $modaleOuverte): self
    {
        return new self(self::ERREURS, [], $modaleOuverte, $form, true);
    }

    /**
     * Action refusée (403): re-rendu sans modale, le toast porte l'info.
     */
    public static function refus(): self
    {
        return new self(self::REFUS, [['danger', 'Action non autorisée.']], null, null, false);
    }
}
