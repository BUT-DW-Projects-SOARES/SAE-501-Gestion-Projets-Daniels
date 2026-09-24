<?php

namespace App\Entity;

use App\Repository\UtilisateurRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Utilisateur de l'application (table « utilisateur » du schéma BDD).
 *
 * L'identifiant de connexion est l'email ; le mot de passe est stocké
 * haché (hasher « auto » configuré dans security.yaml). Les rôles sont
 * conservés en colonne JSON et exposés tels quels à la sécurité Symfony.
 */
#[ORM\Entity(repositoryClass: UtilisateurRepository::class)]
#[ORM\Table(name: 'utilisateur')]
// Nom d'index repris de la migration commitée : sans lui, le diff
// proposerait le renommage vers un nom haché de Doctrine.
#[ORM\UniqueConstraint(name: 'uniq_utilisateur_email', columns: ['email'])]
class Utilisateur implements UserInterface, PasswordAuthenticatedUserInterface
{
    /**
     * Rôles applicatifs (colonne JSON « roles ») :
     * - ROLE_MEMBRE      : utilise l'application (comptes créés à l'inscription)
     * - ROLE_CHEF_PROJET : gère son tableau de projet
     * - ROLE_ADMIN       : gère l'ensemble de l'application (section /admin)
     */
    public const ROLE_MEMBRE = 'ROLE_MEMBRE';
    public const ROLE_CHEF_PROJET = 'ROLE_CHEF_PROJET';
    public const ROLE_ADMIN = 'ROLE_ADMIN';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    // Colonne « mot_de_passe » : jamais exposé via un getter.
    #[ORM\Column(length: 255)]
    private string $motDePasse;

    #[ORM\Column(length: 100)]
    private string $nom;

    #[ORM\Column(length: 100)]
    private string $prenom;

    /**
     * Rôles Symfony sous forme de tableau (colonne JSON), ex.
     * ["ROLE_ADMIN"], ["ROLE_CHEF_PROJET"], ["ROLE_MEMBRE"].
     */
    #[ORM\Column(type: 'json')]
    private array $roles = [];

    // Colonne DATETIME de la BDD ; type explicite requis (sans `type:`,
    // Doctrine inférerait « string » pour un DateTimeInterface).
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateInscription;

    /**
     * Compte bloqué par un admin (login refusé par le user_checker
     * « App\Security\CompteChecker »). Un compte anonymisé
     * (suppression RGPD) est aussi bloqué : double verrou au login.
     *
     * Colonne TINYINT(1) de la BDD (le type boolean de DBAL 4 rend
     * « TINYINT » sans la largeur d'affichage, équivalent fonctionnel).
     */
    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    private bool $bloque = false;

    /**
     * Token « mot de passe oublié » : 32 octets aléatoires en
     * hexadécimal, expiration 1 h, usage unique — les deux colonnes
     * sont vidées après l'usage du lien de réinitialisation.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $tokenReinitialisation = null;

    // Expiration du token de réinitialisation (colonne DATETIME de la
    // BDD ; type explicite requis, idem dateInscription).
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateReinitialisationExpiration = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function setMotDePasse(string $motDePasse): static
    {
        $this->motDePasse = $motDePasse;

        return $this;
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

    public function getPrenom(): string
    {
        return $this->prenom;
    }

    public function setPrenom(string $prenom): static
    {
        $this->prenom = $prenom;

        return $this;
    }

    public function getRoles(): array
    {
        // Garantit au moins un rôle : Symfony attend un tableau non vide.
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_values(array_unique($roles));
    }

    /**
     * Identifiant de connexion : l'email (unique).
     */
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /**
     * Mot de passe haché — utilisé par le hasher/comparateur de la sécurité,
     * jamais affiché dans les templates.
     */
    public function getPassword(): string
    {
        return $this->motDePasse;
    }

    /**
     * Rien à effacer : le hash n'est pas conservé en mémoire hors base.
     */
    public function eraseCredentials(): void
    {
    }

    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    public function getDateInscription(): \DateTimeInterface
    {
        return $this->dateInscription;
    }

    public function setDateInscription(\DateTimeInterface $dateInscription): static
    {
        $this->dateInscription = $dateInscription;

        return $this;
    }

    public function isBloque(): bool
    {
        return $this->bloque;
    }

    public function setBloque(bool $bloque): static
    {
        $this->bloque = $bloque;

        return $this;
    }

    public function getTokenReinitialisation(): ?string
    {
        return $this->tokenReinitialisation;
    }

    public function setTokenReinitialisation(?string $tokenReinitialisation): static
    {
        $this->tokenReinitialisation = $tokenReinitialisation;

        return $this;
    }

    public function getDateReinitialisationExpiration(): ?\DateTimeImmutable
    {
        return $this->dateReinitialisationExpiration;
    }

    public function setDateReinitialisationExpiration(?\DateTimeImmutable $dateReinitialisationExpiration): static
    {
        $this->dateReinitialisationExpiration = $dateReinitialisationExpiration;

        return $this;
    }
}
