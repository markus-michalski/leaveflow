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

namespace App\Tests\Unit\Presentation\Http;

use App\Presentation\Http\YearQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(YearQuery::class)]
final class YearQueryTest extends TestCase
{
    #[Test]
    #[DataProvider('cases')]
    public function readsTheYearFilter(?string $param, ?int $expected): void
    {
        $query = null === $param ? [] : ['year' => $param];

        self::assertSame($expected, YearQuery::fromRequest(new Request($query), 2026));
    }

    /**
     * @return iterable<string, array{string|null, int|null}>
     */
    public static function cases(): iterable
    {
        yield 'missing' => [null, 2026];
        yield 'empty' => ['', 2026];
        yield 'all' => ['all', null];
        yield 'year' => ['2024', 2024];
        yield 'garbage' => ['20x4', 2026];
        yield 'negative' => ['-1', 2026];
    }
}
