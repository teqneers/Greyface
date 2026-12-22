<?php

namespace App\Tests\Security;

use App\Domain\Entity\User\User as DomainUser;
use App\Domain\Entity\User\UserRepository;
use App\Security\ProxyAuthConfig;
use App\Security\ProxyHeaderAuthenticator;
use App\Security\ProxyUserProvisioner;
use App\Security\User;
use App\Test\UserDomainTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * The header is a credential: whoever can set it is signed in. These pin when
 * it is believed, and what the account looks like afterwards.
 */
class ProxyHeaderAuthenticatorTest extends TestCase
{
    use UserDomainTrait;

    private UserRepository&MockObject $userRepository;

    private EntityManagerInterface&MockObject $entityManager;

    protected function setUp(): void
    {
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->entityManager  = $this->createMock(EntityManagerInterface::class);
    }

    private function authenticator(ProxyAuthConfig $config): ProxyHeaderAuthenticator
    {
        return new ProxyHeaderAuthenticator(
            $config,
            new ProxyUserProvisioner($this->userRepository, $this->entityManager, $config)
        );
    }

    private static function config(string $admins = '', string $allowedIps = '10.0.0.0/8'): ProxyAuthConfig
    {
        return new ProxyAuthConfig('X-Auth-Request-User', 'X-Auth-Request-Email', $admins, $allowedIps, '/oauth2/sign_out');
    }

    private static function request(array $headers, string $peer = '10.1.2.3'): Request
    {
        $server = ['REMOTE_ADDR' => $peer];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        return new Request(server: $server);
    }

    private function resolveUser(ProxyHeaderAuthenticator $authenticator, Request $request): User
    {
        $user = $authenticator->authenticate($request)->getBadge(UserBadge::class)->getUser();
        self::assertInstanceOf(User::class, $user);
        return $user;
    }

    public function testIgnoresTheHeaderWhileSwitchedOff(): void
    {
        $authenticator = $this->authenticator(new ProxyAuthConfig());

        self::assertFalse($authenticator->supports(self::request(['X-Auth-Request-User' => 'morten'])));
    }

    public function testIgnoresRequestsWithoutTheHeader(): void
    {
        $authenticator = $this->authenticator(self::config());

        self::assertFalse($authenticator->supports(self::request([])));
        self::assertFalse($authenticator->supports(self::request(['X-Auth-Request-User' => '  '])));
        self::assertTrue($authenticator->supports(self::request(['X-Auth-Request-User' => 'morten'])));
    }

    public function testBelievesTheHeaderOnlyFromAllowedPeers(): void
    {
        $authenticator = $this->authenticator(self::config(allowedIps: '10.0.0.0/8'));
        $headers       = ['X-Auth-Request-User' => 'morten'];

        self::assertTrue($authenticator->supports(self::request($headers, '10.1.2.3')));
        self::assertFalse($authenticator->supports(self::request($headers, '192.168.1.1')));
    }

    public function testRefusesEveryoneUntilTheAllowedAddressesAreSet(): void
    {
        $authenticator = $this->authenticator(self::config(allowedIps: ''));
        $request       = self::request(['X-Auth-Request-User' => 'morten', 'X-Auth-Request-Email' => 'm@example.org']);
        $this->userRepository->expects(self::never())->method('findByUsername');

        self::assertTrue($authenticator->supports($request), 'refused visibly, not silently ignored');
        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->expectExceptionMessage('GREYFACE_AUTH_PROXY_ALLOWED_IPS');
        $authenticator->authenticate($request);
    }

    public function testRefusesAnAccountThatHasAPassword(): void
    {
        $local = self::createAdmin('morten', 'morten@example.org')->setPassword('$2y$hash');
        $this->userRepository->method('findByUsername')->willReturn($local);
        $this->userRepository->expects(self::never())->method('save');

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->resolveUser(
            $this->authenticator(self::config()),
            self::request(['X-Auth-Request-User' => 'morten', 'X-Auth-Request-Email' => 'morten@example.org'])
        );
    }

    public function testRefusesAnAccountWhoseNameOnlyMatchesUnderTheCollation(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(self::createUser('anna', 'anna@example.org'));
        $this->userRepository->expects(self::never())->method('save');

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->resolveUser(
            $this->authenticator(self::config()),
            self::request(['X-Auth-Request-User' => 'Änna', 'X-Auth-Request-Email' => 'attacker@example.org'])
        );
    }

    public function testDoesNotFollowXForwardedForWhenCheckingThePeer(): void
    {
        $authenticator = $this->authenticator(self::config(allowedIps: '10.0.0.0/8'));
        Request::setTrustedProxies(['0.0.0.0/0'], Request::HEADER_X_FORWARDED_FOR);
        try {
            $request = self::request(['X-Auth-Request-User' => 'morten', 'X-Forwarded-For' => '10.9.9.9'], '203.0.113.7');
            self::assertFalse($authenticator->supports($request));
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    public function testCreatesAnAccountOnFirstSight(): void
    {
        $this->userRepository->method('findByUsername')->with('morten')->willReturn(null);
        $saved = null;
        $this->userRepository->expects(self::once())->method('save')
            ->willReturnCallback(function (DomainUser $user) use (&$saved): DomainUser {
                return $saved = $user;
            });
        $this->entityManager->expects(self::once())->method('flush');

        $user = $this->resolveUser(
            $this->authenticator(self::config()),
            self::request(['X-Auth-Request-User' => 'morten', 'X-Auth-Request-Email' => 'morten@example.org'])
        );

        self::assertSame('morten', $user->getUsername());
        self::assertSame('morten@example.org', $user->getEmail());
        self::assertFalse($user->isAdministrator());
        self::assertNull($saved->getPassword(), 'a proxy account must not be usable with the login form');
    }

    public function testMakesListedUsersAdministrators(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(null);

        $user = $this->resolveUser(
            $this->authenticator(self::config('morten@example.org')),
            self::request(['X-Auth-Request-User' => 'morten', 'X-Auth-Request-Email' => 'morten@example.org'])
        );

        self::assertTrue($user->isAdministrator());
    }

    public function testFollowsTheAdminListForExistingAccountsBothWays(): void
    {
        $existing = self::createAdmin('morten', 'morten@example.org');
        $this->userRepository->method('findByUsername')->willReturn($existing);
        $this->entityManager->expects(self::once())->method('flush');

        $user = $this->resolveUser(
            $this->authenticator(self::config()),
            self::request(['X-Auth-Request-User' => 'morten', 'X-Auth-Request-Email' => 'new@example.org'])
        );

        self::assertFalse($user->isAdministrator());
        self::assertSame(DomainUser::ROLE_USER, $existing->getRole());
        self::assertSame('new@example.org', $existing->getEmail());
    }

    public function testDoesNotWriteWhenNothingChanged(): void
    {
        $this->userRepository->method('findByUsername')->willReturn(self::createUser('morten', 'morten@example.org'));
        $this->userRepository->expects(self::never())->method('save');
        $this->entityManager->expects(self::never())->method('flush');

        $this->resolveUser(
            $this->authenticator(self::config()),
            self::request(['X-Auth-Request-User' => 'morten', 'X-Auth-Request-Email' => 'morten@example.org'])
        );
    }

    public function testDoesNotTakeAnEmailShapedUsernameAsTheAddress(): void
    {
        // Otherwise the username alone would match an admin entry meant for an e-mail address.
        $this->userRepository->expects(self::never())->method('findByUsername');
        $this->expectException(CustomUserMessageAuthenticationException::class);

        $this->authenticator(self::config('boss@example.org'))->authenticate(
            self::request(['X-Auth-Request-User' => 'boss@example.org'])
        );
    }

    public function testRejectsAUserWithoutAnEmailAddress(): void
    {
        $this->expectException(CustomUserMessageAuthenticationException::class);

        $this->authenticator(self::config())->authenticate(self::request(['X-Auth-Request-User' => 'morten']));
    }

    public function testRejectsAnOverlongUsername(): void
    {
        $this->expectException(CustomUserMessageAuthenticationException::class);

        $this->authenticator(self::config())->authenticate(
            self::request(['X-Auth-Request-User' => str_repeat('a', 129), 'X-Auth-Request-Email' => 'a@example.org'])
        );
    }

    public function testContinuesTheRequestOnSuccess(): void
    {
        self::assertNull($this->authenticator(self::config())->onAuthenticationSuccess(
            new Request(), $this->createStub(TokenInterface::class), 'main'
        ));
    }

    public function testAnswersFailureWithAForbiddenExplanation(): void
    {
        $response = $this->authenticator(self::config())->onAuthenticationFailure(
            new Request(), new CustomUserMessageAuthenticationException('No e-mail.')
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('No e-mail.', $response->getContent());
    }
}
