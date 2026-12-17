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

use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\User;
use App\Domain\Repository\LeaveRequestAuditEntryRepository;
use App\Presentation\Form\RejectLeaveRequestFormType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Shared parts of the approval screens: the detail page with its two reason
 * forms, and the logged-in approver.
 */
abstract class AbstractApprovalDecisionController extends AbstractController
{
    public function __construct(
        protected readonly LeaveRequestAuditEntryRepository $auditRepository,
        protected readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Pass a submitted reason form to show it again with its errors.
     *
     * @param FormInterface<array{reason: string}|null>|null $rejectForm
     * @param FormInterface<array{reason: string}|null>|null $denyCancelForm
     */
    protected function renderDetail(
        LeaveRequest $leaveRequest,
        ?FormInterface $rejectForm = null,
        ?FormInterface $denyCancelForm = null,
        int $status = Response::HTTP_OK,
    ): Response {
        return $this->render('manager/approvals/show.html.twig', [
            'leaveRequest' => $leaveRequest,
            'auditEntries' => $this->auditRepository->findByLeaveRequest($leaveRequest),
            'rejectForm' => $rejectForm ?? $this->createForm(RejectLeaveRequestFormType::class),
            'denyCancelForm' => $denyCancelForm ?? $this->createForm(RejectLeaveRequestFormType::class),
        ], new Response('', $status));
    }

    protected function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    protected function currentEmployee(): Employee
    {
        $employee = $this->currentUser()->getEmployee();
        if (!$employee instanceof Employee) {
            // Admins without an employee record end up here if they try to act
            // on a request. The UI does not expose the action buttons for them
            // in that case, so this path is a defensive guard.
            throw $this->createAccessDeniedException('Cannot act on leave request without a linked employee record.');
        }

        return $employee;
    }
}
