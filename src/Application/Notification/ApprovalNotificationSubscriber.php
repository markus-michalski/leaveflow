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

namespace App\Application\Notification;

use App\Application\Approval\ApproverResolverInterface;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Enum\LeaveRequestTransition;
use App\Domain\Enum\NotificationType;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Translates LeaveRequest workflow transitions into outbound notifications.
 *
 * Subscribes to `workflow.leave_request_approval.completed` and dispatches
 * the matching NotificationType for transitions that warrant a notification:
 *
 *   approve, reject               -> ApprovalDecided to employee
 *   request_cancel                -> CancelRequested to approver
 *   confirm_cancel, deny_cancel   -> CancelDecided to employee
 *
 * The remaining two transitions (cancel_pending, cancel_recorded) are user
 * self-cancellations of unapproved requests and produce no notification.
 *
 * Persist-only: the dispatcher persists the Notification and the caller
 * (controller that triggered the workflow) flushes — same UnitOfWork
 * convention as ApprovalAuditSubscriber.
 *
 * If the recipient (employee or approver) has no User account the
 * notification is silently skipped — Phase 2 explicitly allows
 * Employee-without-User for ex-employees and imports.
 */
#[AsEventListener(event: 'workflow.leave_request_approval.completed')]
final readonly class ApprovalNotificationSubscriber
{
    public function __construct(
        private NotificationDispatcherInterface $dispatcher,
        private ApproverResolverInterface $approverResolver,
    ) {
    }

    /** @param CompletedEvent<LeaveRequest> $event */
    public function __invoke(CompletedEvent $event): void
    {
        $request = $event->getSubject();
        // @phpstan-ignore instanceof.alwaysTrue (defence-in-depth guard; event subject is typed via PHPDoc but runtime may differ)
        if (!$request instanceof LeaveRequest) {
            return;
        }

        $transition = $event->getTransition();
        if (null === $transition) {
            return;
        }

        $context = $event->getContext();
        $actor = $context['actor'] ?? null;
        $reason = (isset($context['reason']) && \is_string($context['reason']) && '' !== $context['reason'])
            ? $context['reason']
            : null;

        match (LeaveRequestTransition::tryFrom($transition->getName())) {
            LeaveRequestTransition::Approve => $this->dispatchApprovalDecided($request, $actor, 'approved', null),
            LeaveRequestTransition::Reject => $this->dispatchApprovalDecided($request, $actor, 'rejected', $reason),
            LeaveRequestTransition::CancelPending => $this->dispatchRequestWithdrawn($request),
            LeaveRequestTransition::RequestCancel => $this->dispatchCancelRequested($request),
            LeaveRequestTransition::ConfirmCancel => $this->dispatchCancelDecided($request, $actor, 'confirmed', null),
            LeaveRequestTransition::DenyCancel => $this->dispatchCancelDecided($request, $actor, 'denied', $reason),
            // cancel_recorded stays silent — Recorded requests never fired
            // ApprovalRequested in the first place (requiresApproval=false),
            // so no manager has a stale "needs decision" notification.
            default => null,
        };
    }

    private function dispatchApprovalDecided(LeaveRequest $request, mixed $actor, string $decision, ?string $reason): void
    {
        $recipient = $request->getEmployee()->getUser();
        if (null === $recipient) {
            return;
        }

        $approverName = $actor instanceof Employee ? $actor->getFullName() : '';

        $payload = [
            'decision' => $decision,
            'approverName' => $approverName,
            'absenceTypeName' => $request->getAbsenceType()->getName(),
            'startDate' => $request->getStartDate()->format('d.m.Y'),
            'endDate' => $request->getEndDate()->format('d.m.Y'),
        ];
        if (null !== $reason) {
            $payload['reason'] = $reason;
        }

        $this->dispatcher->dispatch(
            type: NotificationType::ApprovalDecided,
            recipient: $recipient,
            payload: $payload,
            relatedEntityType: LeaveRequest::class,
            relatedEntityId: $request->getId(),
        );
    }

    private function dispatchRequestWithdrawn(LeaveRequest $request): void
    {
        // Employee withdrew a Pending request before the manager decided.
        // Manager already has a stale ApprovalRequested notification, so
        // we owe them the heads-up. Recipient resolution mirrors
        // ApprovalRequested so the same person gets the close-the-loop ping.
        $approver = $this->approverResolver->resolve($request);
        if (null === $approver) {
            return;
        }

        $recipient = $approver->getUser();
        if (null === $recipient) {
            return;
        }

        $this->dispatcher->dispatch(
            type: NotificationType::RequestWithdrawn,
            recipient: $recipient,
            payload: [
                'employeeName' => $request->getEmployee()->getFullName(),
                'absenceTypeName' => $request->getAbsenceType()->getName(),
                'startDate' => $request->getStartDate()->format('d.m.Y'),
                'endDate' => $request->getEndDate()->format('d.m.Y'),
            ],
            relatedEntityType: LeaveRequest::class,
            relatedEntityId: $request->getId(),
        );
    }

    private function dispatchCancelRequested(LeaveRequest $request): void
    {
        $approver = $this->approverResolver->resolve($request);
        if (null === $approver) {
            return;
        }

        $recipient = $approver->getUser();
        if (null === $recipient) {
            return;
        }

        $this->dispatcher->dispatch(
            type: NotificationType::CancelRequested,
            recipient: $recipient,
            payload: [
                'employeeName' => $request->getEmployee()->getFullName(),
                'absenceTypeName' => $request->getAbsenceType()->getName(),
                'startDate' => $request->getStartDate()->format('d.m.Y'),
                'endDate' => $request->getEndDate()->format('d.m.Y'),
            ],
            relatedEntityType: LeaveRequest::class,
            relatedEntityId: $request->getId(),
        );
    }

    private function dispatchCancelDecided(LeaveRequest $request, mixed $actor, string $decision, ?string $reason): void
    {
        $recipient = $request->getEmployee()->getUser();
        if (null === $recipient) {
            return;
        }

        $approverName = $actor instanceof Employee ? $actor->getFullName() : '';

        $payload = [
            'decision' => $decision,
            'approverName' => $approverName,
            'absenceTypeName' => $request->getAbsenceType()->getName(),
            'startDate' => $request->getStartDate()->format('d.m.Y'),
            'endDate' => $request->getEndDate()->format('d.m.Y'),
        ];
        if (null !== $reason) {
            $payload['reason'] = $reason;
        }

        $this->dispatcher->dispatch(
            type: NotificationType::CancelDecided,
            recipient: $recipient,
            payload: $payload,
            relatedEntityType: LeaveRequest::class,
            relatedEntityId: $request->getId(),
        );
    }
}
