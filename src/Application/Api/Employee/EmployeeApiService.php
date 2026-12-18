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

namespace App\Application\Api\Employee;

use App\Application\Employee\EmployeeExitService;
use App\Application\Security\UserProvisioningServiceInterface;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Enum\UserRole;
use App\Domain\Enum\Weekday;
use App\Domain\Repository\EmployeeRepository;
use App\Domain\Repository\LocationRepository;
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class EmployeeApiService
{
    public function __construct(
        private readonly UserProvisioningServiceInterface $userProvisioning,
        private readonly EmployeeRepository $employeeRepository,
        private readonly LocationRepository $locationRepository,
        private readonly EmployeeExitService $exitService,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function create(CreateEmployeeRequest $request, Company $company): Employee
    {
        $location = $this->locationRepository->find($request->locationId);
        if (null === $location || $location->getCompany()->getId() !== $company->getId()) {
            throw new NotFoundHttpException('Location not found.');
        }

        if (null !== $this->employeeRepository->findOneByEmployeeNumber($company, $request->employeeNumber)) {
            throw new UnprocessableEntityHttpException('Employee number already in use.');
        }

        if ('admin' === strtolower($request->role)) {
            throw new UnprocessableEntityHttpException('Role "admin" cannot be assigned via the API.');
        }

        $role = match (strtolower($request->role)) {
            'manager' => UserRole::Manager,
            default => UserRole::Employee,
        };

        // Wrapping in a transaction ensures no orphan User row if Employee persist fails.
        return $this->entityManager->wrapInTransaction(function () use ($request, $company, $location, $role): Employee {
            $user = $this->userProvisioning->provisionLocal(
                company: $company,
                email: $request->email,
                role: $role,
            );

            $schedule = WorkSchedule::autoDistribute(
                $request->weeklyHours,
                [Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday],
            );

            // joinedAt format is already validated by #[Assert\Date] on the DTO.
            $joinedAt = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->joinedAt);
            \assert($joinedAt instanceof \DateTimeImmutable);

            $employee = new Employee(
                company: $company,
                fullName: $request->name,
                employeeNumber: $request->employeeNumber,
                location: $location,
                workSchedule: $schedule,
                joinedAt: $joinedAt,
                user: $user,
            );

            $this->entityManager->persist($employee);

            return $employee;
        });
    }

    public function update(Employee $employee, UpdateEmployeeRequest $request): void
    {
        if (null !== $request->name) {
            $employee->rename($request->name);
        }

        if (null !== $request->locationId) {
            $location = $this->locationRepository->find($request->locationId);
            if (null === $location || $location->getCompany()->getId() !== $employee->getCompany()->getId()) {
                throw new NotFoundHttpException('Location not found.');
            }
            $employee->reassignLocation($location);
        }

        if (null !== $request->weeklyHours) {
            $schedule = WorkSchedule::autoDistribute(
                $request->weeklyHours,
                [Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday],
            );
            $employee->updateSchedule($schedule);
        }

        $this->entityManager->flush();
    }

    public function deactivate(Employee $employee, ?\DateTimeImmutable $exitDate = null): void
    {
        $date = $exitDate ?? $this->clock->now();

        // Same rule as Employee::assertLeftAfterJoined(), checked here to answer 422.
        if ($date < $employee->getJoinedAt()) {
            throw new UnprocessableEntityHttpException('Exit date (default: today) must not be earlier than the join date.');
        }

        // EmployeeExitService does not flush (the caller owns the transaction).
        // Wrapping persists the exit date and the linked user's deactivation
        // together, mirroring create(); without this the API returned 204 but
        // never wrote the change.
        $this->entityManager->wrapInTransaction(function () use ($employee, $date): void {
            $this->exitService->execute($employee, $date, $employee->getCompany()->getExitLeaveHandling());
        });
    }
}
