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

namespace App\Tests\Unit\Application\Onboarding;

use App\Application\Onboarding\FirstRunSubscriber;
use App\Domain\Entity\Company;
use App\Domain\Repository\CompanyRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[CoversClass(FirstRunSubscriber::class)]
final class FirstRunSubscriberTest extends TestCase
{
    #[Test]
    public function redirectsToSetupWhileNoCompanyExists(): void
    {
        $subscriber = $this->subscriber($this->repositoryReturning(null));

        $event = $this->dispatch($subscriber, '/dashboard');

        self::assertInstanceOf(RedirectResponse::class, $event->getResponse());
        self::assertSame('/setup', $event->getResponse()->getTargetUrl());
    }

    #[Test]
    public function letsTheSetupPageThrough(): void
    {
        $subscriber = $this->subscriber($this->repositoryReturning(null));

        self::assertNull($this->dispatch($subscriber, '/setup')->getResponse());
    }

    #[Test]
    public function asksTheDatabaseOnlyOncePerRequestCycle(): void
    {
        $repository = $this->createMock(CompanyRepository::class);
        $repository->expects(self::once())->method('findOneBy')->willReturn($this->createStub(Company::class));
        $subscriber = $this->subscriber($repository);

        $this->dispatch($subscriber, '/dashboard');
        $this->dispatch($subscriber, '/dashboard');
    }

    #[Test]
    public function resetForgetsTheCachedStatusSoALongRunningWorkerSeesTheFinishedSetup(): void
    {
        $repository = $this->createStub(CompanyRepository::class);
        $repository->method('findOneBy')->willReturnOnConsecutiveCalls(null, $this->createStub(Company::class));
        $subscriber = $this->subscriber($repository);

        self::assertNotNull($this->dispatch($subscriber, '/dashboard')->getResponse());

        $subscriber->reset();

        self::assertNull($this->dispatch($subscriber, '/dashboard')->getResponse());
    }

    private function subscriber(CompanyRepository $repository): FirstRunSubscriber
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/setup');

        return new FirstRunSubscriber($repository, $urlGenerator);
    }

    private function repositoryReturning(?Company $company): CompanyRepository
    {
        $repository = $this->createStub(CompanyRepository::class);
        $repository->method('findOneBy')->willReturn($company);

        return $repository;
    }

    private function dispatch(FirstRunSubscriber $subscriber, string $path): RequestEvent
    {
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create($path), HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onRequest($event);

        return $event;
    }
}
