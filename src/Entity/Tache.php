<?php

namespace App\Entity;

use App\Repository\TacheRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Tâche : toujours rattachée à un projet (via sa colonne, NOT NULL); le
 * responsable est optionnel et sa FK restrictive (suppression = anonymisation RGPD).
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

    #[ORM\Column(length: 200)]
    private string $titre;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 20, options: ['default' => 'moyenne'])]
    private string $priorite = 'moyenne';

    #[ORM\Column(options: ['default' => 0])]
    private int $ordre = 0;

    // Type explicite requis : sans lui, Doctrine inférerait "string" pour un DateTimeInterface.
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateCreation;

    // Tâche sans échéance (NULL) : jamais "en retard".
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeInterface $dateEcheance = null;

    // Historique de complétion : posée à l'entrée dans une colonne de type
    // fin, vidée quand la tâche en sort (source du burndown réel).
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeInterface $dateTerminaison = null;

    // "nullable" explicite : dans l'ORM 3 il vaudrait true par défaut.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_sprint', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Sprint $sprint = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_colonne', referencedColumnName: 'id', nullable: false)]
    private Colonne $colonne;

    // FK restrictive (RGPD) : NULL = jamais assignée, un compte référencé n'est
    // jamais supprimé physiquement.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_responsable', referencedColumnName: 'id', nullable: true)]
    private ?Utilisateur $responsable = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_createur', referencedColumnName: 'id', nullable: false)]
    private Utilisateur $createur;

    public function getId(): ?int
    {
        return $this->id;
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

    public function getDateTerminaison(): ?\DateTimeInterface
    {
        return $this->dateTerminaison;
    }

    public function setDateTerminaison(?\DateTimeInterface $dateTerminaison): static
    {
        $this->dateTerminaison = $dateTerminaison;

        return $this;
    }

    public function getSprint(): ?Sprint
    {
        return $this->sprint;
    }

    public function setSprint(?Sprint $sprint): static
    {
        $this->sprint = $sprint;

        return $this;
    }

    public function getColonne(): Colonne
    {
        return $this->colonne;
    }

    public function setColonne(Colonne $colonne): static
    {
        $this->colonne = $colonne;

        return $this;
    }

    public function getResponsable(): ?Utilisateur
    {
        return $this->responsable;
    }

    public function setResponsable(?Utilisateur $responsable): static
    {
        $this->responsable = $responsable;

        return $this;
    }

    public function getCreateur(): Utilisateur
    {
        return $this->createur;
    }

    public function setCreateur(Utilisateur $createur): static
    {
        $this->createur = $createur;

        return $this;
    }
}
