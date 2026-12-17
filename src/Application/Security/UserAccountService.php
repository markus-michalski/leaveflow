<?php

declare(strict_types=1);

/*
 * This file is part of LeaveFlow.
 *
 * (c) Markus Michalski <ich@markus-michalski.net>
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace App\Application\Security;

use App\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Self-service changes a user makes to their own account: interface
 * language, iCal subscription token and (through the reset link) password.
 */
final readonly class UserAccountService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    /**
     * Returns the iCal token, generating and storing one on first use so the
     * subscription URL works right away. An existing token is not written.
     */
    public function ensureIcalToken(User $user): string
    {
        $existed = null !== $user->getIcalToken();
        $token = $user->ensureIcalToken();
        if (!$existed) {
            $this->entityManager->flush();
        }

        return $token;
    }

    /**
     * Rotates the token; every calendar subscribed with the old one stops.
     */
    public function resetIcalToken(User $user): void
    {
        $user->resetIcalToken();
        $this->entityManager->flush();
    }

    /**
     * @throws \InvalidArgumentException when the locale is not supported
     */
    public function changeLocale(User $user, ?string $locale): void
    {
        $user->setLocale($locale);
        $this->entityManager->flush();
    }

    public function changePassword(User $user, string $plainPassword): void
    {
        $user->setHashedPassword($this->passwordHasher->hashPassword($user, $plainPassword));
        $this->entityManager->flush();
    }
}
