<?php

namespace App\Entity;

use App\Repository\InvitationProjetRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Invitation par e-mail à un projet : jeton unique, rôle invité, expiration.
 */
#[ORM\Entity(repositoryClass: InvitationProjetRepository::class)]
#[ORM\Table(name: 'invitation_projet')]
// Noms d'index repris de la migration : sans eux, le diff les renommerait (hash Doctrine).
#[ORM\UniqueConstraint(name: 'uniq_invitation_token', columns: ['token'])]
#[ORM\Index(name: 'idx_invitation_projet', columns: ['id_projet'])]
#[ORM\Index(name: 'idx_invitation_invite_par', columns: ['id_invite_par'])]
class InvitationProjet
{
    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_ACCEPTEE = 'acceptee';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // La suppression du projet emporte ses invitations (CASCADE du schéma).
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_projet', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Projet $projet;

    // FK sans clause ON DELETE : la " suppression " d'un utilisateur est une
    // anonymisation (RGPD), un compte référencé n'est jamais purgé, la ligne subsiste.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'id_invite_par', referencedColumnName: 'id', nullable: false)]
    private Utilisateur $invitePar;

    #[ORM\Column(length: 180)]
    private string $emailInvite;

    // 32 octets aléatoires en hex, usage unique (validation à l'acceptation).
    #[ORM\Column(length: 64)]
    private string $token;

    #[ORM\Column(length: 20, options: ['default' => 'membre'])]
    private string $role = 'membre';

    #[ORM\Column(length: 20, options: ['default' => 'en_attente'])]
    private string $statut = self::STATUT_EN_ATTENTE;

    // Type explicite requis : sans lui, Doctrine inférerait " string " pour un DateTimeInterface.
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateCreation;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateExpiration;

    public function getId(): ?int
    {
        return $this->id;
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

    public function getInvitePar(): Utilisateur
    {
        return $this->invitePar;
    }

    public function setInvitePar(Utilisateur $invitePar): static
    {
        $this->invitePar = $invitePar;

        return $this;
    }

    public function getEmailInvite(): string
    {
        return $this->emailInvite;
    }

    public function setEmailInvite(string $emailInvite): static
    {
        $this->emailInvite = $emailInvite;

        return $this;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function setToken(string $token): static
    {
        $this->token = $token;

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

    public function getStatut(): string
    {
        return $this->statut;
    }

    public function setStatut(string $statut): static
    {
        $this->statut = $statut;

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

    public function getDateExpiration(): \DateTimeInterface
    {
        return $this->dateExpiration;
    }

    public function setDateExpiration(\DateTimeInterface $dateExpiration): static
    {
        $this->dateExpiration = $dateExpiration;

        return $this;
    }
}
