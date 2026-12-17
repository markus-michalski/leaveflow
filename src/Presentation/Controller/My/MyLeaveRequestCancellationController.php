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

use App\Application\Approval\ApprovalConflictException;
use App\Application\Approval\ApprovalDecisionService;
use App\Application\Approval\CancellationNotAllowedException;
use App\Application\Approval\InvalidTransitionException;
use App\Domain\Repository\EmployeeRepository;
use App\Domain\Repository\LeaveRequestRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Withdrawing a pending request, cancelling a recorded one, and asking the
 * approver to cancel an approved one.
 */
#[Route('/my/leave-requests', name: 'app_my_leave_request_')]
#[IsGranted('ROLE_USER')]
final class MyLeaveRequestCancellationController extends AbstractOwnLeaveRequestController
{
    public function __construct(
        EmployeeRepository $employeeRepository,
        LeaveRequestRepository $leaveRequestRepository,
        TranslatorInterface $translator,
        private readonly ApprovalDecisionService $decisions,
    ) {
        parent::__construct($employeeRepository, $leaveRequestRepository, $translator);
    }

    #[Route('/{id}/cancel', name: 'cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancel(int $id, Request $request): Response
    {
        $employee = $this->getEmployeeOrRedirect();
        if ($employee instanceof Response) {
            return $employee;
        }

        $leaveRequest = $this->findOwnRequest($id, $employee);

        if (!$this->isCsrfTokenValid('cancel-leave-request-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->decisions->cancelDirect($leaveRequest, $employee);
            $this->addFlash('success', $this->translator->trans('my.leave_requests.flash.cancelled'));
        } catch (InvalidTransitionException) {
            $this->addFlash('error', $this->translator->trans('my.leave_requests.error.cancel_not_allowed'));
        } catch (ApprovalConflictException) {
            $this->addFlash('error', $this->translator->trans('my.leave_requests.error.conflict'));
        }

        return $this->redirectToRoute('app_my_leave_request_show', ['id' => $id]);
    }

    #[Route('/{id}/request-cancel', name: 'request_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function requestCancel(int $id, Request $request): Response
    {
        $employee = $this->getEmployeeOrRedirect();
        if ($employee instanceof Response) {
            return $employee;
        }

        $leaveRequest = $this->findOwnRequest($id, $employee);

        if (!$this->isCsrfTokenValid('request-cancel-leave-request-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->decisions->requestCancel($leaveRequest, $employee);
            $this->addFlash('success', $this->translator->trans('my.leave_requests.flash.cancel_requested'));
        } catch (CancellationNotAllowedException) {
            $this->addFlash('error', $this->translator->trans('my.leave_requests.error.request_cancel_too_late'));
        } catch (InvalidTransitionException) {
            $this->addFlash('error', $this->translator->trans('my.leave_requests.error.request_cancel_not_allowed'));
        } catch (ApprovalConflictException) {
            $this->addFlash('error', $this->translator->trans('my.leave_requests.error.conflict'));
        }

        return $this->redirectToRoute('app_my_leave_request_show', ['id' => $id]);
    }
}
