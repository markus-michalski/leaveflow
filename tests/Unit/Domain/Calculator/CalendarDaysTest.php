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

namespace App\Tests\Unit\Domain\Calculator;

use App\Domain\Calculator\CalendarDays;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CalendarDays::class)]
final class CalendarDaysTest extends TestCase
{
    #[Test]
    public function countsCalendarDaysIgnoringTheTimeOfDay(): void
    {
        self::assertSame(3, CalendarDays::between(
            new \DateTimeImmutable('2026-05-01 23:30:00'),
            new \DateTimeImmutable('2026-05-04 00:10:00'),
        ));
    }

    #[Test]
    public function ignoresTimezoneAndDaylightSavingOffsets(): void
    {
        // Doctrine hands DATE columns back at midnight in the PHP default zone,
        // the clock runs in UTC; across the DST switch a naive diff loses a day.
        self::assertSame(1, CalendarDays::between(
            new \DateTimeImmutable('2026-03-28 00:00:00', new \DateTimeZone('Europe/Berlin')),
            new \DateTimeImmutable('2026-03-29 03:00:00', new \DateTimeZone('UTC')),
        ));
    }

    #[Test]
    public function isZeroOnTheSameDay(): void
    {
        self::assertSame(0, CalendarDays::between(
            new \DateTimeImmutable('2026-05-01 08:00:00'),
            new \DateTimeImmutable('2026-05-01 18:00:00'),
        ));
    }

    #[Test]
    public function isTheAbsoluteDistance(): void
    {
        self::assertSame(2, CalendarDays::between(
            new \DateTimeImmutable('2026-05-03'),
            new \DateTimeImmutable('2026-05-01'),
        ));
    }
}
