<?php

namespace App\Tests\Controller;

use App\Domain\Entity\User\UserRepository;
use App\Test\DatabaseTestTrait;
use App\Test\UserDomainTrait;
use App\Test\WebTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The whole path through the firewall: the settings are read from the
 * environment at runtime, so a fresh client sees whatever the test sets.
 */
class ProxyAuthenticationTest extends WebTestCase
{
    use WebTestTrait, DatabaseTestTrait, UserDomainTrait;

    private const SETTINGS = [
        'GREYFACE_AUTH_PROXY_USER_HEADER' => 'X-Auth-Request-User',
        'GREYFACE_AUTH_PROXY_ADMINS'      => 'proxyadmin',
    ];

    private const HEADERS = [
        'HTTP_X_AUTH_REQUEST_USER'  => 'proxyadmin',
        'HTTP_X_AUTH_REQUEST_EMAIL' => 'proxyadmin@greyface.test',
    ];

    protected function tearDown(): void
    {
        foreach (array_keys(self::SETTINGS) as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        parent::tearDown();
    }

    private static function enable(): void
    {
        foreach (self::SETTINGS as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }

    public function testIgnoresTheHeaderUnlessSwitchedOn(): void
    {
        $client = self::createClient();

        $client->request('GET', '/app', server: self::HEADERS);

        self::assertResponseRedirects('/login', 302);
    }

    public function testSignsInAndProvisionsAnAdministrator(): void
    {
        self::enable();
        $client = self::createClient();

        $client->request('GET', '/app', server: self::HEADERS);

        self::assertResponseStatusCodeSame(200);
        $config = json_decode(
            $client->getCrawler()->filter('div#app')->attr('data-config'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        self::assertSame('/oauth2/sign_out', $config['logoutUrl']);
        // The serializer drops nulls; the menu hides the entry either way.
        self::assertNull($config['changePasswordUrl'] ?? null);
        self::assertTrue($config['user']['is_administrator']);

        $user = self::getContainer()->get(UserRepository::class)->findByUsername('proxyadmin');
        self::assertNotNull($user);
        self::assertNull($user->getPassword());
    }

    public function testOpensTheApiToTheProxyUser(): void
    {
        self::enable();
        $client = self::createClient();

        $client->request('GET', '/api/users', server: self::HEADERS);

        self::assertResponseIsSuccessful();
    }

    public function testKeepsTheLoginFormForEveryoneElse(): void
    {
        self::enable();
        $client = self::createClient();

        $client->request('GET', '/app');

        self::assertResponseRedirects('/login', 302);
    }
}
