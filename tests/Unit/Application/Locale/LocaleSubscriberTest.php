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

namespace App\Tests\Unit\Application\Locale;

use App\Application\Locale\LocaleSubscriber;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\LocaleAwareInterface;

#[CoversClass(LocaleSubscriber::class)]
final class LocaleSubscriberTest extends TestCase
{
    private Security&Stub $security;
    private LocaleAwareInterface&Stub $translator;
    private HttpKernelInterface&Stub $kernel;
    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        $this->security = $this->createStub(Security::class);
        $this->translator = $this->createStub(LocaleAwareInterface::class);
        $this->kernel = $this->createStub(HttpKernelInterface::class);

        $this->company = new Company('Acme GmbH');
        $this->user = new User($this->company, 'jane@example.com', UserRole::Employee);
    }

    #[Test]
    public function subscribesToKernelRequestWithHigherPriorityThanSecurityFirewall(): void
    {
        $events = LocaleSubscriber::getSubscribedEvents();

        self::assertArrayHasKey(KernelEvents::REQUEST, $events);

        $config = $events[KernelEvents::REQUEST];
        $priority = \is_array($config) ? $config[1] : 0;
        self::assertGreaterThan(0, $priority, 'Must run after firewall (firewall priority is 8)');
    }

    #[Test]
    public function subRequestIsIgnored(): void
    {
        $security = $this->createMock(Security::class);
        $this->security = $security;
        $translator = $this->createMock(LocaleAwareInterface::class);
        $this->translator = $translator;

        $security->expects(self::never())->method('getUser');
        $translator->expects(self::never())->method('setLocale');

        $request = Request::create('/profile');
        $event = new RequestEvent($this->kernel, $request, HttpKernelInterface::SUB_REQUEST);

        $this->makeSubscriber()->onRequest($event);
    }

    #[Test]
    public function unauthenticatedRequestLeavesLocaleUnchanged(): void
    {
        $translator = $this->createMock(LocaleAwareInterface::class);
        $this->translator = $translator;

        $this->security->method('getUser')->willReturn(null);
        $translator->expects(self::never())->method('setLocale');

        $request = Request::create('/profile');
        $request->setLocale('fr');
        $event = $this->makeMainEvent($request);

        $this->makeSubscriber()->onRequest($event);

        self::assertSame('fr', $request->getLocale());
    }

    #[Test]
    public function nullLocaleDoesNotOverrideBrowserLocale(): void
    {
        $translator = $this->createMock(LocaleAwareInterface::class);
        $this->translator = $translator;

        $this->user->setLocale(null);
        $this->security->method('getUser')->willReturn($this->user);
        $translator->expects(self::never())->method('setLocale');

        $request = Request::create('/profile');
        $request->setLocale('fr');
        $event = $this->makeMainEvent($request);

        $this->makeSubscriber()->onRequest($event);

        self::assertSame('fr', $request->getLocale());
    }

    #[Test]
    public function germanLocaleIsApplied(): void
    {
        $translator = $this->createMock(LocaleAwareInterface::class);
        $this->translator = $translator;

        $this->user->setLocale('de');
        $this->security->method('getUser')->willReturn($this->user);
        $translator->expects(self::once())->method('setLocale')->with('de');

        $request = Request::create('/profile');
        $event = $this->makeMainEvent($request);

        $this->makeSubscriber()->onRequest($event);

        self::assertSame('de', $request->getLocale());
    }

    #[Test]
    public function englishLocaleIsApplied(): void
    {
        $translator = $this->createMock(LocaleAwareInterface::class);
        $this->translator = $translator;

        $this->user->setLocale('en');
        $this->security->method('getUser')->willReturn($this->user);
        $translator->expects(self::once())->method('setLocale')->with('en');

        $request = Request::create('/profile');
        $event = $this->makeMainEvent($request);

        $this->makeSubscriber()->onRequest($event);

        self::assertSame('en', $request->getLocale());
    }

    private function makeMainEvent(Request $request): RequestEvent
    {
        return new RequestEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function makeSubscriber(): LocaleSubscriber
    {
        return new LocaleSubscriber($this->security, $this->translator);
    }
}
