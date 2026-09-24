<?php

namespace App\Service;

/**
 * Garde de l'administration des comptes (spec-admin-users) : l'action
 * demandée par l'admin est refusée sans aucun effet de bord (action sur
 * son propre compte, dernier administrateur, compte bloqué…).
 *
 * Le controller transforme l'exception en erreur de formulaire
 * (affichage sur la page /admin/users, sans redirection).
 */
final class AdminUserActionException extends \RuntimeException
{
}
