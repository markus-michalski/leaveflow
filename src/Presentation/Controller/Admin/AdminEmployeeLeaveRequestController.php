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

namespace App\Presentation\Controller\Admin;

use App\Application\Company\CurrentCompanyResolver;
use App\Domain\Entity\Employee;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\LeaveRequestRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Leave request history of one employee, with a per-year summary.
 */
#[Route('/admin/employees', name: 'app_admin_employee_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminEmployeeLeaveRequestController extends AbstractController
{
    public function __construct(
        private readonly CurrentCompanyResolver $companies,
        private readonly LeaveRequestRepository $leaveRequestRepository,
    ) {
    }

    #[Route('/{id}/leave-requests', name: 'leave_requests', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function leaveRequests(Request $request, Employee $employee): Response
    {
        if ($employee->getCompany() !== $this->companies->require()) {
            throw $this->createNotFoundException();
        }

        $yearParam = $request->query->get('year');
        $year = \is_string($yearParam) && '' !== $yearParam && ctype_digit($yearParam)
            ? (int) $yearParam
            : null;

        $allRequests = $this->leaveRequestRepository->findAllByEmployee($employee, null);

        // Build year-filter dropdown options from the employee's actual
        // request history (start-year). De-duplicated, newest first.
        $availableYears = [];
        foreach ($allRequests as $req) {
            $availableYears[(int) $req->getStartDate()->format('Y')] = true;
        }
        $availableYears = array_keys($availableYears);
        rsort($availableYears);

        $filteredRequests = null === $year
            ? $allRequests
            : $this->leaveRequestRepository->findAllByEmployee($employee, $year);

        // Aggregate hours by year × absence type for the summary card.
        $yearAggregates = [];
        foreach ($allRequests as $req) {
            $reqYear = (int) $req->getStartDate()->format('Y');
            $typeName = $req->getAbsenceType()->getName();
            $yearAggregates[$reqYear][$typeName] = ($yearAggregates[$reqYear][$typeName] ?? 0.0) + $req->getTotalHours();
        }
        krsort($yearAggregates);

        return $this->render('admin/employees/leave_requests.html.twig', [
            'employee' => $employee,
            'requests' => $filteredRequests,
            'availableYears' => $availableYears,
            'selectedYear' => $year,
            'yearAggregates' => $yearAggregates,
        ]);
    }
}
