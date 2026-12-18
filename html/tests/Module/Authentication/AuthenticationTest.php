<?php

namespace App\Tests\Module\Authentication;

use App\Module\Authentication\Command\CreateUserCommand;
use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AuthenticationTest extends WebTestCase
{
    private AbstractBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConfiguration()->setUseSchemaEditorApi(true);
        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testUserAlwaysHasStandardRoleAndCanReceivePersistedRoles(): void
    {
        $user = new User('USER@example.com');

        self::assertSame(['ROLE_USER'], $user->getRoles());

        $adminRole = new Role('ROLE_ADMIN');
        $user->addRole($adminRole);
        $user->addRole($adminRole);

        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());
        self::assertSame('user@example.com', $user->getUserIdentifier());
    }

    public function testAnonymousVisitorsAreRedirectedFromAccount(): void
    {
        $this->client->request('GET', '/account');

        self::assertResponseRedirects('/login');
    }

    public function testValidCredentialsGrantAccessAndLogoutRequiresCsrfToken(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $crawler = $this->client->request('GET', '/login');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/login', [
            'email' => 'member@example.com',
            'password' => 'correct-password-123',
            '_csrf_token' => $token,
        ]);

        self::assertResponseRedirects('/dashboard');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('member@example.com', $crawler->filter('header.app-header')->text());

        $logoutToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/logout', ['_csrf_token' => 'invalid-token']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();

        $this->client->request('POST', '/logout', ['_csrf_token' => $logoutToken]);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/account');
        self::assertResponseRedirects('/login');
    }

    public function testInvalidCredentialsAndLoginCsrfTokenDoNotGrantAccess(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $crawler = $this->client->request('GET', '/login');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/login', [
            'email' => 'member@example.com',
            'password' => 'wrong-password-123',
            '_csrf_token' => $token,
        ]);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/account');
        self::assertResponseRedirects('/login');

        $this->client->request('GET', '/login');
        $this->client->request('POST', '/login', [
            'email' => 'member@example.com',
            'password' => 'correct-password-123',
            '_csrf_token' => 'invalid-token',
        ]);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/account');
        self::assertResponseRedirects('/login');
    }

    public function testCreateUserCommandStoresOnlyPasswordHashAndPreventsDuplicates(): void
    {
        $command = static::getContainer()->get(CreateUserCommand::class);
        $command->setHelperSet(new HelperSet([$this->queuedPasswordQuestions(['very-secure-password', 'very-secure-password'])]));
        $commandTester = new CommandTester($command);

        self::assertSame(0, $commandTester->execute(['email' => 'new-user@example.com']));

        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'new-user@example.com']);
        self::assertInstanceOf(User::class, $user);
        self::assertNotSame('very-secure-password', $user->getPassword());
        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'very-secure-password'));

        $duplicateTester = new CommandTester($command);
        self::assertSame(1, $duplicateTester->execute(['email' => 'new-user@example.com']));
    }

    private function queuedPasswordQuestions(array $answers): QuestionHelper
    {
        return new class($answers) extends QuestionHelper {
            public function __construct(private array $answers)
            {
            }

            public function ask(InputInterface $input, OutputInterface $output, Question $question): mixed
            {
                if (!$question->isHidden()) {
                    throw new \RuntimeException('Password prompts must be hidden.');
                }

                $answer = array_shift($this->answers);
                $validator = $question->getValidator();

                return null === $validator ? $answer : $validator($answer);
            }
        };
    }

    private function createUser(string $email, string $password): User
    {
        $role = new Role('ROLE_USER');
        $user = new User($email);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, $password));
        $user->addRole($role);

        $this->entityManager->persist($role);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}