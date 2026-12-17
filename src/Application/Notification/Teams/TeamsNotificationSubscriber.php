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

namespace App\Application\Notification\Teams;

use App\Application\Notification\AfterFlushQueue;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Enum\LeaveRequestTransition;
use App\Domain\Event\LeaveRequestSubmittedEvent;
use App\Domain\Repository\CompanyRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Dispatches Microsoft Teams Adaptive Card notifications for leave request events.
 *
 * Listens on two channels:
 *   - LeaveRequestSubmittedEvent: fired by LeaveRequestService after a new Pending request is persisted
 *   - workflow.leave_request_approval.completed: fired by the Symfony Workflow on approve/reject transitions.
 *     The decision is not saved yet at that point, so the card waits in
 *     AfterFlushQueue until the flush that saves it has succeeded.
 *
 * All errors are swallowed by TeamsNotifier — a failing webhook must never
 * block the primary workflow.
 */
final readonly class TeamsNotificationSubscriber
{
    public function __construct(
        private CompanyRepository $companyRepository,
        private TeamsNotifierInterface $notifier,
        private TeamsCardBuilder $cardBuilder,
        private AfterFlushQueue $afterFlush,
    ) {
    }

    #[AsEventListener(event: LeaveRequestSubmittedEvent::class)]
    public function onLeaveRequestSubmitted(LeaveRequestSubmittedEvent $event): void
    {
        $webhookUrl = $this->resolveWebhookUrl();
        if (null === $webhookUrl) {
            return;
        }

        $card = $this->cardBuilder->buildPendingRequestCard($event->leaveRequest);
        $this->notifier->send($webhookUrl, $card);
    }

    /** @param CompletedEvent<LeaveRequest> $event */
    #[AsEventListener(event: 'workflow.leave_request_approval.completed')]
    public function onWorkflowCompleted(CompletedEvent $event): void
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

        $transitionName = $transition->getName();
        if (!\in_array($transitionName, [LeaveRequestTransition::Approve->value, LeaveRequestTransition::Reject->value], true)) {
            return;
        }

        $webhookUrl = $this->resolveWebhookUrl();
        if (null === $webhookUrl) {
            return;
        }

        $context = $event->getContext();
        $actor = $context['actor'] ?? null;
        $decidedBy = $actor instanceof Employee ? $actor->getFullName() : '';
        $decision = LeaveRequestTransition::Approve->value === $transitionName ? 'approved' : 'rejected';

        $this->afterFlush->defer(function () use ($request, $decision, $decidedBy, $webhookUrl): void {
            $card = $this->cardBuilder->buildDecisionCard($request, $decision, $decidedBy);
            $this->notifier->send($webhookUrl, $card);
        });
    }

    private function resolveWebhookUrl(): ?string
    {
        $company = $this->companyRepository->findOneBy([]);
        if (null === $company || !$company->isTeamsEnabled()) {
            return null;
        }

        return $company->getTeamsWebhookUrl();
    }
}
