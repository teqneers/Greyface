<?php

namespace App\Controller;

use App\Domain\Entity\User\UserRepository;
use App\Security\ProxyAuthConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Logout\LogoutUrlGenerator;

class AppController extends AbstractController
{
    use UserBasedController;

    #[Route('/app/{route<.*>?}', name: 'app', methods: ['GET'])]
    public function dashboard(
        #[CurrentUser] UserInterface $user,
        Request $request,
        UserRepository $userRepository,
        UrlGeneratorInterface $urlGenerator,
        LogoutUrlGenerator $logoutUrlGenerator,
        ProxyAuthConfig $proxyAuth
    ): Response {
        $user       = $this->assertUser($user);
        $userEntity = $userRepository->findById($user->getId());
        if (!$userEntity) {
            throw new AccessDeniedException();
        }

        // An account the proxy created has no password to change, and signing
        // out of Greyface alone would only sign it straight back in from the
        // proxy's header. Accounts with a password keep the login form's way out.
        $viaProxy = $proxyAuth->isEnabled() && $userEntity->getPassword() === null;

        $config = [
            'apiUrl'            => $request->getUriForPath('/api'),
            'baseUrl'           => $urlGenerator->generate('app'),
            'logoutUrl'         => $viaProxy && $proxyAuth->getLogoutUrl() !== ''
                ? $proxyAuth->getLogoutUrl()
                : $logoutUrlGenerator->getLogoutPath(),
            'changePasswordUrl' => $viaProxy ? null : $urlGenerator->generate('change_password'),
            'user'              => $userEntity,
            // Defined in version.php, autoloaded by composer and stamped from the
            // git tag at release time. Shown in the account menu so a user can
            // answer "which version are you running?" without shell access.
            'version'           => defined('PRODUCT_VERSION') ? PRODUCT_VERSION : 'dev',
            'build'             => defined('PRODUCT_BUILD') ? PRODUCT_BUILD : 'source',
        ];

        return $this->render(
            'app.html.twig',
            [
                'config' => $config,
            ]
        );
    }
}
