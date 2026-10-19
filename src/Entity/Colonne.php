<?php

namespace App\Entity;

use App\Repository\ColonneRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Colonne du kanban d'un projet (table " colonne " du schéma BDD).
 *
 * Relation possédée uniquement (colonne " id_projet "). " ordre " est la
 * position de la colonne dans le kanban (SMALLINT dans la BDD).
 */
#[ORM\Entity(repositoryClass: ColonneRepository::class)]
#[ORM\Table(name: 'colonne')]
#[ORM\Index(name: 'idx_colonne_projet', columns: ['id_projet'])]
class Colonne
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $nom;

    #[ORM\Column(type: 'smallint')]
    private int $ordre;

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $couleur = null;

    // Colonne NOT NULL de la BDD (dans l'ORM 3, " nullable " vaut true par
    // défaut s'il n'est pas explicite). FK " ON DELETE CASCADE " de la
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
