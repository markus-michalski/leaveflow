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

namespace App\Tests\Integration\Repository;

use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\Location;
use App\Domain\Enum\LeaveDayStatus;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Enum\LeaveRequestStatus;
use App\Domain\Enum\Weekday;
use App\Domain\Repository\LeaveRequestRepository;
use App\Domain\ValueObject\LeaveBreakdown;
use App\Domain\ValueObject\LeaveDay;
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * LeaveRequestRepository::findPendingNeedingEscalation against a real
 * database: the per-company threshold, its exact boundary, and the filters
 * on status and the escalation mark.
 */
#[CoversClass(LeaveRequestRepository::class)]
final class LeaveRequestEscalationQueryTest extends KernelTestCase
{
    private const string NOW = '2099-04-10 12:00:00';

    private EntityManagerInterface $em;
    private LeaveRequestRepository $repository;

    /** @var array<int, AbsenceType> absence type per employee, keyed by object id */
    private array $types = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(LeaveRequestRepository::class);
    }

    #[Test]
    public function returnsRequestsAtOrPastTheThresholdOldestFirst(): void
    {
        $employee = $this->employeeOf($this->company('Acme', 3));

        $past = $this->storeRequest($employee, '2099-04-05 08:00:00');
        $exact = $this->storeRequest($employee, '2099-04-07 12:00:00');
        $this->storeRequest($employee, '2099-04-07 12:00:01');
        $this->storeRequest($employee, '2099-04-09 12:00:00');
        $this->em->flush();

        $ids = $this->idsDueAt(self::NOW);

        self::assertSame([$past->getId(), $exact->getId()], $ids);
    }

    #[Test]
    public function usesTheThresholdOfTheRequestersCompany(): void
    {
        $quick = $this->employeeOf($this->company('Quick', 1));
        $patient = $this->employeeOf($this->company('Patient', 7));

        $quickRequest = $this->storeRequest($quick, '2099-04-08 12:00:00');
        $this->storeRequest($patient, '2099-04-08 12:00:00');
        $patientRequest = $this->storeRequest($patient, '2099-04-03 12:00:00');
        $this->em->flush();

        $ids = $this->idsDueAt(self::NOW);

        self::assertSame([$patientRequest->getId(), $quickRequest->getId()], $ids);
    }

    #[Test]
    public function skipsAlreadyEscalatedAndNonPendingRequests(): void
    {
        $employee = $this->employeeOf($this->company('Acme', 3));

        $escalated = $this->storeRequest($employee, '2099-04-01 08:00:00');
        $escalated->markEscalationNotified(new \DateTimeImmutable('2099-04-05 08:00:00'));

        $approved = $this->storeRequest($employee, '2099-04-01 08:00:00');
        (new \ReflectionProperty(LeaveRequest::class, 'status'))->setValue($approved, LeaveRequestStatus::Approved);

        $due = $this->storeRequest($employee, '2099-04-01 08:00:00');
        $this->em->flush();

        self::assertSame([$due->getId()], $this->idsDueAt(self::NOW));
    }

    #[Test]
    public function loadsEmployeeCompanyAndAbsenceTypeWithTheRequests(): void
    {
        $employee = $this->employeeOf($this->company('Acme', 3));
        $this->storeRequest($employee, '2099-04-01 08:00:00');
        $this->em->flush();
        $this->em->clear();

        $requests = $this->repository->findPendingNeedingEscalation(new \DateTimeImmutable(self::NOW));

        self::assertCount(1, $requests);
        $uow = $this->em->getUnitOfWork();
        self::assertFalse($uow->isUninitializedObject($requests[0]->getEmployee()));
        self::assertFalse($uow->isUninitializedObject($requests[0]->getEmployee()->getCompany()));
        self::assertFalse($uow->isUninitializedObject($requests[0]->getAbsenceType()));
    }

    /**
     * @return list<int|null>
     */
    private function idsDueAt(string $now): array
    {
        $this->em->clear();

        return array_map(
            static fn (LeaveRequest $request): ?int => $request->getId(),
            $this->repository->findPendingNeedingEscalation(new \DateTimeImmutable($now)),
        );
    }

    private function company(string $name, int $escalationDays): Company
    {
        $company = new Company($name, 36, $escalationDays);
        $this->em->persist($company);

        return $company;
    }

    private function employeeOf(Company $company): Employee
    {
        $location = new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $this->em->persist($location);

        $employee = new Employee(
            company: $company,
            fullName: 'Employee of '.$company->getName(),
            employeeNumber: 'E-'.$company->getName(),
            location: $location,
            workSchedule: WorkSchedule::autoDistribute(40.0, [
                Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday,
            ]),
            joinedAt: new \DateTimeImmutable('2020-01-01'),
        );
        $this->em->persist($employee);

        $type = new AbsenceType($company, 'Urlaub', true, true, '#3B82F6');
        $this->em->persist($type);
        $this->types[spl_object_id($employee)] = $type;

        return $employee;
    }

    private function storeRequest(Employee $employee, string $requestedAt): LeaveRequest
    {
        $day = new \DateTimeImmutable('2099-07-06');
        $request = new LeaveRequest(
            employee: $employee,
            absenceType: $this->types[spl_object_id($employee)],
            startDate: $day,
            endDate: $day,
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable($requestedAt),
        );
        $request->applyBreakdown(new LeaveBreakdown([new LeaveDay($day, 8.0, LeaveDayStatus::Working)]));
        $this->em->persist($request);

        return $request;
    }
}
