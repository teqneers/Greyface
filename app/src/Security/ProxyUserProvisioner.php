<?php

namespace App\Security;

use App\Domain\Entity\User\User as DomainUser;
use App\Domain\Entity\User\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * Turns a user the proxy vouched for into a Greyface account.
 *
 * The account is created on first sight and brought in line with the proxy on
 * every request after that: the e-mail address follows the proxy's, and the
 * role follows GREYFACE_AUTH_PROXY_ADMINS, so removing someone from that list
 * takes their admin rights away on their next click, not at the end of the session.
 *
 * Accounts made here have no password and cannot use the login form. The
 * reverse holds too: an account with a password belongs to the login form, and
 * the proxy may not sign into it, take its aliases or rewrite its role.
 */
class ProxyUserProvisioner
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ProxyAuthConfig $config,
    ) {
    }

    public function provision(string $username, string $email): User
    {
        $role = $this->config->isAdmin($username, $email) ? DomainUser::ROLE_ADMIN : DomainUser::ROLE_USER;

        $user = $this->userRepository->findByUsername($username);
        if (!$user) {
            $user = DomainUser::createLocalUser(Uuid::uuid4()->toString(), $username, $email, $role);
            $this->userRepository->save($user);
            $this->entityManager->flush();
            return User::fromUser($user);
        }

        // The username column compares case- and accent-insensitively, so
        // "Ädmin" from the proxy finds "admin". Only the exact name is the same user.
        if ($user->getUsername() !== $username) {
            throw new CustomUserMessageAuthenticationException(
                'The account name differs from the proxy\'s user only in case or accents.'
            );
        }
        if ($user->getPassword() !== null) {
            throw new CustomUserMessageAuthenticationException(
                'This account has a password. Sign in with the login form instead.'
            );
        }

        if ($user->getEmail() !== $email || $user->getRole() !== $role) {
            $user->setEmail($email)->setRole($role);
            $this->userRepository->save($user);
            $this->entityManager->flush();
        }
        return User::fromUser($user);
    }
}
