<?php

namespace App\Entity;

use App\Repository\PreferenceNotificationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Preference de notification d'un utilisateur par type d'evenement (table
 * "preference_notification", en base depuis la migration bonus) : le couple
 * (utilisateur, type_evenement) est unique au niveau application.
 */
#[ORM\Entity(repositoryClass: PreferenceNotificationRepository::class)]
#[ORM\Table(name: 'preference_notification')]
#[ORM\Index(name: 'idx_preference_notification_utilisateur', columns: ['id_utilisateur'])]
class PreferenceNotification
{
    public const EVENEMENT_ATTRIBUTION = 'attribution';

    public const EVENEMENT_ECHEANCE = 'echeance';

    public const CANAL_IN_APP = 'in_app';

    public const CANAL_EMAIL = 'email';

    public const CANAL_DES_DEUX = 'les_deux';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // FK restrictive (RGPD) : le compte n'est jamais supprime physiquement.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_utilisateur', referencedColumnName: 'id', nullable: false)]
    private Utilisateur $utilisateur;

    // Type d'evenement (attribution, echeance) : un reglage couvre les deux alertes echeance.
    #[ORM\Column(length: 50)]
    private string $typeEvenement;

    // Canal (in_app, email, les_deux) : le defaut BDD est les_deux.
    #[ORM\Column(length: 20, options: ['default' => self::CANAL_DES_DEUX])]
    private string $canal = self::CANAL_DES_DEUX;

    // TINYINT(1) de la BDD : une preference est active par defaut.
    #[ORM\Column(type: 'boolean', options: ['default' => 1])]
    private bool $actif = true;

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

    public function getTypeEvenement(): string
    {
        return $this->typeEvenement;
    }

    public function setTypeEvenement(string $typeEvenement): static
    {
        $this->typeEvenement = $typeEvenement;

        return $this;
    }

    public function getCanal(): string
    {
        return $this->canal;
    }

    public function setCanal(string $canal): static
    {
        $this->canal = $canal;

        return $this;
    }

    public function isActif(): bool
    {
        return $this->actif;
    }

    public function setActif(bool $actif): static
    {
        $this->actif = $actif;

        return $this;
    }
}
