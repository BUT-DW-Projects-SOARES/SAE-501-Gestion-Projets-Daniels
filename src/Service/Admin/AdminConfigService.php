<?php

namespace App\Service\Admin;

use App\Entity\Parametre;
use App\Entity\Utilisateur;
use App\Repository\ParametreRepository;
use App\Service\Admin\Exception\AdminConfigException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\Dsn;

/**
 * Source unique de la configuration admin (/admin/config) : en base, jamais
 * dans les .env, le mot de passe SMTP est un secret write-only.
 */
final class AdminConfigService
{
    /**
     * Clés des réglages (colonne "cle" de la table "parametre").
     */
    public const CLE_MAIL_FROM = 'mail_from';
    public const CLE_LONGUEUR_MOT_DE_PASSE = 'password_min_length';
    public const CLE_ROLE_DEFAUT = 'default_register_role';
    public const CLE_NOM_PLATEFORME = 'platform_name';
    public const CLE_MAIL_HOST = 'mail_host';
    public const CLE_MAIL_PORT = 'mail_port';
    public const CLE_MAIL_USER = 'mail_user';
    public const CLE_MAIL_MOT_DE_PASSE = 'mail_password';
    public const CLE_COULEUR = 'mail_couleur';
    public const CLE_LOGO = 'mail_logo';
    public const CLE_ACCUEIL = 'mail_accueil';
    public const CLE_SIGNATURE = 'mail_signature';
    public const CLE_VALIDATION_DELAI = 'validation_delai_jours';
    public const CLE_VALIDATION_COOLDOWN = 'validation_renvoi_cooldown';
    public const CLE_THEME = 'theme';

    private const LONGUEUR_DEFAUT = 8;
    private const LONGUEUR_MIN = 4;
    private const LONGUEUR_MAX = 16;

    /**
     * Seuls les rôles globaux : le chef est un rôle par projet, l'admin ne
     * s'obtient pas à l'inscription.
     */
    private const ROLES_DEFAUT = [Utilisateur::ROLE_MEMBRE];

    private const NOM_DEFAUT = 'SAE501';

    private const VALIDATION_DELAI_DEFAUT = 14;
    private const VALIDATION_DELAI_MIN = 1;
    private const VALIDATION_DELAI_MAX = 90;
    private const VALIDATION_COOLDOWN_DEFAUT = 60;
    private const VALIDATION_COOLDOWN_MIN = 10;
    private const VALIDATION_COOLDOWN_MAX = 3600;

    /**
     * Le port 465 (TLS implicite) fait basculer le schème du transport en "smtps".
     */
    private const PORT_MIN = 1;
    private const PORT_MAX = 65535;
    private const PORT_DEFAUT = 587;
    private const PORT_TLS_IMPLICITE = 465;

    private const COULEUR_DEFAUT = '#3246a0';
    private const LOGO_DEFAUT = 'images/logo.png';
    private const ACCUEIL_DEFAUT = 'Bonjour,';

    /**
     * Secret write-only : jamais rendu (seule vue autorisée, maskedMailPassword()).
     */
    private const MOT_DE_PASSE_MASQUE = '••••';

    /**
     * Mode "sombre" : data-bs-theme posé sur le <body> (et non le <html>)
     * pour suivre les remplacements de page Turbo.
     */
    private const THEME_DEFAUT = 'clair';
    private const THEMES = ['clair', 'sombre'];

    /**
     * Longueur maximale d'une valeur (colonne "valeur" VARCHAR(512)).
     */
    private const VALEUR_MAX = 512;

    /**
     * @param string $defaultMailFrom expéditeur par défaut (env APP_MAIL_FROM)
     * @param string $mailerDsn       transport e-mail (env MAILER_DSN)
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ParametreRepository $parametreRepository,
        private readonly MailerInterface $mailer,
        private readonly string $defaultMailFrom,
        private readonly string $mailerDsn,
    ) {
    }

    public function getValue(string $cle, ?string $defaut = null): ?string
    {
        $parametre = $this->parametreRepository->findByCle($cle);

        return null !== $parametre ? $parametre->getValeur() : $defaut;
    }

    public function setValue(string $cle, string $valeur): void
    {
        $this->setValues([$cle => $valeur]);
    }

    /**
     * Toutes les valeurs sont validées avant la moindre écriture : une valeur refusée n'en laisse aucune en base.
     *
     * @param array<string, string> $valeurs clé de réglage => valeur
     */
    public function setValues(array $valeurs): void
    {
        foreach ($valeurs as $cle => $valeur) {
            // Secret SMTP : conservé tel quel (espaces compris), les autres valeurs sont trimmées.
            $valeurs[$cle] = self::CLE_MAIL_MOT_DE_PASSE === $cle ? $valeur : trim($valeur);
        }

        foreach ($valeurs as $cle => $valeur) {
            $this->valider($cle, $valeur);
        }

        foreach ($valeurs as $cle => $valeur) {
            $parametre = $this->parametreRepository->findByCle($cle);

            if (null === $parametre) {
                $parametre = (new Parametre())->setCle($cle);
                $this->entityManager->persist($parametre);
            }

            $parametre->setValeur($valeur);
        }

        $this->entityManager->flush();
    }

    public function effectiveMailFrom(): string
    {
        return (string) $this->getValue(self::CLE_MAIL_FROM, $this->defaultMailFrom);
    }

    public function effectivePasswordMinLength(): int
    {
        return (int) $this->getValue(self::CLE_LONGUEUR_MOT_DE_PASSE, (string) self::LONGUEUR_DEFAUT);
    }

    public function effectiveValidationDelaiJours(): int
    {
        return (int) $this->getValue(self::CLE_VALIDATION_DELAI, (string) self::VALIDATION_DELAI_DEFAUT);
    }

    public function effectiveValidationRenvoiCooldown(): int
    {
        return (int) $this->getValue(self::CLE_VALIDATION_COOLDOWN, (string) self::VALIDATION_COOLDOWN_DEFAUT);
    }

    /**
     * Jamais ROLE_ADMIN : repli sur ROLE_MEMBRE si la base contient une valeur non autorisée.
     */
    public function effectiveDefaultRegisterRole(): string
    {
        $role = $this->getValue(self::CLE_ROLE_DEFAUT, Utilisateur::ROLE_MEMBRE);

        return in_array($role, self::ROLES_DEFAUT, true) ? (string) $role : Utilisateur::ROLE_MEMBRE;
    }

    public function effectivePlatformName(): string
    {
        return (string) $this->getValue(self::CLE_NOM_PLATEFORME, self::NOM_DEFAUT);
    }

    public function effectiveMailHost(): string
    {
        $hote = trim((string) $this->getValue(self::CLE_MAIL_HOST, ''));

        if ('' !== $hote) {
            return $hote;
        }

        $dsn = $this->dsnEnv();

        return null !== $dsn && 'null' !== $dsn->getScheme() ? $dsn->getHost() : '';
    }

    public function effectiveMailPort(): int
    {
        $port = (string) $this->getValue(self::CLE_MAIL_PORT, '');

        if ('' !== $port && ctype_digit($port)) {
            return (int) $port;
        }

        return $this->dsnEnv()?->getPort() ?? self::PORT_DEFAUT;
    }

    public function effectiveMailUser(): string
    {
        $utilisateur = trim((string) $this->getValue(self::CLE_MAIL_USER, ''));

        if ('' !== $utilisateur) {
            return $utilisateur;
        }

        return (string) ($this->dsnEnv()?->getUser() ?? '');
    }

    /**
     * Secret write-only : se pose sur /admin/config, ne se relit jamais.
     */
    public function maskedMailPassword(): string
    {
        return self::MOT_DE_PASSE_MASQUE;
    }

    public function connexionSmtpEnregistree(): bool
    {
        return '' !== trim((string) $this->getValue(self::CLE_MAIL_HOST, ''));
    }

    /**
     * Contient le mot de passe : usage interne (construction du transport), jamais un rendu.
     */
    public function effectiveMailerDsn(): string
    {
        if (!$this->connexionSmtpEnregistree()) {
            return trim($this->mailerDsn);
        }

        $port = $this->effectiveMailPort();
        $utilisateur = $this->effectiveMailUser();
        $motDePasse = (string) $this->getValue(self::CLE_MAIL_MOT_DE_PASSE, '');

        $identifiants = '';
        if ('' !== $utilisateur) {
            $identifiants = rawurlencode($utilisateur);
            if ('' !== $motDePasse) {
                $identifiants .= ':'.rawurlencode($motDePasse);
            }
            $identifiants .= '@';
        }

        // Port 465 : TLS implicite ("smtps"), sinon "smtp" (STARTTLS).
        return sprintf(
            '%s://%s%s:%d',
            self::PORT_TLS_IMPLICITE === $port ? 'smtps' : 'smtp',
            $identifiants,
            $this->effectiveMailHost(),
            $port,
        );
    }

    public function effectiveCouleur(): string
    {
        return (string) $this->getValue(self::CLE_COULEUR, self::COULEUR_DEFAUT);
    }

    public function effectiveLogo(): string
    {
        return (string) $this->getValue(self::CLE_LOGO, self::LOGO_DEFAUT);
    }

    public function effectiveAccueil(): string
    {
        return (string) $this->getValue(self::CLE_ACCUEIL, self::ACCUEIL_DEFAUT);
    }

    public function effectiveSignature(): string
    {
        return (string) $this->getValue(self::CLE_SIGNATURE, sprintf('L\'équipe %s', $this->effectivePlatformName()));
    }

    public function effectiveTheme(): string
    {
        $theme = $this->getValue(self::CLE_THEME, self::THEME_DEFAUT);

        return in_array($theme, self::THEMES, true) ? (string) $theme : self::THEME_DEFAUT;
    }

    /**
     * Masque le mot de passe avant tout rendu (aucun identifiant ne fuite).
     */
    public function maskedMailerDsn(): string
    {
        $dsn = $this->effectiveMailerDsn();

        if (str_starts_with($dsn, 'null:')) {
            return 'envoi désactivé';
        }

        return preg_replace('~^([^:]+://[^:/@]+):[^@]*@~', '$1:***@', $dsn) ?? $dsn;
    }

    /**
     * DSN parsée; null si le contenu d'env n'est pas exploitable (failover).
     */
    private function dsnEnv(): ?Dsn
    {
        try {
            return Dsn::fromString(trim($this->mailerDsn));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Destination bornée au compte de l'admin connecté : pas de vecteur open-relay.
     */
    public function sendTestEmail(string $to): void
    {
        try {
            $this->mailer->send(
                (new TemplatedEmail())
                    ->subject("Test d'envoi d'e-mail")
                    ->from($this->effectiveMailFrom())
                    ->to($to)
                    ->textTemplate('emails/test.txt.twig')
                    ->htmlTemplate('emails/test.html.twig'),
            );
        } catch (\Throwable $e) {
            throw new AdminConfigException("L'envoi de l'e-mail a échoué, réessayez plus tard.", previous: $e);
        }
    }

    private function valider(string $cle, string $valeur): void
    {
        switch ($cle) {
            case self::CLE_MAIL_FROM:
                if ('' === $valeur) {
                    throw new AdminConfigException("Saisissez l'adresse d'expédition des e-mails.");
                }
                if (false === filter_var($valeur, FILTER_VALIDATE_EMAIL)) {
                    throw new AdminConfigException(sprintf('"%s" n\'est pas une adresse e-mail valide.', $valeur));
                }
                break;

            case self::CLE_LONGUEUR_MOT_DE_PASSE:
                if ('' === $valeur) {
                    throw new AdminConfigException('Saisissez la longueur minimale du mot de passe.');
                }
                if (!ctype_digit($valeur)) {
                    throw new AdminConfigException('La longueur minimale du mot de passe doit être un nombre de caractères.');
                }
                $longueur = (int) $valeur;
                if ($longueur < self::LONGUEUR_MIN || $longueur > self::LONGUEUR_MAX) {
                    throw new AdminConfigException(sprintf(
                        'La longueur minimale du mot de passe doit être comprise entre %d et %d caractères.',
                        self::LONGUEUR_MIN,
                        self::LONGUEUR_MAX,
                    ));
                }
                break;

            case self::CLE_ROLE_DEFAUT:
                if ('' === $valeur) {
                    throw new AdminConfigException('Choisissez le rôle par défaut des inscriptions.');
                }
                if (!in_array($valeur, self::ROLES_DEFAUT, true)) {
                    throw new AdminConfigException('Le rôle par défaut ne peut être que membre.');
                }
                break;

            case self::CLE_VALIDATION_DELAI:
                if ('' === $valeur) {
                    throw new AdminConfigException('Saisissez le délai de validation du compte.');
                }
                if (!ctype_digit($valeur)) {
                    throw new AdminConfigException('Le délai de validation doit être un nombre de jours.');
                }
                $delai = (int) $valeur;
                if ($delai < self::VALIDATION_DELAI_MIN || $delai > self::VALIDATION_DELAI_MAX) {
                    throw new AdminConfigException(sprintf(
                        'Le délai de validation doit être compris entre %d et %d jours.',
                        self::VALIDATION_DELAI_MIN,
                        self::VALIDATION_DELAI_MAX,
                    ));
                }
                break;

            case self::CLE_VALIDATION_COOLDOWN:
                if ('' === $valeur) {
                    throw new AdminConfigException('Saisissez le délai entre deux renvois.');
                }
                if (!ctype_digit($valeur)) {
                    throw new AdminConfigException('Le délai entre deux renvois doit être un nombre de secondes.');
                }
                $cooldown = (int) $valeur;
                if ($cooldown < self::VALIDATION_COOLDOWN_MIN || $cooldown > self::VALIDATION_COOLDOWN_MAX) {
                    throw new AdminConfigException(sprintf(
                        'Le délai entre deux renvois doit être compris entre %d et %d secondes.',
                        self::VALIDATION_COOLDOWN_MIN,
                        self::VALIDATION_COOLDOWN_MAX,
                    ));
                }
                break;

            case self::CLE_NOM_PLATEFORME:
                if ('' === $valeur) {
                    throw new AdminConfigException('Saisissez le nom de la plateforme.');
                }
                break;

            case self::CLE_MAIL_HOST:
                // Vide : désactive la connexion en base, repli sur l'env MAILER_DSN.
                if ('' !== $valeur && 1 !== preg_match('/^[a-z0-9.\-]+$/i', $valeur)) {
                    throw new AdminConfigException(sprintf('"%s" n\'est pas une adresse de serveur SMTP valide.', $valeur));
                }
                break;

            case self::CLE_MAIL_PORT:
                if ('' === $valeur) {
                    throw new AdminConfigException('Saisissez le port du serveur SMTP.');
                }
                if (!ctype_digit($valeur)) {
                    throw new AdminConfigException('Le port du serveur SMTP doit être un nombre.');
                }
                $port = (int) $valeur;
                if ($port < self::PORT_MIN || $port > self::PORT_MAX) {
                    throw new AdminConfigException(sprintf(
                        'Le port du serveur SMTP doit être compris entre %d et %d.',
                        self::PORT_MIN,
                        self::PORT_MAX,
                    ));
                }
                break;

            // Utilisateur optionnel (relais sans authentification); mot de passe :
            // secret write-only, jamais affiché ni journalisé.
            case self::CLE_MAIL_USER:
            case self::CLE_MAIL_MOT_DE_PASSE:
                break;

            case self::CLE_THEME:
                if ('' === $valeur) {
                    throw new AdminConfigException('Choisissez le thème de l\'application.');
                }
                if (!in_array($valeur, self::THEMES, true)) {
                    throw new AdminConfigException('Le thème doit être "clair" ou "sombre".');
                }
                break;

            case self::CLE_COULEUR:
                if (1 !== preg_match('/^#[0-9a-fA-F]{6}$/', $valeur)) {
                    throw new AdminConfigException(sprintf('"%s" n\'est pas une couleur hexadécimale (#rrggbb).', $valeur));
                }
                // RGAA 3.2 / WCAG 1.4.3: le texte des bandeaux et des boutons est posé en #f5f5f5 sur cette
                // couleur, un contraste < 4.5:1 la rend illisible (le défaut d'origine #0d6efd échouait).
                if (self::ratioContraste($valeur, '#f5f5f5') < 4.5) {
                    throw new AdminConfigException('Cette couleur est trop claire: le contraste avec le texte des bandeaux et des boutons passe sous 4,5:1. Choisissez une teinte plus foncée (par exemple #3246a0).');
                }
                // En thème sombre les liens sont éclaircis de 40 % de blanc,
                // le contraste avec le fond de page #1b222e doit rester lisible.
                $lienSombre = self::melangeHex($valeur, '#ffffff', 0.4);
                if (self::ratioContraste($lienSombre, '#1b222e') < 4.5) {
                    throw new AdminConfigException('Cette couleur est trop foncée: les liens du thème sombre passeraient sous 4,5:1 sur le fond de page. Choisissez une teinte plus claire.');
                }
                break;

            case self::CLE_LOGO:
                if ('' === $valeur) {
                    throw new AdminConfigException('Saisissez le logo de la plateforme.');
                }
                break;

            case self::CLE_ACCUEIL:
                if ('' === $valeur) {
                    throw new AdminConfigException('Saisissez le texte d\'accueil de l\'e-mail.');
                }
                break;

            case self::CLE_SIGNATURE:
                if ('' === $valeur) {
                    throw new AdminConfigException('Saisissez la signature de l\'e-mail.');
                }
                break;
        }

        if (mb_strlen($valeur) > self::VALEUR_MAX) {
            throw new AdminConfigException(sprintf('La valeur du réglage ne peut pas dépasser %d caractères.', self::VALEUR_MAX));
        }
    }

    /**
     * Mélange de deux couleurs hexadécimales: partB de B, le reste de A (sRGB,
     * comme color-mix du CSS du thème sombre).
     */
    private static function melangeHex(string $couleurA, string $couleurB, float $partB): string
    {
        $hex = '';
        for ($i = 0; $i < 3; $i++) {
            $canal = (1 - $partB) * hexdec(substr($couleurA, 1 + 2 * $i, 2)) + $partB * hexdec(substr($couleurB, 1 + 2 * $i, 2));
            $hex .= strtoupper(str_pad(dechex(round($canal)), 2, '0', STR_PAD_LEFT));
        }

        return '#' . $hex;
    }

    /**
     * Ratio de contraste WCAG 2.x entre deux couleurs hexadécimales (#rrggbb).
     */
    private static function ratioContraste(string $couleurA, string $couleurB): float
    {
        $luminanceA = self::luminanceRelative($couleurA);
        $luminanceB = self::luminanceRelative($couleurB);

        return (max($luminanceA, $luminanceB) + 0.05) / (min($luminanceA, $luminanceB) + 0.05);
    }

    /**
     * Luminance relative WCAG 2.x d'une couleur hexadécimale.
     */
    private static function luminanceRelative(string $couleur): float
    {
        $luminance = 0.0;
        $poids = [0.2126, 0.7152, 0.0722];
        for ($i = 0; $i < 3; $i++) {
            $canal = hexdec(substr($couleur, 1 + 2 * $i, 2)) / 255;
            $canal = $canal <= 0.04045 ? $canal / 12.92 : (($canal + 0.055) / 1.055) ** 2.4;
            $luminance += $poids[$i] * $canal;
        }

        return $luminance;
    }
}
