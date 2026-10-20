<?php

namespace App\Service;

use App\Entity\Colonne;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Repository\UtilisateurRepository;

/**
 * Agrégation du tableau de bord /admin en lecture seule. Les compteurs
 * s'appuient sur le type de colonne (Colonne::TYPE_*), pas sur le nom.
 */
final class AdminDashboardService
{
    public function __construct(
        private readonly UtilisateurRepository $utilisateurs,
        private readonly ProjetRepository $projets,
        private readonly SprintRepository $sprints,
        private readonly TacheRepository $taches,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getDashboardData(): array
    {
        return [
            'roles' => $this->utilisateurs->countByRoles(),
            'projetsActifs' => $this->projets->countActifs(),
            'projetsArchives' => $this->projets->countArchives(),
            'projets' => $this->buildProjets(),
            'sprintsTotal' => $this->sprints->countTotal(),
            'sprintsAFaire' => $this->sprints->countAFaire(),
            'sprintsEnCours' => $this->sprints->countEnCours(),
            'sprintsFinis' => $this->sprints->countFinis(Colonne::TYPE_FIN),
            'sprintsEnRetard' => $this->sprints->countEnRetard(Colonne::TYPE_FIN),
            'tachesTotal' => $this->taches->countTotal(),
            // Statuts par type de colonne: les tâches hors des trois types
            // connus ne comptent que dans le total; En retard est un
            // sous-ensemble de Encours + AFaire (échéance dépassée), pas un
            // 6e statut.
            'tachesAFaire' => $this->taches->countParColonne(Colonne::TYPE_A_FAIRE),
            'tachesEnCours' => $this->taches->countParColonne(Colonne::TYPE_EN_COURS),
            'tachesTerminees' => $this->taches->countParColonne(Colonne::TYPE_FIN),
            'tachesEnRetard' => $this->taches->countEnRetard(Colonne::TYPE_FIN),
            'derniersInscrits' => $this->utilisateurs->findRecent(5),
            'tachesEnRetardListe' => $this->buildTachesEnRetard(),
        ];
    }

    /**
     * Réutilisé par /admin/projects : source unique de la liste et du calcul de progression.
     *
     * @return list<array<string, mixed>>
     */
    public function buildProjets(): array
    {
        $lignes = $this->projets->findWithProgression(Colonne::TYPE_FIN);

        $projets = [];
        foreach ($lignes as $ligne) {
            $total = (int) $ligne['DC_totalTaches'];
            $terminee = (int) $ligne['DC_tachesTerminees'];

            $projets[] = [
                'id' => (int) $ligne['id'],
                'nom' => $ligne['nom'],
                'createur' => $ligne['createurPrenom'].' '.$ligne['createurNom'],
                'nbMembres' => (int) $ligne['DC_nbMembres'],
                'totalTaches' => $total,
                'tachesTerminees' => $terminee,
                'progression' => 0 === $total ? 0 : intdiv($terminee * 100, $total),
                'dateDebut' => $ligne['dateDebut'],
                'dateFinPrevue' => $ligne['dateFinPrevue'],
                'archive' => (bool) $ligne['archive'],
            ];
        }

        return $projets;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildTachesEnRetard(): array
    {
        $lignes = $this->taches->findTopEnRetard(Colonne::TYPE_FIN);

        $taches = [];
        foreach ($lignes as $ligne) {
            $taches[] = [
                'titre' => $ligne['titre'],
                'projet' => $ligne['projetNom'],
                'responsable' => null !== $ligne['responsablePrenom']
                    ? $ligne['responsablePrenom'].' '.$ligne['responsableNom']
                    : null,
                'dateEcheance' => $ligne['dateEcheance'],
            ];
        }

        return $taches;
    }
}
