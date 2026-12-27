<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Decorates the "username_provider" defined in security.yaml.
 * Symfony doesn't call the user checker when it reloads the user of an open session,
 * so disabled or deleted users are refused here: they are logged out on their next request.
 */
#[AsDecorator('security.user.provider.concrete.username_provider')]
class ActiveUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(
        #[AutowireDecorated] private UserProviderInterface $inner
    ) {
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        $refreshedUser = $this->inner->refreshUser($user);

        if ($refreshedUser instanceof User && ($refreshedUser->getDeleted() || !$refreshedUser->isEnabled())) {
            // Only this exception makes Symfony remove the user from the session
            $exception = new UserNotFoundException('User account is disabled or deleted.');
            $exception->setUserIdentifier($refreshedUser->getUserIdentifier());

            throw $exception;
        }

        return $refreshedUser;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        return $this->inner->loadUserByIdentifier($identifier);
    }

    public function supportsClass(string $class): bool
    {
        return $this->inner->supportsClass($class);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if ($this->inner instanceof PasswordUpgraderInterface) {
            $this->inner->upgradePassword($user, $newHashedPassword);
        }
    }
}
