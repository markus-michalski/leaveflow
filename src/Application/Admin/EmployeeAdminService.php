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

use App\Application\Employee\EmployeeExitService;
use App\Application\Employee\ExitSummary;
use App\Domain\Entity\Employee;
use App\Domain\Enum\ExitLeaveHandling;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes employees maintained under /admin/employees.
 *
 * The caller builds or mutates the Employee through its domain methods;
 * this service owns the write and the flush.
 */
final readonly class EmployeeAdminService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EmployeeExitService $exitService,
    ) {
    }

    public function create(Employee $employee): void
    {
        $this->entityManager->persist($employee);
        $this->entityManager->flush();
    }

    /**
     * Flushes the unit of work after the caller changed the employee through its
     * domain methods; anything else pending is written in the same flush.
     */
    public function save(Employee $employee): void
    {
        $this->entityManager->flush();
    }

    /**
     * Records the exit and writes it. Nothing is written when the exit is
     * refused (for example an exit date before the join date).
     *
     * @throws \InvalidArgumentException when the exit is refused
     */
    public function exit(Employee $employee, \DateTimeImmutable $exitDate, ExitLeaveHandling $handling): ExitSummary
    {
        $summary = $this->exitService->execute($employee, $exitDate, $handling);
        $this->entityManager->flush();

        return $summary;
    }
}
