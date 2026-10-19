<?php

namespace App\Command;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Comptes de démo (tests et présentation). La commande est idempotente:
 * comptes existants mis à jour, autres créés. Mot de passe volontairement
 * simple et documenté dans le README (démo, à remplacer en production).
 */
#[AsCommand(
    name: 'app:seed-users',
    description: 'Crée ou met à jour les comptes de démo (chef de projet, membre, admin)',
)]
final class SeedUsersCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly UtilisateurRepository $userRepository,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $password = 'demo1234';
        $accounts = [
            ['email' => 'florian.seitz@sae501.fr', 'prenom' => 'Florian', 'nom' => 'SEITZ', 'roles' => [Utilisateur::ROLE_CHEF_PROJET]],
            ['email' => 'daniels.soares@sae501.fr', 'prenom' => 'Daniels', 'nom' => 'SOARES', 'roles' => [Utilisateur::ROLE_MEMBRE]],
            ['email' => 'admin@sae501.fr', 'prenom' => 'Admin', 'nom' => 'Groupe 1', 'roles' => [Utilisateur::ROLE_ADMIN]],
        ];

        foreach ($accounts as $account) {
            $user = $this->userRepository->findOneByEmail($account['email']);
            $created = null === $user;
            $user ??= new Utilisateur();

            $user
                ->setEmail($account['email'])
                ->setPrenom($account['prenom'])
                ->setNom($account['nom'])
                ->setRoles($account['roles'])
                ->setMotDePasse($this->passwordHasher->hashPassword($user, $password));

            if ($created) {
                $user->setDateInscription(new \DateTimeImmutable());
                $this->entityManager->persist($user);
            }
        }

        $this->entityManager->flush();

        foreach ($accounts as $account) {
            $user = $this->userRepository->findOneByEmail($account['email']);

            $io->writeln(sprintf(
                '<info>%s</info> : %s — %s',
                $account['email'],
                $user->getPrenom().' '.$user->getNom(),
                implode(', ', array_filter($user->getRoles(), static fn (string $role): bool => 'ROLE_USER' !== $role)),
            ));
        }

        $io->success(sprintf('Comptes de démo prêts — mot de passe commun : %s', $password));

        return Command::SUCCESS;
    }
}
