<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Colonne d'un tableau kanban (table « colonne » du schéma BDD).
 *
 * Chaque colonne appartient à un projet (FK « id_projet ») ; « ordre »
 * pilote le positionnement des colonnes dans le tableau.
 */
#[ORM\Entity]
#[ORM\Table(name: 'colonne')]
#[ORM\Index(name: 'idx_colonne_projet', columns: ['id_projet'])]
class Colonne
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // FK « id_projet » (ON DELETE CASCADE dans le schéma).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_projet', nullable: false, onDelete: 'CASCADE')]
    private ?Projet $idProjet = null;

    #[ORM\Column(length: 100)]
    private string $nom;

    // Colonne « ordre » : SMALLINT NOT NULL, pas de défaut en base.
    #[ORM\Column(type: 'smallint')]
    private int $ordre;

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $couleur = null;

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

    public function getOrdre(): int
    {
        return $this->ordre;
    }

    public function setOrdre(int $ordre): static
    {
        $this->ordre = $ordre;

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
}
