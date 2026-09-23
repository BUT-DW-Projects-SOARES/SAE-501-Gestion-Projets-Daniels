<?php

namespace App\Entity;

use App\Repository\SprintRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Sprint (table « sprint » du schéma BDD).
 *
 * La migration ne pose qu'un défaut « planifie » pour « statut » sans
 * documenter les valeurs possibles : les compteurs du tableau de bord
 * s'appuient donc uniquement sur les dates de début / fin.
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

    // FK « id_projet » (ON DELETE CASCADE dans le schéma).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_projet', nullable: false, onDelete: 'CASCADE')]
    private ?Projet $idProjet = null;

    #[ORM\Column(length: 150)]
    private string $nom;

    // LONGTEXT en base (type « text »), NULL si non renseignée.
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $objectif = null;

    // Colonne « statut » : défaut « planifie » dans le schéma.
    #[ORM\Column(length: 20, options: ['default' => 'planifie'])]
    private string $statut = 'planifie';

    // Colonne DATE de la BDD ; type explicite requis.
    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeInterface $dateDebut;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeInterface $dateFin;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdProjet(): ?Projet
    {
        return $this->idProjet;
    }

    public function setIdProjet(?Projet $idProjet): static
    {
        $this->idProjet = $idProjet;

        return $this;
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
        return $this->objectif;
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
}
