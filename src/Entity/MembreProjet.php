<?php

namespace App\Entity;

use App\Repository\MembreProjetRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Membre d'un projet (table « membre_projet »).
 *
 * Clé primaire composite (id_utilisateur, id_projet) : pas de génération
 * d'identifiant, les deux colonnes de clé sont des identifiants existants.
 * Le mapping porte les FK de la migration commitée (NOT NULL, ON DELETE
 * CASCADE) en associations ManyToOne : c'est ce qui évite au diff de les
 * supprimer, et l'utilisateur / le projet sont navigables depuis l'entité.
 */
#[ORM\Entity(repositoryClass: MembreProjetRepository::class)]
#[ORM\Table(name: 'membre_projet')]
#[ORM\Index(name: 'idx_membre_projet_projet', columns: ['id_projet'])]
#[ORM\Index(name: 'idx_membre_projet_utilisateur', columns: ['id_utilisateur'])]
class MembreProjet
{
    // FK « ON DELETE CASCADE » : le mapping est l'image de la migration
    // commitée. Le cascade ne joue qu'en cas de suppression physique de la
    // ligne référencée (ex. suppression du projet) ; la « suppression »
    // d'un utilisateur est une anonymisation (RGPD) — la ligne utilisateur
    // n'est jamais physiquement supprimée, donc la ligne membre_projet
    // subsiste, pointant vers le compte anonymisé.
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_utilisateur', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Utilisateur $utilisateur;

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_projet', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Projet $projet;

    // « chef_projet » ou « membre » — commentaire repris de la migration.
    #[ORM\Column(length: 20, options: ['default' => 'membre', 'comment' => 'chef_projet ou membre (US1.2)'])]
    private string $role = 'membre';

    // Colonne DATETIME de la BDD ; type explicite requis (sans `type:`,
    // Doctrine inférerait « string » pour un DateTimeInterface).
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
