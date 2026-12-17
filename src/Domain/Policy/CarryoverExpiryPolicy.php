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

namespace App\Domain\Policy;

/**
 * BUrlG §7 Abs. 3 grants employees a 3-month grace period (until 31.03. of
 * the carryover year) to use untaken leave. The employer cannot shorten this
 * floor; an admin can only extend it (illness, parental leave, missing
 * employer notice per BAG case law). For a carryover entry of year N the
 * earliest valid expiry is therefore N-03-31, which is also the default the
 * year transition sets.
 */
final class CarryoverExpiryPolicy
{
    public static function earliestExpiry(int $carryoverYear): \DateTimeImmutable
    {
        return new \DateTimeImmutable(\sprintf('%04d-03-31', $carryoverYear));
    }

    public static function allows(\DateTimeImmutable $expiresAt, int $carryoverYear): bool
    {
        return $expiresAt >= self::earliestExpiry($carryoverYear);
    }
}
