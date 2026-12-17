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

namespace App\Tests\Unit\Application\Admin;

use App\Application\Admin\UserAdminService;
use App\Application\Security\UserProvisioningServiceInterface;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(UserAdminService::class)]
final class UserAdminServiceTest extends TestCase
{
    #[Test]
    public function inviteProvisionsALocalUserWithoutPasswordSetsTheLocaleAndFlushes(): void
    {
        $company = new Company('Acme GmbH');
        $provisioned = new User($company, 'jane@example.com', UserRole::Manager);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);
        $provisioning = $this->createMock(UserProvisioningServiceInterface::class);
        $provisioning->expects(self::once())
            ->method('provisionLocal')
            ->with($company, 'jane@example.com', UserRole::Manager, null)
            ->willReturn($provisioned);

        $user = (new UserAdminService($entityManager, $provisioning))
            ->invite($company, 'jane@example.com', UserRole::Manager, 'en');

        self::assertSame($provisioned, $user);
        self::assertSame('en', $user->getLocale());
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function saveFlushesTheChanges(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);

        (new UserAdminService($entityManager, $this->createStub(UserProvisioningServiceInterface::class)))
            ->save(new User(new Company('Acme GmbH'), 'jane@example.com', UserRole::Employee));

        self::assertSame(['flush'], $log->names());
    }
}
