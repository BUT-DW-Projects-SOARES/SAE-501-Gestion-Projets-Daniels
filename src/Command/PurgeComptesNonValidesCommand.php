<?php

namespace App\Command;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Purge des comptes non validés expirés (spec-validation-compte) : les
 * comptes créés à l'inscription mais jamais validés par e-mail dans le délai
 * (date_validation_expiration passée) sont supprimés physiquement — purge
 * RGPD des inscriptions non confirmées (compte confiné, jamais utilisé :
 * aucune donnée liée, aucune FK restrictive).
 *
 * Commande planifiée (cron — entrée documentée dans deploy/purge-cron.sh) ;
 * le contrôle à l'accès (« App\Security\CompteChecker » +
 * « App\Security\ConfinementListener ») n'en est que le secours. Après purge,
 * le lien de validation et le renvoi ne sont plus possibles (compte
 * inexistant) : il faut se réinscrire.
 */
#[AsCommand(
    name: 'app:purge-comptes-non-valides',
    description: 'Supprime les comptes non validés dont le délai de validation est expiré',
)]
final class PurgeComptesNonValidesCommand extends Command
{
    /**
     * Comptes visés : non validés, avec un délai de validation fixé et
     * expiré. L'horloge est celle de la base (NOW(), idem
     * AdminUserService) : la comparaison reste correcte même si les
     * horloges des deux machines divergent.
     */
    private const CONDITION = 'valide = 0 AND date_validation_expiration IS NOT NULL AND date_validation_expiration < NOW()';

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Liste les comptes supprimables sans rien supprimer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $connection = $this->entityManager->getConnection();

        if ((bool) $input->getOption('dry-run')) {
            $emails = $connection->fetchFirstColumn('SELECT email FROM utilisateur WHERE '.self::CONDITION.' ORDER BY id');

            $io->writeln(sprintf('%d compte(s) non validé(s) expiré(s) seraient supprimés (dry-run : rien n\'est supprimé).', count($emails)));

            foreach ($emails as $email) {
                $io->writeln(sprintf(' - %s', (string) $email));
            }

            return Command::SUCCESS;
        }

        $supprimes = (int) $connection->executeStatement('DELETE FROM utilisateur WHERE '.self::CONDITION);

        // Les entités éventuellement chargées ne décrivent plus la base.
        $this->entityManager->clear();

        if (0 === $supprimes) {
            $io->writeln('Aucun compte non validé expiré à supprimer.');

            return Command::SUCCESS;
        }

        $io->success(sprintf('%d compte(s) non validé(s) expiré(s) supprimé(s).', $supprimes));

        return Command::SUCCESS;
    }
}
