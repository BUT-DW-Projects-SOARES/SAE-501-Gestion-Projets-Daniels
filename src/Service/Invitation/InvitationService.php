<?php

namespace App\Service\Invitation;

use App\Entity\InvitationProjet;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\InvitationProjetRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\UtilisateurRepository;
use App\Service\Admin\AdminConfigService;
use App\Service\Projet\ProjetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Invitations par e-mail (jeton unique, expiration) et acceptation : le compte
 * invité devient MembreProjet avec le rôle choisi à l'invitation.
 */
final class InvitationService
{
    /** Durée de validité d'une invitation : 7 jours. */
    public const DUREE_VALIDITE_JOURS = 7;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InvitationProjetRepository $invitationRepository,
        private readonly MembreProjetRepository $membreProjetRepository,
        private readonly UtilisateurRepository $utilisateurRepository,
        private readonly AdminConfigService $config,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Inviter un e-mail : la ligne n'est persistée que si l'envoi réussit
     * (échec du mailer = pas de ligne, envoi renvoyable).
     */
    public function inviter(Projet $projet, Utilisateur $invitePar, string $email, string $role): void
    {
        // Compte anonymisé (RGPD) : adresse morte, refus avant tout le reste.
        if (str_ends_with($email, '@sae501.local')) {
            throw new InvitationActionException('Cette adresse e-mail est invalide.');
        }

        if (null !== $this->invitationRepository->findEnAttenteEmail($projet->getId(), $email)) {
            throw new InvitationActionException(sprintf('%s est déjà invitée au projet.', $email));
        }

        // L'e-mail existe en compte et est déjà membre : rien à inviter.
        $compte = $this->utilisateurRepository->findOneByEmail($email);

        if (null !== $compte && null !== $this->membreProjetRepository->findMembre($projet->getId(), $compte->getId())) {
            throw new InvitationActionException(sprintf('%s est déjà membre du projet.', $email));
        }

        $token = bin2hex(random_bytes(32));
        $maintenant = new \DateTimeImmutable();
        $expiration = $maintenant->modify(sprintf('+%d days', self::DUREE_VALIDITE_JOURS));

        if (!$this->envoyer($projet, $invitePar, $email, $role, $token, $expiration)) {
            throw new InvitationActionException("L'e-mail d'invitation n'a pas pu être envoyé. Réessayez.", true);
        }

        $invitation = new InvitationProjet();
        $invitation->setProjet($projet);
        $invitation->setInvitePar($invitePar);
        $invitation->setEmailInvite($email);
        $invitation->setToken($token);
        $invitation->setRole($role);
        $invitation->setDateCreation($maintenant);
        $invitation->setDateExpiration($expiration);

        $this->entityManager->persist($invitation);
        $this->entityManager->flush();
    }

    /**
     * Acceptation : re-vérifications complètes (statut, expiration, e-mail,
     * adhésion), réclamation atomique du jeton, ligne MembreProjet créée.
     */
    public function accepter(InvitationProjet $invitation, Utilisateur $utilisateur): void
    {
        if (InvitationProjet::STATUT_EN_ATTENTE !== $invitation->getStatut()) {
            throw new InvitationActionException('Cette invitation a déjà été utilisée.');
        }

        if ($invitation->getDateExpiration() < new \DateTimeImmutable()) {
            throw new InvitationActionException("L'invitation est expirée.");
        }

        // Comparaison insensible à la casse (l'acceptation est liée à l'adresse).
        if (0 !== strcasecmp($utilisateur->getEmail(), $invitation->getEmailInvite())) {
            throw new InvitationActionException('Cette invitation a été envoyée à une autre adresse e-mail.');
        }

        if (null !== $this->membreProjetRepository->findMembre($invitation->getProjet()->getId(), $utilisateur->getId())) {
            throw new InvitationActionException('Ce compte est déjà membre du projet.');
        }

        // Réclamation atomique du jeton : le POST concurrent, deuxième, ne
        // trouve plus la ligne en_attente et est refusé.
        $maj = $this->entityManager
            ->createQuery('UPDATE App\Entity\InvitationProjet i SET i.statut = :acceptee WHERE i.token = :token AND i.statut = :enAttente')
            ->setParameter('acceptee', InvitationProjet::STATUT_ACCEPTEE)
            ->setParameter('token', $invitation->getToken())
            ->setParameter('enAttente', InvitationProjet::STATUT_EN_ATTENTE)
            ->execute();

        if (1 !== $maj) {
            throw new InvitationActionException('Cette invitation a déjà été utilisée.');
        }

        // L'entité suit la réclamation faite en BDD (usage unique).
        $invitation->setStatut(InvitationProjet::STATUT_ACCEPTEE);

        $membre = new MembreProjet();
        $membre->setUtilisateur($utilisateur);
        $membre->setProjet($invitation->getProjet());
        $membre->setRole($invitation->getRole());
        $membre->setDateAjout(new \DateTimeImmutable());

        $this->entityManager->persist($membre);
        $this->entityManager->flush();
    }

    /**
     * Envoi de l'e-mail d'invitation (lien /invitation/{token}, usage unique).
     * False si le mailer échoue, jamais de 500.
     */
    private function envoyer(Projet $projet, Utilisateur $invitePar, string $email, string $role, string $token, \DateTimeInterface $expiration): bool
    {
        try {
            $this->mailer->send(
                (new TemplatedEmail())
                    ->subject(sprintf('Invitation au projet %s (SAE501)', $projet->getNom()))
                    ->from($this->config->effectiveMailFrom())
                    ->to($email)
                    ->textTemplate('emails/invitation_projet.txt.twig')
                    ->htmlTemplate('emails/invitation_projet.html.twig')
                    ->context([
                        'projet' => $projet->getNom(),
                        'inviteur' => $invitePar->getPrenom() . ' ' . $invitePar->getNom(),
                        'role' => ProjetService::ROLE_CHEF_PROJET === $role ? 'chef de projet' : 'membre',
                        'lien' => $this->urlGenerator->generate('app_invitation_accept', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
                        'expiration' => $expiration->format('d/m/Y'),
                    ]),
            );
        // Uniquement les échecs de transport : les erreurs de programmation
        // (template manquant, config cassée) remontent.
        } catch (TransportExceptionInterface) {
            return false;
        }

        return true;
    }
}
