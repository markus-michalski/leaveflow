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

use App\Application\Admin\EmployeeAdminService;
use App\Application\Employee\EmployeeExitService;
use App\Application\Entitlement\EntitlementBalanceReader;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\Location;
use App\Domain\Enum\ExitLeaveHandling;
use App\Domain\Repository\LeaveEntitlementRepository;
use App\Domain\ValueObject\WorkSchedule;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(EmployeeAdminService::class)]
final class EmployeeAdminServiceTest extends TestCase
{
    #[Test]
    public function createPersistsTheEmployeeAndFlushes(): void
    {
        $employee = $this->employee();
        [$service, $log] = $this->service();

        $service->create($employee);

        self::assertSame([['persist', $employee], ['flush']], $log->calls());
    }

    #[Test]
    public function saveFlushesTheChanges(): void
    {
        [$service, $log] = $this->service();

        $service->save($this->employee());

        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function exitMarksTheEmployeeAsLeftFlushesAndReturnsTheSummary(): void
    {
        $employee = $this->employee();
        [$service, $log] = $this->service();
        $exitDate = new \DateTimeImmutable('2026-06-30');

        $summary = $service->exit($employee, $exitDate, ExitLeaveHandling::PayOut);

        self::assertEquals($exitDate, $employee->getLeftAt());
        self::assertEquals($exitDate, $summary->exitDate);
        self::assertSame(['flush'], $log->names());
    }

    #[Test]
    public function aRejectedExitIsNotFlushed(): void
    {
        $employee = $this->employee();
        [$service, $log] = $this->service();

        try {
            // Exit before the join date is refused by the entity.
            $service->exit($employee, new \DateTimeImmutable('2019-12-31'), ExitLeaveHandling::PayOut);
            self::fail('An exit before the join date must be refused.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], $log->names());
    }

    /**
     * @return array{EmployeeAdminService, EntityManagerCallLog}
     */
    private function service(): array
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);
        $repository = $this->createStub(LeaveEntitlementRepository::class);
        $repository->method('findByEmployeeAndYear')->willReturn([]);
        $exitService = new EmployeeExitService(
            new EntitlementBalanceReader($repository),
            new MockClock(new \DateTimeImmutable('2026-06-01')),
        );

        return [new EmployeeAdminService($entityManager, $exitService), $log];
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
