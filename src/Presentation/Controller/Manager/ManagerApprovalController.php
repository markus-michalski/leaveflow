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

namespace App\Presentation\Controller\Manager;

use App\Application\Approval\ApprovalConflictException;
use App\Application\Approval\ApprovalDecisionService;
use App\Application\Approval\InvalidTransitionException;
use App\Application\Approval\LeaveRequestApprovalAttribute;
use App\Application\Approval\RejectionReasonRequiredException;
use App\Application\Company\CurrentCompanyResolver;
use App\Application\Entitlement\InsufficientEntitlementBalanceException;
use App\Application\Input\InputValue;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\LeaveRequestAuditEntryRepository;
use App\Domain\Repository\LeaveRequestRepository;
use App\Presentation\Form\RejectLeaveRequestFormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Manager-facing approval surface for LeaveRequests.
 *
 * List + detail + approve/reject; the cancellation decisions live in
 * ManagerCancellationController. Access is gated by the approval voter — the
 * controller hands the subject to the Voter instead of re-implementing
 * dept-lead/deputy checks.
 *
 * Admins see everything company-wide (bypass via repository). Managers see
 * only requests routed to them by ApproverResolver's rules (dept.lead or
 * dept.deputy, excluding self-approval).
 */
#[Route('/manager/approvals', name: 'app_manager_approval_')]
#[IsGranted(UserRole::ROLE_MANAGER)]
final class ManagerApprovalController extends AbstractApprovalDecisionController
{
    public function __construct(
        LeaveRequestAuditEntryRepository $auditRepository,
        TranslatorInterface $translator,
        private readonly LeaveRequestRepository $leaveRequestRepository,
        private readonly CurrentCompanyResolver $companies,
        private readonly ApprovalDecisionService $decisions,
    ) {
        parent::__construct($auditRepository, $translator);
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $user = $this->currentUser();
        // Toggle: ?filter=open (default, current behavior) or ?filter=all
        // (full team / company history, regardless of status). Admin gets
        // company-wide scope on both; manager stays inside their own
        // department (matches ApproverResolver's lead/deputy boundary).
        $filter = 'all' === $request->query->get('filter') ? 'all' : 'open';

        if (UserRole::Admin === $user->getRole()) {
            $company = $this->companies->require();
            $requests = 'all' === $filter
                ? $this->leaveRequestRepository->findAllInCompany($company)
                : $this->leaveRequestRepository->findActionableInCompany($company);
        } else {
            $employee = $user->getEmployee();
            if (!$employee instanceof Employee) {
                // Non-admin without an employee link cannot approve anything.
                $requests = [];
            } else {
                $requests = 'all' === $filter
                    ? $this->leaveRequestRepository->findAllByApprover($employee)
                    : $this->leaveRequestRepository->findActionableByApprover($employee);
            }
        }

        return $this->render('manager/approvals/index.html.twig', [
            'requests' => $requests,
            'filter' => $filter,
        ]);
    }

    #[Route('/{id}', name: 'show', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function show(LeaveRequest $leaveRequest): Response
    {
        // Loosened from the four action attributes to View so a dept lead or
        // deputy can also pull up an already-decided request from the
        // history tab. The show template already gates the action forms on
        // status, so loosening the GET doesn't expose extra buttons.
        $this->denyAccessUnlessGranted(LeaveRequestApprovalAttribute::View->value, $leaveRequest);

        return $this->renderDetail($leaveRequest);
    }

    #[Route('/{id}/approve', name: 'approve', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function approve(Request $request, LeaveRequest $leaveRequest): Response
    {
        $this->denyAccessUnlessGranted(LeaveRequestApprovalAttribute::Approve->value, $leaveRequest);

        $token = (string) $request->request->get('_token');
        if (!$this->isCsrfTokenValid('approve-leave-request-'.$leaveRequest->getId(), $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->decisions->approve($leaveRequest, $this->currentEmployee());
            $this->addFlash('success', $this->translator->trans('manager.approvals.flash.approved', [
                '%name%' => $leaveRequest->getEmployee()->getFullName(),
            ]));
        } catch (InvalidTransitionException $e) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.invalid_transition'));
        } catch (InsufficientEntitlementBalanceException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.insufficient_balance'));
        } catch (ApprovalConflictException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.conflict'));
        }

        return $this->redirectToRoute('app_manager_approval_index');
    }

    #[Route('/{id}/reject', name: 'reject', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reject(Request $request, LeaveRequest $leaveRequest): Response
    {
        $this->denyAccessUnlessGranted(LeaveRequestApprovalAttribute::Reject->value, $leaveRequest);

        $form = $this->createForm(RejectLeaveRequestFormType::class);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderDetail($leaveRequest, rejectForm: $form, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $reason = InputValue::string($form->get('reason')->getData());

        try {
            $this->decisions->reject($leaveRequest, $this->currentEmployee(), $reason);
            $this->addFlash('success', $this->translator->trans('manager.approvals.flash.rejected', [
                '%name%' => $leaveRequest->getEmployee()->getFullName(),
            ]));
        } catch (RejectionReasonRequiredException) {
            $form->get('reason')->addError(new FormError(
                $this->translator->trans('manager.approvals.reject.reason_required'),
            ));

            return $this->renderDetail($leaveRequest, rejectForm: $form, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidTransitionException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.invalid_transition'));
        } catch (ApprovalConflictException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.conflict'));
        }

        return $this->redirectToRoute('app_manager_approval_index');
    }
}
