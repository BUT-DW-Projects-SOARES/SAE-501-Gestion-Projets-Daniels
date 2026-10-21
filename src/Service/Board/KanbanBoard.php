<?php

namespace App\Service\Board;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use Symfony\Component\Form\Form;

/**
 * Données et formulaires du board kanban: construits une fois par requête,
 * lus par le dispatch (soumission) et le contrôleur (rendu, re-rendu).
 */
final class KanbanBoard
{
    /**
     * @param list<Colonne> $colonnes
     * @param array<int, Colonne> $colonnesParId
     * @param array<int, array{0: string, 1: string, 2: string}> $colonnesTetes
     * @param list<Tache> $taches
     * @param array<int, list<Tache>> $tachesParColonne
     * @param array<int, Tache> $tacheParId
     * @param array<string, Utilisateur> $utilisateurs
     * @param list<int> $idsModifier
     * @param list<int> $idsSupprimer
     * @param array<int, Form> $formsTacheCreer
     * @param array<int, array<string, Form>> $forms
     * @param array<int, array<string, Form>> $formsColonne
     */
    public function __construct(
        public readonly Projet $projet,
        public readonly array $colonnes,
        public readonly array $colonnesParId,
        public readonly array $colonnesTetes,
        public readonly array $taches,
        public readonly array $tachesParColonne,
        public readonly array $tacheParId,
        public readonly array $utilisateurs,
        public readonly array $idsModifier,
        public readonly array $idsSupprimer,
        public readonly Form $colonneCreer,
        public readonly array $formsTacheCreer,
        public readonly array $forms,
        public readonly array $formsColonne,
    ) {
    }

    /**
     * Vues des formulaires pour le template (rendu final et re-rendu).
     *
     * @return array<int|string, mixed>
     */
    public function vues(): array
    {
        $vues = [
            'colonneCreer' => $this->colonneCreer->createView(),
            'tacheCreer' => [],
            'colonne' => [],
        ];
        foreach ($this->formsTacheCreer as $idColonne => $form) {
            $vues['tacheCreer'][$idColonne] = $form->createView();
        }
        foreach ($this->formsColonne as $idColonne => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                $vues['colonne'][$idColonne][$type] = $form->createView();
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
     * Variables du template du board (les icônes restent au contrôleur).
     *
     * @return array<string, mixed>
     */
    public function vars(): array
    {
        return [
            'projet' => $this->projet,
            'colonnes' => $this->colonnes,
            'colonnesTetes' => $this->colonnesTetes,
            'taches' => $this->taches,
            'tachesParColonne' => $this->tachesParColonne,
            'membres' => $this->utilisateurs,
            'peutModifier' => $this->idsModifier,
            'peutSupprimer' => $this->idsSupprimer,
            'forms' => $this->vues(),
        ];
    }
}
