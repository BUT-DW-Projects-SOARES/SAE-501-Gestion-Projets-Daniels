<?php

namespace App\Entity;

use App\Repository\TacheRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Tâche (table « tache » du schéma BDD).
 *
 * Une tâche appartient toujours à une colonne (et donc à un projet,
 * via « id_colonne ») ; le sprint et le responsable sont optionnels
 * (les deux FK sont ON DELETE SET NULL dans le schéma).
 */
#[ORM\Entity(repositoryClass: TacheRepository::class)]
#[ORM\Table(name: 'tache')]
#[ORM\Index(name: 'idx_tache_sprint', columns: ['id_sprint'])]
#[ORM\Index(name: 'idx_tache_colonne', columns: ['id_colonne'])]
#[ORM\Index(name: 'idx_tache_responsable', columns: ['id_responsable'])]
#[ORM\Index(name: 'idx_tache_createur', columns: ['id_createur'])]
class Tache
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // FK « id_sprint » (ON DELETE SET NULL dans le schéma).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_sprint', nullable: true, onDelete: 'SET NULL')]
    private ?Sprint $idSprint = null;

    // FK « id_colonne » (pas de clause de suppression dans le schéma).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_colonne', nullable: false)]
    private ?Colonne $idColonne = null;

    // FK « id_responsable » (ON DELETE SET NULL dans le schéma).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_responsable', nullable: true, onDelete: 'SET NULL')]
    private ?Utilisateur $idResponsable = null;

    // FK « id_createur » (pas de clause de suppression dans le schéma).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_createur', nullable: false)]
    private ?Utilisateur $idCreateur = null;

    #[ORM\Column(length: 200)]
    private string $titre;

    // LONGTEXT en base (type « text »), NULL si non renseignée.
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    // Colonne « priorite » : défaut « normale » dans le schéma.
    #[ORM\Column(length: 20, options: ['default' => 'normale'])]
    private string $priorite = 'normale';

    // Colonne « ordre » : INT NOT NULL DEFAULT 0.
    #[ORM\Column(options: ['default' => 0])]
    private int $ordre = 0;

    // Colonne DATETIME de la BDD ; type explicite requis.
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateCreation;

    // NULL si aucune échéance prévue (jamais comptée « en retard »).
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeInterface $dateEcheance = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdSprint(): ?Sprint
    {
        return $this->idSprint;
    }

    public function setIdSprint(?Sprint $idSprint): static
    {
        $this->idSprint = $idSprint;

        return $this;
    }

    public function getIdColonne(): ?Colonne
    {
        return $this->idColonne;
    }

    public function setIdColonne(?Colonne $idColonne): static
    {
        $this->idColonne = $idColonne;

        return $this;
    }

    public function getIdResponsable(): ?Utilisateur
    {
        return $this->idResponsable;
    }

    public function setIdResponsable(?Utilisateur $idResponsable): static
    {
        $this->idResponsable = $idResponsable;

        return $this;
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

    public function getTitre(): string
    {
        return $this->titre;
    }

    public function setTitre(string $titre): static
    {
        $this->titre = $titre;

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

    public function getPriorite(): string
    {
        return $this->priorite;
    }

    public function setPriorite(string $priorite): static
    {
        $this->priorite = $priorite;

        return $this;
    }

    public function getOrdre(): int
    {
        return $this->ordre;
    }

    public function setOrdre(int $ordre): static
    {
        $this->ordre = $ordre;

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

    public function getDateEcheance(): ?\DateTimeInterface
    {
        return $this->dateEcheance;
    }

    public function setDateEcheance(?\DateTimeInterface $dateEcheance): static
    {
        $this->dateEcheance = $dateEcheance;

        return $this;
    }
}
