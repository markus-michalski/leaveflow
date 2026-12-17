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

namespace App\Tests\Unit\Domain\Policy;

use App\Domain\Policy\CarryoverExpiryPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CarryoverExpiryPolicy::class)]
final class CarryoverExpiryPolicyTest extends TestCase
{
    #[Test]
    public function earliestExpiryIsTheThirtyFirstOfMarchAtMidnight(): void
    {
        self::assertSame('2027-03-31 00:00:00', CarryoverExpiryPolicy::earliestExpiry(2027)->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function anExpiryOnOrAfterTheFloorIsAllowed(): void
    {
        self::assertTrue(CarryoverExpiryPolicy::allows(new \DateTimeImmutable('2027-03-31'), 2027));
        self::assertTrue(CarryoverExpiryPolicy::allows(new \DateTimeImmutable('2027-06-30'), 2027));
    }

    #[Test]
    public function anExpiryBeforeTheFloorIsNotAllowed(): void
    {
        self::assertFalse(CarryoverExpiryPolicy::allows(new \DateTimeImmutable('2027-03-30'), 2027));
        self::assertFalse(CarryoverExpiryPolicy::allows(new \DateTimeImmutable('2026-12-31'), 2027));
    }
}
