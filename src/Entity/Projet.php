<?php

namespace App\Entity;

use App\Repository\ProjetRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Projet (table "projet"), relation possédée uniquement (colonne
 * "id_createur"), pas de relation inverse sur Utilisateur.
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

    #[ORM\Column(length: 150)]
    private string $nom;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $couleur = null;

    // Colonne TINYINT(1) de la BDD (le type boolean de DBAL 4 rend
    // "TINYINT" sans la largeur d'affichage, équivalent fonctionnel).
    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    private bool $archive = false;

    // Colonne DATETIME de la BDD; type explicite requis (sans `type:`,
    // Doctrine inférerait "string" pour un DateTimeInterface).
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateCreation;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeInterface $dateDebut = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeInterface $dateFinPrevue = null;

    // Fenetre d'alerte echeance du projet (heures, 1-720) : defaut 48,
    // l'override utilisateur (NULL) prime quand il est pose.
    #[ORM\Column(options: ['default' => 48])]
    private int $notificationFenetreHeures = 48;

    // Colonne NOT NULL de la BDD (dans l'ORM 3, "nullable" vaut true par
    // défaut s'il n'est pas explicite).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_createur', referencedColumnName: 'id', nullable: false)]
    private Utilisateur $createur;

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

    public function getNotificationFenetreHeures(): int
    {
        return $this->notificationFenetreHeures;
    }

    public function setNotificationFenetreHeures(int $notificationFenetreHeures): static
    {
        $this->notificationFenetreHeures = $notificationFenetreHeures;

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
