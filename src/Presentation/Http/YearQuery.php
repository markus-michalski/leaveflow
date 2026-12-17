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

namespace App\Presentation\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the `?year=` filter of list and export screens: `all` means no
 * filter (null), digits select that year, anything else falls back to the
 * given default.
 */
final class YearQuery
{
    public static function fromRequest(Request $request, int $default): ?int
    {
        $yearParam = $request->query->get('year');

        return match (true) {
            'all' === $yearParam => null,
            \is_string($yearParam) && '' !== $yearParam && ctype_digit($yearParam) => (int) $yearParam,
            default => $default,
        };
    }
}
