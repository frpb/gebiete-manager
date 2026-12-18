<?php

namespace App\Tests\Module\Authentication;

use App\Module\Authentication\Command\GrantRoleCommand;
use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserManagementTest extends WebTestCase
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

    public function testAnonymousVisitorsAreRedirectedToLogin(): void
    {
        $this->client->request('GET', '/users');

        self::assertResponseRedirects('/login');
    }

    public function testMembersWithoutAdminRoleAreForbiddenAndDoNotSeeMenuEntry(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('member@example.com', 'correct-password-123');

        $this->client->request('GET', '/users');
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request('GET', '/dashboard');
        self::assertCount(0, $crawler->filter('#main-navigation a[title="Benutzer"]'));
    }

    public function testAdminSeesUserListWithActiveMenuEntry(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('admin@example.com', 'admin-password-123');

        $crawler = $this->client->request('GET', '/users');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('tbody tr'));
        self::assertSame('Benutzer', trim($crawler->filter('#main-navigation a.nav-link.active')->text()));
    }

    public function testAdminCanCreateUserWithHashedPasswordAndRole(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $this->login('admin@example.com', 'admin-password-123');
        $managerRole = $this->role('ROLE_MANAGER');

        $this->submitUserForm('/users/new', [
            'email' => 'New@Example.com',
            'plainPassword' => 'new-password-123',
            'roles' => [$managerRole->getId()],
        ]);

        self::assertResponseRedirects('/users');
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'new@example.com']);
        self::assertNotNull($user);
        self::assertNotSame('new-password-123', $user->getPassword());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'new-password-123'));
        self::assertContains('ROLE_MANAGER', $user->getRoles());
        self::assertContains('ROLE_USER', $user->getRoles());
    }

    public function testCreatingUserWithExistingEmailIsRejected(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $this->createUser('taken@example.com', 'correct-password-123');
        $this->login('admin@example.com', 'admin-password-123');

        $this->submitUserForm('/users/new', [
            'email' => 'taken@example.com',
            'plainPassword' => 'new-password-123',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('bereits vergeben', $this->client->getResponse()->getContent());
        $this->entityManager->clear();
        self::assertCount(1, $this->entityManager->getRepository(User::class)->findBy(['email' => 'taken@example.com']));
    }

    public function testCreatingUserWithShortPasswordIsRejected(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $this->login('admin@example.com', 'admin-password-123');

        $this->submitUserForm('/users/new', [
            'email' => 'short@example.com',
            'plainPassword' => 'short',
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->entityManager->clear();
        self::assertNull($this->entityManager->getRepository(User::class)->findOneBy(['email' => 'short@example.com']));
    }

    public function testEditingUserChangesEmailAndRolesAndKeepsPasswordWhenEmpty(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $member = $this->createUser('member@example.com', 'correct-password-123');
        $memberId = $member->getId();
        $originalHash = $member->getPassword();
        $managerRole = $this->role('ROLE_MANAGER');
        $this->login('admin@example.com', 'admin-password-123');

        $this->submitUserForm('/users/'.$memberId.'/edit', [
            'email' => 'changed@example.com',
            'plainPassword' => '',
            'roles' => [$managerRole->getId()],
        ]);

        self::assertResponseRedirects('/users');
        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(User::class)->find($memberId);
        self::assertSame('changed@example.com', $updated->getEmail());
        self::assertSame($originalHash, $updated->getPassword());
        self::assertContains('ROLE_MANAGER', $updated->getRoles());
        self::assertContains('ROLE_USER', $updated->getRoles());
    }

    public function testAdminCannotChangeOwnRoles(): void
    {
        $admin = $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $adminId = $admin->getId();
        $managerRole = $this->role('ROLE_MANAGER');
        $this->login('admin@example.com', 'admin-password-123');

        $this->submitUserForm('/users/'.$adminId.'/edit', [
            'email' => 'admin@example.com',
            'plainPassword' => '',
            'roles' => [$managerRole->getId()],
        ]);

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(User::class)->find($adminId);
        self::assertContains('ROLE_ADMIN', $updated->getRoles());
        self::assertNotContains('ROLE_MANAGER', $updated->getRoles());
    }

    public function testDeletingUserRequiresValidTokenAndRemovesAccount(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $member = $this->createUser('member@example.com', 'correct-password-123');
        $memberId = $member->getId();
        $this->login('admin@example.com', 'admin-password-123');

        $crawler = $this->client->request('GET', '/users');
        $token = $crawler->filter('form[action="/users/'.$memberId.'/delete"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/users/'.$memberId.'/delete', ['_token' => 'invalid-token']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/users/'.$memberId.'/delete', ['_token' => $token]);
        self::assertResponseRedirects('/users');
        $this->entityManager->clear();
        self::assertNull($this->entityManager->getRepository(User::class)->find($memberId));
    }

    public function testAdminCannotDeleteOwnAccount(): void
    {
        $admin = $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $adminId = $admin->getId();
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('admin@example.com', 'admin-password-123');

        $crawler = $this->client->request('GET', '/users');
        $token = $crawler->filter('form[action^="/users/"][action$="/delete"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/users/'.$adminId.'/delete', ['_token' => $token]);

        self::assertResponseRedirects('/users');
        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->getRepository(User::class)->find($adminId));
    }

    public function testGrantRoleCommandAssignsRoleAndRejectsInvalidInput(): void
    {
        $member = $this->createUser('member@example.com', 'correct-password-123');
        $memberId = $member->getId();

        $tester = new CommandTester(static::getContainer()->get(GrantRoleCommand::class));

        self::assertSame(Command::SUCCESS, $tester->execute(['email' => 'member@example.com', 'role' => 'ROLE_ADMIN']));
        $this->entityManager->clear();
        self::assertContains('ROLE_ADMIN', $this->entityManager->getRepository(User::class)->find($memberId)->getRoles());

        self::assertSame(Command::FAILURE, $tester->execute(['email' => 'unknown@example.com', 'role' => 'ROLE_ADMIN']));
        self::assertSame(Command::INVALID, $tester->execute(['email' => 'member@example.com', 'role' => 'admin']));
    }

    public function testCreateFormHasSinglePasswordFieldWithoutLock(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $this->login('admin@example.com', 'admin-password-123');

        $crawler = $this->client->request('GET', '/users/new');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="user[plainPassword]"]'));
        self::assertCount(0, $crawler->filter('input[name="user[plainPassword]"][readonly]'));
        self::assertCount(0, $crawler->filter('[data-controller="password-lock"]'));
        self::assertCount(0, $crawler->filter('input[name="user[plainPassword][second]"]'));
    }

    public function testEditFormLocksPasswordBehindLockButton(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $member = $this->createUser('member@example.com', 'correct-password-123');
        $memberId = $member->getId();
        $this->login('admin@example.com', 'admin-password-123');

        $crawler = $this->client->request('GET', '/users/'.$memberId.'/edit');

        self::assertResponseIsSuccessful();
        $group = $crawler->filter('[data-controller="password-lock"]');
        self::assertCount(1, $group);
        self::assertSame('true', $group->attr('data-password-lock-locked-value'));
        self::assertCount(1, $group->filter('button[type="button"][data-action="password-lock#toggle"]'));
        self::assertCount(2, $group->filter('button svg'));

        $input = $group->filter('input[name="user[plainPassword]"]');
        self::assertCount(1, $input);
        self::assertNotNull($input->attr('readonly'));
        self::assertSame('input', $input->attr('data-password-lock-target'));
    }

    public function testEditWithNewPasswordChangesHash(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $member = $this->createUser('member@example.com', 'correct-password-123');
        $memberId = $member->getId();
        $originalHash = $member->getPassword();
        $this->login('admin@example.com', 'admin-password-123');

        $this->submitUserForm('/users/'.$memberId.'/edit', [
            'email' => 'member@example.com',
            'plainPassword' => 'brand-new-password-456',
        ]);

        self::assertResponseRedirects('/users');
        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(User::class)->find($memberId);
        self::assertNotSame($originalHash, $updated->getPassword());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($updated, 'brand-new-password-456'));
    }

    public function testEditWithTooShortPasswordKeepsHashAndUnlocksField(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $member = $this->createUser('member@example.com', 'correct-password-123');
        $memberId = $member->getId();
        $originalHash = $member->getPassword();
        $this->login('admin@example.com', 'admin-password-123');

        $this->submitUserForm('/users/'.$memberId.'/edit', [
            'email' => 'member@example.com',
            'plainPassword' => 'short',
        ]);

        self::assertResponseStatusCodeSame(422);
        $group = $this->client->getCrawler()->filter('[data-controller="password-lock"]');
        self::assertSame('false', $group->attr('data-password-lock-locked-value'));
        self::assertNull($group->filter('input[name="user[plainPassword]"]')->attr('readonly'));
        $this->entityManager->clear();
        self::assertSame($originalHash, $this->entityManager->getRepository(User::class)->find($memberId)->getPassword());
    }

    private function login(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/login', [
            'email' => $email,
            'password' => $password,
            '_csrf_token' => $token,
        ]);
    }

    /**
     * @param array<string, mixed> $userData
     */
    private function submitUserForm(string $url, array $userData): void
    {
        $crawler = $this->client->request('GET', $url);
        $token = $crawler->filter('input[name="user[_token]"]')->attr('value');

        $this->client->request('POST', $url, ['user' => array_merge($userData, ['_token' => $token])]);
    }

    private function role(string $name): Role
    {
        $role = $this->entityManager->getRepository(Role::class)->findOneBy(['name' => $name]);
        if (null === $role) {
            $role = new Role($name);
            $this->entityManager->persist($role);
            $this->entityManager->flush();
        }

        return $role;
    }

    /**
     * @param list<string> $roleNames
     */
    private function createUser(string $email, string $password, array $roleNames = []): User
    {
        $user = new User($email);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, $password));
        $user->addRole($this->role('ROLE_USER'));
        foreach ($roleNames as $roleName) {
            $user->addRole($this->role($roleName));
        }

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
