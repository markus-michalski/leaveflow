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

namespace App\Application\Input;

/**
 * Typed reads of input values that arrive as mixed: form field data,
 * decoded request payloads, console arguments.
 *
 * string() converts scalars, null and Stringable objects like a PHP cast and
 * gives '' for anything else. int() and float() are stricter than a cast: they
 * accept only int, float and numeric strings and give 0 for everything else
 * (booleans, partly numeric strings such as '12abc', arrays, objects).
 */
final class InputValue
{
    public static function string(mixed $value): string
    {
        return \is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }

    public static function float(mixed $value): float
    {
        return \is_int($value) || \is_float($value) || (\is_string($value) && is_numeric($value)) ? (float) $value : 0.0;
    }

    public static function int(mixed $value): int
    {
        return \is_int($value) || \is_float($value) || (\is_string($value) && is_numeric($value)) ? (int) $value : 0;
    }
}
