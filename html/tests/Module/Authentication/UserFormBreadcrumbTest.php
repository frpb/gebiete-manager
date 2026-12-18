<?php

namespace App\Tests\Module\Authentication;

use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserFormBreadcrumbTest extends WebTestCase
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

    public function testEditFormShowsBreadcrumbWithDashboardAndUserListLinks(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $member = $this->createUser('member@example.com', 'correct-password-123');
        $memberId = $member->getId();
        $this->login('admin@example.com', 'admin-password-123');

        $crawler = $this->client->request('GET', '/users/'.$memberId.'/edit');

        self::assertResponseIsSuccessful();
        $breadcrumb = $crawler->filter('nav[aria-label="Breadcrumb"] ol.app-breadcrumb');
        self::assertCount(1, $breadcrumb);
        self::assertCount(3, $breadcrumb->filter('li.breadcrumb-item'));
        self::assertSame('/dashboard', $breadcrumb->filter('li.breadcrumb-item a[title="Dashboard"]')->attr('href'));
        self::assertCount(1, $breadcrumb->filter('li.breadcrumb-item svg'));
        self::assertSame('/users', $breadcrumb->filter('li.breadcrumb-item a[href="/users"]')->attr('href'));
        self::assertSame('Benutzer', trim($breadcrumb->filter('li.breadcrumb-item a[href="/users"]')->text()));

        $current = $breadcrumb->filter('li.breadcrumb-item.active');
        self::assertCount(1, $current);
        self::assertSame('Benutzer bearbeiten', trim($current->text()));
        self::assertSame('page', $current->attr('aria-current'));

        self::assertStringNotContainsString('Zurück zur Benutzerliste', $this->client->getResponse()->getContent());
    }

    public function testCreateFormShowsNewUserAsCurrentBreadcrumbItem(): void
    {
        $this->createUser('admin@example.com', 'admin-password-123', ['ROLE_ADMIN']);
        $this->login('admin@example.com', 'admin-password-123');

        $crawler = $this->client->request('GET', '/users/new');

        self::assertResponseIsSuccessful();
        $breadcrumb = $crawler->filter('nav[aria-label="Breadcrumb"] ol.app-breadcrumb');
        self::assertCount(3, $breadcrumb->filter('li.breadcrumb-item'));
        self::assertSame('/users', $breadcrumb->filter('li.breadcrumb-item a[href="/users"]')->attr('href'));

        $current = $breadcrumb->filter('li.breadcrumb-item.active');
        self::assertSame('Neuer Benutzer', trim($current->text()));
        self::assertSame('page', $current->attr('aria-current'));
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
