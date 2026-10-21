<?php

namespace App\Service\Invitation;

/**
 * Refus d'invitation ou d'acceptation sans effet de bord; le controller l'affiche
 * en erreur de formulaire (422) ou en flash warning (échec du mailer, renvoi possible).
 */
final class InvitationActionException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly bool $estEchecEnvoi = false,
    ) {
        parent::__construct($message);
    }

    /** Échec du mailer : pas de ligne créée, la demande peut être renvoyée. */
    public function estEchecEnvoi(): bool
    {
        return $this->estEchecEnvoi;
    }
}
