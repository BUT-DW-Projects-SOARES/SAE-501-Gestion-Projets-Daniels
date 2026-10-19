<?php

namespace App\Service;

use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Règles du CRUD sprint d'un projet : création, modification et suppression
 * gardées par le chef_projet du projet ou l'admin global.
 */
final class SprintService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProjetService $projetService,
    ) {
    }

    /**
     * Garde commune au CRUD sprint : chef_projet du projet ou admin global.
     */
    public function peutGerer(Projet $projet, Utilisateur $utilisateur): bool
    {
        return $this->projetService->peutGerer($projet, $utilisateur);
    }

    public function creer(
        Projet $projet,
        string $nom,
        ?string $objectif,
        \DateTimeInterface $dateDebut,
        \DateTimeInterface $dateFin,
    ): Sprint {
        $sprint = new Sprint();
        $sprint->setNom($nom);
        $sprint->setObjectif($objectif);
        $sprint->setDateDebut($dateDebut);
        $sprint->setDateFin($dateFin);
        $sprint->setProjet($projet);
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();

        return $sprint;
    }

    public function modifier(
        Sprint $sprint,
        string $nom,
        ?string $objectif,
        \DateTimeInterface $dateDebut,
        \DateTimeInterface $dateFin,
    ): void {
        $sprint->setNom($nom);
        $sprint->setObjectif($objectif);
        $sprint->setDateDebut($dateDebut);
        $sprint->setDateFin($dateFin);
        $this->entityManager->flush();
    }

    /**
     * Les tâches du sprint sont conservées (FK SET NULL): elles deviennent
     * orphelines (sprint NULL) et restent dans leur colonne.
     *
     * @return int Nombre de tâches orphelines, pour le flash.
     */
    public function supprimer(Sprint $sprint): int
    {
        $em = $this->entityManager;

        $taches = $em->createQuery('SELECT t FROM App\Entity\Tache t WHERE t.sprint = :sprint')
            ->setParameter('sprint', $sprint)
            ->getResult();

        // Délier avant le remove: un flush qui verrait la FK encore pointée
        // écrirait NULL de côté, sans ordre garanti entre les deux requêtes.
        foreach ($taches as $tache) {
            $tache->setSprint(null);
        }

        $em->remove($sprint);
        $em->flush();

        return count($taches);
    }
}
