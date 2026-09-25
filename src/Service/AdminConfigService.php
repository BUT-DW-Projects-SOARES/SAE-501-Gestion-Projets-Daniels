<?php

namespace App\Service;

use App\Entity\Parametre;
use App\Entity\Utilisateur;
use App\Repository\ParametreRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\Dsn;

/**
 * Configuration de l'application (/admin/config) — source unique de la
 * configuration (spec-admin-config).
 *
 * Chaque réglage est persisté dans la table clé/valeur « parametre » ;
 * sa valeur effective = la valeur en base si elle existe, sinon le défaut
 * d'env/config (une seule couche de surcharge — l'écriture va en base,
 * jamais dans les .env). Les valeurs sont validées ici (bornes, rôles,
 * e-mail, nom) et refusées en AdminConfigException, que le controller
 * affiche en erreur de formulaire.
 *
 * Les réglages n'affectent que les inscriptions/réinitialisations FUTURES
 * et la config e-mail : aucun compte existant n'est modifié.
 *
 * La connexion SMTP (serveur, port, utilisateur, mot de passe), le thème
 * de l'application (mode clair/sombre) et l'apparence (couleur principale,
 * logo, accueil et signature de l'e-mail) sont également réglables ici ;
 * le mot de passe SMTP est un secret write-only (« maskedMailPassword() »
 * est la seule vue autorisée).
 */
final class AdminConfigService
{
    /**
     * Clés des réglages (colonne « cle » de la table « parametre »).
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

    /**
     * Longueur minimale du mot de passe : défaut 8, bornes 4–16.
     */
    private const LONGUEUR_DEFAUT = 8;
    private const LONGUEUR_MIN = 4;
    private const LONGUEUR_MAX = 16;

    /**
     * Rôles proposés au rôle par défaut des inscriptions : membre ou chef
     * de projet — jamais ROLE_ADMIN (un admin ne s'obtient pas à
     * l'inscription).
     */
    private const ROLES_DEFAUT = [Utilisateur::ROLE_MEMBRE, Utilisateur::ROLE_CHEF_PROJET];

    /**
     * Nom de la plateforme quand « platform_name » est absent de la base.
     */
    private const NOM_DEFAUT = 'SAE501';

    /**
     * Validation du compte à l'inscription : délai de validation en jours
     * (défaut 14, bornes 1–90) et cooldown de renvoi de l'e-mail en
     * secondes (défaut 60, bornes 10–3600).
     */
    private const VALIDATION_DELAI_DEFAUT = 14;
    private const VALIDATION_DELAI_MIN = 1;
    private const VALIDATION_DELAI_MAX = 90;
    private const VALIDATION_COOLDOWN_DEFAUT = 60;
    private const VALIDATION_COOLDOWN_MIN = 10;
    private const VALIDATION_COOLDOWN_MAX = 3600;

    /**
     * Bornes du port SMTP (1–65535) et port proposé quand aucun réglage ni
     * env n'en donne. Le port 465 (TLS implicite) fait basculer le schème
     * de la connexion construite en « smtps ».
     */
    private const PORT_MIN = 1;
    private const PORT_MAX = 65535;
    private const PORT_DEFAUT = 587;
    private const PORT_TLS_IMPLICITE = 465;

    /**
     * Apparence par défaut quand les clés correspondantes sont absentes de
     * la base : couleur principale des formulaires (et de l'e-mail), logo
     * (topbar + e-mail) et texte d'accueil de l'e-mail. La signature par
     * défaut dépend du nom de plateforme : « L'équipe {nom} ».
     */
    private const COULEUR_DEFAUT = '#0d6efd';
    private const LOGO_DEFAUT = 'images/logo.png';
    private const ACCUEIL_DEFAUT = 'Bonjour,';

    /**
     * Tout ce qui reste visible du mot de passe SMTP : secret write-only,
     * jamais rendu (« maskedMailPassword() »).
     */
    private const MOT_DE_PASSE_MASQUE = '••••';

    /**
     * Thème de l'application : les deux modes autorisés (« clair » et
     * « sombre ») et le mode par défaut quand « theme » est absent de la
     * base. Le mode « sombre » pose « data-bs-theme="dark" » sur <body>
     * (attribut natif Bootstrap 5 ; posé sur le <body> — et non le
     * <html> — pour suivre les remplacements de page Turbo) et les
     * variables « page » / « surface » d'« app.css » ; les deux modes
     * basculent le fond, le texte et les surfaces de l'app.
     */
    private const THEME_DEFAUT = 'clair';
    private const THEMES = ['clair', 'sombre'];

    /**
     * Longueur maximale d'une valeur (colonne « valeur » VARCHAR(512)).
     */
    private const VALEUR_MAX = 512;

    /**
     * @param string $defaultMailFrom expéditeur par défaut (paramètre
     *                                « app.mail_from », env APP_MAIL_FROM)
     * @param string $mailerDsn       transport e-mail (paramètre
     *                                « app.mailer_dsn », env MAILER_DSN) —
     *                                affiché masqué sur /admin/config
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ParametreRepository $parametreRepository,
        private readonly MailerInterface $mailer,
        private readonly string $defaultMailFrom,
        private readonly string $mailerDsn,
    ) {
    }

    /**
     * La valeur enregistrée du réglage (null si la clé est absente de la
     * table « parametre »), repliée sur le défaut donné.
     */
    public function getValue(string $cle, ?string $defaut = null): ?string
    {
        $parametre = $this->parametreRepository->findByCle($cle);

        return null !== $parametre ? $parametre->getValeur() : $defaut;
    }

    /**
     * Enregistre un réglage (upsert : la ligne est créée ou mise à jour —
     * enregistrer deux fois la même clé ne crée aucun doublon). La valeur
     * est validée avant l'écriture ; refusée, rien n'est persisté.
     */
    public function setValue(string $cle, string $valeur): void
    {
        $this->setValues([$cle => $valeur]);
    }

    /**
     * Enregistre plusieurs réglages d'un coup : toutes les valeurs sont
     * validées avant la moindre écriture (par exemple la paire
     * sécurité — longueur minimale + rôle par défaut — où une valeur
     * refusée ne doit laisser aucune des deux en base).
     *
     * @param array<string, string> $valeurs clé de réglage => valeur
     */
    public function setValues(array $valeurs): void
    {
        foreach ($valeurs as $cle => $valeur) {
            // Le mot de passe SMTP est un secret : conservé tel quel (ses
            // espaces en font partie), les autres valeurs perdent leurs
            // espaces de bord.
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

    /**
     * Expéditeur effectif des e-mails : « mail_from » en base, sinon
     * l'expéditeur par défaut (env APP_MAIL_FROM). Posé en en-tête « From »
     * (qui pilote aussi l'enveloppe SMTP quand aucun header Sender n'est
     * posé).
     */
    public function effectiveMailFrom(): string
    {
        return (string) $this->getValue(self::CLE_MAIL_FROM, $this->defaultMailFrom);
    }

    /**
     * Longueur minimale effective du mot de passe : « password_min_length »
     * en base, sinon 8 — réellement appliquée à l'inscription ET à la
     * réinitialisation.
     */
    public function effectivePasswordMinLength(): int
    {
        return (int) $this->getValue(self::CLE_LONGUEUR_MOT_DE_PASSE, (string) self::LONGUEUR_DEFAUT);
    }

    /**
     * Délai de validation du compte à l'inscription, en jours (« validation_delai_jours » en base, sinon 14).
     */
    public function effectiveValidationDelaiJours(): int
    {
        return (int) $this->getValue(self::CLE_VALIDATION_DELAI, (string) self::VALIDATION_DELAI_DEFAUT);
    }

    /**
     * Cooldown de renvoi de l'e-mail de validation, en secondes (« validation_renvoi_cooldown » en base, sinon 60).
     */
    public function effectiveValidationRenvoiCooldown(): int
    {
        return (int) $this->getValue(self::CLE_VALIDATION_COOLDOWN, (string) self::VALIDATION_COOLDOWN_DEFAUT);
    }

    /**
     * Rôle par défaut effectif des inscriptions : « default_register_role »
     * en base, sinon ROLE_MEMBRE. Jamais ROLE_ADMIN (repli sur ROLE_MEMBRE
     * si la base contient une valeur non autorisée) : un admin ne s'obtient
     * pas à l'inscription.
     */
    public function effectiveDefaultRegisterRole(): string
    {
        $role = $this->getValue(self::CLE_ROLE_DEFAUT, Utilisateur::ROLE_MEMBRE);

        return in_array($role, self::ROLES_DEFAUT, true) ? (string) $role : Utilisateur::ROLE_MEMBRE;
    }

    /**
     * Nom de la plateforme effectif : « platform_name » en base, sinon
     * « SAE501 » — suffixe du <title> et signature de l'e-mail de
     * réinitialisation (fonction Twig « platform_name() »).
     */
    public function effectivePlatformName(): string
    {
        return (string) $this->getValue(self::CLE_NOM_PLATEFORME, self::NOM_DEFAUT);
    }

    /**
     * Serveur SMTP effectif : « mail_host » en base, sinon le serveur de
     * l'env MAILER_DSN parsée (vide pour un transport non SMTP comme
     * « null://null ») — pré-remplissage du formulaire de connexion.
     */
    public function effectiveMailHost(): string
    {
        $hote = trim((string) $this->getValue(self::CLE_MAIL_HOST, ''));

        if ('' !== $hote) {
            return $hote;
        }

        $dsn = $this->dsnEnv();

        return null !== $dsn && 'null' !== $dsn->getScheme() ? $dsn->getHost() : '';
    }

    /**
     * Port SMTP effectif : « mail_port » en base, sinon le port de l'env
     * MAILER_DSN parsée, sinon 587.
     */
    public function effectiveMailPort(): int
    {
        $port = (string) $this->getValue(self::CLE_MAIL_PORT, '');

        if ('' !== $port && ctype_digit($port)) {
            return (int) $port;
        }

        return $this->dsnEnv()?->getPort() ?? self::PORT_DEFAUT;
    }

    /**
     * Utilisateur SMTP effectif : « mail_user » en base, sinon l'utilisateur
     * de l'env MAILER_DSN parsée (vide = connexion sans authentification).
     */
    public function effectiveMailUser(): string
    {
        $utilisateur = trim((string) $this->getValue(self::CLE_MAIL_USER, ''));

        if ('' !== $utilisateur) {
            return $utilisateur;
        }

        return (string) ($this->dsnEnv()?->getUser() ?? '');
    }

    /**
     * Le mot de passe SMTP affiché : toujours « •••• ». C'est un secret
     * write-only — on peut le poser sur /admin/config, jamais le relire ;
     * ceci est la seule vue autorisée.
     */
    public function maskedMailPassword(): string
    {
        return self::MOT_DE_PASSE_MASQUE;
    }

    /**
     * La connexion SMTP est-elle réglée en base (« mail_host » présent) ?
     * Sans ce réglage, les envois utilisent le transport de l'env
     * MAILER_DSN (ConfigurableMailerTransport).
     */
    public function connexionSmtpEnregistree(): bool
    {
        return '' !== trim((string) $this->getValue(self::CLE_MAIL_HOST, ''));
    }

    /**
     * Connexion e-mail effective complète (scheme://user:pass@host:port)
     * utilisée à l'envoi : les réglages de la base s'ils existent, sinon
     * l'env MAILER_DSN telle quelle. Attention : contrairement à
     * « maskedMailerDsn() », le mot de passe y figure — usage interne
     * uniquement (construction du transport), jamais un rendu.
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

        // Port 465 : TLS implicite (« smtps »), sinon « smtp » (STARTTLS).
        return sprintf(
            '%s://%s%s:%d',
            self::PORT_TLS_IMPLICITE === $port ? 'smtps' : 'smtp',
            $identifiants,
            $this->effectiveMailHost(),
            $port,
        );
    }

    /**
     * Couleur principale effective : « mail_couleur » en base, sinon
     * #0d6efd — pilote le thème des formulaires (variable CSS
     * « --couleur-principale ») et l'en-tête/liens de l'e-mail.
     */
    public function effectiveCouleur(): string
    {
        return (string) $this->getValue(self::CLE_COULEUR, self::COULEUR_DEFAUT);
    }

    /**
     * Logo effectif (URL ou chemin d'asset) : « mail_logo » en base, sinon
     * images/logo.png — topbar et en-tête de l'e-mail.
     */
    public function effectiveLogo(): string
    {
        return (string) $this->getValue(self::CLE_LOGO, self::LOGO_DEFAUT);
    }

    /**
     * Texte d'accueil effectif du corps de l'e-mail : « mail_accueil » en
     * base, sinon « Bonjour, ».
     */
    public function effectiveAccueil(): string
    {
        return (string) $this->getValue(self::CLE_ACCUEIL, self::ACCUEIL_DEFAUT);
    }

    /**
     * Signature effective du corps de l'e-mail : « mail_signature » en
     * base, sinon « L'équipe {nom de plateforme} ».
     */
    public function effectiveSignature(): string
    {
        return (string) $this->getValue(self::CLE_SIGNATURE, sprintf('L\'équipe %s', $this->effectivePlatformName()));
    }

    /**
     * Thème de l'application effectif : « theme » en base, sinon « clair ».
     * Deux modes réels : « clair » = fond clair + texte sombre + composants
     * Bootstrap clairs ; « sombre » = fond sombre + texte clair + composants
     * sombres (le layout pose data-bs-theme sur <body>).
     * Jamais une valeur hors liste (repli sur « clair » si la base en
     * contient une) : appliqué aux pages de l'app (layout).
     */
    public function effectiveTheme(): string
    {
        $theme = $this->getValue(self::CLE_THEME, self::THEME_DEFAUT);

        return in_array($theme, self::THEMES, true) ? (string) $theme : self::THEME_DEFAUT;
    }

    /**
     * Connexion e-mail (effective : réglages en base, sinon env
     * MAILER_DSN) en lecture seule pour l'écran /admin/config : mot de
     * passe masqué (« smtps://u:***@h:465 »), ou « envoi désactivé » pour
     * le transport null (aucun identifiant ne fuite).
     */
    public function maskedMailerDsn(): string
    {
        $dsn = $this->effectiveMailerDsn();

        if (str_starts_with($dsn, 'null:')) {
            return 'envoi désactivé';
        }

        // Masque le mot de passe du userinfo (scheme://user:pass@host:port).
        return preg_replace('~^([^:]+://[^:/@]+):[^@]*@~', '$1:***@', $dsn) ?? $dsn;
    }

    /**
     * L'env MAILER_DSN parsée (repli de la connexion), ou null si le
     * contenu du fichier d'environnement n'est pas une DSN exploitable
     * (syntaxe failover…).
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
     * E-mail de test (« config_mail_test ») : un message unique envoyé au
     * compte de l'admin connecté, avec l'expéditeur effectif et la gueule
     * de l'e-mail de la configuration (accueil, logo, couleur, signature).
     * Aucune adresse de destination libre (pas de vecteur open-relay). Un
     * échec du mailer est relancé en AdminConfigException (le controller
     * l'affiche en erreur de formulaire, pas de 500).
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

    /**
     * Valide la valeur d'un réglage (borne, rôle, e-mail, nom) — refuse en
     * AdminConfigException, sans effet de bord.
     */
    private function valider(string $cle, string $valeur): void
    {
        switch ($cle) {
            case self::CLE_MAIL_FROM:
                if ('' === $valeur) {
                    throw new AdminConfigException("Saisissez l'adresse d'expédition des e-mails.");
                }
                if (false === filter_var($valeur, FILTER_VALIDATE_EMAIL)) {
                    throw new AdminConfigException(sprintf('« %s » n\'est pas une adresse e-mail valide.', $valeur));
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
                    throw new AdminConfigException('Le rôle par défaut ne peut être que membre ou chef de projet.');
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
                // Vide : pas de connexion SMTP enregistrée — les envois
                // repassent sur le transport de l'env MAILER_DSN (repli du
                // transport effectif). Non vide : adresse de serveur.
                if ('' !== $valeur && 1 !== preg_match('/^[a-z0-9.\-]+$/i', $valeur)) {
                    throw new AdminConfigException(sprintf('« %s » n\'est pas une adresse de serveur SMTP valide.', $valeur));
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

            // L'utilisateur SMTP est optionnel (relais sans authentification)
            // et le mot de passe est un secret write-only : aucune règle de
            // forme (jamais affiché, jamais journalisé).
            case self::CLE_MAIL_USER:
            case self::CLE_MAIL_MOT_DE_PASSE:
                break;

            case self::CLE_THEME:
                if ('' === $valeur) {
                    throw new AdminConfigException('Choisissez le thème de l\'application.');
                }
                if (!in_array($valeur, self::THEMES, true)) {
                    throw new AdminConfigException('Le thème doit être « clair » ou « sombre ».');
                }
                break;

            case self::CLE_COULEUR:
                if (1 !== preg_match('/^#[0-9a-fA-F]{6}$/', $valeur)) {
                    throw new AdminConfigException(sprintf('« %s » n\'est pas une couleur hexadécimale (#rrggbb).', $valeur));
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
}
