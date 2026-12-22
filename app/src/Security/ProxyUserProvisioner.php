<?php

namespace App\Security;

use App\Domain\Entity\User\User as DomainUser;
use App\Domain\Entity\User\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Turns a user the proxy vouched for into a Greyface account.
 *
 * The account is created on first sight and brought in line with the proxy on
 * every request after that: the e-mail address follows the proxy's, and the
 * role follows GREYFACE_AUTH_PROXY_ADMINS, so removing someone from that list
 * takes their admin rights away on their next click, not at the end of the session.
 *
 * Accounts made here have no password and cannot use the login form.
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

        if ($user->getEmail() !== $email || $user->getRole() !== $role) {
            $user->setEmail($email)->setRole($role);
            $this->userRepository->save($user);
            $this->entityManager->flush();
        }
        return User::fromUser($user);
    }
}
