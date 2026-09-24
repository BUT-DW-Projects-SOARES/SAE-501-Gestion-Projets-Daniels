<?php

namespace App\Entity;

use App\Repository\SprintRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Sprint d'un projet (table « sprint » du schéma BDD).
 *
 * Relation possédée uniquement (colonne « id_projet »). La colonne « statut »
 * n'est que mappée, jamais interrogée : la migration ne documente pas son
 * vocabulaire (default « planifie ») — les compteurs du dashboard s'appuient
 * uniquement sur les dates.
 */
#[ORM\Entity(repositoryClass: SprintRepository::class)]
#[ORM\Table(name: 'sprint')]
#[ORM\Index(name: 'idx_sprint_projet', columns: ['id_projet'])]
class Sprint
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    private string $nom;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $objectif = null;

    // Valeurs non documentées par la migration (default « planifie »).
    #[ORM\Column(length: 20, options: ['default' => 'planifie'])]
    private string $statut = 'planifie';

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeInterface $dateDebut;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeInterface $dateFin;

    // Colonne NOT NULL de la BDD (dans l'ORM 3, « nullable » vaut true par
    // défaut s'il n'est pas explicite). FK « ON DELETE CASCADE » de la
    // migration commitée.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_projet', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Projet $projet;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    public function setNom(string $nom): static
    {
        $this->nom = $nom;

        return $this;
    }

    public function getObjectif(): ?string
    {
        return $this.objectif;
    }

    public function setObjectif(?string $objectif): static
    {
        $this->objectif = $objectif;

        return $this;
    }

    public function getStatut(): string
    {
        return $this->statut;
    }

    public function setStatut(string $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getDateDebut(): \DateTimeInterface
    {
        return $this->dateDebut;
    }

    public function setDateDebut(\DateTimeInterface $dateDebut): static
    {
        $this->dateDebut = $dateDebut;

        return $this;
    }

    public function getDateFin(): \DateTimeInterface
    {
        return $this->dateFin;
    }

    public function setDateFin(\DateTimeInterface $dateFin): static
    {
        $this->dateFin = $dateFin;

        return $this;
    }

    public function getProjet(): Projet
    {
        return $this->projet;
    }

    public function setProjet(Projet $projet): static
    {
        $this->projet = $projet;

        return $this;
    }
}
