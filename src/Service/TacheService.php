<?php

namespace App\Service;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Règles du CRUD tâche d'un projet : création ouverte aux membres du projet
 * (tout rôle) et à l'admin, édition et suppression gardées par tâche.
 */
final class TacheService
{
    /**
     * Les quatre priorités, libellé affiché => valeur BDD (ordre des clés
     * d'un ChoiceType scalaire : la clé est le libellé, la valeur est
     * l'option soumise).
     */
    public const PRIORITES = [
        'Basse' => 'basse',
        'Moyenne' => 'moyenne',
        'Normale' => 'normale',
        'Urgente' => 'urgente',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProjetService $projetService,
    ) {
    }

    /**
     * Création : tout membre du projet (chef ou membre) ou admin global.
     */
    public function peutCreer(Projet $projet, Utilisateur $utilisateur): bool
    {
        return $this->projetService->peutVoir($projet, $utilisateur);
    }

    /**
     * Édition : chef_projet, admin global ou responsable de la tâche.
     */
    public function peutModifier(Tache $tache, Utilisateur $utilisateur): bool
    {
        if ($this->projetService->peutGerer($tache->getColonne()->getProjet(), $utilisateur)) {
            return true;
        }

        $responsable = $tache->getResponsable();

        return null !== $responsable && $responsable->getId() === $utilisateur->getId();
    }

    /**
     * Suppression : chef_projet, admin global ou créateur de la tâche;
     * le responsable seul n'y a pas droit.
     */
    public function peutSupprimer(Tache $tache, Utilisateur $utilisateur): bool
    {
        if ($this->projetService->peutGerer($tache->getColonne()->getProjet(), $utilisateur)) {
            return true;
        }

        return $tache->getCreateur()->getId() === $utilisateur->getId();
    }

    public function creer(
        Utilisateur $createur,
        string $titre,
        ?string $description,
        string $priorite,
        ?\DateTimeInterface $dateEcheance,
        ?Utilisateur $responsable,
        Colonne $colonne,
        ?Sprint $sprint,
    ): Tache {
        $tache = new Tache();
        $tache->setTitre($titre);
        $tache->setDescription($description);
        $tache->setPriorite($priorite);
        $tache->setDateEcheance($dateEcheance);
        $tache->setResponsable($responsable);
        $tache->setColonne($colonne);
        $tache->setSprint($sprint);
        $tache->setOrdre($this->ordreFinDeColonne($colonne));
        $tache->setCreateur($createur);
        $tache->setDateCreation(new \DateTimeImmutable());
        $this->entityManager->persist($tache);
        $this->entityManager->flush();

        return $tache;
    }

    /**
     * Création d'une colonne: même garde que la création de tâche (membre du
     * projet ou admin global), position en fin de projet.
     */
    public function creerColonne(
        Utilisateur $createur,
        Projet $projet,
        string $nom,
        ?string $couleur,
        ?string $icone = null,
    ): Colonne {
        if (!$this->peutCreer($projet, $createur)) {
            throw new AccessDeniedException('Création de colonne refusée.');
        }

        $colonne = new Colonne();
        $colonne->setProjet($projet);
        $colonne->setNom($nom);
        $colonne->setCouleur($couleur);
        $colonne->setIcone($icone);
        $colonne->setOrdre($this->ordreFinDeProjet($projet));
        $this->entityManager->persist($colonne);
        $this->entityManager->flush();

        return $colonne;
    }

    /**
     * Modification d'une colonne: même garde que la création. Le nom
     * "Terminés" est la référence des compteurs (recherche par nom).
     */
    public function modifierColonne(Colonne $colonne, string $nom, ?string $couleur, ?string $icone): void
    {
        $colonne->setNom($nom);
        $colonne->setCouleur($couleur);
        $colonne->setIcone($icone);
        $this->entityManager->flush();
    }

    /**
     * Suppression d'une colonne: FK tache.colonne NOT NULL RESTRICT, une
     * colonne avec des tâches est refusée en base, pas d'orphelines.
     */
    public function supprimerColonne(Colonne $colonne): void
    {
        $this->entityManager->remove($colonne);
        $this->entityManager->flush();
    }

    public function modifier(
        Tache $tache,
        string $titre,
        ?string $description,
        string $priorite,
        ?\DateTimeInterface $dateEcheance,
        ?Utilisateur $responsable,
        ?Sprint $sprint,
        ?Colonne $colonne = null,
    ): void {
        $tache->setTitre($titre);
        $tache->setDescription($description);
        $tache->setPriorite($priorite);
        $tache->setDateEcheance($dateEcheance);
        $tache->setResponsable($responsable);
        $tache->setSprint($sprint);
        // Colonne: null (kanban, le drag-and-drop arrive plus tard) ou la
        // colonne du select (page sprints), replacée en fin de colonne.
        if (null !== $colonne && $colonne->getId() !== $tache->getColonne()->getId()) {
            $tache->setOrdre($this->ordreFinDeColonne($colonne));
            $tache->setColonne($colonne);
        }
        $this->entityManager->flush();
    }

    public function supprimer(Tache $tache): void
    {
        $this->entityManager->remove($tache);
        $this->entityManager->flush();
    }

    /**
     * Position libre en fin de colonne (max + 1), écrite une seule fois,
     * à la création: pas de réordonnancement manuel.
     */
    private function ordreFinDeColonne(Colonne $colonne): int
    {
        $max = $this->entityManager
            ->createQuery('SELECT MAX(t.ordre) FROM App\Entity\Tache t WHERE t.colonne = :colonne')
            ->setParameter('colonne', $colonne)
            ->getSingleScalarResult();

        return (int) ($max ?? 0) + 1;
    }

    /**
     * Position libre en fin de projet (max + 1) pour une nouvelle colonne.
     */
    private function ordreFinDeProjet(Projet $projet): int
    {
        $max = $this->entityManager
            ->createQuery('SELECT MAX(c.ordre) FROM App\Entity\Colonne c WHERE c.projet = :projet')
            ->setParameter('projet', $projet)
            ->getSingleScalarResult();

        return (int) ($max ?? 0) + 1;
    }
}
