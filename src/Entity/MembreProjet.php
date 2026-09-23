<?php

namespace App\Entity;

use App\Repository\MembreProjetRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Membre d'un projet (table « membre_projet »).
 *
 * Clé primaire composite (id_utilisateur, id_projet) : pas de génération
 * d'identifiant, les deux colonnes de clé sont des identifiants existants.
 * Aucune relation possédée : les clés restent des entiers bruts, le compte
 * et le projet ne sont pas navigables depuis cette entité.
 */
#[ORM\Entity(repositoryClass: MembreProjetRepository::class)]
#[ORM\Table(name: 'membre_projet')]
#[ORM\Index(name: 'idx_membre_projet_projet', columns: ['id_projet'])]
#[ORM\Index(name: 'idx_membre_projet_utilisateur', columns: ['id_utilisateur'])]
class MembreProjet
{
    #[ORM\Id]
    #[ORM\Column]
    private int $idUtilisateur;

    #[ORM\Id]
    #[ORM\Column]
    private int $idProjet;

    // « chef_projet » ou « membre » — commentaire repris de la migration.
    #[ORM\Column(length: 20, options: ['default' => 'membre', 'comment' => 'chef_projet ou membre (US1.2)'])]
    private string $role = 'membre';

    // Colonne DATETIME de la BDD ; type explicite requis (sans `type:`,
    // Doctrine inférerait « string » pour un DateTimeInterface).
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateAjout;

    public function getIdUtilisateur(): int
    {
        return $this->idUtilisateur;
    }

    public function setIdUtilisateur(int $idUtilisateur): static
    {
        $this->idUtilisateur = $idUtilisateur;

        return $this;
    }

    public function getIdProjet(): int
    {
        return $this->idProjet;
    }

    public function setIdProjet(int $idProjet): static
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
