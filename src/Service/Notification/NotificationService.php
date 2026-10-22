<?php

namespace App\Service\Notification;

use App\Entity\Notification;
use App\Entity\PreferenceNotification;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\NotificationRepository;
use App\Repository\PreferenceNotificationRepository;
use App\Service\Admin\AdminConfigService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Point d'entrée unique de création des notifications (CAP-7) : ligne in-app
 * + e-mail selon les préférences de l'utilisateur, dédupliquée par
 * (utilisateur, tache, type), échec de transport jamais fatal.
 */
final class NotificationService
{
    /** Bornes de la fenêtre d'alerte (heures) : projet et override utilisateur. */
    public const FENETRE_MIN = 1;

    public const FENETRE_MAX = 720;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NotificationRepository $notificationRepository,
        private readonly PreferenceNotificationRepository $preferenceRepository,
        private readonly AdminConfigService $config,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Attribution de tâche : l'auto-assignation (acteur = responsable) ne
     * notifie personne ; les hooks TacheService filtrent avant l'appel.
     *
     * @return bool Une ligne et/ou un e-mail a été émis
     */
    public function notifierAttribution(Tache $tache, Utilisateur $responsable, Utilisateur $acteur): bool
    {
        if ($responsable->getId() === $acteur->getId()) {
            return false;
        }

        return $this->notifier($tache, $responsable, Notification::TYPE_ATTRIBUTION, $acteur);
    }

    /**
     * Alerte échéance (echeance_proche ou echeance_retard) : un seul des deux
     * par tâche à une exécution donnée, décision du balayage de la commande.
     *
     * @return bool Une ligne et/ou un e-mail a été émis
     */
    public function notifierEcheance(Tache $tache, Utilisateur $responsable, string $type): bool
    {
        return $this->notifier($tache, $responsable, $type);
    }

    /**
     * Canaux effectifs d'un événement : aucune ligne de préférence = actif,
     * canal les_deux ; actif = 0 ou canal non inclus = ni ligne ni e-mail.
     * Utilisé par la commande (dry-run) pour lister l'émettable réel.
     *
     * @return array{inApp: bool, email: bool}
     */
    public function canauxActifs(Utilisateur $utilisateur, string $evenement): array
    {
        $preference = $this->preferenceRepository->findOneUtilisateurType($utilisateur->getId(), $evenement);

        if (null === $preference || !$preference->isActif()) {
            return null === $preference
                ? ['inApp' => true, 'email' => true]
                : ['inApp' => false, 'email' => false];
        }

        return match ($preference->getCanal()) {
            PreferenceNotification::CANAL_IN_APP => ['inApp' => true, 'email' => false],
            PreferenceNotification::CANAL_EMAIL => ['inApp' => false, 'email' => true],
            default => ['inApp' => true, 'email' => true],
        };
    }

    /**
     * @return bool Une ligne et/ou un e-mail a été émis
     */
    private function notifier(Tache $tache, Utilisateur $destinataire, string $type, ?Utilisateur $acteur = null): bool
    {
        $evenement = Notification::TYPE_ATTRIBUTION === $type
            ? PreferenceNotification::EVENEMENT_ATTRIBUTION
            : PreferenceNotification::EVENEMENT_ECHEANCE;

        $canaux = $this->canauxActifs($destinataire, $evenement);

        if (!$canaux['inApp'] && !$canaux['email']) {
            return false;
        }

        // Une notification par (utilisateur, tache, type) : contrôle d'existence
        // avant insertion, l'alerte déjà posée couvre les deux canaux.
        if ($this->notificationRepository->existePour($tache->getId(), $type, $destinataire->getId())) {
            return false;
        }

        if ($canaux['inApp']) {
            // Ligne posée avant l'envoi : un échec de transport ne la perd pas.
            $notification = new Notification();
            $notification->setUtilisateur($destinataire);
            $notification->setTache($tache);
            $notification->setType($type);
            $notification->setContenu($this->contenu($tache, $type, $acteur));
            $notification->setLien($this->lien($tache));
            $notification->setDateCreation(new \DateTimeImmutable());
            $this->entityManager->persist($notification);
            $this->entityManager->flush();
        }

        if ($canaux['email']) {
            $this->envoyer($tache, $destinataire, $type, $acteur);
        }

        return true;
    }

    /**
     * Libellé in-app (VARCHAR(255) en base) : borné pour éviter l'overflow
     * sur une tâche ou un projet au nom long.
     */
    private function contenu(Tache $tache, string $type, ?Utilisateur $acteur = null): string
    {
        $titre = $tache->getTitre();
        $projet = $tache->getColonne()->getProjet()->getNom();
        // L'attribuant est l'acteur de l'assignation (le createur de la tache
        // n'a pas forcement fait l'assignation, ex. re-attribution).
        $attribuant = $acteur ?? $tache->getCreateur();

        $contenu = match ($type) {
            Notification::TYPE_ATTRIBUTION => sprintf(
                'Tâche « %s » attribuée par %s (projet %s)',
                $titre,
                $attribuant->getPrenom().' '.$attribuant->getNom(),
                $projet,
            ),
            Notification::TYPE_ECHEANCE_PROCHE => sprintf(
                'Échéance de la tâche « %s » le %s (projet %s)',
                $titre,
                $tache->getDateEcheance()->format('d/m/Y'),
                $projet,
            ),
            default => sprintf(
                'La tâche « %s » est en retard (échéance %s, projet %s)',
                $titre,
                $tache->getDateEcheance()->format('d/m/Y'),
                $projet,
            ),
        };

        return mb_substr($contenu, 0, 255);
    }

    /**
     * Lien vers la carte kanban (route app_kanban_projet + ancre carte),
     * généré par le routeur : base path porté en prod, host en CLI (DEFAULT_URI).
     */
    private function lien(Tache $tache): string
    {
        return $this->urlGenerator
            ->generate('app_kanban_projet', ['id' => $tache->getColonne()->getProjet()->getId()])
            . '#tache-ligne-' . $tache->getId();
    }

    /**
     * Envoi au pattern invitation (TemplatedEmail txt+html, effectiveMailFrom,
     * lien absolu) : false sur échec de transport, jamais de 500.
     */
    private function envoyer(Tache $tache, Utilisateur $destinataire, string $type, ?Utilisateur $acteur = null): bool
    {
        // Adresse morte d'un compte anonymisé (RGPD) : pas d'envoi.
        if (str_ends_with($destinataire->getEmail(), '@sae501.local')) {
            return false;
        }

        $projet = $tache->getColonne()->getProjet();

        try {
            $email = (new TemplatedEmail())
                ->subject(match ($type) {
                    Notification::TYPE_ATTRIBUTION => sprintf('Tâche attribuée : %s (SAE501)', $tache->getTitre()),
                    Notification::TYPE_ECHEANCE_PROCHE => sprintf('Échéance proche : %s (SAE501)', $tache->getTitre()),
                    default => sprintf('Échéance dépassée : %s (SAE501)', $tache->getTitre()),
                })
                ->from($this->config->effectiveMailFrom())
                ->to($destinataire->getEmail())
                // Un seul appel context() : un second appel le remplacerait
                // (les templates echeance reutilisent titre, projet, lien).
                ->context([
                    'titre' => $tache->getTitre(),
                    'projet' => $projet->getNom(),
                    'echeance' => null !== $tache->getDateEcheance() ? $tache->getDateEcheance()->format('d/m/Y') : '',
                    'acteur' => ($acteur ?? $tache->getCreateur())->getPrenom().' '.($acteur ?? $tache->getCreateur())->getNom(),
                    'proche' => Notification::TYPE_ECHEANCE_PROCHE === $type,
                    'lien' => $this->urlGenerator->generate('app_kanban_projet', ['id' => $projet->getId()], UrlGeneratorInterface::ABSOLUTE_URL).'#tache-ligne-'.$tache->getId(),
                ]);

            if (Notification::TYPE_ATTRIBUTION === $type) {
                $email
                    ->textTemplate('emails/notification_attribution.txt.twig')
                    ->htmlTemplate('emails/notification_attribution.html.twig');
            } else {
                $email
                    ->textTemplate('emails/notification_echeance.txt.twig')
                    ->htmlTemplate('emails/notification_echeance.html.twig');
            }

            $this->mailer->send($email);
        // Uniquement les échecs de transport : les erreurs de programmation
        // (template manquant, config cassée) remontent.
        } catch (TransportExceptionInterface) {
            return false;
        }

        return true;
    }
}
