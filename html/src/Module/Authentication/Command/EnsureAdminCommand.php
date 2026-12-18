<?php

namespace App\Module\Authentication\Command;

use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Legt nicht-interaktiv den ersten Administrator an, solange noch kein Benutzer existiert.
 * Gedacht für den Container-Start (init-db). E-Mail und Passwort kommen aus den
 * Umgebungsvariablen ADMIN_EMAIL und ADMIN_PASSWORD. Gibt es bereits Benutzer, passiert nichts.
 */
#[AsCommand(name: 'app:authentication:ensure-admin', description: 'Creates the first administrator from ADMIN_EMAIL/ADMIN_PASSWORD if no user exists yet.')]
final class EnsureAdminCommand extends Command
{
    private const ADMIN_ROLES = ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_ZONE_EDIT'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $userRepository = $this->entityManager->getRepository(User::class);
        if ($userRepository->count([]) > 0) {
            $io->writeln('Benutzer vorhanden, kein Admin angelegt.');

            return Command::SUCCESS;
        }

        $email = mb_strtolower(trim((string) ($_SERVER['ADMIN_EMAIL'] ?? getenv('ADMIN_EMAIL') ?: '')));
        $password = (string) ($_SERVER['ADMIN_PASSWORD'] ?? getenv('ADMIN_PASSWORD') ?: '');

        if (false === filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 180) {
            $io->error('ADMIN_EMAIL fehlt oder ist keine gültige E-Mail-Adresse.');

            return Command::INVALID;
        }

        if (strlen($password) < 12) {
            $io->error('ADMIN_PASSWORD fehlt oder hat weniger als 12 Zeichen.');

            return Command::INVALID;
        }

        $user = new User($email);
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));

        $roleRepository = $this->entityManager->getRepository(Role::class);
        foreach (self::ADMIN_ROLES as $roleName) {
            $role = $roleRepository->findOneBy(['name' => $roleName]);
            if (null === $role) {
                $role = new Role($roleName);
                $this->entityManager->persist($role);
            }
            $user->addRole($role);
        }

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(sprintf('Administrator %s wurde angelegt.', $email));

        return Command::SUCCESS;
    }
}
