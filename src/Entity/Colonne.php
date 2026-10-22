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
     * Style inline de l'en-tête de la colonne: couleur en fond, texte au
     * meilleur contraste (blanc ou #111, luminance WCAG). Vide si pas de
     * couleur (repli sur la classe kb-tag--* de la tête, kanban et dashboard).
     */
    public function styleEntete(): string
    {
        // Ne pas faire confiance au setter: hors format #rrggbb, pas de
        // style (repli sur la classe kb-tag--* de la tête).
        if (null === $this->couleur || !preg_match('/^#[0-9a-fA-F]{6}$/', $this->couleur)) {
            return '';
        }

        // Luminance WCAG 2.x: un seuil de luminance simple est faux pour les
        // verts et cyans de luminance moyenne (le blanc y passait sous 3:1).
        $luminance = static function (string $hex): float {
            $somme = 0.0;
            foreach ([0.2126, 0.7152, 0.0722] as $i => $poids) {
                $canal = hexdec(substr($hex, 2 * $i, 2)) / 255;
                $canal = $canal <= 0.04045 ? $canal / 12.92 : (($canal + 0.055) / 1.055) ** 2.4;
                $somme += $poids * $canal;
            }

            return $somme;
        };

        $fond = $luminance(ltrim($this->couleur, '#'));
        $sombre = $luminance('111111');
        $blanc = 1.05 / ($fond + 0.05);
        $noir = (max($fond, $sombre) + 0.05) / (min($fond, $sombre) + 0.05);

        return 'background: ' . $this->couleur . '; color: ' . ($blanc >= $noir ? '#fff' : '#111');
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
