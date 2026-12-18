<?php

namespace App\Tests\Module\Zone;

use App\Module\Authentication\Entity\Role;
use App\Module\Authentication\Entity\User;
use App\Module\Zone\Entity\Zone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ZoneTest extends WebTestCase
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

    public function testZonesAreForbiddenWithoutZoneRole(): void
    {
        $this->createUser('member@example.com', 'member-password-123', ['ROLE_USER']);
        $this->login('member@example.com', 'member-password-123');

        $this->client->request('GET', '/zones');

        self::assertResponseStatusCodeSame(403);
    }

    public function testZoneEditorCanCreateDeliveryZoneWithHours(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $this->login('editor@example.com', 'editor-password-123');

        $crawler = $this->client->request('GET', '/zones/new?type='.Zone::TYPE_PICKUP);
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="zone[_token]"]')->attr('value');

        $this->client->request('POST', '/zones/new?type='.Zone::TYPE_PICKUP, [
            'zone' => [
                'countryCode' => 'DE',
                'validFrom' => '2026-01-01',
                'validTo' => '',
                'value' => '12',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/zones?type='.Zone::TYPE_PICKUP);
        $this->entityManager->clear();
        $zones = $this->entityManager->getRepository(Zone::class)->findAll();
        self::assertCount(1, $zones);
        self::assertSame(Zone::TYPE_PICKUP, $zones[0]->getName());
        self::assertSame('DE', $zones[0]->getCountryCode());
        self::assertSame('12', $zones[0]->getValue());
        self::assertNull($zones[0]->getValidTo());
    }

    public function testProductExclusionStoresProductListInValue(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $this->login('editor@example.com', 'editor-password-123');

        $crawler = $this->client->request('GET', '/zones/new?type='.Zone::TYPE_PRODUCT_EXCLUSION);
        $token = $crawler->filter('input[name="zone[_token]"]')->attr('value');

        $this->client->request('POST', '/zones/new?type='.Zone::TYPE_PRODUCT_EXCLUSION, [
            'zone' => [
                'countryCode' => 'CH',
                'validFrom' => '2026-01-01',
                'validTo' => '',
                'value' => 'OPC|OSC',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/zones?type='.Zone::TYPE_PRODUCT_EXCLUSION);
        $this->entityManager->clear();
        $zones = $this->entityManager->getRepository(Zone::class)->findAll();
        self::assertCount(1, $zones);
        self::assertSame('OPC|OSC', $zones[0]->getValue());
    }

    public function testDeliveryHoursMustBeWholeNumber(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $this->login('editor@example.com', 'editor-password-123');

        $crawler = $this->client->request('GET', '/zones/new?type='.Zone::TYPE_DELIVERY);
        $token = $crawler->filter('input[name="zone[_token]"]')->attr('value');

        $this->client->request('POST', '/zones/new?type='.Zone::TYPE_DELIVERY, [
            'zone' => [
                'countryCode' => 'AT',
                'validFrom' => '2026-01-01',
                'validTo' => '',
                'value' => 'zwei Tage',
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->entityManager->clear();
        self::assertCount(0, $this->entityManager->getRepository(Zone::class)->findAll());
    }

    public function testEndDateBeforeStartDateIsRejected(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $this->login('editor@example.com', 'editor-password-123');

        $crawler = $this->client->request('GET', '/zones/new?type='.Zone::TYPE_DELIVERY);
        $token = $crawler->filter('input[name="zone[_token]"]')->attr('value');

        $this->client->request('POST', '/zones/new?type='.Zone::TYPE_DELIVERY, [
            'zone' => [
                'countryCode' => 'AT',
                'validFrom' => '2026-06-01',
                'validTo' => '2026-01-01',
                'value' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->entityManager->clear();
        self::assertCount(0, $this->entityManager->getRepository(Zone::class)->findAll());
    }

    public function testDeleteRemovesZoneWithValidCsrfToken(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $zone = new Zone();
        $zone->setName(Zone::TYPE_DELIVERY);
        $zone->setCountryCode('CH');
        $this->entityManager->persist($zone);
        $this->entityManager->flush();
        $zoneId = $zone->getId();
        $this->login('editor@example.com', 'editor-password-123');

        $crawler = $this->client->request('GET', '/zones');
        $token = $crawler->filter('form[action="/zones/'.$zoneId.'/delete"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/zones/'.$zoneId.'/delete', ['_token' => $token]);

        self::assertResponseRedirects('/zones?type='.Zone::TYPE_DELIVERY);
        $this->entityManager->clear();
        self::assertNull($this->entityManager->getRepository(Zone::class)->find($zoneId));
    }

    public function testListShowsOnlyZonesOfSelectedType(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $this->createZone(Zone::TYPE_DELIVERY, 'CH', '24');
        $this->createZone(Zone::TYPE_PICKUP, 'AT', '8');
        $this->login('editor@example.com', 'editor-password-123');

        $crawler = $this->client->request('GET', '/zones?type='.Zone::TYPE_PICKUP);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.nav-link.active[href="/zones?type='.Zone::TYPE_PICKUP.'"]');
        self::assertCount(1, $crawler->filter('tbody tr'));
        self::assertSelectorTextContains('tbody', 'AT');
        self::assertSelectorNotExists('th:contains("Typ")');
    }

    public function testDefaultListUsesDeliveryType(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $this->login('editor@example.com', 'editor-password-123');

        $this->client->request('GET', '/zones');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.nav-link.active[href="/zones?type='.Zone::TYPE_DELIVERY.'"]');
    }

    public function testUnknownTypeReturnsNotFound(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $this->login('editor@example.com', 'editor-password-123');

        $this->client->request('GET', '/zones?type=UNBEKANNT');

        self::assertResponseStatusCodeSame(404);
    }

    public function testCopyKeepsTypeAndValue(): void
    {
        $this->createUser('editor@example.com', 'editor-password-123', ['ROLE_ZONE_EDIT']);
        $source = $this->createZone(Zone::TYPE_PICKUP, 'AT', '8');
        $this->login('editor@example.com', 'editor-password-123');

        $crawler = $this->client->request('GET', '/zones/new?copy='.$source->getId());
        $token = $crawler->filter('input[name="zone[_token]"]')->attr('value');

        $this->client->request('POST', '/zones/new?copy='.$source->getId(), [
            'zone' => [
                'countryCode' => 'DE',
                'validFrom' => '2026-01-01',
                'validTo' => '',
                'value' => '8',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/zones?type='.Zone::TYPE_PICKUP);
        $this->entityManager->clear();
        $zones = $this->entityManager->getRepository(Zone::class)->findBy(['name' => Zone::TYPE_PICKUP]);
        self::assertCount(2, $zones);
    }

    private function createZone(string $type, string $countryCode, string $value): Zone
    {
        $zone = new Zone();
        $zone->setName($type);
        $zone->setCountryCode($countryCode);
        $zone->setValue($value);
        $this->entityManager->persist($zone);
        $this->entityManager->flush();

        return $zone;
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
