<?php

namespace App\Entity;

use App\Repository\NotificationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Notification in-app d'un utilisateur (table "notification", en base depuis
 * la migration socle) : attribution de tâche ou alerte echeance, jamais de temps reel.
 */
#[ORM\Entity(repositoryClass: NotificationRepository::class)]
#[ORM\Table(name: 'notification')]
#[ORM\Index(name: 'idx_notification_utilisateur', columns: ['id_utilisateur'])]
#[ORM\Index(name: 'idx_notification_tache', columns: ['id_tache'])]
class Notification
{
    public const TYPE_ATTRIBUTION = 'attribution';

    public const TYPE_ECHEANCE_PROCHE = 'echeance_proche';

    public const TYPE_ECHEANCE_RETARD = 'echeance_retard';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // FK restrictive (RGPD) : le compte n'est jamais supprime physiquement.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_utilisateur', referencedColumnName: 'id', nullable: false)]
    private Utilisateur $utilisateur;

    // La tâche concernee : NULL seulement si elle a ete supprimee (cascade BDD).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_tache', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Tache $tache = null;

    // Type d'evenement (attribution, echeance_proche, echeance_retard).
    #[ORM\Column(length: 50)]
    private string $type;

    // Libelle lisible de la notification (VARCHAR(255) en base).
    #[ORM\Column(length: 255)]
    private string $contenu;

    // Lien relatif vers la carte kanban (ex. /home/kanban/projet-1#tache-ligne-3).
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $lien = null;

    // TINYINT(1) de la BDD : les notifications sont non lues a la creation.
    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    private bool $lue = false;

    // Type explicite requis : sans lui, Doctrine infererait "string" pour un DateTimeInterface.
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateCreation;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUtilisateur(): Utilisateur
    {
        return $this->utilisateur;
    }

    public function setUtilisateur(Utilisateur $utilisateur): static
    {
        $this->utilisateur = $utilisateur;

        return $this;
    }

    public function getTache(): ?Tache
    {
        return $this->tache;
    }

    public function setTache(?Tache $tache): static
    {
        $this->tache = $tache;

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

    public function getContenu(): string
    {
        return $this->contenu;
    }

    public function setContenu(string $contenu): static
    {
        $this->contenu = $contenu;

        return $this;
    }

    public function getLien(): ?string
    {
        return $this->lien;
    }

    public function setLien(?string $lien): static
    {
        $this->lien = $lien;

        return $this;
    }

    public function isLue(): bool
    {
        return $this->lue;
    }

    public function setLue(bool $lue): static
    {
        $this->lue = $lue;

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
}
