<?php

namespace App\Module\Authentication\Command;

use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:authentication:grant-role', description: 'Grants a ROLE_* role to an existing user account.')]
final class GrantRoleCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'The email address of the account')
            ->addArgument('role', InputArgument::REQUIRED, 'The role to grant, e.g. ROLE_ADMIN');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = mb_strtolower(trim((string) $input->getArgument('email')));
        $roleName = strtoupper(trim((string) $input->getArgument('role')));

        if (!preg_match('/^ROLE_[A-Z0-9_]+$/', $roleName)) {
            $io->error('The role must use the ROLE_* format, e.g. ROLE_ADMIN.');

            return Command::INVALID;
        }

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        if (null === $user) {
            $io->error(sprintf('No user with the email address %s exists.', $email));

            return Command::FAILURE;
        }

        $roleRepository = $this->entityManager->getRepository(Role::class);
        $role = $roleRepository->findOneBy(['name' => $roleName]);
        if (null === $role) {
            $role = new Role($roleName);
            $this->entityManager->persist($role);
        }

        $user->addRole($role);
        $this->entityManager->flush();

        $io->success(sprintf('The role %s was granted to %s.', $roleName, $email));

        return Command::SUCCESS;
    }
}
