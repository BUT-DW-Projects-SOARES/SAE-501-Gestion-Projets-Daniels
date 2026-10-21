<?php

namespace App\Service\Board;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use Symfony\Component\Form\Form;

/**
 * Données et formulaires du board sprints: construits une fois par requête,
 * lus par le dispatch (soumission) et le contrôleur (rendu, re-rendu).
 */
final class SprintsBoard
{
    /**
     * @param list<array{ 'sprint': Sprint, 'terminees': int, 'enCours': int, 'aFaire': int }> $lignes
     * @param array<int, Sprint> $sprintsParId
     * @param array<int, list<Tache>> $tachesParSprint
     * @param list<Tache> $tachesSansSprint
     * @param array<int, Tache> $tachesListe
     * @param array<int, Colonne> $colonnesParId
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     * @param array<string, int> $compteurs
     * @param array<int, array<string, Form>> $forms
     * @param array<int, Form> $formsTacheCreer
     * @param array<int, array<string, Form>> $formsTaches
     */
    public function __construct(
        public readonly Projet $projet,
        public readonly array $lignes,
        public readonly array $sprintsParId,
        public readonly array $tachesParSprint,
        public readonly array $tachesSansSprint,
        public readonly array $tachesListe,
        public readonly array $colonnesParId,
        public readonly ?Colonne $colonneDefaut,
        public readonly array $utilisateurs,
        public readonly array $idsModifier,
        public readonly array $idsSupprimer,
        public readonly array $compteurs,
        public readonly bool $peutGerer,
        public readonly Form $creer,
        public readonly array $forms,
        public readonly array $formsTacheCreer,
        public readonly array $formsTaches,
    ) {
    }

    /**
     * Compteurs projet zéro (source unique: état vide du contrôleur et
     * initialisation avant les incréments du service).
     *
     * @return array<string, int>
     */
    public static function compteursVides(): array
    {
        return ['total' => 0, 'aFaire' => 0, 'enCours' => 0, 'fait' => 0, 'enRetard' => 0];
    }

    /**
     * Vues des formulaires pour le template (rendu final et re-rendu).
     *
     * @return array<int|string, mixed>
     */
    public function vues(): array
    {
        $vues = [
            'creer' => $this->creer->createView(),
            'tacheCreer' => [],
            'tache' => [],
        ];
        foreach ($this->formsTacheCreer as $idSprint => $form) {
            $vues['tacheCreer'][$idSprint] = $form->createView();
        }
        foreach ($this->formsTaches as $idTache => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                $vues['tache'][$idTache][$type] = $form->createView();
            }
        }
        foreach ($this->forms as $id => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                $vues[$id][$type] = $form->createView();
            }
        }

        return $vues;
    }

    /**
     * Variables du template du board.
     *
     * @return array<string, mixed>
     */
    public function vars(): array
    {
        return [
            'projet' => $this->projet,
            'lignes' => $this->lignes,
            'tachesParSprint' => $this->tachesParSprint,
            'tachesSansSprint' => $this->tachesSansSprint,
            'taches' => array_values($this->tachesListe),
            'compteurs' => $this->compteurs,
            'membres' => $this->utilisateurs,
            'peutGerer' => $this->peutGerer,
            'peutModifier' => $this->idsModifier,
            'peutSupprimer' => $this->idsSupprimer,
            'forms' => $this->vues(),
        ];
    }
}
