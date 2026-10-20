<?php

namespace App\Entity;

use App\Repository\ColonneRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Colonne du kanban d'un projet (table "colonne"), FK possédée sur projet.
 * "ordre" est la position de la colonne dans le kanban (SMALLINT).
 */
#[ORM\Entity(repositoryClass: ColonneRepository::class)]
#[ORM\Table(name: 'colonne')]
#[ORM\Index(name: 'idx_colonne_projet', columns: ['id_projet'])]
class Colonne
{
    /**
     * Types de colonne: les compteurs (taches, retards, progressions)
     * s'appuient sur le type, pas sur le nom de la colonne.
     */
    public const TYPE_A_FAIRE = 'afaire';

    public const TYPE_EN_COURS = 'encours';

    public const TYPE_FIN = 'fin';

    public const TYPE_LIBRE = 'libre';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $nom;

    #[ORM\Column(length: 20, options: ['default' => 'libre'])]
    private string $type = 'libre';

    #[ORM\Column(type: 'smallint')]
    private int $ordre;

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $couleur = null;

    /**
     * Nom d'icône Bootstrap (ex. "bi-check-lg"), choisi à la création.
     */
    #[ORM\Column(length: 50, nullable: true)]
    private ?string $icone = null;

    // NOT NULL en base : dans l'ORM 3, nullable vaut true par défaut sans
    // l'option explicite.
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

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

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

    public function getIcone(): ?string
    {
        return $this->icone;
    }

    public function setIcone(?string $icone): static
    {
        $this->icone = $icone;

        return $this;
    }

    /**
     * Style inline de l'en-tête de la colonne : couleur en fond, texte au
     * contraste lisible (luminance), vide si pas de couleur (repli sur la
     * classe kb-tag--* de la tête, style commun au kanban et au dashboard).
     */
    public function styleEntete(): string
    {
        // Ne pas faire confiance au setter: hors format #rrggbb, pas de
        // style (repli sur la classe kb-tag--* de la tête).
        if (null === $this->couleur || !preg_match('/^#[0-9a-fA-F]{6}$/', $this->couleur)) {
            return '';
        }

        $hex = ltrim($this->couleur, '#');
        $luminance = 0.299 * hexdec(substr($hex, 0, 2))
            + 0.587 * hexdec(substr($hex, 2, 2))
            + 0.114 * hexdec(substr($hex, 4, 2));

        return 'background: ' . $this->couleur . '; color: ' . ($luminance >= 146 ? '#111' : '#fff');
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
