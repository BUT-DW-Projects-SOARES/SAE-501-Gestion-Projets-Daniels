<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Adhésion d'un utilisateur à un projet (table « membre_projet »).
 *
 * La clé primaire composite (id_utilisateur, id_projet) garantit qu'un
 * utilisateur n'adhère qu'une fois à un projet ; la colonne « role »
 * distingue chef_projet et membre. Les deux FK sont ON DELETE CASCADE
 * dans le schéma commité.
 */
#[ORM\Entity]
#[ORM\Table(name: 'membre_projet')]
#[ORM\Index(name: 'idx_membre_projet_projet', columns: ['id_projet'])]
#[ORM\Index(name: 'idx_membre_projet_utilisateur', columns: ['id_utilisateur'])]
class MembreProjet
{
    // Premier champ de la clé primaire composite (FK vers l'utilisateur).
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_utilisateur', nullable: false, onDelete: 'CASCADE')]
    private ?Utilisateur $idUtilisateur = null;

    // Second champ de la clé primaire composite (FK vers le projet).
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_projet', nullable: false, onDelete: 'CASCADE')]
    private ?Projet $idProjet = null;

    // Colonne « role » : défaut « membre » et commentaire du schéma commité
    // (le commentaire de colonne se déclare dans « options » en ORM 3).
    #[ORM\Column(length: 20, options: ['default' => 'membre', 'comment' => 'chef_projet ou membre (US1.2)'])]
    private string $role = 'membre';

    // Colonne DATETIME de la BDD ; type explicite requis.
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateAjout;

    public function getIdUtilisateur(): ?Utilisateur
    {
        return $this->idUtilisateur;
    }

    public function setIdUtilisateur(?Utilisateur $idUtilisateur): static
    {
        $this->idUtilisateur = $idUtilisateur;

        return $this;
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

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): static
    {
        $this->role = $role;

        return $this;
    }

    public function getDateAjout(): \DateTimeInterface
    {
        return $this->dateAjout;
    }

    public function setDateAjout(\DateTimeInterface $dateAjout): static
    {
        $this->dateAjout = $dateAjout;

        return $this;
    }
}
