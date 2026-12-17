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

namespace App\Presentation\Controller;

use App\Application\Calendar\TeamCalendarHolidays;
use App\Domain\Entity\Employee;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\AbsenceTypeRepository;
use App\Domain\Repository\DepartmentRepository;
use App\Domain\Repository\EmployeeRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Team Calendar (Phase 7) — read-only calendar of approved leave requests for
 * the current user's company.
 *
 * - Default scope: current user's department (admins see the whole company).
 * - The HTML page is just the FullCalendar shell; the Stimulus controller
 *   loads the events from TeamCalendarEventsController.
 */
#[Route('/team/calendar', name: 'app_team_calendar_')]
#[IsGranted('ROLE_USER')]
final class TeamCalendarController extends AbstractController
{
    public function __construct(
        private readonly EmployeeRepository $employeeRepository,
        private readonly DepartmentRepository $departmentRepository,
        private readonly AbsenceTypeRepository $absenceTypeRepository,
        private readonly TeamCalendarHolidays $holidays,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(#[CurrentUser] User $user): Response
    {
        $company = $user->getCompany();
        $employee = $this->employeeRepository->findOneBy(['user' => $user]);

        $defaultDepartmentId = $this->resolveDefaultDepartmentId($employee);

        return $this->render('team/calendar/index.html.twig', [
            'departments' => $this->departmentRepository->findBy(
                ['company' => $company],
                ['name' => 'ASC'],
            ),
            'absenceTypes' => $this->absenceTypeRepository->findBy(
                ['company' => $company],
                ['name' => 'ASC'],
            ),
            'defaultDepartmentId' => $defaultDepartmentId,
            'isAdmin' => $this->isGranted(UserRole::ROLE_ADMIN),
            'holidays' => $this->holidays->forCompany($company),
        ]);
    }

    private function resolveDefaultDepartmentId(?Employee $employee): ?int
    {
        if ($this->isGranted(UserRole::ROLE_ADMIN)) {
            return null;
        }

        return $employee?->getDepartment()?->getId();
    }
}
