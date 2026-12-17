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
        ];
    }
}
