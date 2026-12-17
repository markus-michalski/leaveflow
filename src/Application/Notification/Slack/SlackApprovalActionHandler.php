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

namespace App\Application\Notification\Slack;

use App\Application\Approval\ApprovalConflictException;
use App\Application\Approval\ApprovalDecisionService;
use App\Application\Approval\InvalidTransitionException;
use App\Application\Entitlement\InsufficientEntitlementBalanceException;
use App\Application\Input\InputValue;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Enum\LeaveRequestTransition;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\LeaveRequestRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Approve / Reject button clicks on leave-request cards (Slack
 * `block_actions` payloads). Replies to the person who clicked follow
 * their LeaveFlow locale; the replaced channel message and the stored
 * rejection reason use the default locale, like the cards themselves.
 */
final readonly class SlackApprovalActionHandler
{
    public function __construct(
        private SlackUserResolver $userResolver,
        private SlackNotifierInterface $notifier,
        private ApprovalDecisionService $decisions,
        private LeaveRequestRepository $leaveRequestRepository,
        private TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed> the immediate JSON answer to Slack
     */
    public function handle(array $payload): array
    {
        $actions = (array) ($payload['actions'] ?? []);
        $responseUrl = InputValue::string($payload['response_url'] ?? null);
        /** @var array<string, mixed> $slackUser */
        $slackUser = (array) ($payload['user'] ?? []);

        $actor = $this->userResolver->resolveEmployee(InputValue::string($slackUser['id'] ?? null));
        if (null === $actor) {
            return [
                'response_type' => 'ephemeral',
                'text' => $this->translator->trans('slack.interactive.not_linked', [], null, $this->defaultLocale),
                'replace_original' => false,
            ];
        }
        $locale = $actor->getUser()?->getLocale() ?? $this->defaultLocale;

        foreach ($actions as $action) {
            /** @var array<string, mixed> $action */
            $actionId = InputValue::string($action['action_id'] ?? null);
            [$actionName, $requestId] = $this->parseActionId($actionId);
            $transition = null === $actionName ? null : LeaveRequestTransition::tryFrom($actionName);
            if (null === $requestId) {
                continue;
            }

            $leaveRequest = $this->leaveRequestRepository->find($requestId);
            if (null === $leaveRequest) {
                continue;
            }

            if (!$this->isActorAuthorizedToDecide($actor, $leaveRequest)) {
                $this->replyEphemeral($responseUrl, 'slack.interactive.not_authorized', $locale);
                continue;
            }

            try {
                if (LeaveRequestTransition::Approve === $transition) {
                    $this->decisions->approve($leaveRequest, $actor);
                } elseif (LeaveRequestTransition::Reject === $transition) {
                    $reason = $this->translator->trans('slack.interactive.reject_reason', [], null, $this->defaultLocale);
                    $this->decisions->reject($leaveRequest, $actor, $reason);
                } else {
                    continue;
                }

                if ('' !== $responseUrl) {
                    $statusKey = LeaveRequestTransition::Approve === $transition
                        ? 'slack.interactive.approved_by'
                        : 'slack.interactive.rejected_by';
                    $this->notifier->sendResponseUrl($responseUrl, [
                        'replace_original' => true,
                        'text' => $this->translator->trans($statusKey, ['%name%' => $actor->getFullName()], null, $this->defaultLocale),
                    ]);
                }
            } catch (InvalidTransitionException) {
                $this->replyEphemeral($responseUrl, 'slack.interactive.not_changeable', $locale);
            } catch (InsufficientEntitlementBalanceException) {
                $this->replyEphemeral($responseUrl, 'slack.interactive.insufficient_entitlement', $locale);

                // The transaction was rolled back and the EntityManager is
                // closed; further actions in this payload cannot be saved.
                break;
            } catch (ApprovalConflictException) {
                $this->replyEphemeral($responseUrl, 'slack.interactive.conflict', $locale);

                // The EntityManager is closed after a conflict; further
                // actions in this payload cannot be saved.
                break;
            }
        }

        return [];
    }

    /** Answers only the person who pressed the button; the original message stays. */
    private function replyEphemeral(string $responseUrl, string $messageKey, string $locale): void
    {
        if ('' === $responseUrl) {
            return;
        }

        $this->notifier->sendResponseUrl($responseUrl, [
            'replace_original' => false,
            'response_type' => 'ephemeral',
            'text' => $this->translator->trans($messageKey, [], null, $locale),
        ]);
    }

    /**
     * @return array{?string, ?int}
     */
    private function parseActionId(string $actionId): array
    {
        $parts = explode(':', $actionId, 2);
        if (2 !== \count($parts)) {
            return [null, null];
        }

        $id = (int) $parts[1];
        if ($id <= 0) {
            return [null, null];
        }

        return [$parts[0], $id];
    }

    /**
     * Mirrors the rules from LeaveRequestApprovalVoter for the Slack context
     * where no security session/token exists (auth is the HMAC signature).
     *
     * Rules:
     *   - Self-approval is always denied (four-eyes principle)
     *   - Admins may act on any request
     *   - Otherwise the actor must be the department lead or deputy
     */
    private function isActorAuthorizedToDecide(Employee $actor, LeaveRequest $leaveRequest): bool
    {
        if ($actor === $leaveRequest->getEmployee()) {
            return false;
        }

        $user = $actor->getUser();
        if (null !== $user && UserRole::Admin === $user->getRole()) {
            return true;
        }

        $department = $leaveRequest->getEmployee()->getDepartment();
        if (null === $department || !$department->isActive()) {
            return false;
        }

        return $actor === $department->getLead() || $actor === $department->getDeputy();
    }
}
