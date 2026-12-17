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

use App\Application\Entitlement\EntitlementAdminService;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveEntitlement;
use App\Domain\Entity\LeaveEntitlementAuditEntry;
use App\Domain\Entity\Location;
use App\Domain\Enum\LeaveEntitlementType;
use App\Domain\ValueObject\WorkSchedule;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(EntitlementAdminService::class)]
final class EntitlementAdminServiceTest extends TestCase
{
    private const string NOW = '2026-03-10 09:15:00';

    #[Test]
    public function createPersistsTheEntitlementAndFlushes(): void
    {
        $entitlement = new LeaveEntitlement($this->employee(), 2026, LeaveEntitlementType::Regular, 240.0);
        [$service, $log] = $this->service();

        $service->create($entitlement);

        self::assertSame([['persist', $entitlement], ['flush']], $log->calls());
    }

    #[Test]
    public function adjustingTheGrantWritesTheChangeAndItsAuditEntryInOneFlush(): void
    {
        $employee = $this->employee();
        $entitlement = new LeaveEntitlement($employee, 2026, LeaveEntitlementType::Regular, 240.0);
        [$service, $log] = $this->service();

        $service->adjustGrantedHours($entitlement, 200.0, $employee, 'Teilzeit ab März');

        self::assertSame(200.0, $entitlement->getHoursGranted());
        self::assertSame(['persist', 'flush'], $log->names());
        $audit = $log->calls()[0][1] ?? null;
        self::assertInstanceOf(LeaveEntitlementAuditEntry::class, $audit);
        self::assertSame($entitlement, $audit->getEntitlement());
        self::assertSame($employee, $audit->getActor());
        self::assertSame(240.0, $audit->getOldHoursGranted());
        self::assertSame(200.0, $audit->getNewHoursGranted());
        self::assertSame('Teilzeit ab März', $audit->getReason());
        self::assertEquals(new \DateTimeImmutable(self::NOW), $audit->getOccurredAt());
    }

    #[Test]
    public function aGrantBelowTheBookedHoursIsRefusedWithoutAnyWrite(): void
    {
        $entitlement = new LeaveEntitlement($this->employee(), 2026, LeaveEntitlementType::Regular, 240.0);
        $entitlement->consume(80.0);
        [$service, $log] = $this->service();

        try {
            $service->adjustGrantedHours($entitlement, 40.0, null, 'Korrektur');
            self::fail('Lowering the grant below the booked hours must be refused.');
        } catch (\DomainException) {
        }

        self::assertSame([], $log->names());
    }

    #[Test]
    public function adjustingTheExpiryWritesTheChangeAndItsAuditEntryInOneFlush(): void
    {
        $entitlement = new LeaveEntitlement(
            $this->employee(),
            2026,
            LeaveEntitlementType::Carryover,
            40.0,
            new \DateTimeImmutable('2026-03-31'),
        );
        [$service, $log] = $this->service();

        $service->adjustExpiry($entitlement, new \DateTimeImmutable('2026-06-30'), null, 'Verlängert wegen Krankheit');

        self::assertEquals(new \DateTimeImmutable('2026-06-30'), $entitlement->getExpiresAt());
        self::assertSame(['persist', 'flush'], $log->names());
        $audit = $log->calls()[0][1] ?? null;
        self::assertInstanceOf(LeaveEntitlementAuditEntry::class, $audit);
        self::assertNull($audit->getActor());
        self::assertEquals(new \DateTimeImmutable('2026-03-31'), $audit->getOldExpiresAt());
        self::assertEquals(new \DateTimeImmutable('2026-06-30'), $audit->getNewExpiresAt());
        self::assertEquals(new \DateTimeImmutable(self::NOW), $audit->getOccurredAt());
    }

    /**
     * @return array{EntitlementAdminService, EntityManagerCallLog}
     */
    private function service(): array
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);

        return [new EntitlementAdminService($entityManager, new MockClock(new \DateTimeImmutable(self::NOW))), $log];
    }

    private function employee(): Employee
    {
        $company = new Company('Acme GmbH');

        return new Employee(
            $company,
            'Jane Doe',
            'EMP-0001',
            new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin'),
            WorkSchedule::standardFullTime(),
            new \DateTimeImmutable('2020-01-01'),
        );
    }
}
