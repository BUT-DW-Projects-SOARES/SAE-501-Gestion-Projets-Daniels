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

    /**
     * Compte validé par e-mail (inscription → e-mail de validation → lien
     * /valider/{token}). Un compte non validé est confiné sur la page
     * d'attente (listener « App\Security\ConfinementListener ») et supprimé
     * physiquement si son délai de validation expire (purge planifiée +
     * contrôle à l'accès).
     *
     * Défaut « validé » : les comptes créés avant ce parcours (démo, seed,
     * inscriptions de l'ancien flux) restent utilisables ; seules les
     * nouvelles inscriptions sont créées non validées
     * (SecurityController::register pose valide = false).
     *
     * Colonne TINYINT(1) de la BDD (idem bloque).
     */
    #[ORM\Column(type: 'boolean', options: ['default' => 1])]
    private bool $valide = true;

    /**
     * Date de validation du compte par le lien e-mail (usage unique).
     */
    // Colonne DATETIME de la BDD ; type explicite requis, idem dateInscription.
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateValidation = null;

    /**
     * Token de validation du compte : 32 octets aléatoires en hexadécimal,
     * usage unique. La colonne est vidée à la validation ; chaque renvoi
     * pose un nouveau token (l'ancien lien est alors invalide).
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $tokenValidation = null;

    /**
     * Fin du délai de validation : date_inscription + « validation_delai_jours »
     * (table « parametre », 14 j par défaut). Fixée à l'inscription et
     * JAMAIS prolongée par un renvoi — le compte vit au plus ce délai après
     * l'inscription, renvois ou non.
     */
    // Colonne DATETIME de la BDD ; type explicite requis, idem dateInscription.
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateValidationExpiration = null;

    /**
     * Date du dernier renvoi de l'e-mail de validation (anti-spam) : le
     * renvoi est refusé tant que « validation_renvoi_cooldown » (table
     * « parametre », 60 s par défaut) ne s'est pas écoulé depuis.
     */
    // Colonne DATETIME de la BDD ; type explicite requis, idem dateInscription.
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateDernierRenvoi = null;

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

    public function isValide(): bool
    {
        return $this->valide;
    }

    public function setValide(bool $valide): static
    {
        $this->valide = $valide;

        return $this;
    }

    public function getDateValidation(): ?\DateTimeImmutable
    {
        return $this->dateValidation;
    }

    public function setDateValidation(?\DateTimeImmutable $dateValidation): static
    {
        $this->dateValidation = $dateValidation;

        return $this;
    }

    public function getTokenValidation(): ?string
    {
        return $this->tokenValidation;
    }

    public function setTokenValidation(?string $tokenValidation): static
    {
        $this->tokenValidation = $tokenValidation;

        return $this;
    }

    public function getDateValidationExpiration(): ?\DateTimeImmutable
    {
        return $this->dateValidationExpiration;
    }

    public function setDateValidationExpiration(?\DateTimeImmutable $dateValidationExpiration): static
    {
        $this->dateValidationExpiration = $dateValidationExpiration;

        return $this;
    }

    public function getDateDernierRenvoi(): ?\DateTimeImmutable
    {
        return $this->dateDernierRenvoi;
    }

    public function setDateDernierRenvoi(?\DateTimeImmutable $dateDernierRenvoi): static
    {
        $this->dateDernierRenvoi = $dateDernierRenvoi;

        return $this;
    }
}
