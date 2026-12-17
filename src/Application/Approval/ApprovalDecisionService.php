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

namespace App\Application\Approval;

use App\Application\Notification\AfterFlushQueue;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;

/**
 * Saves a decision on a leave request: approve, reject, confirm or deny a
 * cancellation (managers), withdraw or request a cancellation (employees).
 * The web UI and the Slack buttons both go through here.
 *
 * Each decision runs in one transaction. The request row is locked
 * (SELECT ... FOR UPDATE) and re-read before the transition is checked, so a
 * second decision arriving at the same time waits for the first and then
 * sees its result instead of the stale status it loaded earlier. The
 * transition, the entitlement booking it triggers and the audit entry are
 * committed together. Slack, Teams and e-mail messages that the decision
 * queues leave only after the COMMIT: the queue is held for the transaction
 * and dropped when it fails.
 *
 * Errors:
 * - InvalidTransitionException / RejectionReasonRequiredException /
 *   CancellationNotAllowedException: the
 *   decision is not allowed (for example, already decided). Nothing changed,
 *   the EntityManager stays usable.
 * - EntitlementReleaseException: confirming a cancellation cannot give the
 *   hours back. Same outcome as the insufficient balance below.
 * - InsufficientEntitlementBalanceException: the entitlement does not cover
 *   the approval. The booking runs before the new status is set, so the
 *   notification listeners never ran; the transaction was rolled back and
 *   the EntityManager is closed.
 * - ApprovalConflictException: another write to the request or one of its
 *   entitlements got there first (version check, lock timeout or deadlock).
 *   The transaction was rolled back and the EntityManager is closed.
 */
final readonly class ApprovalDecisionService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ApprovalWorkflow $approvalWorkflow,
        private AfterFlushQueue $afterFlush,
    ) {
    }

    public function approve(LeaveRequest $request, Employee $approver): void
    {
        $this->decide($request, fn () => $this->approvalWorkflow->approve($request, $approver));
    }

    public function reject(LeaveRequest $request, Employee $approver, string $reason): void
    {
        $this->decide($request, fn () => $this->approvalWorkflow->reject($request, $approver, $reason));
    }

    /** The employee withdraws their own pending or recorded request. */
    public function cancelDirect(LeaveRequest $request, Employee $employee): void
    {
        $this->decide($request, fn () => $this->approvalWorkflow->cancelDirect($request, $employee));
    }

    /** The employee asks to cancel an approved request. */
    public function requestCancel(LeaveRequest $request, Employee $employee): void
    {
        $this->decide($request, fn () => $this->approvalWorkflow->requestCancel($request, $employee));
    }

    public function confirmCancel(LeaveRequest $request, Employee $manager): void
    {
        $this->decide($request, fn () => $this->approvalWorkflow->confirmCancel($request, $manager));
    }

    public function denyCancel(LeaveRequest $request, Employee $manager, string $reason): void
    {
        $this->decide($request, fn () => $this->approvalWorkflow->denyCancel($request, $manager, $reason));
    }

    /**
     * @param callable(): void $transition
     */
    private function decide(LeaveRequest $request, callable $transition): void
    {
        $this->afterFlush->hold();

        try {
            $refused = $this->entityManager->wrapInTransaction(
                function () use ($request, $transition): InvalidTransitionException|RejectionReasonRequiredException|CancellationNotAllowedException|null {
                    $this->entityManager->refresh($request, LockMode::PESSIMISTIC_WRITE);

                    try {
                        $transition();
                    } catch (InvalidTransitionException|RejectionReasonRequiredException|CancellationNotAllowedException $e) {
                        // Thrown before anything is changed: commit the empty
                        // transaction so the EntityManager stays open.
                        return $e;
                    }

                    return null;
                },
            );
        } catch (OptimisticLockException|LockWaitTimeoutException|DeadlockException $e) {
            $this->afterFlush->abandonHeld();

            throw new ApprovalConflictException($e);
        } catch (\Throwable $e) {
            $this->afterFlush->abandonHeld();

            throw $e;
        }

        $this->afterFlush->releaseHeld();

        if (null !== $refused) {
            throw $refused;
        }
    }
}
