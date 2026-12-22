<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Signs in whoever an authenticating reverse proxy (oauth2-proxy and the like)
 * names in a request header. See docs/operating.md, "Signing in through a proxy".
 *
 * It runs on every request that carries the header, not once per session, so
 * the account always matches what the proxy says right now. The session is not
 * renewed when the user stays the same.
 */
class ProxyHeaderAuthenticator extends AbstractAuthenticator
{
    private const MAX_USERNAME_LENGTH = 128;

    public function __construct(
        private readonly ProxyAuthConfig $config,
        private readonly ProxyUserProvisioner $provisioner,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        if (!$this->config->isEnabled()) {
            return false;
        }
        if (trim((string) $request->headers->get($this->config->getUserHeader(), '')) === '') {
            return false;
        }
        $allowedIps = $this->config->getAllowedIps();
        if ($allowedIps === []) {
            // Not ignored: authenticate() refuses it, so a missing setting
            // shows up as an error instead of a header believed from anyone.
            return true;
        }
        // The direct peer, deliberately not getClientIp(): that follows
        // X-Forwarded-For, which the client controls.
        $peer = (string) $request->server->get('REMOTE_ADDR', '');
        return $peer !== '' && IpUtils::checkIp($peer, $allowedIps);
    }

    public function authenticate(Request $request): Passport
    {
        if ($this->config->getAllowedIps() === []) {
            throw new CustomUserMessageAuthenticationException(
                'GREYFACE_AUTH_PROXY_ALLOWED_IPS is not set. Set it to the address of your proxy,'
                . ' or to 0.0.0.0/0,::/0 if nothing but the proxy can reach Greyface.'
            );
        }

        $username = trim((string) $request->headers->get($this->config->getUserHeader(), ''));
        if ($username === '' || strlen($username) > self::MAX_USERNAME_LENGTH) {
            throw new CustomUserMessageAuthenticationException('The proxy sent an unusable username.');
        }

        $email = '';
        if ($this->config->getEmailHeader() !== '') {
            $email = trim((string) $request->headers->get($this->config->getEmailHeader(), ''));
        }
        // No falling back to an e-mail-shaped username: admin entries with an
        // @ are matched against this address, and it must be one the proxy vouched for.
        if ($email === '' || strlen($email) > 128 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new CustomUserMessageAuthenticationException(
                'The proxy sent no usable e-mail address. Pass it in the configured e-mail header.'
            );
        }

        return new SelfValidatingPassport(
            new UserBadge($username, fn(string $identifier): User => $this->provisioner->provision($identifier, $email))
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Carry on with the request that was asked for.
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Falling through to the login form would hide a proxy misconfiguration
        // behind a page the user has no password for.
        return new Response(
            'Sign-in through the proxy failed: ' . strtr($exception->getMessageKey(), $exception->getMessageData()),
            Response::HTTP_FORBIDDEN,
            ['Content-Type' => 'text/plain; charset=UTF-8']
        );
    }
}
