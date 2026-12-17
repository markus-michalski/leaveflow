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

namespace App\Presentation\Controller\My;

use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\User;
use App\Domain\Repository\EmployeeRepository;
use App\Domain\Repository\LeaveRequestRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Shared lookups of the "my leave requests" screens: the employee record of
 * the logged-in user and one of that employee's own requests.
 */
abstract class AbstractOwnLeaveRequestController extends AbstractController
{
    public function __construct(
        protected readonly EmployeeRepository $employeeRepository,
        protected readonly LeaveRequestRepository $leaveRequestRepository,
        protected readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * A user without an employee record (e.g. an IT-only admin) is sent to
     * the profile page with a hint instead of an error.
     */
    protected function getEmployeeOrRedirect(): Employee|Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $employee = $this->employeeRepository->findOneByUser($user);
        if (null === $employee) {
            $this->addFlash('warning', $this->translator->trans('my.leave_requests.error.no_employee_record'));

            return $this->redirectToRoute('app_profile');
        }

        return $employee;
    }

    /**
     * Someone else's request answers 404, so its existence does not leak.
     */
    protected function findOwnRequest(int $id, Employee $employee): LeaveRequest
    {
        $leaveRequest = $this->leaveRequestRepository->find($id);
        if (null === $leaveRequest || $leaveRequest->getEmployee() !== $employee) {
            throw $this->createNotFoundException();
        }

        return $leaveRequest;
    }
}
