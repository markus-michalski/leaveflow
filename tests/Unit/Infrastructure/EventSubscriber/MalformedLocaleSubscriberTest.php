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

use App\Infrastructure\EventSubscriber\MalformedLocaleSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class MalformedLocaleSubscriberTest extends TestCase
{
    #[Test]
    #[DataProvider('acceptedLocales')]
    public function itLetsValidOrAbsentLocalePass(?string $locale): void
    {
        $this->expectNotToPerformAssertions();

        (new MalformedLocaleSubscriber())->onKernelRequest($this->requestEvent($locale));
    }

    #[Test]
    #[DataProvider('malformedLocales')]
    public function itRejectsMalformedLocaleWith400(string $locale): void
    {
        $this->expectException(BadRequestHttpException::class);

        (new MalformedLocaleSubscriber())->onKernelRequest($this->requestEvent($locale));
    }

    #[Test]
    public function itRejectsAnArrayValue(): void
    {
        $request = Request::create('/login', 'GET', ['_locale' => ['de', 'en']]);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        // InputBag throws this itself; the kernel renders it as a 400.
        $this->expectException(BadRequestException::class);

        (new MalformedLocaleSubscriber())->onKernelRequest($event);
    }

    #[Test]
    public function itOnlyActsOnTheMainRequest(): void
    {
        $this->expectNotToPerformAssertions();

        // A malformed sub-request must not abort the whole response.
        (new MalformedLocaleSubscriber())->onKernelRequest(
            $this->requestEvent('de?_locale=en', HttpKernelInterface::SUB_REQUEST)
        );
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function acceptedLocales(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'two-letter' => ['de'];
        yield 'english' => ['en'];
        yield 'with region' => ['de_DE'];
        yield 'english region' => ['en_US'];
        yield 'three-letter language' => ['fil'];
        yield 'with script' => ['zh_Hant'];
        yield 'with script and region' => ['zh_Hant_TW'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedLocales(): iterable
    {
        yield 'chained attack value' => ['de?_locale=en?_locale=de?_locale=de'];
        yield 'hyphen instead of underscore' => ['en-US'];
        yield 'lowercase region' => ['de_de'];
        yield 'too long' => ['english'];
        yield 'too short' => ['d'];
        yield 'trailing junk' => ['de_DEE'];
        yield 'trailing newline' => ["de\n"];
        yield 'path traversal' => ['../../etc/passwd'];
    }

    private function requestEvent(?string $locale, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $query = null === $locale ? [] : ['_locale' => $locale];
        $request = Request::create('/login', 'GET', $query);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }
}
