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
        $sprint->setOrdre($this->ordreFinDeProjet($projet));
        $this->entityManager->persist($sprint);
        $this->entityManager->flush();

        return $sprint;
    }

    /**
     * Déplacement d'un sprint (drag-and-drop): même garde que les autres
     * actions de sprint (vérifiée par le contrôleur). Insertion avant $avant
     * (ou en fin si null), réindexation 1..n de l'ordre du projet.
     */
    public function deplacer(Sprint $sprint, ?Sprint $avant): void
    {
        if (null !== $avant && $sprint->getProjet()->getId() !== $avant->getProjet()->getId()) {
            throw new \InvalidArgumentException('Le sprint cible doit appartenir au même projet.');
        }

        if (null !== $avant && $avant->getId() === $sprint->getId()) {
            // Insertion avant soi-même : rien à changer.
            return;
        }

        $sprints = $this->entityManager
            ->createQuery('SELECT s FROM App\Entity\Sprint s WHERE s.projet = :projet ORDER BY s.ordre ASC, s.id ASC')
            ->setParameter('projet', $sprint->getProjet())
            ->getResult();

        $liste = [];
        foreach ($sprints as $s) {
            if ($s->getId() !== $sprint->getId()) {
                $liste[] = $s;
            }
        }

        $position = count($liste);
        if (null !== $avant) {
            foreach ($liste as $i => $s) {
                if ($s->getId() === $avant->getId()) {
                    $position = $i;
                    break;
                }
            }
        }

        array_splice($liste, $position, 0, [$sprint]);

        $ordre = 0;
        foreach ($liste as $s) {
            $s->setOrdre(++$ordre);
        }

        $this->entityManager->flush();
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

    /**
     * Position libre en fin de projet (max + 1) pour un nouveau sprint.
     */
    private function ordreFinDeProjet(Projet $projet): int
    {
        $max = $this->entityManager
            ->createQuery('SELECT MAX(s.ordre) FROM App\Entity\Sprint s WHERE s.projet = :projet')
            ->setParameter('projet', $projet)
            ->getSingleScalarResult();

        return (int) ($max ?? 0) + 1;
    }
}
