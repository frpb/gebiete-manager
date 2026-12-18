<?php

namespace App\Tests\Module\Dashboard;

use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class DashboardTest extends WebTestCase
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

    public function testAnonymousVisitorsAreRedirectedFromDashboard(): void
    {
        $this->client->request('GET', '/dashboard');

        self::assertResponseRedirects('/login');
    }

    public function testDashboardShowsNavigationFromKnpMenuWithActiveEntry(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('member@example.com', 'correct-password-123');

        $crawler = $this->client->request('GET', '/dashboard');

        self::assertResponseIsSuccessful();
        $navigation = $crawler->filter('#main-navigation');
        self::assertSame('Dashboard', trim($navigation->filter('a.nav-link.active')->text()));
        self::assertCount(1, $navigation->filter('li.nav-item'));
        self::assertCount(0, $crawler->filter('main.app-content > *'));
        self::assertSame('', trim($crawler->filter('main.app-content')->text()));
    }

    public function testAccountPageIsReachableFromHeaderButNotFromSidebar(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('member@example.com', 'correct-password-123');

        $crawler = $this->client->request('GET', '/account');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#main-navigation a[href="/account"]'));
        self::assertCount(0, $crawler->filter('#main-navigation a.nav-link.active'));
        self::assertSame('Mein Konto', trim($crawler->filter('header.app-header a.dropdown-item[href="/account"]')->text()));
    }

    public function testAuthenticatedUsersAreRedirectedFromLoginToDashboard(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('member@example.com', 'correct-password-123');

        $this->client->request('GET', '/login');

        self::assertResponseRedirects('/dashboard');
    }

    public function testLoginPageContainsFormFieldsAndCsrfToken(): void
    {
        $crawler = $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="email"]'));
        self::assertCount(1, $crawler->filter('input[name="password"]'));
        self::assertCount(1, $crawler->filter('input[name="_csrf_token"]'));
    }

    public function testHeaderShowsUserInitialsAndCsrfProtectedLogout(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('member@example.com', 'correct-password-123');

        $crawler = $this->client->request('GET', '/dashboard');

        self::assertResponseIsSuccessful();
        self::assertSame('ME', trim($crawler->filter('header.app-header .app-avatar')->text()));
        self::assertStringContainsString('member@example.com', $crawler->filter('header.app-header')->text());
        self::assertCount(1, $crawler->filter('header.app-header form[action="/logout"] input[name="_csrf_token"]'));
    }

    public function testSidebarEntriesHaveIconAndTitle(): void
    {
        $this->createUser('member@example.com', 'correct-password-123');
        $this->login('member@example.com', 'correct-password-123');

        $crawler = $this->client->request('GET', '/dashboard');

        self::assertResponseIsSuccessful();
        $navigation = $crawler->filter('#main-navigation');
        self::assertCount(1, $navigation->filter('a.nav-link svg.app-icon'));
        self::assertCount(1, $navigation->filter('a.nav-link[title="Dashboard"]'));
        self::assertCount(0, $navigation->filter('a.nav-link[title="Mein Konto"]'));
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
