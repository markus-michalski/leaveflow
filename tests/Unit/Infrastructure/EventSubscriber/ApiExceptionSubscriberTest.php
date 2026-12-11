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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

    #[Test]
    public function itReturnsAGenericMessageForUnexpectedExceptions(): void
    {
        $event = $this->exceptionEvent('/api/v1/employees', new \RuntimeException('internal detail'));

        $this->subscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertJsonStringEqualsJsonString(
            '{"error":true,"message":"An unexpected error occurred."}',
            (string) $response->getContent(),
        );
    }

    #[Test]
    public function itLogsUnexpectedExceptions(): void
    {
        $exception = new \RuntimeException('internal detail');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('critical')
            ->with(self::anything(), ['exception' => $exception]);

        $this->subscriber(logger: $logger)->onKernelException(
            $this->exceptionEvent('/api/v1/employees', $exception),
        );
    }

    #[Test]
    public function itKeepsTheMessageOfHttpExceptionsWithoutLoggingThem(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method(self::anything());
        $event = $this->exceptionEvent('/api/v1/employees', new NotFoundHttpException('Location not found.'));

        $this->subscriber(logger: $logger)->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertJsonStringEqualsJsonString(
            '{"error":true,"message":"Location not found."}',
            (string) $response->getContent(),
        );
    }

    #[Test]
    #[TestWith([Response::HTTP_INTERNAL_SERVER_ERROR])]
    #[TestWith([Response::HTTP_SERVICE_UNAVAILABLE])]
    public function itLogsHttpExceptionsWithAServerErrorStatus(int $status): void
    {
        $exception = new HttpException($status, 'Storage unavailable.');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('critical')
            ->with(self::anything(), ['exception' => $exception]);
        $event = $this->exceptionEvent('/api/v1/employees', $exception);

        $this->subscriber(logger: $logger)->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame($status, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString(
            '{"error":true,"message":"Storage unavailable."}',
            (string) $response->getContent(),
        );
    }

    #[Test]
    #[DataProvider('securityExceptions')]
    public function itDoesNotLogSecurityExceptions(\Throwable $exception): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method(self::anything());

        $this->subscriber(logger: $logger)->onKernelException(
            $this->exceptionEvent('/api/v1/employees', $exception),
        );
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function securityExceptions(): iterable
    {
        yield 'failed authentication' => [new CustomUserMessageAuthenticationException('nope')];
        yield 'access denied' => [new AccessDeniedException()];
    }

    private function subscriber(bool $authenticatedUser = false, ?LoggerInterface $logger = null): ApiExceptionSubscriber
    {
        $tokenStorage = $this->createStub(TokenStorageInterface::class);

        if ($authenticatedUser) {
            $token = $this->createStub(TokenInterface::class);
            $token->method('getUser')->willReturn($this->createStub(UserInterface::class));
            $tokenStorage->method('getToken')->willReturn($token);
        } else {
            $tokenStorage->method('getToken')->willReturn(null);
        }

        return new ApiExceptionSubscriber($tokenStorage, $logger ?? new NullLogger());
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
