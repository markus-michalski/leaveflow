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

namespace App\Domain\Calculator;

/**
 * Calendar-day difference, timezone-agnostic. Doctrine returns DATE columns
 * at midnight in PHP's default timezone while ClockInterface uses UTC, so a
 * naive `diff()->days` between the two leaks DST and offset hours and shifts
 * the count by one. Both dates are projected onto UTC midnight first.
 */
final class CalendarDays
{
    public static function between(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $utc = new \DateTimeZone('UTC');
        $fromUtc = new \DateTimeImmutable($from->format('Y-m-d'), $utc);
        $toUtc = new \DateTimeImmutable($to->format('Y-m-d'), $utc);

        return (int) $fromUtc->diff($toUtc)->days;
    }
}
