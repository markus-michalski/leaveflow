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

use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\User;
use App\Domain\Repository\EmployeeRepository;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Maps the logged-in admin User to its Employee for the audit-trail actor.
 * Returns null for IT-only admin accounts without an HR record — the audit
 * entry's actor is nullable, and the history panel and notifications fall
 * back to a generic "Administrator" label in that case.
 */
final readonly class AdminActorResolver
{
    public function __construct(
        private EmployeeRepository $employeeRepository,
    ) {
    }

    public function employeeFor(?UserInterface $user, Company $company): ?Employee
    {
        if (!$user instanceof User) {
            return null;
        }
        $employee = $this->employeeRepository->findOneBy(['user' => $user]);
        if (!$employee instanceof Employee || $employee->getCompany() !== $company) {
            return null;
        }

        return $employee;
    }
}
