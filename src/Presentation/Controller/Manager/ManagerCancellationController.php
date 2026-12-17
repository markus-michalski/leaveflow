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
use App\Application\Entitlement\EntitlementReleaseException;
use App\Application\Input\InputValue;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\LeaveRequestAuditEntryRepository;
use App\Presentation\Form\RejectLeaveRequestFormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Decisions on a cancellation the employee asked for: confirm or deny.
 * Access is gated by the approval voter, as on ManagerApprovalController.
 */
#[Route('/manager/approvals', name: 'app_manager_approval_')]
#[IsGranted(UserRole::ROLE_MANAGER)]
final class ManagerCancellationController extends AbstractApprovalDecisionController
{
    public function __construct(
        LeaveRequestAuditEntryRepository $auditRepository,
        TranslatorInterface $translator,
        private readonly ApprovalDecisionService $decisions,
    ) {
        parent::__construct($auditRepository, $translator);
    }

    #[Route('/{id}/confirm-cancel', name: 'confirm_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function confirmCancel(Request $request, LeaveRequest $leaveRequest): Response
    {
        $this->denyAccessUnlessGranted(LeaveRequestApprovalAttribute::ConfirmCancel->value, $leaveRequest);

        $token = (string) $request->request->get('_token');
        if (!$this->isCsrfTokenValid('confirm-cancel-leave-request-'.$leaveRequest->getId(), $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->decisions->confirmCancel($leaveRequest, $this->currentEmployee());
            $this->addFlash('success', $this->translator->trans('manager.approvals.flash.cancel_confirmed', [
                '%name%' => $leaveRequest->getEmployee()->getFullName(),
            ]));
        } catch (InvalidTransitionException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.invalid_transition'));
        } catch (EntitlementReleaseException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.release_failed'));
        } catch (ApprovalConflictException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.conflict'));
        }

        return $this->redirectToRoute('app_manager_approval_index');
    }

    #[Route('/{id}/deny-cancel', name: 'deny_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function denyCancel(Request $request, LeaveRequest $leaveRequest): Response
    {
        $this->denyAccessUnlessGranted(LeaveRequestApprovalAttribute::DenyCancel->value, $leaveRequest);

        $form = $this->createForm(RejectLeaveRequestFormType::class);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderDetail($leaveRequest, denyCancelForm: $form, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $reason = InputValue::string($form->get('reason')->getData());

        try {
            $this->decisions->denyCancel($leaveRequest, $this->currentEmployee(), $reason);
            $this->addFlash('success', $this->translator->trans('manager.approvals.flash.cancel_denied', [
                '%name%' => $leaveRequest->getEmployee()->getFullName(),
            ]));
        } catch (RejectionReasonRequiredException) {
            $form->get('reason')->addError(new FormError(
                $this->translator->trans('manager.approvals.deny_cancel.reason_required'),
            ));

            return $this->renderDetail($leaveRequest, denyCancelForm: $form, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidTransitionException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.invalid_transition'));
        } catch (ApprovalConflictException) {
            $this->addFlash('error', $this->translator->trans('manager.approvals.flash.conflict'));
        }

        return $this->redirectToRoute('app_manager_approval_index');
    }
}
