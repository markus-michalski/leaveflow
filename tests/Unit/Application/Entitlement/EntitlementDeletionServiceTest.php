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

namespace App\Tests\Unit\Application\Entitlement;

use App\Application\Approval\ApprovalConflictException;
use App\Application\Entitlement\EntitlementDeletionService;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveEntitlement;
use App\Domain\Entity\Location;
use App\Domain\Enum\LeaveEntitlementType;
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(EntitlementDeletionService::class)]
final class EntitlementDeletionServiceTest extends TestCase
{
    #[Test]
    public function anUnusedEntitlementIsReadAgainWithAWriteLockInsideTheTransactionAndRemoved(): void
    {
        $entitlement = $this->entitlement();
        /** @var \ArrayObject<string, bool> $state */
        $state = new \ArrayObject(['inTransaction' => false, 'lockedInTransaction' => false]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(
            static function (callable $work) use ($state): mixed {
                $state['inTransaction'] = true;
                try {
                    return $work();
                } finally {
                    $state['inTransaction'] = false;
                }
            },
        );
        $entityManager->expects(self::once())->method('refresh')->with(
            self::identicalTo($entitlement),
            LockMode::PESSIMISTIC_WRITE,
        )->willReturnCallback(static function () use ($state): void {
            $state['lockedInTransaction'] = true === $state['inTransaction'];
        });
        $entityManager->expects(self::once())->method('remove')->with(self::identicalTo($entitlement));

        self::assertSame(0.0, (new EntitlementDeletionService($entityManager))->deleteIfUnused($entitlement));
        self::assertTrue($state['lockedInTransaction'], 'The row lock only holds inside the transaction.');
    }

    #[Test]
    public function anEntitlementWithBookedHoursStaysAndReportsTheHours(): void
    {
        $entitlement = $this->entitlement();
        $entitlement->consume(16.0);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $entityManager->expects(self::once())->method('refresh');
        $entityManager->expects(self::never())->method('remove');

        self::assertSame(16.0, (new EntitlementDeletionService($entityManager))->deleteIfUnused($entitlement));
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function lockFailures(): iterable
    {
        $driver = new class('lock failure') extends \Doctrine\DBAL\Driver\AbstractException {
        };

        yield 'lock wait timeout' => [new LockWaitTimeoutException($driver, null)];
        yield 'deadlock' => [new DeadlockException($driver, null)];
    }

    #[Test]
    #[DataProvider('lockFailures')]
    public function aLockThatCannotBeTakenBecomesAConflict(\Throwable $failure): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willThrowException($failure);

        try {
            (new EntitlementDeletionService($entityManager))->deleteIfUnused($this->entitlement());
            self::fail('The lock failure must become a conflict.');
        } catch (ApprovalConflictException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
    }

    private function entitlement(): LeaveEntitlement
    {
        $company = new Company('Acme GmbH');
        $employee = new Employee(
            company: $company,
            fullName: 'Jane Doe',
            employeeNumber: 'EMP-0001',
            location: new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin'),
            workSchedule: WorkSchedule::standardFullTime(),
            joinedAt: new \DateTimeImmutable('2020-01-01'),
        );

        return new LeaveEntitlement($employee, 2026, LeaveEntitlementType::Regular, 240.0);
    }
}
