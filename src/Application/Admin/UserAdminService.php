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

namespace App\Application\Admin;

use App\Application\Security\UserProvisioningServiceInterface;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes user accounts maintained under /admin/users.
 */
final readonly class UserAdminService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserProvisioningServiceInterface $provisioning,
    ) {
    }

    /**
     * Creates a local account without a password; the invitee sets it
     * through the reset-password link the caller sends afterwards.
     *
     * @throws \InvalidArgumentException when the locale is not supported
     */
    public function invite(Company $company, string $email, UserRole $role, ?string $locale): User
    {
        $user = $this->provisioning->provisionLocal($company, $email, $role);
        $user->setLocale($locale);
        $this->entityManager->flush();

        return $user;
    }

    /**
     * Flushes the unit of work after the caller changed the account through
     * its domain methods (profile edit, activation toggle, 2FA reset);
     * anything else pending is written in the same flush.
     */
    public function save(User $user): void
    {
        $this->entityManager->flush();
    }
}
