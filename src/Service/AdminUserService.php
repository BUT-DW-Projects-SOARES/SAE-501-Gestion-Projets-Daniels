<?php

namespace App\Service;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Actions d'administration des comptes (/admin/users) — blocage,
 * anonymisation RGPD, réinitialisation du mot de passe par e-mail.
 *
 * L'admin n'agit jamais sur le mot de passe lui-même (ni saisi, ni généré
 * affiché) : son action d'« réinitialisation » envoie l'e-mail de
 * réinitialisation et c'est l'utilisateur qui pose son nouveau mot de
 * passe via le lien du token.
 *
 * Anonymisation (suppression RGPD) : la ligne « utilisateur » est
 * conservée — toutes les FK vers « utilisateur » sont restrictives
 * (suppression physique bloquée en base ; cf. docblock d'anonymiser()) ;
 * e-mail unique non réutilisable, nom générique, mot de passe haché
 * aléatoire inutilisable, rôles vidés et compte bloqué (double verrou au
 * login).
 */
final class AdminUserService
{
    /**
     * Durée de validité du token de réinitialisation : 1 heure.
     */
    private const TOKEN_DUREE = '+1 hour';

    /**
     * L'expéditeur des e-mails de réinitialisation (en-tête « From » +
     * enveloppe SMTP) vient de la configuration de l'application
     * (AdminConfigService::effectiveMailFrom — « mail_from » en base, sinon
     * l'env APP_MAIL_FROM) : source unique de l'expéditeur (spec-admin-config).
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UtilisateurRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly AdminConfigService $config,
    ) {
    }

    /**
     * Bloque un compte : les nouveaux logins sont refusés par le
     * user_checker « App\Security\CompteChecker ».
     */
    public function bloquer(Utilisateur $admin, Utilisateur $cible): void
    {
        $this->verifierGardes($admin, $cible, 'bloqué');

        $cible->setBloque(true);
        $this->entityManager->flush();
    }

    /**
     * Débloque un compte : les logins sont de nouveau possibles.
     *
     * Refusé pour un compte supprimé (anonymisé, e-mail se terminant par
     * « @sae501.local ») : le double verrou d'anonymisation n'est pas
     * réversible.
     */
    public function debloquer(Utilisateur $admin, Utilisateur $cible): void
    {
        $this->verifierGardes($admin, $cible, 'bloqué');

        if (str_ends_with($cible->getEmail(), '@sae501.local')) {
            throw new AdminUserActionException('Un compte supprimé (anonymisé) ne peut pas être débloqué.');
        }

        $cible->setBloque(false);
        $this->entityManager->flush();
    }

    /**
     * « Suppression » d'un compte = anonymisation RGPD : la ligne est
     * conservée — toutes les FK vers « utilisateur » sont restrictives
     * (aucune clause ON DELETE : les FK createur l'étaient déjà depuis la
     * migration du socle, les 4 restantes — memberships,
     * tache.id_responsable, notifications, préférences — depuis la
     * migration Version20261019120000), la suppression physique est donc
     * bloquée en base — mais le compte n'est plus
     * identifiable ni connectable : e-mail unique non réutilisable
     * « supprime-{id}-{8 hex}@sae501.local » (le domaine .local est hors
     * scope des inscriptions réelles), nom générique, mot de passe haché
     * aléatoire inutilisable, rôles vidés, token de réinitialisation en
     * attente vidé (un lien valide ne doit pas survivre sur le compte
     * anonymisé) et compte bloqué.
     */
    public function anonymiser(Utilisateur $admin, Utilisateur $cible): void
    {
        $this->verifierGardes($admin, $cible, 'supprimé');

        // L'anonymisation est un état terminal : le listing ne propose plus
        // d'action sur un compte anonymisé, cette garde couvre le cas d'un
        // POST forgé sur sa ligne.
        if (str_ends_with($cible->getEmail(), '@sae501.local')) {
            throw new AdminUserActionException('Le compte est déjà supprimé (anonymisé).');
        }

        $id = $cible->getId();
        $cible
            ->setEmail(sprintf('supprime-%d-%s@sae501.local', $id, bin2hex(random_bytes(4))))
            ->setPrenom('Utilisateur')
            ->setNom('Supprimé')
            ->setMotDePasse($this->passwordHasher->hashPassword($cible, bin2hex(random_bytes(32))))
            ->setRoles([])
            ->setBloque(true)
            ->setTokenReinitialisation(null)
            ->setDateReinitialisationExpiration(null);

        $this->entityManager->flush();
    }

    /**
     * Action admin « réinitialiser » : envoie l'e-mail de
     * réinitialisation au compte (l'admin ne pose jamais le mot de passe).
     * Refusé si le compte cible est bloqué ou anonymisé (aucun e-mail
     * vers une adresse non connectable).
     *
     * La garde « dernier admin » ne s'applique pas ici volontairement
     * (aucune mutation des rôles, aucun effet de bord — AC 5) : seule la
     * garde « pas d'action sur soi » est conservée.
     */
    public function envoyerReinitialisation(Utilisateur $admin, Utilisateur $cible): void
    {
        if ($admin->getId() === $cible->getId()) {
            throw new AdminUserActionException('Vous ne pouvez pas agir sur votre propre compte.');
        }

        if ($cible->isBloque()) {
            throw new AdminUserActionException('Un compte bloqué ne peut pas recevoir d\'e-mail de réinitialisation.');
        }

        $this->genererTokenEtEnvoyer($cible);
    }

    /**
     * Auto-service « mot de passe oublié » : pose le token et envoie
     * l'e-mail de réinitialisation si le compte existe et est actif.
     *
     * Renvoie un booléen que le controller ignore volontairement : la
     * réponse à l'utilisateur est toujours générique (un compte inconnu,
     * bloqué ou un échec du mailer ne reçoivent pas d'e-mail et donnent
     * le même message — top 10 OWASP, aucune révélation d'existence de
     * compte).
     */
    public function demanderReinitialisation(string $email): bool
    {
        $user = $this->userRepository->findOneByEmail($email);

        if (null === $user || $user->isBloque()) {
            return false;
        }

        try {
            $this->genererTokenEtEnvoyer($user);
        } catch (AdminUserActionException) {
            // Échec du mailer : la réponse reste générique — le token
            // posé en base sans son lien n'est pas exploitable (il est
            // écrasé par le nouvel essai).
            return false;
        }

        return true;
    }

    /**
     * L'utilisateur d'un token de réinitialisation valide (existe, non
     * expiré — comparé à l'horloge de la base, compte non bloqué), sinon
     * null (token inconnu, déjà utilisé ou expiré, compte bloqué).
     */
    public function validerToken(string $token): ?Utilisateur
    {
        $user = $this->userRepository->findOneBy(['tokenReinitialisation' => $token]);

        if (null === $user
            || null === $user->getDateReinitialisationExpiration()
            || $user->getDateReinitialisationExpiration() < $this->maintenantBase()
            || $user->isBloque()) {
            return null;
        }

        return $user;
    }

    /**
     * Pose le nouveau mot de passe (hashé) et vide les colonnes du token :
     * le lien est à usage unique.
     */
    public function definirNouveauMotDePasse(Utilisateur $user, string $motDePasse): void
    {
        $user
            ->setMotDePasse($this->passwordHasher->hashPassword($user, $motDePasse))
            ->setTokenReinitialisation(null)
            ->setDateReinitialisationExpiration(null);

        $this->entityManager->flush();
    }

    /**
     * Gardes communes des actions bloquer/débloquer/supprimer : le dernier
     * administrateur de la plateforme ne peut être ni bloqué ni supprimé
     * (compté via countByRoles — jamais getRoles(), qui injecte le rôle
     * virtuel ROLE_USER), ni d'action sur son propre compte.
     */
    private function verifierGardes(Utilisateur $admin, Utilisateur $cible, string $actionRefusee): void
    {
        if (1 === $this->userRepository->countByRoles()[Utilisateur::ROLE_ADMIN]
            && in_array(Utilisateur::ROLE_ADMIN, $cible->getRoles(), true)) {
            throw new AdminUserActionException(sprintf('Le dernier administrateur ne peut pas être %s.', $actionRefusee));
        }

        if ($admin->getId() === $cible->getId()) {
            throw new AdminUserActionException('Vous ne pouvez pas agir sur votre propre compte.');
        }
    }

    /**
     * Pose le token (32 octets aléatoires en hexadécimal), l'expiration
     * (+1 h) et envoie l'e-mail de réinitialisation avec le lien absolu
     * vers la page « nouveau mot de passe ».
     *
     * Un échec du mailer est relancé en AdminUserActionException : le
     * chemin admin l'affiche en erreur de formulaire (pas de 500) et le
     * chemin auto-service la convertit en réponse générique.
     */
    private function genererTokenEtEnvoyer(Utilisateur $user): void
    {
        $token = bin2hex(random_bytes(32));

        $user
            ->setTokenReinitialisation($token)
            ->setDateReinitialisationExpiration(new \DateTimeImmutable(self::TOKEN_DUREE));

        $this->entityManager->flush();

        try {
            $this->mailer->send(
                (new TemplatedEmail())
                    ->subject('Réinitialisation de votre mot de passe — SAE501')
                    ->from($this->config->effectiveMailFrom())
                    ->to($user->getEmail())
                    ->textTemplate('emails/reset_password.txt.twig')
                    ->htmlTemplate('emails/reset_password.html.twig')
                    ->context([
                        'lien' => $this->urlGenerator->generate('app_security_reset_password', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
                    ]),
            );
        } catch (\Throwable $e) {
            throw new AdminUserActionException("L'envoi de l'e-mail a échoué, réessayez plus tard.", previous: $e);
        }
    }

    /**
     * L'horloge de la base (et non de l'application) : la comparaison
     * d'expiration reste correcte même si les horloges des deux machines
     * divergent (serveur d'application ≠ serveur de base de données).
     */
    private function maintenantBase(): \DateTimeImmutable
    {
        $reponse = $this->entityManager->getConnection()->fetchOne('SELECT NOW()');

        return \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $reponse);
    }
}
