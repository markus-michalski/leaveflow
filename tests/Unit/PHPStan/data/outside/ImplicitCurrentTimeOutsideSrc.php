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

namespace App\Tests\Unit\PHPStan\data\outside;

final class ImplicitCurrentTimeOutsideSrc
{
    /** @return list<mixed> */
    public function all(): array
    {
        return [
            new \DateTimeImmutable(),
            time(),
        ];
    }
}
