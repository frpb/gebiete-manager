<?php

namespace App\Tests\Module\Authentication;

use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ImpersonationTest extends WebTestCase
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

    public function testUserListOffersSwitchUserForOtherAccountsOnly(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('admin@example.com', 'admin-password-123');

        $crawler = $this->client->request('GET', '/users');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href*="_switch_user"]'));
        $link = $crawler->filter('a[href*="_switch_user"]');
        self::assertSame('Reinschalten', trim($link->text()));
        self::assertSame('false', $link->attr('data-turbo'));
        self::assertSame('false', $link->attr('data-turbo-prefetch'));
    }

    public function testAdminCanSwitchToMemberAndExitBackToUserList(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('admin@example.com', 'admin-password-123');

        $this->client->request('GET', '/dashboard?_switch_user=member@example.com');
        self::assertResponseRedirects('/dashboard');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('member@example.com', $crawler->filter('header.app-header')->text());
        self::assertCount(0, $crawler->filter('header.app-header input[name="_csrf_token"]'));
        self::assertSame('Benutzer verlassen', trim($crawler->filter('header.app-header a.dropdown-item[href*="_switch_user=_exit"]')->text()));
        self::assertCount(0, $crawler->filter('#main-navigation a[title="Benutzer"]'));

        $this->client->request('GET', '/users');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/users?_switch_user=_exit');
        self::assertResponseRedirects('/users');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('admin@example.com', $crawler->filter('header.app-header')->text());
        self::assertCount(1, $crawler->filter('header.app-header form input[name="_csrf_token"]'));
        self::assertCount(0, $crawler->filter('header.app-header a.dropdown-item[href*="_switch_user=_exit"]'));
    }

    public function testNonAdminCannotSwitchUser(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $this->createUser('other@example.com', 'other-password-123');
        $this->login('member@example.com', 'correct-password-123');

        $this->client->request('GET', '/dashboard?_switch_user=other@example.com');
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('member@example.com', $crawler->filter('header.app-header')->text());
        self::assertStringNotContainsString('other@example.com', $crawler->filter('header.app-header')->text());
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
}
