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

final class ExplicitTime
{
    /** @return list<mixed> */
    public function all(string $userInput): array
    {
        return [
            new \DateTimeImmutable('2026-01-01'),
            new \DateTime('2026-01-01 10:00:00'),
            new \DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('January 2026'),
            new \DateTimeImmutable('@1700000000'),
            new \DateTimeImmutable($userInput),
            new \DateTimeZone('Europe/Berlin'),
            \DateTimeImmutable::createFromFormat('!Y-m-d', '2026-01-01'),
            date('Y', 0),
            gmdate('Y', 0),
            strtotime('+1 day', 0),
            mktime(0, 0, 0, 1, 1, 2026),
            date_create('2026-01-01'),
            getdate(0),
            \DateTimeImmutable::createFromFormat('Y-m-d|', '2026-01-01'),
            \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-01-01 10:00:00'),
            \DateTimeImmutable::createFromFormat('Y-m-d H:i', '2026-01-01 10:00'),
            \DateTimeImmutable::createFromFormat('U', '1700000000'),
            \DateTimeImmutable::createFromFormat($userInput, '2026-01-01'),
            date_create_immutable_from_format('!d.m.Y', '01.01.2026'),
            new \DateTimeImmutable('2026-01-01', timezone: new \DateTimeZone('UTC')),
            new \DateTimeImmutable(datetime: '2026-01-01'),
            idate('Y', 0),
            gmmktime(0, 0, 0, 1, 1, 2026),
            strftime('%Y', 0),
        ];
    }
}
