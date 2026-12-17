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

namespace App\Tests\Integration\Application\Approval;

use App\Application\Approval\ApprovalConflictException;
use App\Application\Approval\ApprovalDecisionService;
use App\Application\Approval\ApprovalWorkflow;
use App\Application\Approval\InvalidTransitionException;
use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveEntitlement;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\Location;
use App\Domain\Enum\LeaveDayStatus;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Enum\LeaveEntitlementType;
use App\Domain\Enum\LeaveRequestStatus;
use App\Domain\Enum\Weekday;
use App\Domain\ValueObject\LeaveBreakdown;
use App\Domain\ValueObject\LeaveDay;
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\Common\EventManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Concurrency behaviour of manager decisions.
 *
 * A second EntityManager on the same connection stands in for a second PHP
 * process (web UI vs. Slack button): it holds its own, possibly stale, copy
 * of the same rows.
 */
#[CoversClass(ApprovalDecisionService::class)]
final class ApprovalDecisionServiceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ApprovalDecisionService $service;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->service = self::getContainer()->get(ApprovalDecisionService::class);
    }

    #[Test]
    public function approveBooksHoursAndPersistsStatus(): void
    {
        [$request, $manager, $entitlement] = $this->createPendingRequest();

        $this->service->approve($request, $manager);

        self::assertSame(LeaveRequestStatus::Approved, $request->getStatus());
        self::assertSame(40.0, $this->hoursUsedInDatabase($entitlement));
        self::assertSame('approved', $this->statusInDatabase($request));
    }

    #[Test]
    public function secondApprovalOfTheSameRequestBooksHoursOnlyOnce(): void
    {
        [$request, $manager, $entitlement] = $this->createPendingRequest();
        $requestId = $request->getId();
        self::assertNotNull($requestId);

        // The second "process" loads the request while it is still pending.
        $otherEm = $this->createSecondEntityManager();
        $staleRequest = $otherEm->find(LeaveRequest::class, $requestId);
        $staleManager = $otherEm->find(Employee::class, $manager->getId());
        self::assertNotNull($staleRequest);
        self::assertNotNull($staleManager);
        self::assertSame(LeaveRequestStatus::Pending, $staleRequest->getStatus());

        // First process approves and commits.
        $this->service->approve($request, $manager);
        self::assertSame(40.0, $this->hoursUsedInDatabase($entitlement));

        // Second process acts on its stale copy and must be turned away.
        $otherService = new ApprovalDecisionService(
            $otherEm,
            self::getContainer()->get(ApprovalWorkflow::class),
        );

        try {
            $otherService->approve($staleRequest, $staleManager);
            self::fail('The second approval must be rejected.');
        } catch (InvalidTransitionException) {
        }

        self::assertSame(40.0, $this->hoursUsedInDatabase($entitlement), 'Hours must be booked exactly once.');
        self::assertTrue($otherEm->isOpen(), 'A lost race is a normal outcome and must not close the EntityManager.');
    }

    #[Test]
    public function approvalOnAStaleEntitlementFailsWithAConflict(): void
    {
        [$request, $manager, $entitlement] = $this->createPendingRequest();
        $entitlementId = $entitlement->getId();
        self::assertNotNull($entitlementId);

        // Another process books hours on the same entitlement after this
        // process has loaded it.
        $otherEm = $this->createSecondEntityManager();
        $otherEntitlement = $otherEm->find(LeaveEntitlement::class, $entitlementId);
        self::assertNotNull($otherEntitlement);
        $otherEntitlement->consume(16.0);
        $otherEm->flush();

        try {
            $this->service->approve($request, $manager);
            self::fail('Writing over a newer entitlement version must fail.');
        } catch (ApprovalConflictException) {
        }

        self::assertSame(16.0, $this->hoursUsedInDatabase($entitlement), 'The other booking must not be overwritten.');
        self::assertSame('pending', $this->statusInDatabase($request));
    }

    #[Test]
    public function rejectPersistsStatus(): void
    {
        [$request, $manager, $entitlement] = $this->createPendingRequest();

        $this->service->reject($request, $manager, 'Teambesetzung');

        self::assertSame('rejected', $this->statusInDatabase($request));
        self::assertSame(0.0, $this->hoursUsedInDatabase($entitlement));
    }

    #[Test]
    public function confirmCancelReleasesHoursOnlyOnce(): void
    {
        [$request, $manager, $entitlement] = $this->createPendingRequest();
        $this->service->approve($request, $manager);
        self::getContainer()->get(ApprovalWorkflow::class)->requestCancel($request, $request->getEmployee());
        $this->em->flush();

        $otherEm = $this->createSecondEntityManager();
        $staleRequest = $otherEm->find(LeaveRequest::class, $request->getId());
        $staleManager = $otherEm->find(Employee::class, $manager->getId());
        self::assertNotNull($staleRequest);
        self::assertNotNull($staleManager);

        $this->service->confirmCancel($request, $manager);
        self::assertSame(0.0, $this->hoursUsedInDatabase($entitlement));

        $otherService = new ApprovalDecisionService(
            $otherEm,
            self::getContainer()->get(ApprovalWorkflow::class),
        );

        $this->expectException(InvalidTransitionException::class);
        $otherService->confirmCancel($staleRequest, $staleManager);
    }

    #[Test]
    public function leaveRequestAndEntitlementAreVersioned(): void
    {
        self::assertTrue($this->em->getClassMetadata(LeaveRequest::class)->isVersioned);
        self::assertTrue($this->em->getClassMetadata(LeaveEntitlement::class)->isVersioned);
    }

    private function createSecondEntityManager(): EntityManager
    {
        $eventManager = $this->em->getEventManager();
        self::assertInstanceOf(EventManager::class, $eventManager);

        return new EntityManager($this->em->getConnection(), $this->em->getConfiguration(), $eventManager);
    }

    private function hoursUsedInDatabase(LeaveEntitlement $entitlement): float
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT hours_used FROM leave_entitlements WHERE id = ?',
            [$entitlement->getId()],
        );

        self::assertIsNumeric($value);

        return (float) $value;
    }

    private function statusInDatabase(LeaveRequest $request): string
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT status FROM leave_requests WHERE id = ?',
            [$request->getId()],
        );

        self::assertIsString($value);

        return $value;
    }

    /**
     * @return array{0: LeaveRequest, 1: Employee, 2: LeaveEntitlement}
     */
    private function createPendingRequest(): array
    {
        $company = new Company('Concurrency GmbH');
        $this->em->persist($company);

        $location = new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $this->em->persist($location);

        $schedule = WorkSchedule::autoDistribute(40.0, [
            Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday,
        ]);

        $employee = new Employee(
            company: $company,
            fullName: 'Jane Doe',
            employeeNumber: 'EMP-1001',
            location: $location,
            workSchedule: $schedule,
            joinedAt: new \DateTimeImmutable('2020-01-01'),
        );
        $this->em->persist($employee);

        $manager = new Employee(
            company: $company,
            fullName: 'Max Manager',
            employeeNumber: 'EMP-1002',
            location: $location,
            workSchedule: $schedule,
            joinedAt: new \DateTimeImmutable('2018-01-01'),
        );
        $this->em->persist($manager);

        $urlaub = new AbsenceType(
            company: $company,
            name: 'Urlaub',
            deductsFromLeave: true,
            requiresApproval: true,
            color: '#3B82F6',
        );
        $this->em->persist($urlaub);

        $request = new LeaveRequest(
            employee: $employee,
            absenceType: $urlaub,
            startDate: new \DateTimeImmutable('2099-07-06'),
            endDate: new \DateTimeImmutable('2099-07-10'),
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable('2099-04-01 09:00:00'),
        );
        $request->applyBreakdown(new LeaveBreakdown([
            new LeaveDay(new \DateTimeImmutable('2099-07-06'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-07'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-08'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-09'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-10'), 8.0, LeaveDayStatus::Working),
        ]));
        $this->em->persist($request);

        $entitlement = new LeaveEntitlement($employee, 2099, LeaveEntitlementType::Regular, 240.0);
        $this->em->persist($entitlement);
        $this->em->flush();

        return [$request, $manager, $entitlement];
    }
}
