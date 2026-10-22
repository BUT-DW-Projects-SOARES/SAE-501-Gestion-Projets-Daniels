<?php

namespace App\Service\Admin;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use App\Service\Admin\Exception\AdminUserActionException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * L'admin ne pose jamais le mot de passe (e-mail + lien de token); la "suppression" est une
 * anonymisation, les FK restrictives vers utilisateur interdisant le DELETE.
 */
final class AdminUserService
{
    private const TOKEN_DUREE = '+1 hour';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UtilisateurRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly AdminConfigService $config,
    ) {
    }

    public function bloquer(Utilisateur $admin, Utilisateur $cible): void
    {
        $this->verifierGardes($admin, $cible, 'bloqué');

        $cible->setBloque(true);
        $this->entityManager->flush();
    }

    /**
     * Refusé pour un compte anonymisé : le double verrou d'anonymisation est irréversible.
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
     * Les FK restrictives (aucune clause ON DELETE) interdisent le DELETE : la ligne reste mais
     * n'est plus identifiable ni connectable (e-mail @sae501.local hors scope des inscriptions).
     */
    public function anonymiser(Utilisateur $admin, Utilisateur $cible): void
    {
        $this->verifierGardes($admin, $cible, 'supprimé');

        // L'anonymisation est un état terminal : cette garde couvre un POST forgé sur sa ligne.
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
     * La garde "dernier admin" ne s'applique pas (aucune mutation des rôles).
     * Seule la garde "pas d'action sur soi" est conservée.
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
     * Réponse toujours générique (OWASP : aucune révélation d'existence de compte).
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
            // Le token posé sans son e-mail n'est pas exploitable : écrasé au prochain essai.
            return false;
        }

        return true;
    }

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

    public function definirNouveauMotDePasse(Utilisateur $user, string $motDePasse): void
    {
        $user
            ->setMotDePasse($this->passwordHasher->hashPassword($user, $motDePasse))
            ->setTokenReinitialisation(null)
            ->setDateReinitialisationExpiration(null);

        $this->entityManager->flush();
    }

    /**
     * Compté via countByRoles : getRoles() injecte le rôle virtuel ROLE_USER.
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

    private function genererTokenEtEnvoyer(Utilisateur $user): void
    {
        $token = bin2hex(random_bytes(32));

        // Expiration evaluee sur l'horloge de la base, comme maintenantBase() :
        // l'app est en UTC, la session MySQL en CEST, un DATETIME sans fuseau
        // evalue par l'horloge PHP serait decale de 2 h et toujours "expire".
        $user
            ->setTokenReinitialisation($token)
            ->setDateReinitialisationExpiration($this->maintenantBase()->modify(self::TOKEN_DUREE));

        $this->entityManager->flush();

        try {
            $this->mailer->send(
                (new TemplatedEmail())
                    ->subject('Réinitialisation de votre mot de passe (SAE501)')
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
     * Horloge de la base : correcte même si les horloges des deux machines divergent.
     */
    private function maintenantBase(): \DateTimeImmutable
    {
        $reponse = $this->entityManager->getConnection()->fetchOne('SELECT NOW()');

        return \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $reponse);
    }
}
