<?php

namespace App\Service;

use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Repository\UtilisateurRepository;

/**
 * Agrégation des données du tableau de bord admin (/admin).
 *
 * Strictement en lecture seule : aucune mutation de compte, projet, sprint
 * ou tâche. Le controller reste mince, le service porte l'agrégation et la
 * constante unique de la colonne « Terminés » du kanban (convention du
 * kanban démo) : c'est le seul point à changer quand la story qui remplacera
 * le kanban par les vraies données introduira un autre libellé.
 */
final class AdminDashboardService
{
    public const COLONNE_TERMINEES = 'Terminés';

    public function __construct(
        private readonly UtilisateurRepository $utilisateurs,
        private readonly ProjetRepository $projets,
        private readonly SprintRepository $sprints,
        private readonly TacheRepository $taches,
    ) {
    }

    /**
     * Toutes les données du dashboard, prêtes pour le template.
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(): array
    {
        return [
            'roles' => $this->utilisateurs->countByRoles(),
            'projetsActifs' => $this->projets->countActifs(),
            'projetsArchives' => $this->projets->countArchives(),
            'projets' => $this->buildProjets(),
            'sprintsEnCours' => $this->sprints->countEnCours(),
            'sprintsPlanifies' => $this->sprints->countPlanifies(),
            'sprintsFinis' => $this->sprints->countFinis(),
            'tachesTotal' => $this->taches->countTotal(),
            'tachesTerminees' => $this->taches->countTerminees(self::COLONNE_TERMINEES),
            'tachesEnRetard' => $this->taches->countEnRetard(self::COLONNE_TERMINEES),
            'derniersInscrits' => $this->utilisateurs->findRecent(5),
            'tachesEnRetardListe' => $this->buildTachesEnRetard(),
        ];
    }

    /**
     * Table « Tous les projets » : les compteurs de membres/tâches du
     * repository, normalisés (entiers, libellé du créateur, progression en
     * pourcentage — 0 % si le projet n'a aucune tâche, sans division).
     *
     * Exposé (spec-admin-projects) : la page /admin/projects réutilise la
     * même liste et le même calcul de progression — source unique, pas de
     * deuxième implémentation.
     *
     * @return list<array<string, mixed>>
     */
    public function buildProjets(): array
    {
        $lignes = $this->projets->findWithProgression(self::COLONNE_TERMINEES);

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
     * Top 5 des tâches en retard : titre, projet, responsable (« — » si le
     * compte a été supprimé), échéance.
     *
     * @return list<array<string, mixed>>
     */
    private function buildTachesEnRetard(): array
    {
        $lignes = $this->taches->findTopEnRetard(self::COLONNE_TERMINEES);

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
