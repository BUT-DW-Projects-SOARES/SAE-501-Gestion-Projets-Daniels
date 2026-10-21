<?php

namespace App\Service\Projet;

use App\Entity\Colonne;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use App\Service\Admin\AdminProjectService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Règles du CRUD projet côté application, gardées par le chef_projet ou
 * l'admin, la suppression réutilisant AdminProjectService (sémantique prouvée).
 */
final class ProjetService
{
    public const ROLE_CHEF_PROJET = 'chef_projet';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProjetRepository $projetRepository,
        private readonly AdminProjectService $adminProjectService,
    ) {
    }

    /**
     * Crée le projet, son créateur chef_projet et les 3 colonnes par défaut
     * du kanban: un seul flush, les lignes partent ou restent ensemble.
     */
    public function creer(
        Utilisateur $createur,
        string $nom,
        ?string $description,
        ?string $couleur,
        ?\DateTimeInterface $dateDebut,
        ?\DateTimeInterface $dateFinPrevue,
    ): Projet {
        $maintenant = new \DateTimeImmutable();

        $projet = new Projet();
        $projet->setNom($nom);
        $projet->setDescription($description);
        $projet->setCouleur($couleur);
        $projet->setDateDebut($dateDebut);
        $projet->setDateFinPrevue($dateFinPrevue);
        $projet->setCreateur($createur);
        $projet->setDateCreation($maintenant);

        $membre = new MembreProjet();
        $membre->setUtilisateur($createur);
        $membre->setProjet($projet);
        $membre->setRole(self::ROLE_CHEF_PROJET);
        $membre->setDateAjout($maintenant);

        $this->entityManager->persist($projet);
        $this->entityManager->persist($membre);

        // Colonnes par défaut du kanban (seed de données, pas de migration);
        // les projets déjà existants ne sont pas modifiés.
        $colonnesDefaut = [
            ['À faire', Colonne::TYPE_A_FAIRE, 1],
            ['En cours', Colonne::TYPE_EN_COURS, 2],
            ['Terminés', Colonne::TYPE_FIN, 3],
        ];
        foreach ($colonnesDefaut as [$nomColonne, $typeColonne, $ordreColonne]) {
            $colonne = new Colonne();
            $colonne->setProjet($projet);
            $colonne->setNom($nomColonne);
            $colonne->setType($typeColonne);
            $colonne->setOrdre($ordreColonne);
            $this->entityManager->persist($colonne);
        }

        $this->entityManager->flush();

        return $projet;
    }

    public function modifier(
        Projet $projet,
        string $nom,
        ?string $description,
        ?string $couleur,
        ?\DateTimeInterface $dateDebut,
        ?\DateTimeInterface $dateFinPrevue,
        ?int $fenetre = null,
    ): void {
        $projet->setNom($nom);
        $projet->setDescription($description);
        $projet->setCouleur($couleur);
        $projet->setDateDebut($dateDebut);
        $projet->setDateFinPrevue($dateFinPrevue);

        // Fenêtre d'alerte échéance du projet (1-720 h, contrôlée par le formulaire).
        if (null !== $fenetre) {
            $projet->setNotificationFenetreHeures($fenetre);
        }

        $this->entityManager->flush();
    }

    public function archiver(Projet $projet): void
    {
        $this->adminProjectService->archiver($projet);
    }

    public function dearchiver(Projet $projet): void
    {
        $this->adminProjectService->dearchiver($projet);
    }

    /**
     * @return int Nombre de tâches supprimées avec le projet (pour le flash).
     */
    public function supprimer(Projet $projet): int
    {
        return $this->adminProjectService->supprimer($projet);
    }

    /**
     * Gestion du projet : chef_projet (ligne membre_projet) ou admin global.
     */
    public function peutGerer(Projet $projet, Utilisateur $utilisateur): bool
    {
        if ($this->estAdmin($utilisateur)) {
            return true;
        }

        return self::ROLE_CHEF_PROJET === $this->projetRepository->findRoleUtilisateur($utilisateur->getId(), $projet->getId());
    }

    /**
     * Consultation du projet : membre (tout rôle), créateur ou admin global.
     */
    public function peutVoir(Projet $projet, Utilisateur $utilisateur): bool
    {
        if ($this->estAdmin($utilisateur)) {
            return true;
        }

        if (null !== $projet->getCreateur()->getId() && $projet->getCreateur()->getId() === $utilisateur->getId()) {
            return true;
        }

        return null !== $this->projetRepository->findRoleUtilisateur($utilisateur->getId(), $projet->getId());
    }

    private function estAdmin(Utilisateur $utilisateur): bool
    {
        return in_array(Utilisateur::ROLE_ADMIN, $utilisateur->getRoles(), true);
    }
}
