<?php

namespace App\Entity;

use App\Repository\UtilisateurRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Utilisateur : identifiant de connexion l'email, mot de passe haché, rôles
 * en colonne JSON exposés tels quels à la sécurité Symfony.
 */
#[ORM\Entity(repositoryClass: UtilisateurRepository::class)]
#[ORM\Table(name: 'utilisateur')]
// Nom d'index repris de la migration : sans lui, le diff le renommerait (hash Doctrine).
#[ORM\UniqueConstraint(name: 'uniq_utilisateur_email', columns: ['email'])]
class Utilisateur implements UserInterface, PasswordAuthenticatedUserInterface
{
    /**
     * Rôles globaux (colonne JSON) : MEMBRE, ADMIN. Le chef est un rôle par
     * projet (membre_projet.role), jamais un rôle global.
     */
    public const ROLE_MEMBRE = 'ROLE_MEMBRE';
    public const ROLE_ADMIN = 'ROLE_ADMIN';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    // Colonne "mot_de_passe" : jamais exposé via un getter.
    #[ORM\Column(length: 255)]
    private string $motDePasse;

    #[ORM\Column(length: 100)]
    private string $nom;

    #[ORM\Column(length: 100)]
    private string $prenom;

    #[ORM\Column(type: 'json')]
    private array $roles = [];

    // Type explicite requis : sans lui, Doctrine inférerait "string" pour un DateTimeInterface.
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeInterface $dateInscription;

    /**
     * Bloqué : login refusé (user_checker); un compte anonymisé (RGPD) est
     * aussi bloqué, double verrou au login.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    private bool $bloque = false;

    /**
     * Token "mot de passe oublié" (32 octets aléatoires hex, expiration 1 h,
     * usage unique) : les deux colonnes sont vidées après l'usage du lien.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $tokenReinitialisation = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateReinitialisationExpiration = null;

    /**
     * Validé par e-mail : défaut "validé" pour les comptes existants, seules
     * les nouvelles inscriptions démarrent non validées (confinement + purge).
     */
    #[ORM\Column(type: 'boolean', options: ['default' => 1])]
    private bool $valide = true;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateValidation = null;

    /**
     * Token de validation (32 octets aléatoires hex, usage unique) : vidé à la
     * validation, chaque renvoi en pose un nouveau (l'ancien lien expire).
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $tokenValidation = null;

    /**
     * Fin du délai de validation (date_inscription + "validation_delai_jours") :
     * fixée à l'inscription, JAMAIS prolongée par un renvoi.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateValidationExpiration = null;

    /**
     * Dernier renvoi de l'e-mail de validation : anti-spam, renvoi refusé tant
     * que le cooldown ("validation_renvoi_cooldown") n'est pas écoulé.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateDernierRenvoi = null;

    // Override de la fenetre d'alerte echeance (heures, 1-720) : NULL =
    // suivre la fenetre du projet (colonne projet.notification_fenetre_heures).
    #[ORM\Column(nullable: true)]
    private ?int $notificationFenetreHeures = null;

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

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /**
     * Hash du mot de passe, jamais affiché dans les templates.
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

    public function getNotificationFenetreHeures(): ?int
    {
        return $this->notificationFenetreHeures;
    }

    public function setNotificationFenetreHeures(?int $notificationFenetreHeures): static
    {
        $this->notificationFenetreHeures = $notificationFenetreHeures;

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
