<?php

namespace App\Command;

use App\Entity\Notification;
use App\Entity\PreferenceNotification;
use App\Entity\Tache;
use App\Repository\NotificationRepository;
use App\Repository\TacheRepository;
use App\Service\Notification\NotificationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Balayage quotidien des alertes échéance (cron Plesk) : echeance_proche dans
 * la fenêtre effective du responsable, echeance_retard au-delà ; one-shot par
 * (tâche, type) via le service, dry-run possible.
 */
#[AsCommand(
    name: 'app:notify-echeances',
    description: "Émet les alertes d'échéance (proche ou dépassée) des tâches qui ont un responsable",
)]
final class NotifyEcheancesCommand extends Command
{
    public function __construct(
        private readonly TacheRepository $tacheRepository,
        private readonly NotificationRepository $notificationRepository,
        private readonly NotificationService $notificationService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Liste les alertes qui seraient émises sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = new \DateTimeImmutable();

        $alertes = [];

        foreach ($this->tacheRepository->findPourAlertesEcheance() as $tache) {
            $type = $this->typeAlerte($tache, $now);

            if (null === $type) {
                continue;
            }

            // Émettable réel (dry-run fidèle) : déjà notifiée ou canaux coupés = rien.
            $canaux = $this->notificationService->canauxActifs($tache->getResponsable(), PreferenceNotification::EVENEMENT_ECHEANCE);

            if (
                $this->notificationRepository->existePour($tache->getId(), $type, $tache->getResponsable()->getId())
                || (!$canaux['inApp'] && !$canaux['email'])
            ) {
                continue;
            }

            $alertes[] = [$tache, $type];
        }

        if ((bool) $input->getOption('dry-run')) {
            $io->writeln(sprintf('%d alerte(s) serait(eraient) émise(s) (dry-run : rien n\'est écrit).', count($alertes)));

            foreach ($alertes as [$tache, $type]) {
                $responsable = $tache->getResponsable();
                $io->writeln(sprintf(
                    ' - %s : tâche « %s » (id %d) vers %s %s (projet %s)',
                    $type,
                    $tache->getTitre(),
                    $tache->getId(),
                    $responsable->getPrenom(),
                    $responsable->getNom(),
                    $tache->getColonne()->getProjet()->getNom(),
                ));
            }

            return Command::SUCCESS;
        }

        $emises = 0;

        foreach ($alertes as [$tache, $type]) {
            if ($this->notificationService->notifierEcheance($tache, $tache->getResponsable(), $type)) {
                ++$emises;
            }
        }

        if (0 === $emises) {
            $io->writeln('Aucune alerte à émettre.');
        } else {
            $io->success(sprintf('%d alerte(s) émise(s).', $emises));
        }

        return Command::SUCCESS;
    }

    /**
     * Type d'alerte d'une tâche à l'instant $now : echeance_retard si dépassée,
     * echeance_proche si l'échéance tombe dans la fenêtre effective du
     * responsable (override utilisateur, sinon fenêtre du projet), sinon rien.
     */
    private function typeAlerte(Tache $tache, \DateTimeImmutable $now): ?string
    {
        $echeance = $tache->getDateEcheance();

        if ($echeance < $now) {
            return Notification::TYPE_ECHEANCE_RETARD;
        }

        // Responsable garanti par la requête de balayage (responsable IS NOT NULL).
        $responsable = $tache->getResponsable();
        $fenetre = $responsable->getNotificationFenetreHeures()
            ?? $tache->getColonne()->getProjet()->getNotificationFenetreHeures();

        return $echeance <= $now->modify('+'.$fenetre.' hours')
            ? Notification::TYPE_ECHEANCE_PROCHE
            : null;
    }
}
