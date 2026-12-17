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

namespace App\Tests\Unit\Application\Onboarding;

use App\Application\Onboarding\InitialSetupService;
use App\Application\Security\UserProvisioningServiceInterface;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(InitialSetupService::class)]
final class InitialSetupServiceTest extends TestCase
{
    #[Test]
    public function setUpCreatesTheCompanyAndItsFirstAdminInOneFlush(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);
        /** @var \ArrayObject<int, Company> $provisionedFor */
        $provisionedFor = new \ArrayObject();
        $provisioning = $this->createMock(UserProvisioningServiceInterface::class);
        $provisioning->expects(self::once())
            ->method('provisionLocal')
            ->willReturnCallback(static function (Company $company, string $email, UserRole $role, ?string $password) use ($provisionedFor): User {
                self::assertSame('admin@acme.test', $email);
                self::assertSame(UserRole::Admin, $role);
                self::assertSame('a very long secret', $password);
                $provisionedFor[] = $company;

                return new User($company, $email, $role);
            });

        $company = (new InitialSetupService($entityManager, $provisioning))
            ->setUp('Acme GmbH', 'admin@acme.test', 'a very long secret');

        self::assertSame('Acme GmbH', $company->getName());
        self::assertSame([['persist', $company], ['flush']], $log->calls());
        self::assertSame($company, $provisionedFor[0] ?? null);
    }
}
