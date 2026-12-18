<?php

namespace App\Module\Authentication\Command;

use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:authentication:create-user', description: 'Creates a user account with the standard user role.')]
final class CreateUserCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'The account email address');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = mb_strtolower(trim((string) $input->getArgument('email')));

        if (false === filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 180) {
            $io->error('Enter a valid email address of at most 180 characters.');

            return Command::INVALID;
        }

        if (null !== $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email])) {
            $io->error('A user with this email address already exists.');

            return Command::FAILURE;
        }

        $questionHelper = $this->getHelper('question');
        if (!$questionHelper instanceof QuestionHelper) {
            throw new \LogicException('The question helper is unavailable.');
        }

        $passwordQuestion = new Question('Password (at least 12 characters): ');
        $passwordQuestion->setHidden(true);
        $passwordQuestion->setHiddenFallback(false);
        $passwordQuestion->setValidator(static function (?string $password): string {
            if (null === $password || strlen($password) < 12) {
                throw new \RuntimeException('The password must contain at least 12 characters.');
            }

            return $password;
        });
        $password = $questionHelper->ask($input, $output, $passwordQuestion);

        $confirmationQuestion = new Question('Confirm password: ');
        $confirmationQuestion->setHidden(true);
        $confirmationQuestion->setHiddenFallback(false);
        $confirmation = $questionHelper->ask($input, $output, $confirmationQuestion);

        if ($password !== $confirmation) {
            $io->error('The passwords do not match.');

            return Command::FAILURE;
        }

        $roleRepository = $this->entityManager->getRepository(Role::class);
        $userRole = $roleRepository->findOneBy(['name' => 'ROLE_USER']);
        if (null === $userRole) {
            $userRole = new Role('ROLE_USER');
            $this->entityManager->persist($userRole);
        }

        $user = new User($email);
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $user->addRole($userRole);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(sprintf('User %s was created.', $email));

        return Command::SUCCESS;
    }
}