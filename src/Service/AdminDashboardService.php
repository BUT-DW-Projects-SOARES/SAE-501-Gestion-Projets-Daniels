<?php

namespace App\Service;

use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Repository\UtilisateurRepository;

/**
 * Agrégation en lecture seule du tableau de bord admin (index /admin).
 *
 * Le controller n'appelle que getDashboardData() ; le libellé de la
 * colonne « terminée » (convention du kanban démo) est centralisé dans
 * une constante unique, pour que la story qui remplacera le kanban démo
 * puisse le changer en un seul point.
 */
final class AdminDashboardService
{
    /**
     * Libellé de la colonne « terminée » du kanban (convention démo).
     */
    public const COLONNE_TERMINEES = 'Terminés';

    public function __construct(
        private readonly ProjetRepository $projetRepository,
        private readonly SprintRepository $sprintRepository,
        private readonly TacheRepository $tacheRepository,
        private readonly UtilisateurRepository $utilisateurRepository,
    ) {
    }

    /**
     * Données complètes du tableau de bord : compteurs (utilisateurs par
     * rôle, projets, sprints, tâches), table « Tous les projets » avec
     * progression, 5 derniers inscrits et top 5 des tâches en retard.
     */
    public function getDashboardData(): array
    {
        $roles = [
            Utilisateur::ROLE_ADMIN,
            Utilisateur::ROLE_CHEF_PROJET,
            Utilisateur::ROLE_MEMBRE,
        ];

        return [
            'utilisateurs' => $this->utilisateurRepository->countByRoles($roles),
            'projetsActifs' => $this->projetRepository->countActive(),
            'projetsArchives' => $this->projetRepository->countArchived(),
            'sprintsEnCours' => $this->sprintRepository->countEnCours(),
            'sprintsPlanifies' => $this->sprintRepository->countPlanifies(),
            'tachesTotal' => $this->tacheRepository->countTotal(),
            'tachesTerminees' => $this->tacheRepository->countTerminees(self::COLONNE_TERMINEES),
            'tachesEnRetard' => $this->tacheRepository->countEnRetard(self::COLONNE_TERMINEES),
            'projets' => $this->projetRepository->findWithProgression(self::COLONNE_TERMINEES),
            'derniersInscrits' => $this->utilisateurRepository->findRecent(5),
            'tachesEnRetardList' => $this->tacheRepository->findTopEnRetard(self::COLONNE_TERMINEES, 5),
        ];
    }
}
