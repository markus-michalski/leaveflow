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

namespace App\Presentation\Controller\Webhook;

use App\Application\Input\InputValue;
use App\Application\Notification\Slack\SlackApprovalActionHandler;
use App\Application\Notification\Slack\SlackLeaveRequestSubmissionHandler;
use App\Application\Security\EncryptionServiceInterface;
use App\Application\Security\SlackSignatureVerifier;
use App\Domain\Repository\CompanyRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Handles Slack interactive component payloads.
 *
 * Two payload types are processed:
 *   block_actions    — Approve / Reject button clicks on leave-request cards
 *   view_submission  — Modal form submission from the /urlaub slash command
 *
 * All requests are HMAC-verified before any business logic runs.
 * Responses must be delivered within Slack's 3-second timeout.
 */
#[Route('/webhook/slack')]
final class SlackInteractiveController extends AbstractController
{
    public function __construct(
        private readonly CompanyRepository $companyRepository,
        private readonly SlackSignatureVerifier $signatureVerifier,
        private readonly EncryptionServiceInterface $encryption,
        private readonly SlackApprovalActionHandler $approvalActions,
        private readonly SlackLeaveRequestSubmissionHandler $leaveRequestSubmission,
    ) {
    }

    #[Route('/interactive', name: 'app_slack_interactive', methods: ['POST'])]
    public function interactive(Request $request): Response
    {
        $signingSecret = $this->resolveSigningSecret();
        if (null === $signingSecret) {
            return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if (!$this->signatureVerifier->verify($request, $signingSecret)) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $raw = (string) $request->request->get('payload', '');
        if ('' === $raw) {
            return new JsonResponse(['error' => 'missing payload'], Response::HTTP_BAD_REQUEST);
        }

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($raw, associative: true);
        if (!\is_array($payload)) {
            return new JsonResponse(['error' => 'invalid payload'], Response::HTTP_BAD_REQUEST);
        }

        $type = InputValue::string($payload['type'] ?? null);

        return match ($type) {
            'block_actions' => new JsonResponse($this->approvalActions->handle($payload)),
            'view_submission' => new JsonResponse($this->leaveRequestSubmission->handle($payload)),
            default => new JsonResponse([]),
        };
    }

    private function resolveSigningSecret(): ?string
    {
        $company = $this->companyRepository->findOneBy([]);
        if (null === $company || !$company->isSlackEnabled()) {
            return null;
        }

        $encryptedSecret = $company->getSlackSigningSecret();
        if (null === $encryptedSecret) {
            return null;
        }

        return $this->encryption->tryDecrypt($encryptedSecret);
    }
}
