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

namespace App\Infrastructure\EventSubscriber;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Converts exceptions on /api/* routes to JSON responses.
 * Without this, Symfony returns HTML error pages to API clients.
 *
 * Runs at priority 10, ahead of the firewall's own exception listener
 * (priority 1), so it owns the API error rendering. That means it must also
 * translate the security exceptions the firewall would otherwise have turned
 * into a challenge: an unauthenticated request gets 401 with a Bearer
 * challenge (not 500), and a forbidden authenticated request gets 403.
 *
 * Setting the response stops propagation, so Symfony's own error logging never
 * runs for these requests. Server errors are therefore logged here. For
 * unexpected exceptions the client only receives a generic message.
 */
final class ApiExceptionSubscriber implements EventSubscriberInterface
{
    private const string CHALLENGE = 'Bearer realm="LeaveFlow API"';
    private const string UNEXPECTED_ERROR = 'An unexpected error occurred.';

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', 10]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();

        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        $event->setResponse($this->buildResponse($event->getThrowable()));
    }

    private function buildResponse(\Throwable $exception): JsonResponse
    {
        // A failed authentication (e.g. bad token scheme) is always a 401.
        if ($exception instanceof AuthenticationException) {
            return $this->unauthorized($exception->getMessageKey());
        }

        // Access denied: 401 when nobody is authenticated (the firewall would
        // have issued a challenge), 403 when an authenticated client simply
        // lacks the required role.
        if ($exception instanceof AccessDeniedException) {
            return $this->isAuthenticated()
                ? $this->json(Response::HTTP_FORBIDDEN, $exception->getMessage())
                : $this->unauthorized('Authentication required.');
        }

        if ($exception instanceof HttpExceptionInterface) {
            if ($exception->getStatusCode() >= Response::HTTP_INTERNAL_SERVER_ERROR) {
                $this->logServerError($exception);
            }

            return $this->json($exception->getStatusCode(), $exception->getMessage());
        }

        $this->logServerError($exception);

        return $this->json(Response::HTTP_INTERNAL_SERVER_ERROR, self::UNEXPECTED_ERROR);
    }

    private function logServerError(\Throwable $exception): void
    {
        $this->logger->critical('Server error on an API request.', ['exception' => $exception]);
    }

    private function isAuthenticated(): bool
    {
        return $this->tokenStorage->getToken()?->getUser() instanceof UserInterface;
    }

    private function unauthorized(string $message): JsonResponse
    {
        return $this->json(Response::HTTP_UNAUTHORIZED, $message, ['WWW-Authenticate' => self::CHALLENGE]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function json(int $statusCode, string $message, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => true, 'message' => $message], $statusCode, $headers);
    }
}
