<?php

namespace App\Entity;

use App\Repository\MembreProjetRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Membre d'un projet : clé primaire composite (pas d'identifiant généré),
 * ManyToOne porte les FK commitées (le diff ne les supprime pas).
 */
#[ORM\Entity(repositoryClass: MembreProjetRepository::class)]
#[ORM\Table(name: 'membre_projet')]
#[ORM\Index(name: 'idx_membre_projet_projet', columns: ['id_projet'])]
#[ORM\Index(name: 'idx_membre_projet_utilisateur', columns: ['id_utilisateur'])]
class MembreProjet
{
    // FK sans clause ON DELETE : la " suppression " d'un utilisateur est une
    // anonymisation (RGPD), un compte référencé n'est jamais purgé, la ligne subsiste.
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_utilisateur', referencedColumnName: 'id', nullable: false)]
    private Utilisateur $utilisateur;

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_projet', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Projet $projet;

    #[ORM\Column(length: 20, options: ['default' => 'membre', 'comment' => 'chef_projet ou membre (US1.2)'])]
    private string $role = 'membre';

    // Type explicite requis : sans lui, Doctrine inférerait " string " pour un DateTimeInterface.
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateAjout;

    public function getUtilisateur(): Utilisateur
    {
        return $this->utilisateur;
    }

    public function setUtilisateur(Utilisateur $utilisateur): static
    {
        $this->utilisateur = $utilisateur;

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
