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

namespace App\Tests\Unit\PHPStan\data\src;

final class ImplicitCurrentTime
{
    /** @return list<mixed> */
    public function all(): array
    {
        return [
            new \DateTimeImmutable(),
            new \DateTime(),
            new \DateTimeImmutable('now'),
            new \DateTimeImmutable('today'),
            new \DateTime('+1 day'),
            time(),
            microtime(true),
            hrtime(true),
            date('Y'),
            gmdate('Y'),
            strtotime('+1 day'),
            mktime(0, 0, 0),
            date_create(),
            date_create_immutable('now'),
            getdate(),
            \DateTimeImmutable::createFromFormat('Y-m-d', '2026-01-01'),
            \DateTime::createFromFormat('Y-m-d', '2026-01-01'),
            date_create_from_format('Y-m-d', '2026-01-01'),
            date_create_immutable_from_format('H:i', '10:00'),
            new \DateTimeImmutable(timezone: new \DateTimeZone('UTC')),
            gettimeofday(true),
            idate('Y'),
            localtime(),
            gmmktime(0, 0, 0),
            strftime('%Y'),
            gmstrftime('%Y'),
        ];
    }
}
