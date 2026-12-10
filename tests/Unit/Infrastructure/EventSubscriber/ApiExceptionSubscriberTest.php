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

namespace App\Tests\Unit\Infrastructure\EventSubscriber;

use App\Infrastructure\EventSubscriber\ApiExceptionSubscriber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;

final class ApiExceptionSubscriberTest extends TestCase
{
    #[Test]
    public function itIgnoresNonApiPaths(): void
    {
        $event = $this->exceptionEvent('/admin/employees', new NotFoundHttpException());

        $this->subscriber()->onKernelException($event);

        self::assertNull($event->getResponse());
    }

    #[Test]
    public function itMapsAuthenticationExceptionTo401WithChallenge(): void
    {
        $event = $this->exceptionEvent('/api/v1/employees', new CustomUserMessageAuthenticationException('nope'));

        $this->subscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame('Bearer realm="LeaveFlow API"', $response->headers->get('WWW-Authenticate'));
    }

    #[Test]
    public function itMapsAccessDeniedForAnonymousUserTo401(): void
    {
        $event = $this->exceptionEvent('/api/v1/employees', new AccessDeniedException());

        $this->subscriber(authenticatedUser: false)->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame('Bearer realm="LeaveFlow API"', $response->headers->get('WWW-Authenticate'));
    }

    #[Test]
    public function itMapsAccessDeniedForAuthenticatedUserTo403(): void
    {
        $event = $this->exceptionEvent('/api/v1/employees', new AccessDeniedException());

        $this->subscriber(authenticatedUser: true)->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertFalse($response->headers->has('WWW-Authenticate'));
    }

    #[Test]
    public function itKeepsHttpExceptionStatusCodes(): void
    {
        $event = $this->exceptionEvent('/api/v1/employees', new NotFoundHttpException('gone'));

        $this->subscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    #[Test]
    public function itFallsBackTo500ForUnexpectedExceptions(): void
    {
        $event = $this->exceptionEvent('/api/v1/employees', new \RuntimeException('boom'));

        $this->subscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    private function subscriber(bool $authenticatedUser = false): ApiExceptionSubscriber
    {
        $tokenStorage = $this->createStub(TokenStorageInterface::class);

        if ($authenticatedUser) {
            $token = $this->createStub(TokenInterface::class);
            $token->method('getUser')->willReturn($this->createStub(UserInterface::class));
            $tokenStorage->method('getToken')->willReturn($token);
        } else {
            $tokenStorage->method('getToken')->willReturn(null);
        }

        return new ApiExceptionSubscriber($tokenStorage);
    }

    private function exceptionEvent(string $path, \Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );
    }
}
