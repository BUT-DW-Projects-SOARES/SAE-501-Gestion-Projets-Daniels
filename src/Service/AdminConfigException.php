<?php

namespace App\Service;

/**
 * Garde de la configuration admin (spec-admin-config) : la valeur demandée
 * est refusée sans aucun effet de bord (adresse d'expédition invalide,
 * longueur minimale hors bornes, rôle non autorisé, nom de plateforme
 * vide) ou l'envoi de l'e-mail de test a échoué.
 *
 * Le controller transforme l'exception en erreur de formulaire
 * (affichage sur la page /admin/config, sans redirection).
 */
final class AdminConfigException extends \RuntimeException
{
}
