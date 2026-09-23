<?php

namespace App\Entity;

use App\Repository\ProjetRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Projet (table « projet » du schéma BDD).
 *
 * Le créateur est un utilisateur (FK « id_createur ») ; le drapeau
 * « archive » marque les projets archivés. Les dates « date_debut » et
 * « date_fin_prevue » sont des dates prévues (nulles si non renseignées).
 */
#[ORM\Entity(repositoryClass: ProjetRepository::class)]
#[ORM\Table(name: 'projet')]
#[ORM\Index(name: 'idx_projet_createur', columns: ['id_createur'])]
class Projet
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // FK « id_createur » (pas de clause de suppression dans le schéma).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_createur', nullable: false)]
    private ?Utilisateur $idCreateur = null;

    #[ORM\Column(length: 150)]
    private string $nom;

    // LONGTEXT en base (type « text »), NULL si non renseignée.
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $couleur = null;

    // Colonne « archive » : TINYINT(1) NOT NULL DEFAULT 0.
    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    private bool $archive = false;

    // Colonne DATETIME de la BDD ; type explicite requis.
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateCreation;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeInterface $dateDebut = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeInterface $dateFinPrevue = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdCreateur(): ?Utilisateur
    {
        return $this->idCreateur;
    }

    public function setIdCreateur(?Utilisateur $idCreateur): static
    {
        $this->idCreateur = $idCreateur;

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

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getCouleur(): ?string
    {
        return $this->couleur;
    }

    public function setCouleur(?string $couleur): static
    {
        $this->couleur = $couleur;

        return $this;
    }

    public function isArchive(): bool
    {
        return $this->archive;
    }

    public function setArchive(bool $archive): static
    {
        $this->archive = $archive;

        return $this;
    }

    public function getDateCreation(): \DateTimeInterface
    {
        return $this->dateCreation;
    }

    public function setDateCreation(\DateTimeInterface $dateCreation): static
    {
        $this->dateCreation = $dateCreation;

        return $this;
    }

    public function getDateDebut(): ?\DateTimeInterface
    {
        return $this->dateDebut;
    }

    public function setDateDebut(?\DateTimeInterface $dateDebut): static
    {
        $this->dateDebut = $dateDebut;

        return $this;
    }

    public function getDateFinPrevue(): ?\DateTimeInterface
    {
        return $this->dateFinPrevue;
    }

    public function setDateFinPrevue(?\DateTimeInterface $dateFinPrevue): static
    {
        $this->dateFinPrevue = $dateFinPrevue;

        return $this;
    }
}
