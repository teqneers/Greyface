<?php

namespace App\Security;

/**
 * Settings for signing in through an authenticating reverse proxy such as
 * oauth2-proxy. Off unless a user header is configured.
 *
 * The proxy decides who gets in; Greyface trusts the header it sets. Anyone
 * who can reach Greyface without passing the proxy can set that header too,
 * which is what $allowedIps is for.
 */
final class ProxyAuthConfig
{
    /** @var list<string> lower-cased usernames and e-mail addresses */
    private readonly array $admins;

    /** @var list<string> */
    private readonly array $allowedIps;

    public function __construct(
        private readonly string $userHeader = '',
        private readonly string $emailHeader = '',
        string $admins = '',
        string $allowedIps = '',
        private readonly string $logoutUrl = '',
    ) {
        $this->admins     = self::split(strtolower($admins));
        $this->allowedIps = self::split($allowedIps);
    }

    public function isEnabled(): bool
    {
        return trim($this->userHeader) !== '';
    }

    public function getUserHeader(): string
    {
        return trim($this->userHeader);
    }

    public function getEmailHeader(): string
    {
        return trim($this->emailHeader);
    }

    /** @return list<string> */
    public function getAllowedIps(): array
    {
        return $this->allowedIps;
    }

    public function getLogoutUrl(): string
    {
        return trim($this->logoutUrl);
    }

    /**
     * The list may name a user by username or by e-mail address, in any case.
     * An entry with an @ only ever matches the e-mail address, and one without
     * only the username, so a username that happens to look like an admin's
     * address does not make its owner an admin.
     */
    public function isAdmin(string $username, string $email): bool
    {
        foreach ($this->admins as $entry) {
            $candidate = str_contains($entry, '@') ? $email : $username;
            if ($candidate !== '' && strtolower($candidate) === $entry) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private static function split(string $list): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $list)),
            static fn(string $item): bool => $item !== ''
        ));
    }
}
