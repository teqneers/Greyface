<?php

namespace App\Tests\Security;

use App\Security\ProxyAuthConfig;
use PHPUnit\Framework\TestCase;

class ProxyAuthConfigTest extends TestCase
{
    public function testIsOffWithoutAUserHeader(): void
    {
        self::assertFalse((new ProxyAuthConfig())->isEnabled());
        self::assertFalse((new ProxyAuthConfig('  '))->isEnabled());
        self::assertTrue((new ProxyAuthConfig('X-Auth-Request-User'))->isEnabled());
    }

    public function testMatchesAdminsByUsernameOrEmailIgnoringCaseAndBlanks(): void
    {
        $config = new ProxyAuthConfig('X-User', '', ' Morten , ,admin@Example.org ');

        self::assertTrue($config->isAdmin('morten', 'm@example.org'));
        self::assertTrue($config->isAdmin('someone', 'ADMIN@example.org'));
        self::assertFalse($config->isAdmin('mortenn', 'other@example.org'));
        self::assertFalse((new ProxyAuthConfig('X-User'))->isAdmin('', ''));
    }

    public function testMatchesEntriesWithAnAtOnlyAgainstTheEmailAddress(): void
    {
        $config = new ProxyAuthConfig('X-User', '', 'admin@example.org, morten');

        self::assertFalse($config->isAdmin('admin@example.org', 'someone@example.org'));
        self::assertFalse($config->isAdmin('someone', 'morten'));
    }

    public function testSplitsTheAllowedAddresses(): void
    {
        $config = new ProxyAuthConfig('X-User', '', '', '10.0.0.0/8, 192.168.1.5,');

        self::assertSame(['10.0.0.0/8', '192.168.1.5'], $config->getAllowedIps());
    }
}
